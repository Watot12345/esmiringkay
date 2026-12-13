<?php

use App\Domain\Matching\Services\MatchingEngine;
use App\Domain\Rooms\Events\RoomEnded;
use App\Domain\Rooms\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

test('participant leaving room ends it cleanly without 7-day skip ban', function () {
    Event::fake([RoomEnded::class]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Chill', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userA)
        ->postJson("/room/{$room->id}/leave")
        ->assertOk()
        ->assertJson(['success' => true, 'already_ended' => false]);

    $room->refresh();
    expect($room->ended_at)->not->toBeNull();
    expect($room->end_reason)->toBe('leave');

    $pivot = $room->participants()->where('users.id', $userA->id)->first()->pivot;
    expect($pivot->left_at)->not->toBeNull();
    expect((bool) $pivot->skipped)->toBeFalse();

    expect(app(MatchingEngine::class)->isExcluded((string) $userA->id, (string) $userB->id))->toBeFalse();

    Event::assertDispatched(RoomEnded::class, fn ($e) => $e->roomId === $room->id && $e->reason === 'leave');
});

test('leaving an already ended room is idempotent and does not overwrite end_reason', function () {
    Event::fake([RoomEnded::class]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create([
        'type' => 'text',
        'vibe' => 'Chill',
        'started_at' => now(),
        'ended_at' => now(),
        'end_reason' => 'skip',
    ]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userB)
        ->postJson("/room/{$room->id}/leave")
        ->assertOk()
        ->assertJson(['success' => true, 'already_ended' => true]);

    $room->refresh();
    expect($room->end_reason)->toBe('skip');
    Event::assertNotDispatched(RoomEnded::class);
});

test('non-participant receives 403 when calling room leave', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $intruder = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Chill', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($intruder)
        ->postJson("/room/{$room->id}/leave")
        ->assertForbidden();
});

test('1-tap next ends current room, excludes old partner, and immediately pairs with waiting peer', function () {
    Event::fake([RoomEnded::class]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $userC = User::factory()->create();

    $room = Room::create(['type' => 'video', 'vibe' => 'Chill', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    // User C is waiting in the same Vibe + Mode
    app(MatchingEngine::class)->matchOrEnqueue('ticket-c', (string) $userC->id, 'Chill', 'video');

    $response = $this->actingAs($userA)
        ->postJson("/room/{$room->id}/next")
        ->assertOk()
        ->assertJson([
            'status' => 'matched',
            'vibe' => 'Chill',
            'mode' => 'video',
        ]);

    $newRoomId = $response->json('room_id');
    expect($newRoomId)->not->toBeNull();
    expect($newRoomId)->not->toBe($room->id);

    $room->refresh();
    expect($room->ended_at)->not->toBeNull();
    expect($room->end_reason)->toBe('skip');
    Event::assertDispatched(RoomEnded::class, fn ($e) => $e->roomId === $room->id && $e->reason === 'skip');

    expect(app(MatchingEngine::class)->isExcluded((string) $userA->id, (string) $userB->id))->toBeTrue();

    $newRoom = Room::findOrFail($newRoomId);
    expect($newRoom->participants()->pluck('users.id')->sort()->values()->all())
        ->toBe([$userA->id, $userC->id]);
});

test('1-tap next enqueues user into waiting state when no other peer is waiting', function () {
    Event::fake([RoomEnded::class]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Play', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userA)
        ->postJson("/room/{$room->id}/next")
        ->assertOk()
        ->assertJson([
            'status' => 'waiting',
            'vibe' => 'Play',
            'mode' => 'text',
        ])
        ->assertJsonStructure(['ticket_id']);
});

test('non-participant receives 403 when calling room next', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $intruder = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Chill', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($intruder)
        ->postJson("/room/{$room->id}/next")
        ->assertForbidden();
});
