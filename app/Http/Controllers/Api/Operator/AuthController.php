<?php

namespace App\Http\Controllers\Api\Operator;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\OperatorCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100'],
            'cookie' => ['sometimes', 'boolean'],
        ]);
        $email = strtolower(trim($data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || ! Hash::check($data['password'], $user->password) || ! $user->is_operator) {
            throw ValidationException::withMessages(['email' => ['The provided credentials are invalid.']]);
        }

        $cookie = (bool) ($data['cookie'] ?? false);
        $expiresAt = $cookie
            ? now()->addDays(OperatorCookie::days())
            : now()->addDays((int) config('chat.operator_token_ttl_days'));
        $token = $user->createToken(trim($data['device_name']), ['chat:read', 'chat:reply'], $expiresAt);
        $operator = ['id' => (string) $user->id, 'name' => $user->name];

        // The Desk asks for a cookie: the token goes into it and never into the body.
        if ($cookie) {
            return response()->json(['data' => [
                'session' => 'cookie',
                'expires_at' => $expiresAt->toISOString(),
                'operator' => $operator,
            ]])->withCookie(OperatorCookie::make($token->plainTextToken, $expiresAt));
        }

        return response()->json(['data' => [
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toISOString(),
            'operator' => $operator,
        ]]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();
        $fromCookie = $request->attributes->get('operator_cookie') === true;

        // A cookie session slides: opening the Desk pushes its end out again
        // (at most once an hour, so the row is not rewritten on every load).
        if ($fromCookie) {
            $until = now()->addDays(OperatorCookie::days());
            if ($token->expires_at === null || $token->expires_at->lt($until->copy()->subHour())) {
                $token->forceFill(['expires_at' => $until])->save();
            }
        }

        $response = response()->json(['data' => [
            'id' => (string) $user->id,
            'name' => $user->name,
            'is_operator' => true,
            'device' => ['name' => $token->name, 'expires_at' => $token->expires_at?->toISOString()],
        ]]);

        if ($fromCookie) {
            $response->withCookie(OperatorCookie::make((string) $request->cookies->get(OperatorCookie::name()), $token->expires_at));
        }

        return $response;
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Operator device signed out.'])->withCookie(OperatorCookie::forget());
    }
}
