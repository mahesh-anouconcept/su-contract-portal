<?php

namespace App\Emails;

use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/** Links in emails are signed URLs of this site that expire, and nothing else. */
final class EmailLink
{
    /** The pages an email link may open. The portal's own pages are not signed, so every email link goes through the signed `email-link` route. */
    public const PAGES = [
        'orders' => 'filament.portal.pages.orders',
        'approvals' => 'filament.portal.pages.approvals',
        'my-details' => 'filament.portal.pages.my-details',
        'staff-approvals' => 'filament.lunar.pages.order-approvals',
        'invoices' => 'filament.portal.pages.invoices',
        'returns' => 'filament.portal.pages.returns',
    ];

    /** A signed link that expires, to one of PAGES. */
    public static function to(string $page, int $days): string
    {
        return URL::temporarySignedRoute('email-link', now()->addDays($days), ['page' => $page]);
    }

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
