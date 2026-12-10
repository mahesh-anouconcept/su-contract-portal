<?php

/**
 * One concurrent checkout for AllowanceRaceTest: boots the application against the throwaway
 * race database (from the environment), reserves RACE_REQUESTS for one order in RACE_CONTRACT
 * through the real Allowances service, and prints "ok" or "refused: <message>".
 */

use App\Allowances\Allowances;
use App\Allowances\OrderLines;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\StubOrderLines;

require __DIR__.'/../../../../vendor/autoload.php';

$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->bind(OrderLines::class, StubOrderLines::class);

DB::statement("set application_name = 'allowance-race'");

try {
    $contract = Contract::query()->findOrFail((int) getenv('RACE_CONTRACT'));
    $requests = json_decode((string) getenv('RACE_REQUESTS'), true, flags: JSON_THROW_ON_ERROR);
    app(ContractContext::class)->run($contract, fn () => app(Allowances::class)->reserveLines($requests));
    echo 'ok';
} catch (Throwable $exception) {
    echo 'refused: '.$exception->getMessage();
}
