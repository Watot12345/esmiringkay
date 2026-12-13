<?php

use App\Domain\Rooms\Events\RoomReactionSent;
use App\Domain\Rooms\Events\UserTyping;
use App\Domain\Rooms\Models\Room;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('guest user can reroll their fun display handle and persist it', function () {
    $this->get('/')->assertOk();
    $guest = auth()->user();
    $oldName = $guest->display_name;

    $response = $this->postJson('/account/reroll-handle')
        ->assertOk()
        ->assertJson(['success' => true])
        ->assertJsonStructure(['display_name']);

    $newName = $response->json('display_name');
    expect($newName)->toBeString()->not->toBeEmpty();
    expect($newName)->not->toBe($oldName);

    $guest->refresh();
    expect($guest->display_name)->toBe($newName);
});

test('room participant can broadcast a live floating reaction on PrivateChannel', function () {
    Event::fake([RoomReactionSent::class]);

    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $intruder = User::factory()->create();

    $room = Room::create(['type' => 'video', 'vibe' => 'Play', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($intruder)
        ->postJson("/room/{$room->id}/react", ['emoji' => '🔥'])
        ->assertForbidden();

    $this->actingAs($userA)
        ->postJson("/room/{$room->id}/react", ['emoji' => '🔥'])
        ->assertOk()
        ->assertJson(['success' => true, 'emoji' => '🔥']);

    Event::assertDispatched(RoomReactionSent::class, function (RoomReactionSent $event) use ($room, $userA) {
        $channels = $event->broadcastOn();

        return $event->roomId === $room->id
            && $event->senderId === (string) $userA->id
            && $event->emoji === '🔥'
            && $channels[0] instanceof PrivateChannel
            && $channels[0]->name === "private-room.{$room->id}";
    });
});

test('room participant can broadcast typing indicator on PrivateChannel', function () {
    Event::fake([UserTyping::class]);

    $userA = User::factory()->create(['display_name' => 'Solar Otter']);
    $userB = User::factory()->create();
    $intruder = User::factory()->create();

    $room = Room::create(['type' => 'text', 'vibe' => 'Chill', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($intruder)
        ->postJson("/room/{$room->id}/typing", ['typing' => true])
        ->assertForbidden();

    $this->actingAs($userA)
        ->postJson("/room/{$room->id}/typing", ['typing' => true])
        ->assertOk();

    Event::assertDispatched(UserTyping::class, function (UserTyping $event) use ($room, $userA) {
        $channels = $event->broadcastOn();

        return $event->roomId === $room->id
            && $event->senderId === (string) $userA->id
            && $event->typing === true
            && $channels[0] instanceof PrivateChannel;
    });
});

test('room show passes a vibe-matched starterPrompt to break the ice immediately', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $room = Room::create(['type' => 'video', 'vibe' => 'Debate', 'started_at' => now()]);
    $room->participants()->attach([$userA->id, $userB->id]);

    $this->actingAs($userA)
        ->get("/room/{$room->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Room/Show')
            ->whereType('starterPrompt', 'string')
        );
});
