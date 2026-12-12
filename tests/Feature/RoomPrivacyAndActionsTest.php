<?php

use App\Domain\Connections\Models\Connection;
use App\Domain\Matching\Services\MatchingEngine;
use App\Domain\Moderation\Models\Report;
use App\Domain\Rooms\Events\ActivityUpdated;
use App\Domain\Rooms\Events\KeepRequested;
use App\Domain\Rooms\Events\MessageSent;
use App\Domain\Rooms\Events\RoomEnded;
use App\Domain\Rooms\Events\WebRtcSignal;
use App\Domain\Rooms\Models\Room;
use App\Domain\Rooms\Services\TurnCredentialService;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

test('non-participant receives 403 when accessing room or sending messages', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $intruder = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Chill', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($intruder)
        ->get("/room/{$room->id}")
        ->assertForbidden();

    $this->actingAs($intruder)
        ->postJson("/room/{$room->id}/message", ['body' => 'snooping'])
        ->assertForbidden();

    $this->actingAs($intruder)
        ->postJson("/room/{$room->id}/signal", ['signalType' => 'offer', 'payload' => ['sdp' => 'x']])
        ->assertForbidden();
});

test('keep connects the two actual room participants without creating fake stranger_peer', function () {
    Event::fake();

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Spark', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userA)
        ->postJson("/room/{$room->id}/keep", ['type' => 'friend'])
        ->assertOk()
        ->assertJson(['success' => true, 'is_mutual' => false]);

    $this->actingAs($userB)
        ->postJson("/room/{$room->id}/keep", ['type' => 'friend'])
        ->assertOk()
        ->assertJson(['success' => true, 'is_mutual' => true]);

    expect(User::where('email', 'stranger_peer@emiringkay.test')->exists())->toBeFalse();
    expect(User::where('email', 'guest@emiringkay.test')->exists())->toBeFalse();

    $connection = Connection::first();
    expect($connection)->not->toBeNull();
    expect($connection->status)->toBe('mutual');
    expect([$connection->user_a, $connection->user_b])->toContain($userA->id, $userB->id);
});

test('report records actual partner as reported_id instead of reporter', function () {
    Event::fake();

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Chill', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userA)
        ->postJson("/room/{$room->id}/report", [
            'category' => 'harassment',
            'note' => 'rude behavior',
        ])
        ->assertOk();

    $report = Report::first();
    expect($report)->not->toBeNull();
    expect($report->reporter_id)->toBe($userA->id);
    expect($report->reported_id)->toBe($userB->id);
});

test('skip records a 7-day matching exclusion between the two real participants', function () {
    Event::fake();

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Chill', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userA)
        ->postJson("/room/{$room->id}/skip")
        ->assertOk();

    $engine = app(MatchingEngine::class);
    expect($engine->isExcluded((string) $userA->id, (string) $userB->id))->toBeTrue();
});

test('room realtime events broadcast on PrivateChannel', function () {
    $events = [
        new MessageSent('room-1', '1', 'hello', '12:00:00'),
        new WebRtcSignal('room-1', '1', 'offer', ['sdp' => 'v=0']),
        new RoomEnded('room-1', 'skip'),
        new KeepRequested('room-1', '1', 'friend'),
        new ActivityUpdated('room-1', 'doodle', 'draw', []),
    ];

    foreach ($events as $event) {
        $channels = $event->broadcastOn();
        expect($channels)->toHaveCount(1);
        expect($channels[0])->toBeInstanceOf(PrivateChannel::class);
        expect($channels[0]->name)->toBe('private-room.room-1');
    }
});

test('turn credential service omits fake turn server when unconfigured and includes it when configured', function () {
    config()->set('services.turn.url', null);
    config()->set('services.turn.secret', null);

    $service = app(TurnCredentialService::class);
    $stunOnly = $service->generateIceServers('1');

    expect($stunOnly)->toHaveCount(1);
    expect(json_encode($stunOnly))->not->toContain('turn.emiringkay.com');

    config()->set('services.turn.url', 'turn:real-turn.example.com:3478');
    config()->set('services.turn.secret', 'super-secret');

    $withTurn = $service->generateIceServers('1');
    expect($withTurn)->toHaveCount(2);
    expect($withTurn[1]['urls'])->toBe('turn:real-turn.example.com:3478');
});
