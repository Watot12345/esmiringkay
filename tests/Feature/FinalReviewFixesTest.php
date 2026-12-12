<?php

use App\Domain\Matching\Services\MatchingEngine;
use App\Domain\Rooms\Events\MessageSent;
use App\Domain\Rooms\Events\WebRtcSignal;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Services\TurnCredentialService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

test('services.turn defaults to null without hardcoded fake turn server', function () {
    expect(config('services.turn.url'))->toBeNull();
    expect(config('services.turn.secret'))->toBeNull();

    $servers = app(TurnCredentialService::class)->generateIceServers('1');
    expect($servers)->toHaveCount(1);
    expect(json_encode($servers))->not->toContain('turn.emiringkay.com');
});

test('attemptRelaxedMatch returns existing room instead of creating duplicate if already matched', function () {
    $engine = app(MatchingEngine::class);
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $userC = User::factory()->create();

    // A waits in Chill, C waits in Play
    expect($engine->matchOrEnqueue('ticket-a', (string) $userA->id, 'Chill', 'text'))->toBeNull();
    expect($engine->matchOrEnqueue('ticket-c', (string) $userC->id, 'Play', 'text'))->toBeNull();

    // B pairs with A in Chill -> ticket-a now has an existing match
    $originalRoom = $engine->matchOrEnqueue('ticket-b', (string) $userB->id, 'Chill', 'text');
    expect($originalRoom)->not->toBeNull();

    // If A's stale relaxed poll runs, it must return A's existing room, NOT create a second room with C
    $relaxedRoom = $engine->attemptRelaxedMatch('ticket-a', (string) $userA->id, 'Chill', 'text');
    expect($relaxedRoom)->not->toBeNull();
    expect($relaxedRoom->id)->toBe($originalRoom->id);
    expect(Room::count())->toBe(1);
});

test('meet controller uses authenticated user id instead of spoofed client user_id or sender_id', function () {
    Event::fake([MessageSent::class, WebRtcSignal::class]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    // User A tries to spoof a non-numeric client user_id when matching
    $this->actingAs($userA)->postJson('/match', [
        'vibe' => 'Chill',
        'mode' => 'text',
        'user_id' => 'spoofed_client_id',
    ])->assertOk();

    // User B matches and should pair with real User A (numeric ID attached to room_participants)
    $matchRes = $this->actingAs($userB)->postJson('/match', [
        'vibe' => 'Chill',
        'mode' => 'text',
        'user_id' => 'another_spoofed_id',
    ])->assertOk()->assertJson(['status' => 'matched']);

    $roomId = $matchRes->json('room_id');
    $room = Room::findOrFail($roomId);
    expect($room->participants()->pluck('users.id')->sort()->values()->all())
        ->toBe([$userA->id, $userB->id]);

    // Spoofed sender_id on message and signal must be ignored in favor of auth user ID
    $this->actingAs($userA)->postJson("/room/{$roomId}/message", [
        'body' => 'hello',
        'sender_id' => (string) $userB->id,
    ])->assertOk()->assertJson(['sender_id' => (string) $userA->id]);

    Event::assertDispatched(MessageSent::class, fn ($e) => $e->senderId === (string) $userA->id);

    $this->actingAs($userA)->postJson("/room/{$roomId}/signal", [
        'signalType' => 'offer',
        'payload' => ['sdp' => 'v=0'],
        'sender_id' => (string) $userB->id,
    ])->assertOk();

    Event::assertDispatched(WebRtcSignal::class, fn ($e) => $e->senderId === (string) $userA->id);
});

test('non-participant receives 403 on room activity endpoints', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $intruder = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Play', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($intruder)
        ->getJson("/room/{$room->id}/activity/doodle")
        ->assertForbidden();

    $this->actingAs($intruder)
        ->postJson("/room/{$room->id}/activity", [
            'kind' => 'doodle',
            'action' => 'draw',
            'payload' => ['x' => 1, 'y' => 2],
        ])
        ->assertForbidden();
});
