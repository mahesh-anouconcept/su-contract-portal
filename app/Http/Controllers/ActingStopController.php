<?php

namespace App\Http\Controllers;

use App\Auth\ActingOnBehalf;
use Illuminate\Http\RedirectResponse;

/** The banner's "End session": closes the acting session and returns the staff member to the person's record. */
final class ActingStopController
{
    public function __invoke(ActingOnBehalf $acting): RedirectResponse
    {
        $session = $acting->current();
        abort_if($session === null, 403);

        $acting->end($session, 'staff_ended');

        return redirect()->to(ActingOnBehalf::returnUrl($session));
    }
}
