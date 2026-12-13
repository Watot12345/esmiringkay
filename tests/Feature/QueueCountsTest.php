<?php

use App\Domain\Matching\Services\MatchingEngine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

test('waitingCountsByMode returns zeroes when all queues are empty', function () {
    $counts = app(MatchingEngine::class)->waitingCountsByMode();

    expect($counts)->toBe([
        'text' => 0,
        'video' => 0,
        'mask' => 0,
    ]);
});

test('waitingCountsByMode counts alive waiting tickets across vibes per mode and prunes abandoned tickets', function () {
    $engine = app(MatchingEngine::class);
    $u1 = User::factory()->create();
    $u2 = User::factory()->create();
    $u3 = User::factory()->create();
    $ghost = User::factory()->create();

    $engine->enqueue('t1', (string) $u1->id, 'Chill', 'video');
    $engine->enqueue('t2', (string) $u2->id, 'Play', 'video');
    $engine->enqueue('t3', (string) $u3->id, 'Vent', 'text');
    $engine->enqueue('t-ghost', (string) $ghost->id, 'Spark', 'mask');

    // Simulate ghost tab closing (heartbeat expired)
    Cache::forget('ticket_alive:t-ghost');

    expect($engine->waitingCountsByMode())->toBe([
        'text' => 1,
        'video' => 2,
        'mask' => 0,
    ]);
});

test('welcome screen passes real queueCounts Inertia prop', function () {
    $user = User::factory()->create();
    app(MatchingEngine::class)->enqueue('t-video', (string) $user->id, 'Chill', 'video');

    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Welcome')
            ->where('queueCounts', [
                'text' => 0,
                'video' => 1,
                'mask' => 0,
            ])
        );
});
