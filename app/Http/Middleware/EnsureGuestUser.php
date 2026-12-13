<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class EnsureGuestUser
{
    /** @var list<string> */
    private const ADJECTIVES = [
        'Cosmic', 'Neon', 'Velvet', 'Misty', 'Solar',
        'Lunar', 'Breezy', 'Crispy', 'Golden', 'Cobalt',
        'Electric', 'Dreamy', 'Mellow', 'Starry', 'Pixel',
        'Minty', 'Coral', 'Amber', 'Witty', 'Cozy',
    ];

    /** @var list<string> */
    private const NOUNS = [
        'Otter', 'Mango', 'Gecko', 'Panda', 'Comet',
        'Fox', 'Waffle', 'Noodle', 'Penguin', 'Sprout',
        'Cloud', 'Dolphin', 'Kitten', 'Koala', 'Boba',
        'Firefly', 'Badger', 'Puffin', 'Cactus', 'Raccoon',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('account/login', 'account/logout')) {
            return $next($request);
        }

        if (! Auth::check()) {
            $handle = $this->generateHandle();

            $user = User::create([
                'name' => $handle,
                'display_name' => $handle,
                'email' => 'guest_'.Str::uuid().'@guest.emiringkay.local',
                'password' => Str::random(32),
                'birthdate_confirmed' => true,
                'trust_score' => 50,
                'status' => 'active',
                'is_guest' => true,
            ]);

            Auth::login($user, remember: true);
        }

        return $next($request);
    }

    public static function randomHandle(?string $exclude = null): string
    {
        for ($i = 0; $i < 6; $i++) {
            $adjective = self::ADJECTIVES[array_rand(self::ADJECTIVES)];
            $noun = self::NOUNS[array_rand(self::NOUNS)];
            $candidate = "{$adjective} {$noun}";
            if ($candidate !== $exclude) {
                return $candidate;
            }
        }

        return self::ADJECTIVES[0].' '.self::NOUNS[0].' '.random_int(10, 99);
    }

    protected function generateHandle(): string
    {
        return self::randomHandle();
    }
}
