<?php

namespace App\Emails;

use InvalidArgumentException;

/** Links in emails are signed URLs of this site that expire, and nothing else. */
final class EmailLink
{
    public static function assertSigned(string $url): void
    {
        $parts = parse_url($url);
        parse_str((string) ($parts['query'] ?? ''), $query);
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (($parts['host'] ?? null) !== $appHost || ! isset($query['signature'])) {
            throw new InvalidArgumentException('An email link must be a signed URL of this site.');
        }

        $expires = $query['expires'] ?? null;

        if (! is_string($expires) || ! ctype_digit($expires) || (int) $expires <= now()->getTimestamp()) {
            throw new InvalidArgumentException('An email link must expire, and must not be expired already.');
        }
    }
}
