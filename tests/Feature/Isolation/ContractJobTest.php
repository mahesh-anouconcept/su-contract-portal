<?php

use App\Jobs\ContractScopedJob;
use App\Jobs\Middleware\WithContractContext;
use App\Models\Account;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Test job: records which contract it ran in and creates an account there. */
class RecordContractJob implements ContractScopedJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @var list<int|null> */
    public static array $seen = [];

    public function __construct(private int $contractId) {}

    public function contractId(): int
    {
        return $this->contractId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [app(WithContractContext::class)];
    }

    public function handle(ContractContext $context): void
    {
        self::$seen[] = $context->id();
        Account::factory()->create(['name' => 'Made by job']);
    }
}

beforeEach(fn () => RecordContractJob::$seen = []);

it('runs a job inside its contract and clears the context afterwards', function () {
    $a = Contract::factory()->create();

    RecordContractJob::dispatch($a->id);

    expect(RecordContractJob::$seen)->toBe([$a->id])
        ->and(app(ContractContext::class)->has())->toBeFalse()
        ->and(inContract($a, fn () => Account::where('name', 'Made by job')->count()))->toBe(1);
});

it('never leaks one job’s contract into the next', function () {
    $a = Contract::factory()->create();
    $b = Contract::factory()->create();

    RecordContractJob::dispatch($a->id);
    RecordContractJob::dispatch($b->id);

    expect(RecordContractJob::$seen)->toBe([$a->id, $b->id])
        ->and(inContract($a, fn () => Account::count()))->toBe(1)
        ->and(inContract($b, fn () => Account::count()))->toBe(1);
});

it('refuses a job whose contract is missing or archived', function () {
    $archived = Contract::factory()->archived()->create();

    RecordContractJob::dispatch(999_999);
    RecordContractJob::dispatch($archived->id);

    expect(RecordContractJob::$seen)->toBe([]);
});
