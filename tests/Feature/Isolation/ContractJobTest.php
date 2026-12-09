<?php

use App\Jobs\ContractScopedJob;
use App\Jobs\Middleware\WithContractContext;
use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Event;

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

it('audits writes made inside a queued job (console auditing on)', function () {
    $a = Contract::factory()->create();

    RecordContractJob::dispatch($a->id);

    $audit = inContract($a, fn () => Audit::where('auditable_type', Account::class)->where('event', 'created')->first());
    expect($audit)->not->toBeNull()
        ->and($audit->new_values['name'])->toBe('Made by job');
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

it('fails a job whose contract is missing or archived, without running it', function () {
    $archived = Contract::factory()->archived()->create();
    $failed = [];
    Event::listen(JobFailed::class, function (JobFailed $event) use (&$failed) {
        $failed[] = $event->exception->getMessage();
    });

    RecordContractJob::dispatch(999_999);
    RecordContractJob::dispatch($archived->id);

    expect(RecordContractJob::$seen)->toBe([])
        ->and($failed)->toHaveCount(2)
        ->and($failed[0])->toContain('[999999] is missing or archived');
});
