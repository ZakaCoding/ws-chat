<?php

namespace App\Support;

use DateTimeInterface;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The Zaka Desk session cookie. It carries the operator's Sanctum token so the
 * browser never hands it to JavaScript: HttpOnly, Secure, SameSite=Strict, and
 * __Host- (this host only, path /, no Domain). zakacoding.dev and
 * chat.zakacoding.dev are one site, so the Desk's fetches still send it.
 */
final class OperatorCookie
{
    public static function name(): string
    {
        return (string) config('chat.operator_session.cookie');
    }

    public static function days(): int
    {
        return max(1, (int) config('chat.operator_session.days'));
    }

    public static function make(string $token, DateTimeInterface $expiresAt): Cookie
    {
        return Cookie::create(self::name(), $token, $expiresAt, '/', null, true, true, false, Cookie::SAMESITE_STRICT);
    }

    public static function forget(): Cookie
    {
        return Cookie::create(self::name(), '', 1, '/', null, true, true, false, Cookie::SAMESITE_STRICT);
    }
}
