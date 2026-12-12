<?php

namespace App\Enums;

/** Who may read an order comment. Fixed when the comment is posted; never changed afterwards. */
enum CommentAudience: string
{
    case PersonAndAdmins = 'person_and_admins';
    case ClientAdmins = 'client_admins';
    case Internal = 'internal';

    public function label(): string
    {
        return match ($this) {
            self::PersonAndAdmins => 'Person and their admins',
            self::ClientAdmins => 'Client admins only',
            self::Internal => 'Internal (Southern Uniforms only)',
        };
    }

    /** Short wording for the filter tabs and the composer buttons. */
    public function shortLabel(): string
    {
        return match ($this) {
            self::PersonAndAdmins => 'Person and admins',
            self::ClientAdmins => 'Client admins',
            self::Internal => 'Internal',
        };
    }

    /** Whether any client person can ever read this audience. */
    public function reachesClients(): bool
    {
        return $this !== self::Internal;
    }
}
