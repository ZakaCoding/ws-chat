<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The key rate limits count a client by. An IPv4 address is one client; an
 * IPv6 client usually holds a whole /64, so it counts as one.
 */
final class ClientNetwork
{
    public static function key(Request $request): string
    {
        return self::of((string) $request->ip());
    }

    public static function of(string $ip): string
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }

        $packed = inet_pton($ip);

        return $packed === false ? $ip : bin2hex(substr($packed, 0, 8)).'::/64';
    }
}
