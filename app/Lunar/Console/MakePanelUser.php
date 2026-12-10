<?php

namespace App\Lunar\Console;

use Filament\Commands\MakeUserCommand;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

final class MakePanelUser extends MakeUserCommand
{
    protected function createUser(): Model&Authenticatable
    {
        if ($this->panel->getAuthGuard() === 'staff') {
            throw new AuthorizationException('Lunar staff provisioning is closed.');
        }

        return parent::createUser();
    }
}
