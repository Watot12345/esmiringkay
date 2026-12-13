<?php

namespace App\Domain\Matching\Services;

use App\Domain\Rooms\Models\Room;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

class MatchingEngine
{
    public const SEVEN_DAYS_SECONDS = 7 * 24 * 60 * 60;

    /** @var list<string> */
    public const VIBES = ['Chill', 'Vent', 'Play', 'Spark', 'Debate'];

    /**
     * Normalize interest tags to lowercase unique tokens (max 5).
     *
     * @param  array<int, string>  $interests
     * @return list<string>
     */
    public function normalizeInterests(array $interests): array
    {
        $normalized = [];

        foreach ($interests as $tag) {
            $clean = mb_strtolower(trim($tag));
            if ($clean === '' || mb_strlen($clean) > 24) {
                continue;
            }
            $normalized[$clean] = $clean;
            if (count($normalized) >= 5) {
                break;
            }
        }

        return array_values($normalized);
    }

    /**
     * Join the matching queue with vibe, mode, language, trust pool, and optional interests.
     *
     * @param  array<int, string>  $interests
     */
    public function enqueue(
        string $ticketId,
        string $userId,
        string $vibe = 'Chill',
        string $mode = 'text',
        string $lang = 'en',
        string $pool = 'standard',
        array $interests = []
    ): void {
        $normalizedInterests = $this->normalizeInterests($interests);

        $this->heartbeat($ticketId);
        $joinedAt = microtime(true);
        Cache::put("ticket_meta:{$ticketId}", [
            'ticket_id' => $ticketId,
            'user_id' => $userId,
            'vibe' => $vibe,
            'mode' => $mode,
            'lang' => $lang,
            'pool' => $pool,
            'interests' => $normalizedInterests,
            'joined_at' => $joinedAt,
        ], 300);

        $key = $this->getQueueKey($pool, $vibe, $mode, $lang);
        $ticketPayload = json_encode([
            'ticket_id' => $ticketId,
            'user_id' => $userId,
            'vibe' => $vibe,
            'mode' => $mode,
            'lang' => $lang,
            'interests' => $normalizedInterests,
            'joined_at' => $joinedAt,
        ]);

        // Add to sorted set with timestamp as score
        try {
            Redis::zadd($key, $joinedAt, $ticketPayload);
        } catch (\Throwable $e) {
            // Fallback to cache array if Redis extension or service is connecting locally
            $existing = Cache::get($key, []);
            $existing[$ticketId] = [
                'ticket_id' => $ticketId,
                'user_id' => $userId,
                'vibe' => $vibe,
                'mode' => $mode,
                'lang' => $lang,
                'interests' => $normalizedInterests,
                'joined_at' => $joinedAt,
            ];
            Cache::put($key, $existing, 300);
        }
    }

    /**
     * Atomically try to pair, otherwise join the queue. Running both steps under one lock
     * prevents two simultaneous users from each missing the other and waiting forever.
     *
     * @param  array<int, string>  $interests
     */
    public function matchOrEnqueue(
        string $ticketId,
        string $userId,
        string $vibe = 'Chill',
        string $mode = 'text',
        string $lang = 'en',
        string $pool = 'standard',
        array $interests = []
    ): ?Room {
        $normalizedInterests = $this->normalizeInterests($interests);
        $lockKey = "match_lock:{$pool}:{$mode}";

        try {
            return Cache::lock($lockKey, 5)->block(5, function () use ($ticketId, $userId, $vibe, $mode, $lang, $pool, $normalizedInterests) {
                $room = $this->findAndPair($ticketId, $userId, $vibe, $mode, $lang, $pool, null, $normalizedInterests);

                if (! $room) {
                    $this->enqueue($ticketId, $userId, $vibe, $mode, $lang, $pool, $normalizedInterests);
                }

                return $room;
            });
        } catch (LockTimeoutException $e) {
            $this->enqueue($ticketId, $userId, $vibe, $mode, $lang, $pool, $normalizedInterests);

            return null;
        }
    }

    /**
     * Keep a waiting ticket alive; tickets not polled for ~15s are treated as abandoned.
     */
    public function heartbeat(string $ticketId): void
    {
        Cache::put("ticket_alive:{$ticketId}", true, 15);
    }

    /**
     * Attempt to pair the given ticket with a compatible waiting ticket.
     * Uses atomic locking and checks 7-day skip/block exclusions (FR-12).
     *
     * @param  array<int, string>  $interests
     */
    public function attemptMatch(
        string $ticketId,
        string $userId,
        string $vibe = 'Chill',
        string $mode = 'text',
        string $lang = 'en',
        string $pool = 'standard',
        array $interests = []
    ): ?Room {
        $normalizedInterests = $this->normalizeInterests($interests);
        $lockKey = "match_lock:{$pool}:{$mode}";

        try {
            return Cache::lock($lockKey, 5)->block(5, fn () => $this->findAndPair($ticketId, $userId, $vibe, $mode, $lang, $pool, null, $normalizedInterests));
        } catch (LockTimeoutException $e) {
            return null;
        }
    }

