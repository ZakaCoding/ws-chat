<?php

namespace App\Auth;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use SensitiveParameter;

class WorkDeskGuestGuard implements Guard
{
    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function guest(): bool
    {
        return ! $this->check();
    }

    public function user(): ?Authenticatable
    {
        $identity = request()->attributes->get('work_desk_identity');

        return is_array($identity) ? new GenericUser($identity) : null;
    }

    public function id(): int|string|null
    {
        return $this->user()?->getAuthIdentifier();
    }

    public function validate(#[SensitiveParameter] array $credentials = []): bool
    {
        return false;
    }

    public function hasUser(): bool
    {
        return $this->user() !== null;
    }

    public function setUser(Authenticatable $user): static
    {
        request()->attributes->set('work_desk_identity', ['id' => $user->getAuthIdentifier(), 'name' => $user->name]);

        return $this;
    }
}
