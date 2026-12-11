<?php

namespace App\Support;

/**
 * The look both panels share (Figma design v1): theme files, font, grey scale and the sidebar headings.
 * The primary colour is Southern Uniforms navy; the client panel replaces it with each contract's brand colour.
 */
final class ShellTheme
{
    public const STAFF_THEME = 'resources/css/filament/staff/theme.css';

    public const PORTAL_THEME = 'resources/css/filament/portal/theme.css';

    public const FONT = 'Inter Variable';

    public const NAVY = '#242256';

    /** The staff sidebar headings after the dashboard, in order. */
    public const STAFF_GROUPS = ['Work', 'Manage', 'Admin'];

    /** @return array<string, string|array<int, string>> */
    public static function colors(): array
    {
        return [
            'primary' => self::NAVY,
            'gray' => [
                50 => '#f6f7f9',
                100 => '#eef0f3',
                200 => '#e4e7ec',
                300 => '#d0d5dd',
                400 => '#98a2b3',
                500 => '#667085',
                600 => '#475467',
                700 => '#344054',
                800 => '#1d2939',
                900 => '#0e1726',
                950 => '#0a1020',
            ],
        ];
    }
}
