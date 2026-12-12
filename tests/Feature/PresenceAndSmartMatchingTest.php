<?php

use App\Domain\Matching\Services\MatchingEngine;
use App\Domain\Matching\Services\PresenceService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

test('presence service tracks real active users without hardcoded counts', function () {
    $presence = app(PresenceService::class);
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    expect($presence->onlineCount())->toBe(0);
    expect($presence->isOnline($userA->id))->toBeFalse();

    $presence->touch($userA);
    expect($presence->onlineCount())->toBe(1);
    expect($presence->isOnline($userA->id))->toBeTrue();
    expect($presence->isOnline($userB->id))->toBeFalse();

    $presence->touch($userB);
    expect($presence->onlineCount())->toBe(2);
    expect($presence->isOnline($userB->id))->toBeTrue();
});

test('welcome screen renders real online count instead of hardcoded 1284', function () {
    $this->get('/')
        ->assertStatus(200)
        ->assertInertia(fn (Assert $page) => $page
            ->component('Welcome')
            ->where('onlineCount', 1)
        );
});

test('matching engine attaches both paired users to room_participants', function () {
    $engine = app(MatchingEngine::class);
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $first = $engine->matchOrEnqueue('ticket-a', (string) $userA->id, 'Chill', 'text');
    expect($first)->toBeNull();

    $room = $engine->matchOrEnqueue('ticket-b', (string) $userB->id, 'Chill', 'text');
    expect($room)->not->toBeNull();

    $participantIds = $room->participants()->pluck('users.id')->sort()->values()->all();
    expect($participantIds)->toBe([$userA->id, $userB->id]);
});

test('smart low-traffic matching pairs different vibes in the same mode when relaxed', function () {
    $engine = app(MatchingEngine::class);
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    // User A waits in Chill + text
    expect($engine->matchOrEnqueue('ticket-a', (string) $userA->id, 'Chill', 'text'))->toBeNull();

    // User B tries exact Play + text: should not pair immediately
    expect($engine->matchOrEnqueue('ticket-b', (string) $userB->id, 'Play', 'text'))->toBeNull();

    // After waiting, User B requests relaxed vibe matching for same mode
    $room = $engine->attemptRelaxedMatch('ticket-b', (string) $userB->id, 'Play', 'text');
    expect($room)->not->toBeNull();
    expect($room->type)->toBe('text');

    // Both users are attached to room_participants and User A's ticket receives the match
    $participantIds = $room->participants()->pluck('users.id')->sort()->values()->all();
    expect($participantIds)->toBe([$userA->id, $userB->id]);

    $matchForA = $engine->getTicketMatch('ticket-a');
    expect($matchForA)->not->toBeNull();
    expect($matchForA['room_id'])->toBe($room->id);
});

test('relaxed matching never pairs incompatible modes like text and video', function () {
    $engine = app(MatchingEngine::class);
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    expect($engine->matchOrEnqueue('ticket-a', (string) $userA->id, 'Chill', 'video'))->toBeNull();
    expect($engine->matchOrEnqueue('ticket-b', (string) $userB->id, 'Play', 'text'))->toBeNull();

    $room = $engine->attemptRelaxedMatch('ticket-b', (string) $userB->id, 'Play', 'text');
    expect($room)->toBeNull();
});
