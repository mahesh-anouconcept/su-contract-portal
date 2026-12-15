<?php

/**
 * One concurrent checkout for StockRaceTest: boots the application against the throwaway race
 * database (from the environment), signs in RACE_USER and places the order for their cart through the
 * real Checkout::place. Prints "ok" or "refused: <exception class>: <message>".
 */

use App\Models\Contract;
use App\Models\User;
use App\Orders\Checkout;
use App\Support\ContractContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeStripe;

require __DIR__.'/../../../../vendor/autoload.php';

$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// A guard: no card payment is expected, but if one were opened it must never reach Stripe.
FakeStripe::install();

DB::statement("set application_name = 'checkout-race'");

try {
    $contract = Contract::query()->findOrFail((int) getenv('RACE_CONTRACT'));
    app(ContractContext::class)->run($contract, function (): void {
        Auth::guard('web')->setUser(User::query()->findOrFail((int) getenv('RACE_USER')));
        app(Checkout::class)->place((int) getenv('RACE_MEMBER'), (string) getenv('RACE_DELIVERY'), [], (string) Str::uuid());
    });
    echo 'ok';
} catch (Throwable $exception) {
    echo 'refused: '.$exception::class.': '.$exception->getMessage();
}
