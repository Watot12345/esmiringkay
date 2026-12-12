<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('visiting home automatically provisions and authenticates a real guest user', function () {
    $response = $this->get('/');

    $response->assertStatus(200);
    $this->assertAuthenticated();

    $user = auth()->user();
    expect($user)->toBeInstanceOf(User::class);
    expect($user->is_guest)->toBeTrue();
    expect($user->display_name)->not->toBeEmpty();
    expect($user->email)->not->toBe('guest@emiringkay.test');
});

test('subsequent requests in the same session reuse the same guest user', function () {
    $this->get('/')->assertStatus(200);
    $firstUserId = auth()->id();

    $this->get('/')->assertStatus(200);
    $secondUserId = auth()->id();

    expect($secondUserId)->toBe($firstUserId);
    expect(User::count())->toBe(1);
});

test('two independent visitors receive two distinct guest users', function () {
    $this->get('/')->assertStatus(200);
    $firstUserId = auth()->id();

    // Simulate a fresh browser/incognito session
    auth()->logout();
    session()->invalidate();

    $this->get('/')->assertStatus(200);
    $secondUserId = auth()->id();

    expect($secondUserId)->not->toBe($firstUserId);
    expect(User::count())->toBe(2);
});

test('inertia shares authenticated guest user identity props', function () {
    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->has('auth.user', fn (Assert $user) => $user
                ->whereType('id', 'integer')
                ->whereType('display_name', 'string')
                ->where('is_guest', true)
            )
        );
});
