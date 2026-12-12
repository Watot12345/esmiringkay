<?php

use App\Domain\Plaza\Models\PlazaEvent;
use App\Domain\Plaza\Models\PlazaRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('plaza starts clean with zero fake rooms or fake events on empty database', function () {
    $this->get('/plaza')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Plaza/Index')
            ->has('rooms', 0)
            ->has('events', 0)
        );

    expect(PlazaRoom::count())->toBe(0);
    expect(PlazaEvent::count())->toBe(0);
    expect(User::where('email', 'guest@emiringkay.test')->exists())->toBeFalse();
});

test('two real users can create and join a plaza room with accurate participant count', function () {
    $host = User::factory()->create(['display_name' => 'Solar Otter']);
    $guest = User::factory()->create(['display_name' => 'Minty Fox']);

    $createResponse = $this->actingAs($host)
        ->postJson('/plaza/rooms', [
            'topic' => 'Late Night Lo-Fi',
            'vibe' => 'Chill',
            'capacity' => 6,
        ])
        ->assertOk();

    $roomId = $createResponse->json('room.id');

    $this->actingAs($guest)
        ->get("/plaza/rooms/{$roomId}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Plaza/Show')
            ->where('room.current_participants', 2)
            ->has('room.members', 2)
        );
});
