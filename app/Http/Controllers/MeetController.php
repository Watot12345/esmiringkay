<?php

namespace App\Http\Controllers;

use App\Domain\Connections\Services\ConnectionService;
use App\Domain\Matching\Services\MatchingEngine;
use App\Domain\Matching\Services\PresenceService;
use App\Domain\Moderation\Models\Report;
use App\Domain\Moderation\Models\Sanction;
use App\Domain\Moderation\Services\ModerationQueueService;
use App\Domain\Moderation\Services\SentinelService;
use App\Domain\Rooms\Events\KeepRequested;
use App\Domain\Rooms\Events\MessageSent;
use App\Domain\Rooms\Events\RoomEnded;
use App\Domain\Rooms\Events\RoomReactionSent;
use App\Domain\Rooms\Events\UserTyping;
use App\Domain\Rooms\Events\WebRtcSignal;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Services\ActivityService;
use App\Domain\Rooms\Services\TurnCredentialService;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class MeetController extends Controller
{
    public function __construct(
        protected MatchingEngine $matchingEngine,
        protected PresenceService $presenceService,
        protected TurnCredentialService $turnService,
        protected SentinelService $sentinelService,
        protected ModerationQueueService $moderationService,
        protected ConnectionService $connectionService,
        protected ActivityService $activityService
    ) {}

    /**
     * Home / Meet Screen
     */
    public function index(Request $request): Response
    {
        if ($request->user()) {
            $this->presenceService->touch($request->user());
        }

        return Inertia::render('Welcome', [
            'onlineCount' => $this->presenceService->onlineCount(),
            'queueCounts' => $this->matchingEngine->waitingCountsByMode(),
            'defaultVibe' => 'Chill',
        ]);
    }

    /**
     * Start matchmaking or attempt pairing
     */
    public function match(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vibe' => 'required|string|in:Chill,Vent,Play,Spark,Debate',
            'mode' => 'required|string|in:text,video,mask',
            'ticket_id' => 'nullable|string',
            'user_id' => 'nullable|string',
            'companion' => 'nullable|boolean',
            'interests' => 'nullable|array|max:5',
            'interests.*' => 'string|max:24',
        ]);

        $user = $request->user();
        if ($user) {
            $this->presenceService->touch($user);
        }

        $ticketId = $validated['ticket_id'] ?? (string) Str::uuid();
        $userId = (string) ($user?->id ?? $validated['user_id'] ?? session()->getId());
        $interests = $this->matchingEngine->normalizeInterests($validated['interests'] ?? []);

        // Instant test companion room only in local/testing environments
        if (! empty($validated['companion']) && app()->environment(['local', 'testing'])) {
            $room = Room::create([
                'type' => $validated['mode'],
                'vibe' => $validated['vibe'],
                'started_at' => now(),
            ]);

            if ($user) {
                $room->participants()->syncWithoutDetaching([
                    $user->id => ['joined_at' => now()],
                ]);
            }

            return response()->json([
                'status' => 'matched',
                'room_id' => $room->id,
                'vibe' => $room->vibe,
                'mode' => $room->type,
            ]);
        }

        $room = $this->matchingEngine->matchOrEnqueue(
            ticketId: $ticketId,
            userId: $userId,
            vibe: $validated['vibe'],
            mode: $validated['mode'],
            interests: $interests
        );

        if ($room) {
            return response()->json([
                'status' => 'matched',
                'room_id' => $room->id,
                'vibe' => $room->vibe,
                'mode' => $room->type,
            ]);
        }

        return response()->json([
            'status' => 'waiting',
            'ticket_id' => $ticketId,
            'vibe' => $validated['vibe'],
            'mode' => $validated['mode'],
        ]);
    }

    /**
     * Create a shareable private 1-on-1 room invite link so users can bring a friend directly.
     */
    public function createInvite(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vibe' => 'required|string|in:Chill,Vent,Play,Spark,Debate',
            'mode' => 'required|string|in:text,video,mask',
        ]);

        $user = $request->user();
        abort_if(! $user, 401);

        $this->presenceService->touch($user);

        $room = Room::create([
            'type' => $validated['mode'],
            'vibe' => $validated['vibe'],
            'started_at' => now(),
        ]);

        $room->participants()->syncWithoutDetaching([
            $user->id => ['joined_at' => now()],
        ]);

        $code = Str::lower(Str::random(8));
        Cache::put("room_invite:{$code}", $room->id, 3600);
        Cache::put("room_invite_code:{$room->id}", $code, 3600);

        return response()->json([
            'room_id' => $room->id,
            'invite_code' => $code,
            'invite_url' => route('room.join', ['code' => $code]),
            'vibe' => $room->vibe,
            'mode' => $room->type,
        ]);
    }

    /**
     * Join a private room via its shareable invite code.
     */
    public function joinInvite(Request $request, string $code): RedirectResponse
    {
        $roomId = Cache::get("room_invite:{$code}");
        if (! is_string($roomId) || $roomId === '') {
            return redirect()->route('home')->with('error', 'This invite link has expired or does not exist.');
        }

        $room = Room::find($roomId);
        if (! $room || $room->ended_at !== null) {
            return redirect()->route('home')->with('error', 'This private room has already ended.');
        }

        $user = $request->user();
        if (! $user) {
            return redirect()->route('home');
        }

        $this->presenceService->touch($user);

        $alreadyInRoom = $room->participants()->where('users.id', $user->id)->exists();
        if (! $alreadyInRoom && $room->participants()->count() >= 2) {
            return redirect()->route('home')->with('error', 'This private room is already full.');
        }

        $room->participants()->syncWithoutDetaching([
            $user->id => ['joined_at' => now()],
        ]);

        return redirect()->route('room.show', ['id' => $room->id]);
    }

    /**
     * Poll ticket status while waiting in matching queue
     */
    public function matchStatus(Request $request): JsonResponse
    {
        $ticketId = $request->query('ticket_id');
        if (! $ticketId) {
            return response()->json(['status' => 'invalid'], 400);
        }

        if ($request->user()) {
            $this->presenceService->touch($request->user());
        }

        $match = $this->matchingEngine->getTicketMatch($ticketId);
        if ($match) {
            return response()->json([
                'status' => 'matched',
                'room_id' => $match['room_id'],
                'vibe' => $match['vibe'],
                'mode' => $match['mode'],
            ]);
        }

        $this->matchingEngine->heartbeat($ticketId);

        $meta = $this->matchingEngine->getTicketMeta($ticketId);
        $shouldRelax = $request->boolean('relax')
            || ($meta && (microtime(true) - (float) ($meta['joined_at'] ?? microtime(true))) >= 8.0);

        if ($shouldRelax && $meta) {
            $room = $this->matchingEngine->attemptRelaxedMatch(
                ticketId: $ticketId,
                userId: (string) $meta['user_id'],
                originalVibe: (string) $meta['vibe'],
                mode: (string) $meta['mode'],
                lang: (string) ($meta['lang'] ?? 'en'),
                pool: (string) ($meta['pool'] ?? 'standard'),
                interests: is_array($meta['interests'] ?? null) ? $meta['interests'] : []
            );

            if ($room) {
                return response()->json([
                    'status' => 'matched',
                    'room_id' => $room->id,
                    'vibe' => $room->vibe,
                    'mode' => $room->type,
                    'relaxed' => true,
                ]);
            }
        }

        return response()->json([
            'status' => 'waiting',
            'ticket_id' => $ticketId,
            'relaxed' => $shouldRelax,
            'online_count' => $this->presenceService->onlineCount(),
        ]);
    }

    /**
     * Room live session
     */
    public function room(Request $request, string $id): Response
    {
        $room = Room::findOrFail($id);
        $user = $request->user();

        if ($user) {
            $this->authorizeRoomParticipant($room, $user);
            $this->presenceService->touch($user);
        }

        $userId = (string) ($user?->id ?? 'guest_'.substr(session()->getId(), 0, 8));
        $partner = $user ? $this->resolveRoomPartner($room, $user) : null;

        // Deterministic initiator: the first participant recorded in cache becomes the offer initiator
        $initiatorKey = "room_initiator:{$room->id}";
        $initiatorId = Cache::remember($initiatorKey, 600, fn () => $userId);
        $isInitiator = ($initiatorId === $userId);

        $inviteCode = Cache::get("room_invite_code:{$room->id}");
        $sharedInterests = Cache::get("room_shared_interests:{$room->id}", []);

        return Inertia::render('Room/Show', [
            'room' => [
                'id' => $room->id,
                'vibe' => $room->vibe,
                'type' => $room->type,
                'started_at' => $room->started_at,
            ],
            'currentUserId' => $userId,
            'partnerName' => $partner?->display_name ?? $partner?->name ?? 'Stranger',
            'starterPrompt' => $this->pickStarterPrompt($room->vibe),
            'sharedInterests' => is_array($sharedInterests) ? $sharedInterests : [],
            'inviteUrl' => is_string($inviteCode) ? route('room.join', ['code' => $inviteCode]) : null,
            'isInitiator' => $isInitiator,
            'iceServers' => $this->turnService->generateIceServers($userId),
        ]);
    }

    /**
     * WebRTC signaling relay (Offer, Answer, ICE candidates, ready, unmask)
     */
    public function signal(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'signalType' => 'required|string|in:ready,offer,answer,candidate,unmask_request,unmask_accept',
            'payload' => 'nullable|array',
            'sender_id' => 'nullable|string',
        ]);

        $room = Room::findOrFail($id);
        $user = $request->user();

        if ($user) {
            $this->authorizeRoomParticipant($room, $user);
        }

        $senderId = (string) ($user?->id ?? $validated['sender_id'] ?? 'guest_'.substr(session()->getId(), 0, 8));

        broadcast(new WebRtcSignal(
            roomId: $room->id,
            senderId: $senderId,
            signalType: $validated['signalType'],
            payload: $validated['payload'] ?? []
        ));

        return response()->json(['success' => true]);
    }

    /**
     * Broadcast a live floating emoji reaction to both room participants.
     */
    public function react(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'emoji' => 'required|string|in:flame,smile,heart,sparkles,star,thumbs-up,🔥,😂,💜,✨,😮,👏',
        ]);

        $room = Room::findOrFail($id);
        $user = $request->user();
        abort_if(! $user, 401);

        $this->authorizeRoomParticipant($room, $user);

        broadcast(new RoomReactionSent(
            roomId: $room->id,
            senderId: (string) $user->id,
            emoji: $validated['emoji']
        ));

        return response()->json([
            'success' => true,
            'emoji' => $validated['emoji'],
        ]);
    }

    /**
     * Broadcast live typing status to the room partner.
     */
    public function typing(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'typing' => 'required|boolean',
        ]);

        $room = Room::findOrFail($id);
        $user = $request->user();
        abort_if(! $user, 401);

        $this->authorizeRoomParticipant($room, $user);

        broadcast(new UserTyping(
            roomId: $room->id,
            senderId: (string) $user->id,
            typing: (bool) $validated['typing']
        ))->toOthers();

        return response()->json(['success' => true]);
    }

    protected function pickStarterPrompt(string $vibe): string
    {
        $prompts = [
            'Chill' => [
                'What song instantly puts you in a calm mood?',
                'What is your favorite late-night comfort snack?',
                'If you could teleport anywhere peaceful right now, where would you go?',
            ],
            'Vent' => [
                'What is one thing on your mind today that you just want to get off your chest?',
                'Scale of 1 to 10, how heavy was your week?',
            ],
            'Play' => [
                'Quick: would you rather fight 1 horse-sized duck or 100 duck-sized horses?',
                'What is the most useless talent you secretly have?',
                'Name a movie you could quote from memory.',
            ],
            'Spark' => [
                'What is a tiny green flag in people that you immediately notice?',
                'What is something you are genuinely excited about lately?',
            ],
            'Debate' => [
                'Hot take: pineapple on pizza — genius or culinary crime?',
                'Is a hotdog a sandwich? Defend your answer.',
                'Cats vs dogs: which one actually runs the household?',
            ],
        ];

        $pool = $prompts[$vibe] ?? $prompts['Chill'];

        return $pool[array_rand($pool)];
    }

    /**
     * Send message in live room (Protected by Sentinel automated safety engine)
     */
    public function sendMessage(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'body' => 'required|string|max:1000',
            'sender_id' => 'nullable|string',
        ]);

        $room = Room::findOrFail($id);
        $sender = $request->user();

        if ($sender) {
            $this->authorizeRoomParticipant($room, $sender);
            $this->presenceService->touch($sender);
        }

        // 1. Sentinel automated safety check (09-agents.md)
        $safety = $this->sentinelService->inspectText($validated['body'], $room->id, $sender);

        if ($safety['flagged']) {
            if ($safety['is_crisis']) {
                return response()->json([
                    'success' => false,
                    'flagged' => true,
                    'crisis' => true,
                    'message' => 'You are not alone. Please consider reaching out to the National Center for Mental Health (PH: 1553 / 0917-899-8727) or your local crisis line.',
                ], 422);
            }

            return response()->json([
                'success' => false,
                'flagged' => true,
                'reason' => $safety['reason'],
            ], 403);
        }

        // 2. Broadcast safe message
        $senderId = (string) ($sender?->id ?? $validated['sender_id'] ?? 'guest_'.substr(session()->getId(), 0, 8));
        $timestamp = now()->toTimeString();

        broadcast(new MessageSent($room->id, $senderId, $validated['body'], $timestamp));

        return response()->json([
            'success' => true,
            'body' => $validated['body'],
            'timestamp' => $timestamp,
            'sender_id' => $senderId,
        ]);
    }

    /**
     * Skip/End the current room
     */
    public function skip(Request $request, string $id): JsonResponse
    {
        $room = Room::findOrFail($id);
        $user = $request->user();

        if ($user) {
            $this->authorizeRoomParticipant($room, $user);

            $room->participants()->updateExistingPivot($user->id, [
                'skipped' => true,
                'left_at' => now(),
            ]);

            $partner = $this->resolveRoomPartner($room, $user);
            if ($partner) {
                $this->matchingEngine->recordSkip((string) $user->id, (string) $partner->id);
            }
        }

        $room->update([
            'ended_at' => now(),
            'end_reason' => 'skip',
        ]);

        broadcast(new RoomEnded($room->id, 'skip'))->toOthers();

        return response()->json(['success' => true]);
    }

    /**
     * Gracefully leave the current room (e.g. tab close via sendBeacon) without a 7-day skip ban.
     */
    public function leave(Request $request, string $id): JsonResponse
    {
        $room = Room::findOrFail($id);
        $user = $request->user();

        if ($user) {
            $this->authorizeRoomParticipant($room, $user);

            $room->participants()->updateExistingPivot($user->id, [
                'left_at' => now(),
            ]);
        }

        if ($room->ended_at !== null) {
            return response()->json([
                'success' => true,
                'already_ended' => true,
            ]);
        }

        $room->update([
            'ended_at' => now(),
            'end_reason' => 'leave',
        ]);

        broadcast(new RoomEnded($room->id, 'leave'))->toOthers();

        return response()->json([
            'success' => true,
            'already_ended' => false,
        ]);
    }

    /**
     * 1-tap "Next Stranger": end current room, exclude current partner, and immediately re-enter matchmaking.
     */
    public function next(Request $request, string $id): JsonResponse
    {
        $room = Room::findOrFail($id);
        $user = $request->user();
        abort_if(! $user, 401, 'Authentication required.');

        $this->authorizeRoomParticipant($room, $user);
        $this->presenceService->touch($user);

        $room->participants()->updateExistingPivot($user->id, [
            'skipped' => true,
            'left_at' => now(),
        ]);

        $partner = $this->resolveRoomPartner($room, $user);
        if ($partner) {
            $this->matchingEngine->recordSkip((string) $user->id, (string) $partner->id);
        }

        if ($room->ended_at === null) {
            $room->update([
                'ended_at' => now(),
                'end_reason' => 'skip',
            ]);

            broadcast(new RoomEnded($room->id, 'skip'))->toOthers();
        }

        $ticketId = (string) Str::uuid();
        $nextRoom = $this->matchingEngine->matchOrEnqueue(
            ticketId: $ticketId,
            userId: (string) $user->id,
            vibe: $room->vibe,
            mode: $room->type
        );

        if ($nextRoom) {
            return response()->json([
                'status' => 'matched',
                'room_id' => $nextRoom->id,
                'vibe' => $nextRoom->vibe,
                'mode' => $nextRoom->type,
            ]);
        }

        return response()->json([
            'status' => 'waiting',
            'ticket_id' => $ticketId,
            'vibe' => $room->vibe,
            'mode' => $room->type,
        ]);
    }

    /**
     * Submit Report (1-tap abuse report)
     */
    public function report(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'category' => 'required|string|max:100',
            'note' => 'nullable|string|max:500',
        ]);

        $room = Room::findOrFail($id);
        $user = $request->user();

        if ($user) {
            $this->authorizeRoomParticipant($room, $user);
        }

        $partner = $user ? $this->resolveRoomPartner($room, $user) : null;
        $reporterId = $user?->id ?? 1;
        $reportedId = $partner?->id ?? $reporterId;

        Report::create([
            'room_id' => $room->id,
            'reporter_id' => $reporterId,
            'reported_id' => $reportedId,
            'category' => $validated['category'],
            'note' => $validated['note'] ?? null,
            'status' => 'pending',
            'severity' => 'high',
        ]);

        if ($user && $partner) {
            $this->matchingEngine->recordBlock((string) $user->id, (string) $partner->id);
        }

        $room->update([
            'ended_at' => now(),
            'end_reason' => 'report',
        ]);
        broadcast(new RoomEnded($room->id, 'report'))->toOthers();

        return response()->json(['success' => true]);
    }

    /**
     * Submit Keep request (Mutual matching per 01-context.md Section 5)
     */
    public function keep(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'type' => 'required|string|in:friend,rival,spark,confidant',
            'target_user_id' => 'nullable|exists:users,id',
        ]);

        $room = Room::findOrFail($id);
        $user = $request->user();

        abort_if(! $user, 401, 'Authentication required.');
        $this->authorizeRoomParticipant($room, $user);

        $partner = isset($validated['target_user_id'])
            ? User::find($validated['target_user_id'])
            : $this->resolveRoomPartner($room, $user);

        if (! $partner || $partner->id === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'No peer found in this room to keep.',
            ], 422);
        }

        // Process Keep through ConnectionService
        $result = $this->connectionService->requestKeep(
            user: $user,
            targetUserId: $partner->id,
            type: $validated['type'],
            roomId: $room->id
        );

        broadcast(new KeepRequested($room->id, (string) $user->id, $validated['type']))->toOthers();

        return response()->json([
            'success' => true,
            'type' => $validated['type'],
            'is_mutual' => $result['is_mutual'],
            'connection_id' => $result['connection']->id,
        ]);
    }

    protected function authorizeRoomParticipant(Room $room, User $user): void
    {
        if (! $room->participants()->exists()) {
            return;
        }

        abort_unless(
            $room->participants()->where('users.id', $user->id)->exists(),
            403,
            'You are not a participant of this room.'
        );
    }

    protected function resolveRoomPartner(Room $room, User $user): ?User
    {
        return $room->participants()
            ->where('users.id', '!=', $user->id)
            ->first();
    }

    /**
     * Submit an appeal against an active sanction
     */
    public function appeal(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sanction_id' => 'required|exists:sanctions,id',
            'explanation' => 'required|string|min:10|max:1000',
        ]);

        $sanction = Sanction::findOrFail($validated['sanction_id']);
        $this->moderationService->submitAppeal($sanction, $validated['explanation']);

        return response()->json([
            'success' => true,
            'message' => 'Your appeal has been submitted for review within 72 hours.',
        ]);
    }

    /**
     * Get state of a shared activity (doodle, trivia, breathing, icebreaker)
     */
    public function getActivity(Request $request, string $id, string $kind): JsonResponse
    {
        $room = Room::findOrFail($id);
        if ($request->user()) {
            $this->authorizeRoomParticipant($room, $request->user());
        }

        $activity = $this->activityService->getActivityState($room->id, $kind);

        return response()->json([
            'kind' => $activity->kind,
            'state' => $activity->state,
        ]);
    }

    /**
     * Update shared activity (collaborative drawing, trivia answers)
     */
    public function updateActivity(Request $request, string $id): JsonResponse
    {
        $room = Room::findOrFail($id);
        if ($request->user()) {
            $this->authorizeRoomParticipant($room, $request->user());
        }

        $validated = $request->validate([
            'kind' => 'required|string|in:doodle,trivia,breathing,icebreaker',
            'action' => 'required|string',
            'payload' => 'nullable|array',
        ]);

        $activity = $this->activityService->updateActivity(
            roomId: $room->id,
            kind: $validated['kind'],
            action: $validated['action'],
            payload: $validated['payload'] ?? []
        );

        return response()->json([
            'success' => true,
            'state' => $activity->state,
        ]);
    }
}