    /**
     * Relaxed low-traffic matchmaking: after waiting on exact vibe, scan other vibes in the same mode.
     *
     * @param  array<int, string>  $interests
     */
    public function attemptRelaxedMatch(
        string $ticketId,
        string $userId,
        string $originalVibe = 'Chill',
        string $mode = 'text',
        string $lang = 'en',
        string $pool = 'standard',
        array $interests = []
    ): ?Room {
        $normalizedInterests = $this->normalizeInterests($interests);
        $lockKey = "match_lock:{$pool}:{$mode}";

        try {
            return Cache::lock($lockKey, 5)->block(5, function () use ($ticketId, $userId, $originalVibe, $mode, $lang, $pool, $normalizedInterests) {
                $existingMatch = $this->getTicketMatch($ticketId);
                if ($existingMatch && isset($existingMatch['room_id'])) {
                    return Room::find($existingMatch['room_id']);
                }

                $orderedVibes = array_values(array_unique([$originalVibe, ...self::VIBES]));
                $originalKey = $this->getQueueKey($pool, $originalVibe, $mode, $lang);

                foreach ($orderedVibes as $candidateVibe) {
                    $room = $this->findAndPair(
                        ticketId: $ticketId,
                        userId: $userId,
                        vibe: $candidateVibe,
                        mode: $mode,
                        lang: $lang,
                        pool: $pool,
                        originQueueKey: $originalKey,
                        interests: $normalizedInterests
                    );

                    if ($room) {
                        return $room;
                    }
                }

                return null;
            });
        } catch (LockTimeoutException $e) {
            return null;
        }
    }

    /**
     * Retrieve metadata for an enqueued ticket.
     *
     * @return array<string, mixed>|null
     */
    public function getTicketMeta(string $ticketId): ?array
    {
        return Cache::get("ticket_meta:{$ticketId}");
    }

    /**
     * Count currently alive waiting tickets per mode across all vibes, pruning abandoned tickets.
     *
     * @return array{text: int, video: int, mask: int}
     */
    public function waitingCountsByMode(string $lang = 'en', string $pool = 'standard'): array
    {
        $counts = [
            'text' => 0,
            'video' => 0,
            'mask' => 0,
        ];
        $useRedis = config('cache.default') === 'redis';

        foreach (array_keys($counts) as $mode) {
            $seenTickets = [];

            foreach (self::VIBES as $vibe) {
                $key = $this->getQueueKey($pool, $vibe, $mode, $lang);
                $candidates = [];

                if ($useRedis) {
                    try {
                        $rawCandidates = Redis::zrange($key, 0, -1);
                        foreach ($rawCandidates as $raw) {
                            $decoded = json_decode($raw, true);
                            if (is_array($decoded)) {
                                $candidates[] = $decoded;
                            }
                        }
                    } catch (\Throwable $e) {
                        $candidates = array_values(Cache::get($key, []));
                    }
                } else {
                    $candidates = array_values(Cache::get($key, []));
                }

                foreach ($candidates as $candidate) {
                    $ticketId = (string) ($candidate['ticket_id'] ?? '');
                    if ($ticketId === '' || ! Cache::has("ticket_alive:{$ticketId}")) {
                        continue;
                    }

                    $seenTickets[$ticketId] = true;
                }
            }

            $counts[$mode] = count($seenTickets);
        }

        return $counts;
    }

    /**
     * @param  list<string>  $interests
     */
    protected function findAndPair(
        string $ticketId,
        string $userId,
        string $vibe,
        string $mode,
        string $lang,
        string $pool,
        ?string $originQueueKey = null,
        array $interests = []
    ): ?Room {
        $key = $this->getQueueKey($pool, $vibe, $mode, $lang);
        $candidates = [];

        try {
            // Fetch up to 20 waiting candidates from sorted set
            $rawCandidates = Redis::zrange($key, 0, 19);
            foreach ($rawCandidates as $raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $candidates[] = $decoded;
                }
            }
        } catch (\Throwable $e) {
            $candidates = array_values(Cache::get($key, []));
        }

        $bestCandidate = null;
        $bestSharedInterests = [];
        $bestScore = -1;

