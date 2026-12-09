<?php

arch('no debugging calls are left in the code')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'die', 'exit'])
    ->not->toBeUsed();

arch('env() is only read in config files')
    ->expect('env')
    ->not->toBeUsed();

arch('the application uses strict, explicit models')
    ->expect('App\Models')
    ->toExtend('Illuminate\Database\Eloquent\Model')
    ->ignoring(['App\Models\Concerns', 'App\Models\Scopes', 'App\Models\Contracts', 'App\Models\Collections', 'App\Models\Relations']);
