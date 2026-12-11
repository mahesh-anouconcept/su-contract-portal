<?php

namespace App\Lunar;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * The staff avatar: the person's initials on the brand's pale navy (Figma "Avatar"), drawn as an inline SVG.
 * It replaces Lunar's Gravatar default, which sent a hash of each person's email address to an outside service.
 */
final class InitialsAvatarProvider implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" fill="#eeeef8"/>'
            .'<text x="32" y="32" dy=".35em" text-anchor="middle" fill="#302d73" font-family="Inter Variable, Inter, system-ui, sans-serif" font-size="25" font-weight="500">'
            .e(self::initials(Filament::getUserName($record)))
            .'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** Up to two capital letters: the first letters of the first and last words. */
    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return '?';
        }

        $first = mb_substr($words[0], 0, 1);
        $last = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
