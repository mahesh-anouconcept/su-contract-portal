<?php

/**
 * One concurrent checkout for StockRaceTest: boots the application against the throwaway race
 * database (from the environment), takes the stock of RACE_ORDER in RACE_CONTRACT through the real
 * OrderStock service inside a transaction, and prints "ok" or "refused: <message>".
 */

use App\Models\Contract;
use App\Orders\OrderStock;
use App\Support\ContractContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../../vendor/autoload.php';

$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DB::statement("set application_name = 'stock-race'");

try {
    $contract = Contract::query()->findOrFail((int) getenv('RACE_CONTRACT'));
    app(ContractContext::class)->run($contract, fn () => DB::transaction(fn () => app(OrderStock::class)->take((int) getenv('RACE_ORDER'))));
    echo 'ok';
} catch (Throwable $exception) {
    echo 'refused: '.$exception->getMessage();
}
