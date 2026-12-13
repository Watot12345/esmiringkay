<?php

use App\Domain\Connections\Models\Connection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('guest user can claim their account while preserving existing Circle connections', function () {
    $this->get('/')->assertOk();
    $guest = auth()->user();
    expect($guest->is_guest)->toBeTrue();

    $friend = User::factory()->create(['display_name' => 'Minty Fox']);
    $connection = Connection::create([
        'user_a' => $guest->id,
        'user_b' => $friend->id,
        'type' => 'friend',
        'status' => 'mutual',
    ]);

    $this->postJson('/account/claim', [
        'display_name' => 'Starlight Sam',
        'email' => 'sam@example.com',
        'password' => 'strong-pass-123',
    ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'user' => [
                'id' => $guest->id,
                'display_name' => 'Starlight Sam',
                'is_guest' => false,
            ],
        ]);

    $guest->refresh();
    expect($guest->is_guest)->toBeFalse();
    expect($guest->email)->toBe('sam@example.com');
    expect($guest->display_name)->toBe('Starlight Sam');
    expect(Hash::check('strong-pass-123', $guest->password))->toBeTrue();

    // Existing Circle connection still accessible
    $this->get("/circle/{$connection->id}")->assertOk();
});

test('claiming with an already taken email returns 422 without modifying guest', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->get('/')->assertOk();
    $guest = auth()->user();

    $this->postJson('/account/claim', [
        'display_name' => 'Duplicate',
        'email' => 'taken@example.com',
        'password' => 'strong-pass-123',
    ])->assertStatus(422)->assertJsonValidationErrors(['email']);

    $guest->refresh();
    expect($guest->is_guest)->toBeTrue();
});

test('already claimed non-guest user cannot call claim endpoint', function () {
    $user = User::factory()->create(['is_guest' => false]);

    $this->actingAs($user)
        ->postJson('/account/claim', [
            'display_name' => 'New Name',
            'email' => 'new@example.com',
            'password' => 'strong-pass-123',
        ])
        ->assertStatus(422);
});

test('claimed user can log out and log back in from a fresh session and keep their Circle', function () {
    $claimed = User::factory()->create([
        'email' => 'returner@example.com',
        'password' => 'my-secret-pass',
        'display_name' => 'Returning Owl',
        'is_guest' => false,
    ]);
    $friend = User::factory()->create();
    $connection = Connection::create([
        'user_a' => $claimed->id,
        'user_b' => $friend->id,
        'type' => 'spark',
        'status' => 'mutual',
    ]);

    $this->actingAs($claimed)
        ->postJson('/account/logout')
        ->assertOk();

    $this->postJson('/account/login', [
        'email' => 'returner@example.com',
        'password' => 'my-secret-pass',
    ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'user' => [
                'id' => $claimed->id,
                'display_name' => 'Returning Owl',
                'is_guest' => false,
            ],
        ]);

    $this->get("/circle/{$connection->id}")->assertOk();
});
