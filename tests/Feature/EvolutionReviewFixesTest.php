<?php

use App\Domain\Matching\Services\MatchingEngine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

test('app blade renders runtime reverb-app-key meta tag and app.ts has no hardcoded fallback key', function () {
    config()->set('reverb.apps.apps.0.key', 'rotated-runtime-reverb-key');

    $response = $this->get('/');
    $response->assertOk();
    $response->assertSee('<meta name="reverb-app-key" content="rotated-runtime-reverb-key">', false);

    $appTs = file_get_contents(resource_path('js/app.ts'));
    expect($appTs)->not->toContain('qsgvmwadpmdqqovwougw');

    $renderDocs = file_get_contents(base_path('RENDER_DEPLOYMENT.md'));
    expect($renderDocs)->not->toContain('uhusoopdvye1o9opnju8');
    expect($renderDocs)->not->toContain('base64:lIaIQLTRzpkDFv/Rv7a2UY7yKMjReXWj2KaOSd4aeao=');
    expect($renderDocs)->toContain('REDIS_CACHE_DB');
});

test('account claim normalizes uppercase email before unique validation and returns 422 instead of 500', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->get('/')->assertOk();

    $this->postJson('/account/claim', [
        'display_name' => 'Case Test',
        'email' => '  TAKEN@Example.com ',
        'password' => 'strong-pass-123',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

test('failed login does not create orphan guest user rows', function () {
    expect(User::count())->toBe(0);

    $this->postJson('/account/login', [
        'email' => 'nobody@example.com',
        'password' => 'wrong-password',
    ])->assertStatus(422);

    expect(User::count())->toBe(0);
});

test('waitingCountsByMode is read-only and does not mutate cache queues', function () {
    $engine = app(MatchingEngine::class);
    $u1 = User::factory()->create();
    $ghost = User::factory()->create();

    $engine->enqueue('alive-t', (string) $u1->id, 'Chill', 'video');
    $engine->enqueue('ghost-t', (string) $ghost->id, 'Chill', 'video');
    Cache::forget('ticket_alive:ghost-t');

    $counts = $engine->waitingCountsByMode();
    expect($counts)->toBe(['text' => 0, 'video' => 1, 'mask' => 0]);

    // Queue key was not rewritten by unlocked read
    $rawQueue = Cache::get($engine->getQueueKey('standard', 'Chill', 'video', 'en'), []);
    expect($rawQueue)->toHaveKey('alive-t');
    expect($rawQueue)->toHaveKey('ghost-t');
});
