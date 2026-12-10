<?php

namespace App\Emails;

use Carbon\CarbonInterface;

/** Money and dates as emails show them: dollars from integer cents, Australia/Sydney time. */
final class EmailFormat
{
    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').'$'.number_format(abs($cents) / 100, 2);
    }

    public static function dateTime(CarbonInterface $when): string
    {
        return $when->copy()->timezone((string) config('emails.timezone'))->format('j M Y, g:ia T');
    }

    public static function date(CarbonInterface $when): string
    {
        return $when->copy()->timezone((string) config('emails.timezone'))->format('j M Y');
    }
}