        foreach ($candidates as $candidate) {
            // Cannot pair with self
            if ($candidate['ticket_id'] === $ticketId || $candidate['user_id'] === $userId) {
                continue;
            }

            // Skip abandoned tickets (tab closed / cancelled): clients heartbeat while waiting
            if (! Cache::has("ticket_alive:{$candidate['ticket_id']}")) {
                $this->removeCandidate($key, $candidate);

                continue;
            }

            // Check 7-day exclusion list (skips and blocks per FR-12)
            if ($this->isExcluded($userId, $candidate['user_id'])) {
                continue;
            }

            $candidateInterests = is_array($candidate['interests'] ?? null) ? $candidate['interests'] : [];
            $shared = ($interests !== [] && $candidateInterests !== [])
                ? array_values(array_intersect($interests, $candidateInterests))
                : [];
            $score = count($shared);

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestCandidate = $candidate;
                $bestSharedInterests = $shared;

                // Fast-path: if caller has no interests, first valid FIFO candidate wins immediately
                if ($interests === []) {
                    break;
                }
            }
        }

        if ($bestCandidate === null) {
            return null;
        }

        // Compatible pair found! Remove both from queue(s)
        $this->removeCandidate($key, $bestCandidate);
        $this->removeTicket($key, $ticketId);
        if ($originQueueKey && $originQueueKey !== $key) {
            $this->removeTicket($originQueueKey, $ticketId);
        }

        // Create live Room for both peers
        $room = Room::create([
            'type' => $mode,
            'vibe' => $vibe,
            'started_at' => now(),
        ]);

        $this->attachParticipants($room, [(string) $bestCandidate['user_id'], $userId]);

        if ($bestSharedInterests !== []) {
            Cache::put("room_shared_interests:{$room->id}", $bestSharedInterests, 3600);
        }

        // Save match for the waiting user's ticket
        Cache::put("ticket_match:{$bestCandidate['ticket_id']}", [
            'room_id' => $room->id,
            'vibe' => $vibe,
            'mode' => $mode,
        ], 120);

        return $room;
    }

    /**
     * Attach valid User records to room_participants pivot table.
     *
     * @param  list<string>  $userIds
     */
    protected function attachParticipants(Room $room, array $userIds): void
    {
        $numericIds = array_values(array_unique(array_map(
            'intval',
            array_filter($userIds, fn (string $id): bool => ctype_digit($id))
        )));

        if ($numericIds === []) {
            return;
        }

        $existingIds = User::whereIn('id', $numericIds)->pluck('id')->all();
        $now = now();
        $syncPayload = [];

        foreach ($existingIds as $id) {
            $syncPayload[$id] = ['joined_at' => $now];
        }

        if ($syncPayload !== []) {
            $room->participants()->syncWithoutDetaching($syncPayload);
        }
    }

    /**
     * Check if a waiting ticket has been paired with a live room.
     */
    public function getTicketMatch(string $ticketId): ?array
    {
        return Cache::get("ticket_match:{$ticketId}");
    }

    /**
     * Remove ticket from queue when cancelled or matched.
     */
    public function removeTicket(string $key, string $ticketId): void
    {
        try {
            $rawCandidates = Redis::zrange($key, 0, -1);
            foreach ($rawCandidates as $raw) {
                $data = json_decode($raw, true);
                if ($data && ($data['ticket_id'] ?? null) === $ticketId) {
                    Redis::zrem($key, $raw);
                }
            }
        } catch (\Throwable $e) {
            $existing = Cache::get($key, []);
            unset($existing[$ticketId]);
            Cache::put($key, $existing, 300);
        }
    }

    protected function removeCandidate(string $key, array $candidate): void
    {
        try {
            Redis::zrem($key, json_encode($candidate));
        } catch (\Throwable $e) {
            $existing = Cache::get($key, []);
            unset($existing[$candidate['ticket_id']]);
            Cache::put($key, $existing, 300);
        }
    }

    /**
     * Record a skip between two users (7 days exclusion per FR-12).
     */
    public function recordSkip(string $userId, string $targetUserId): void
    {
        Cache::put("exclusion:{$userId}:{$targetUserId}", true, self::SEVEN_DAYS_SECONDS);
        Cache::put("exclusion:{$targetUserId}:{$userId}", true, self::SEVEN_DAYS_SECONDS);
    }

    /**
     * Record a block between two users.
     */
    public function recordBlock(string $userId, string $targetUserId): void
    {
        Cache::forever("blocked:{$userId}:{$targetUserId}", true);
        Cache::forever("blocked:{$targetUserId}:{$userId}", true);
    }

    /**
     * Check if two users are currently excluded from rematching.
     */
    public function isExcluded(string $userA, string $userB): bool
    {
        if (Cache::has("blocked:{$userA}:{$userB}") || Cache::has("blocked:{$userB}:{$userA}")) {
            return true;
        }

        if (Cache::has("exclusion:{$userA}:{$userB}") || Cache::has("exclusion:{$userB}:{$userA}")) {
            return true;
        }

        return false;
    }

    public function getQueueKey(string $pool, string $vibe, string $mode, string $lang): string
    {
        return "queue:{$pool}:{$vibe}:{$mode}:{$lang}";
    }
}
