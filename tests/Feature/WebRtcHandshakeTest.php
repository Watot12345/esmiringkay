<?php

use App\Domain\Rooms\Events\WebRtcSignal;
use App\Domain\Rooms\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

test('room signal endpoint accepts ready handshake signal for webrtc synchronization', function () {
    Event::fake([WebRtcSignal::class]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create([
        'type' => 'video',
        'vibe' => 'Chill',
        'started_at' => now(),
    ]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userB)
        ->postJson("/room/{$room->id}/signal", [
            'signalType' => 'ready',
            'payload' => ['peer' => true],
        ])
        ->assertOk()
        ->assertJson(['success' => true]);

    Event::assertDispatched(WebRtcSignal::class, function (WebRtcSignal $event) use ($room, $userB) {
        return $event->roomId === $room->id
            && $event->senderId === (string) $userB->id
            && $event->signalType === 'ready';
    });
});

test('room signal endpoint accepts mutual unmask_request and unmask_accept signals', function () {
    Event::fake([WebRtcSignal::class]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create([
        'type' => 'mask',
        'vibe' => 'Spark',
        'started_at' => now(),
    ]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userA)
        ->postJson("/room/{$room->id}/signal", [
            'signalType' => 'unmask_request',
            'payload' => [],
        ])
        ->assertOk();

    $this->actingAs($userB)
        ->postJson("/room/{$room->id}/signal", [
            'signalType' => 'unmask_accept',
            'payload' => [],
        ])
        ->assertOk();

    Event::assertDispatched(WebRtcSignal::class, fn ($e) => $e->signalType === 'unmask_request' && $e->senderId === (string) $userA->id);
    Event::assertDispatched(WebRtcSignal::class, fn ($e) => $e->signalType === 'unmask_accept' && $e->senderId === (string) $userB->id);
});
