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

    /** Navy shades; 600 (buttons, links, the active item) is the Southern Uniforms navy itself. */
    public const PRIMARY = [
        50 => '#eeeef8',
        100 => '#dcdcf0',
        200 => '#b9b8e0',
        300 => '#8a88c8',
        400 => '#5f5cae',
        500 => '#302d73',
        600 => '#242256',
        700 => '#1f1d49',
        800 => '#1a1840',
        900 => '#141233',
        950 => '#0e0d24',
    ];

    /** The staff sidebar headings after the dashboard, in order. */
    public const STAFF_GROUPS = ['Work', 'Contracts', 'Manage', 'Admin'];

    /** @return array<string, string|array<int, string>> */
    public static function colors(): array
    {
        return [
            'primary' => self::PRIMARY,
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
