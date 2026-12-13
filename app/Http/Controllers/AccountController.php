<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureGuestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function claim(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, 401, 'Authentication required.');

        if (! $user->is_guest) {
            return response()->json([
                'message' => 'This account is already claimed.',
            ], 422);
        }

        $request->merge([
            'email' => strtolower(trim((string) $request->input('email'))),
        ]);

        $validated = $request->validate([
            'display_name' => 'required|string|min:2|max:40',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => 'required|string|min:8|max:128',
        ]);

        $user->update([
            'name' => $validated['display_name'],
            'display_name' => $validated['display_name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'is_guest' => false,
        ]);

        Auth::login($user, remember: true);

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'display_name' => $user->display_name,
                'is_guest' => false,
            ],
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        if (! Auth::attempt([
            'email' => strtolower(trim($validated['email'])),
            'password' => $validated['password'],
        ], remember: true)) {
            return response()->json([
                'message' => 'Invalid email or password.',
            ], 422);
        }

        $request->session()->regenerate();
        $user = $request->user();

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'display_name' => $user->display_name ?? $user->name,
                'is_guest' => (bool) $user->is_guest,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'success' => true,
            'csrf_token' => csrf_token(),
        ]);
    }

    public function rerollHandle(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, 401, 'Authentication required.');

        $newHandle = EnsureGuestUser::randomHandle($user->display_name);

        $user->update([
            'name' => $newHandle,
            'display_name' => $newHandle,
        ]);

        return response()->json([
            'success' => true,
            'display_name' => $newHandle,
        ]);
    }
}
