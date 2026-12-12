<?php

use App\Domain\Connections\Events\DirectMessageSent;
use App\Domain\Connections\Events\KeepMatched;
use App\Domain\Connections\Models\Connection;
use App\Domain\Matching\Services\PresenceService;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

test('circle index and show report real partner online presence instead of hardcoded true', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $connection = Connection::create([
        'user_a' => $userA->id,
        'user_b' => $userB->id,
        'type' => 'friend',
        'status' => 'mutual',
    ]);

    // Partner B is offline initially
    $this->actingAs($userA)
        ->get('/circle')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Circle/Index')
            ->where('connections.0.is_online', false)
        );

    $this->actingAs($userA)
        ->get("/circle/{$connection->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Circle/Show')
            ->where('connection.is_online', false)
        );

    // Now partner B touches presence
    app(PresenceService::class)->touch($userB);

    $this->actingAs($userA)
        ->get('/circle')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('connections.0.is_online', true)
        );

    $this->actingAs($userA)
        ->get("/circle/{$connection->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('connection.is_online', true)
        );
});

test('circle index does not create hardcoded guest@emiringkay.test account', function () {
    $this->get('/circle')->assertOk();

    expect(User::where('email', 'guest@emiringkay.test')->exists())->toBeFalse();
});

test('direct message and keep matched events broadcast on PrivateChannel', function () {
    $dmEvent = new DirectMessageSent(10, 1, 2, 'hi there');
    $dmChannels = $dmEvent->broadcastOn();
    expect($dmChannels)->toHaveCount(2);
    expect($dmChannels[0])->toBeInstanceOf(PrivateChannel::class);
    expect($dmChannels[0]->name)->toBe('private-connection.10');
    expect($dmChannels[1])->toBeInstanceOf(PrivateChannel::class);
    expect($dmChannels[1]->name)->toBe('private-user.2');

    $keepEvent = new KeepMatched(10, 1, 2, 'spark');
    $keepChannels = $keepEvent->broadcastOn();
    expect($keepChannels)->toHaveCount(2);
    expect($keepChannels[0])->toBeInstanceOf(PrivateChannel::class);
    expect($keepChannels[0]->name)->toBe('private-user.1');
    expect($keepChannels[1])->toBeInstanceOf(PrivateChannel::class);
    expect($keepChannels[1]->name)->toBe('private-user.2');
});
