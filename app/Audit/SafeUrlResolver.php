<?php

namespace App\Audit;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Request;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Contracts\Resolver;

/**
 * The URL stored with an audit row, without secrets: no query string (reset links and signatures),
 * and a route `token` (invitation links) replaced by a placeholder. Outside a request (console) it is `console`.
 */
final class SafeUrlResolver implements Resolver
{
    public static function resolve(Auditable $auditable): string
    {
        return self::current();
    }

    public static function current(): string
    {
        $route = Request::route();

        if (! $route instanceof Route) {
            return 'console';
        }

        $url = Request::url();
        $token = $route->parameter('token');

        return is_string($token) && $token !== '' ? str_replace($token, '[token]', $url) : $url;
    }
}
