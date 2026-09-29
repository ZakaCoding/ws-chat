<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

class WorkDeskIdentity
{
    /** @return array{id: string, name: string, token: string, expires_at: string} */
    public function issue(string $name): array
    {
        $expiresAt = now()->addMinutes((int) config('work.guest_token_minutes'));
        $id = (string) Str::uuid();

        return [
            'id' => $id,
            'name' => $name,
            'token' => Crypt::encryptString(json_encode(['id' => $id, 'name' => $name, 'expires' => $expiresAt->timestamp], JSON_THROW_ON_ERROR)),
            'expires_at' => $expiresAt->toISOString(),
        ];
    }

    /** @return array{id: string, name: string}|null */
    public function fromToken(?string $token): ?array
    {
        if (! $token) {
            return null;
        }

        try {
            $identity = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($identity) || ! is_string($identity['id'] ?? null)
            || ! Str::isUuid($identity['id']) || ! is_string($identity['name'] ?? null)
            || ! is_int($identity['expires'] ?? null) || $identity['expires'] <= now()->timestamp) {
            return null;
        }

        return ['id' => $identity['id'], 'name' => $identity['name']];
    }
}
