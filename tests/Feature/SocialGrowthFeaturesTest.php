<?php

use App\Domain\Matching\Services\MatchingEngine;
use App\Domain\Rooms\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

it('creates a shareable invite room and lets a friend join via code', function () {
    $host = User::factory()->create(['display_name' => 'HostLantern']);
    $friend = User::factory()->create(['display_name' => 'FriendBreeze']);

    $createResponse = $this->actingAs($host)
        ->postJson('/room/invite', [
            'vibe' => 'Chill',
            'mode' => 'video',
        ]);

    $createResponse->assertOk()
        ->assertJsonStructure(['room_id', 'invite_code', 'invite_url']);

    $roomId = $createResponse->json('room_id');
    $inviteCode = $createResponse->json('invite_code');

    expect(Room::find($roomId))->not->toBeNull();
    expect(Room::find($roomId)->participants()->where('users.id', $host->id)->exists())->toBeTrue();

    // Friend joins via /join/{code}
    $joinResponse = $this->actingAs($friend)->get("/join/{$inviteCode}");
    $joinResponse->assertRedirect(route('room.show', ['id' => $roomId]));

    expect(Room::find($roomId)->participants()->where('users.id', $friend->id)->exists())->toBeTrue();

    // Friend can load the room page without 403
    $this->actingAs($friend)->get("/room/{$roomId}")->assertOk();
});

it('rejects a third user when a private invite room already has two participants', function () {
    $host = User::factory()->create();
    $friend = User::factory()->create();
    $intruder = User::factory()->create();

    $createResponse = $this->actingAs($host)->postJson('/room/invite', [
        'vibe' => 'Play',
        'mode' => 'mask',
    ])->assertOk();

    $roomId = $createResponse->json('room_id');
    $code = $createResponse->json('invite_code');

    $this->actingAs($friend)->get("/join/{$code}")
        ->assertRedirect(route('room.show', ['id' => $roomId]));

    $this->actingAs($intruder)->get("/join/{$code}")
        ->assertRedirect(route('home'));

    expect(Room::find($roomId)->participants()->where('users.id', $intruder->id)->exists())->toBeFalse();
});

it('redirects home cleanly when joining an invalid or expired invite code', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/join/doesnotexist')
        ->assertRedirect(route('home'));
});

it('prioritizes matching users with shared interest tags and passes sharedInterests to the room', function () {
    $engine = app(MatchingEngine::class);

    $userB = User::factory()->create(['display_name' => 'CookingFan']);
    $userA = User::factory()->create(['display_name' => 'MusicGamer']);
    $userC = User::factory()->create(['display_name' => 'AnimeMusic']);

    // User B joins first with unrelated tag 'cooking'
    $this->actingAs($userB)->postJson('/match', [
        'vibe' => 'Chill',
        'mode' => 'text',
        'ticket_id' => 'ticket-b',
        'interests' => ['cooking'],
    ])->assertOk()->assertJson(['status' => 'waiting']);

    // User A joins second with ['gaming', 'music'] — wait, if A pairs with B immediately,
    // let's enqueue B and A directly so both are waiting in the queue when C arrives!
    Cache::flush();

    $engine->enqueue('ticket-b', (string) $userB->id, 'Chill', 'text', 'en', 'standard', ['cooking']);
    $engine->enqueue('ticket-a', (string) $userA->id, 'Chill', 'text', 'en', 'standard', ['gaming', 'music']);

    // User C arrives with ['music', 'anime'] — should pair with User A (shared 'music') over User B
    $matchResponse = $this->actingAs($userC)->postJson('/match', [
        'vibe' => 'Chill',
        'mode' => 'text',
        'ticket_id' => 'ticket-c',
        'interests' => ['Music', 'Anime'],
    ])->assertOk()->assertJson(['status' => 'matched']);

    $roomId = $matchResponse->json('room_id');
    $room = Room::findOrFail($roomId);

    $participantIds = $room->participants()->pluck('users.id')->all();
    expect($participantIds)->toContain($userA->id);
    expect($participantIds)->toContain($userC->id);
    expect($participantIds)->not->toContain($userB->id);

    // Room page should receive sharedInterests prop containing 'music'
    $this->actingAs($userC)
        ->get("/room/{$roomId}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Room/Show')
            ->where('sharedInterests', ['music'])
        );
});

it('still matches users normally when no interest tags overlap', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $this->actingAs($userA)->postJson('/match', [
        'vibe' => 'Chill',
        'mode' => 'video',
        'ticket_id' => 'ticket-no-overlap-a',
        'interests' => ['chess'],
    ])->assertOk()->assertJson(['status' => 'waiting']);

    $match = $this->actingAs($userB)->postJson('/match', [
        'vibe' => 'Chill',
        'mode' => 'video',
        'ticket_id' => 'ticket-no-overlap-b',
        'interests' => ['skateboarding'],
    ])->assertOk()->assertJson(['status' => 'matched']);

    expect($match->json('room_id'))->not->toBeNull();
});
