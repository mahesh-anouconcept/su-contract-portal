<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\Allowances;
use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\Models\AllowanceEntry;
use App\Models\Audit;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\StubOrderLines;

/** The database's message when it refuses $statement (in its own savepoint), or null. */
function ledgerRefusal(Closure $statement): ?string
{
    try {
        DB::transaction($statement);
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return null;
}

beforeEach(function () {
    useStubOrderLines();
    $this->w = clientWorld();
    $this->product = contractProduct();
    $this->tops = allowanceGroup('Tops', [$this->product], [['kind' => 'replacement', 'quantity' => 3]]);
    $this->person = $this->w['eastUser'];
    $this->allowances = app(Allowances::class);
    $this->allowances->start($this->person);
    $this->line = fn (int $quantity, array $attributes = [], ?int $order = null): int => StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, $quantity, $attributes, $order);
});

describe('starting an allowance', function () {
    it('creates the account and posts the starter grant once, however often it runs', function () {
        $this->allowances->start($this->person);

        expect(figures($this->person, $this->tops))->toBe([3, 0, 0])
            ->and(AllowanceEntry::query()->where('type', 'grant')->count())->toBe(1)
            ->and(AllowanceEntry::query()->sole()->source)->toBe('start')
            ->and($this->person->fresh()->started_on)->not->toBeNull();
    });

    it('prefers a starter rule for the first period', function () {
        $pants = allowanceGroup('Pants', [], [['kind' => 'starter', 'quantity' => 5], ['kind' => 'replacement', 'quantity' => 2]]);
        $this->allowances->start($this->person);

        expect(figures($this->person, $pants))->toBe([5, 0, 0]);
    });

    it('gives nothing to a deactivated person', function () {
        $this->w['westUser']->forceFill(['deactivated_at' => now()])->save();
        $this->allowances->start($this->w['westUser']);

        expect(DB::table('allowance_accounts')->where('membership_id', $this->w['westUser']->id)->count())->toBe(0);
    });

    it('starts when a person accepts their invitation', function () {
        Notification::fake();
        actAs($this->w['eastAdmin']);
        $ann = app(ClientInvitations::class)->inviteNew('Ann', 'ann@example.test', $this->w['east']->id, $this->w['userRole']->id, $this->w['eastAdmin']);
        $token = null;
        Notification::assertSentTo(User::find($ann->user_id), ClientInvited::class, function (ClientInvited $mail) use (&$token) {
            $token = last(explode('/', (string) parse_url($mail->url, PHP_URL_PATH)));

            return true;
        });

        expect(DB::table('allowance_accounts')->where('membership_id', $ann->id)->count())->toBe(0)
            ->and(app(ClientInvitations::class)->accept($token, 'a long and fresh passphrase'))->toBeTrue()
            ->and(figures($ann, $this->tops))->toBe([3, 0, 0]);
    });
});

describe('ledger maths', function () {
    it('reserves one entry per unit and counts reserved, used and available', function () {
        $line = ($this->line)(2);
        $entries = $this->allowances->reserve($this->person, $this->tops->id, 2, $line);

        expect($entries)->toHaveCount(2)
            ->and($entries->pluck('quantity')->all())->toBe([-1, -1])
            ->and(figures($this->person, $this->tops))->toBe([1, 2, 0]);

        DB::table('lunar_order_lines')->where('id', $line)->update(['shipped' => 1]);
        expect(figures($this->person, $this->tops))->toBe([1, 1, 1]);

        $this->allowances->release($line, 'Back-ordered unit cancelled');
        expect(figures($this->person, $this->tops))->toBe([2, 0, 1]);

        $this->allowances->returnUnit($line);
        expect(figures($this->person, $this->tops))->toBe([3, 0, 0]);
    });

    it('writes an audit row for every entry, naming the contract', function () {
        $before = Audit::query()->where('auditable_type', AllowanceEntry::class)->count();
        $this->allowances->reserve($this->person, $this->tops->id, 2, ($this->line)(2));

        expect(Audit::query()->where('auditable_type', AllowanceEntry::class)->count())->toBe($before + 2)
            ->and(Audit::query()->where('auditable_type', AllowanceEntry::class)->latest('id')->first()->contract_id)->toBe($this->w['contract']->id);
    });

    it('works out every balance with one entries query', function () {
        $others = collect([$this->w['westUser'], $this->w['eastAdmin']])->each(fn ($person) => $this->allowances->start($person));
        $ids = collect([$this->person, ...$others])->map(fn ($person) => allowanceAccount($person, $this->tops)->id)->all();
        $this->allowances->reserve($this->person, $this->tops->id, 1, ($this->line)(1));

        DB::enableQueryLog();
        $balances = $this->allowances->balances($ids);
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'allowance_entries'));

        expect($queries)->toHaveCount(1)->and(collect($balances)->map->available->values()->all())->toBe([2, 3, 3]);
    });
});

describe('reserve', function () {
    it('refuses more than is available and changes nothing', function () {
        $before = allowanceData();

        expect(fn () => $this->allowances->reserve($this->person, $this->tops->id, 4, ($this->line)(4)))
            ->toThrow(AllowanceRefused::class, 'Not enough Tops allowance left: 3 available, 4 needed.')
            ->and(allowanceData())->toBe($before);
    });

    it('returns the same entries on a retry and refuses a different quantity', function () {
        $line = ($this->line)(2);
        $first = $this->allowances->reserve($this->person, $this->tops->id, 2, $line);

        expect($this->allowances->reserve($this->person, $this->tops->id, 2, $line)->modelKeys())->toBe($first->modelKeys())
            ->and(fn () => $this->allowances->reserve($this->person, $this->tops->id, 1, $line))->toThrow(AllowanceRefused::class, 'every unit of the line')
            ->and(figures($this->person, $this->tops))->toBe([1, 2, 0]);
    });

    it('refuses someone else’s line, a paid line, too many units and a product outside the group', function () {
        $other = StubOrderLines::line($this->w['contract']->id, $this->w['westUser']->id, $this->product, 1);
        $paid = ($this->line)(1, ['employer_funded' => false, 'paid_by_card' => true]);
        $loose = StubOrderLines::line($this->w['contract']->id, $this->person->id, contractProduct(), 1);
        $before = allowanceData();

        expect(fn () => $this->allowances->reserve($this->person, $this->tops->id, 1, $other))->toThrow(AllowanceRefused::class, 'someone else')
            ->and(fn () => $this->allowances->reserve($this->person, $this->tops->id, 1, $paid))->toThrow(AllowanceRefused::class, 'employer-funded')
            ->and(fn () => $this->allowances->reserve($this->person, $this->tops->id, 3, ($this->line)(2)))->toThrow(AllowanceRefused::class, 'employer-funded')
            ->and(fn () => $this->allowances->reserve($this->person, $this->tops->id, 1, $loose))->toThrow(AllowanceRefused::class, 'doesn’t count')
            ->and(allowanceData())->toBe($before);
    });

    it('reserves several lines of one order all or nothing', function () {
        $pantsProduct = contractProduct();
        $pants = allowanceGroup('Pants', [$pantsProduct], [['kind' => 'replacement', 'quantity' => 1]]);
        $this->allowances->start($this->person);
        $order = StubOrderLines::order($this->w['contract']->id);
        $topsLine = ($this->line)(2, [], $order);
        $pantsLine = StubOrderLines::line($this->w['contract']->id, $this->person->id, $pantsProduct, 2, [], $order);
        $before = allowanceData();

        expect(fn () => $this->allowances->reserveLines([
            ['line' => $topsLine, 'group' => $this->tops->id, 'quantity' => 2],
            ['line' => $pantsLine, 'group' => $pants->id, 'quantity' => 2],
        ]))->toThrow(AllowanceRefused::class, 'Not enough Pants')
            ->and(allowanceData())->toBe($before);

        DB::table('lunar_order_lines')->where('id', $pantsLine)->update(['quantity' => 1]); // the person pays for the second pair (12B splits it)
        $this->allowances->reserveLines([
            ['line' => $topsLine, 'group' => $this->tops->id, 'quantity' => 2],
            ['line' => $pantsLine, 'group' => $pants->id, 'quantity' => 1],
        ]);

        expect(figures($this->person, $this->tops))->toBe([1, 2, 0])->and(figures($this->person, $pants))->toBe([0, 1, 0]);
    });

    it('refuses lines from two orders at once', function () {
        expect(fn () => $this->allowances->reserveLines([
            ['line' => ($this->line)(1), 'group' => $this->tops->id, 'quantity' => 1],
            ['line' => ($this->line)(1), 'group' => $this->tops->id, 'quantity' => 1],
        ]))->toThrow(AllowanceRefused::class, 'one order at a time');
    });
    it('refuses the same line twice in one call', function () {
        $line = ($this->line)(1);
        $before = allowanceData();

        expect(fn () => $this->allowances->reserveLines([
            ['line' => $line, 'group' => $this->tops->id, 'quantity' => 1],
            ['line' => $line, 'group' => $this->tops->id, 'quantity' => 1],
        ]))->toThrow(AllowanceRefused::class, 'once')
            ->and(allowanceData())->toBe($before);
    });

    it('refuses reserving only part of a line', function () {
        expect(fn () => $this->allowances->reserve($this->person, $this->tops->id, 2, ($this->line)(3)))
            ->toThrow(AllowanceRefused::class, 'every unit of the line');
    });

    it('refuses reserving a released line again instead of reporting the old entries', function () {
        $line = ($this->line)(1);
        $this->allowances->reserve($this->person, $this->tops->id, 1, $line);
        $this->allowances->release($line, 'Cancelled');
        $before = allowanceData();

        expect(fn () => $this->allowances->reserve($this->person, $this->tops->id, 1, $line))->toThrow(AllowanceRefused::class, 'already reserved')
            ->and(allowanceData())->toBe($before);
    });
});

describe('release', function () {
    it('releases every open unit once; a second call changes nothing', function () {
        $line = ($this->line)(3);
        $this->allowances->reserve($this->person, $this->tops->id, 3, $line);

        expect($this->allowances->release($line, 'Order rejected'))->toHaveCount(3)
            ->and($this->allowances->release($line, 'Order rejected (retry)'))->toHaveCount(0)
            ->and(figures($this->person, $this->tops))->toBe([3, 0, 0]);
    });

    it('releases exactly the chosen unit, once', function () {
        $line = ($this->line)(3);
        $units = $this->allowances->reserve($this->person, $this->tops->id, 3, $line);
        $chosen = [$units[1]->id];

        expect($this->allowances->release($line, 'One cancelled', $chosen))->toHaveCount(1)
            ->and($this->allowances->release($line, 'Double click', $chosen))->toHaveCount(0)
            ->and(figures($this->person, $this->tops))->toBe([1, 2, 0])
            ->and(AllowanceEntry::query()->where('type', 'release')->sole()->reverses_entry_id)->toBe($units[1]->id);
    });

    it('never releases a shipped unit', function () {
        $line = ($this->line)(2, ['shipped' => 1]);
        $units = $this->allowances->reserve($this->person, $this->tops->id, 2, $line);

        expect(fn () => $this->allowances->release($line, 'Cancel both', $units->modelKeys()))->toThrow(AllowanceRefused::class, 'Only 1 of these units')
            ->and($this->allowances->release($line, 'Cancel the rest'))->toHaveCount(1)
            ->and($this->allowances->release($line, 'Again'))->toHaveCount(0)
            ->and(figures($this->person, $this->tops))->toBe([2, 0, 1]);
    });

    it('never releases a shipped unit, counting from the open reserves', function () {
        $line = ($this->line)(3);
        $this->allowances->reserve($this->person, $this->tops->id, 3, $line);
        $this->allowances->release($line, 'One cancelled', [AllowanceEntry::query()->where('type', 'reserve')->max('id')]);
        DB::table('lunar_order_lines')->where('id', $line)->update(['shipped' => 2]);

        expect($this->allowances->release($line, 'Cancel the rest'))->toHaveCount(0)
            ->and(figures($this->person, $this->tops))->toBe([1, 0, 2]);
    });

    it('refuses units of another line', function () {
        $line = ($this->line)(1);
        $other = ($this->line)(1);
        $this->allowances->reserve($this->person, $this->tops->id, 1, $line);
        $foreign = $this->allowances->reserve($this->person, $this->tops->id, 1, $other);

        expect(fn () => $this->allowances->release($line, 'Wrong unit', $foreign->modelKeys()))->toThrow(AllowanceRefused::class, 'Choose units of this order line');
    });
});

describe('return', function () {
    it('gives a dispatched unit back, but never more than were shipped', function () {
        $line = ($this->line)(2, ['shipped' => 1]);
        $this->allowances->reserve($this->person, $this->tops->id, 2, $line);

        expect($this->allowances->returnUnit($line)->quantity)->toBe(1)
            ->and(fn () => $this->allowances->returnUnit($line))->toThrow(AllowanceRefused::class, 'already been returned')
            ->and(figures($this->person, $this->tops))->toBe([2, 1, 0]);
    });

    it('does nothing for a line that used no allowance', function () {
        expect($this->allowances->returnUnit(($this->line)(1, ['employer_funded' => false, 'paid_by_card' => true, 'shipped' => 1])))->toBeNull();
    });

    it('can’t return a released unit (one reversal per unit)', function () {
        $line = ($this->line)(1);
        $this->allowances->reserve($this->person, $this->tops->id, 1, $line);
        $this->allowances->release($line, 'Cancelled');
        DB::table('lunar_order_lines')->where('id', $line)->update(['shipped' => 1]); // a forged shipment after the release

        expect(fn () => $this->allowances->returnUnit($line))->toThrow(AllowanceRefused::class)
            ->and(figures($this->person, $this->tops))->toBe([3, 0, 0]);
    });
});

describe('database guards', function () {
    beforeEach(function () {
        $this->allowances->reserve($this->person, $this->tops->id, 1, $this->reserved = ($this->line)(1));
        $this->entry = AllowanceEntry::query()->where('type', 'reserve')->sole();
    });

    it('refuses changing or deleting an entry, in the model and in the database', function () {
        expect(fn () => $this->entry->forceFill(['quantity' => 5])->save())->toThrow(LogicException::class, 'add-only')
            ->and(fn () => $this->entry->fresh()->delete())->toThrow(LogicException::class, 'add-only')
            ->and(ledgerRefusal(fn () => DB::table('allowance_entries')->update(['quantity' => 5])))->toContain('add-only')
            ->and(ledgerRefusal(fn () => DB::table('allowance_entries')->delete()))->toContain('add-only')
            ->and(ledgerRefusal(fn () => DB::table('allowance_entries')->truncate()))->toContain('add-only');
    });

    it('gives the app role no UPDATE or DELETE on entries', function () {
        $asAppRole = fn (Closure $statement) => ledgerRefusal(function () use ($statement) {
            DB::statement('set local role su_app_test');
            $statement();
        });

        expect($asAppRole(fn () => DB::table('allowance_entries')->update(['quantity' => 5])))->toContain('permission denied')
            ->and($asAppRole(fn () => DB::table('allowance_entries')->delete()))->toContain('permission denied')
            ->and($asAppRole(fn () => DB::statement('alter table allowance_entries disable trigger allowance_entries_no_update_delete')))->toContain('must be owner');
    });

    it('ties each type to its sign', function () {
        $row = fn (array $values) => ledgerRefusal(fn () => DB::table('allowance_entries')->insert([
            'contract_id' => $this->w['contract']->id, 'allowance_account_id' => $this->entry->allowance_account_id,
            'period_start' => '2026-01-01', 'effective_on' => '2026-01-01', 'created_at' => now(), ...$values,
        ]));

        expect($row(['type' => 'reserve', 'quantity' => 1, 'order_line_id' => 1]))->toContain('allowance_entries_type_sign_check')
            ->and($row(['type' => 'grant', 'quantity' => -2, 'source' => 'reset']))->toContain('allowance_entries_type_sign_check')
            ->and($row(['type' => 'adjust', 'quantity' => 2]))->toContain('allowance_entries_type_sign_check') // no reason or requester
            ->and($row(['type' => 'cover', 'quantity' => -1, 'order_line_id' => 1]))->toContain('allowance_entries_unit_check')
            ->and($row(['type' => 'grant', 'quantity' => 2, 'source' => 'start', 'period_start' => $this->entry->period_start->toDateString()]))->toContain('allowance_entries_one_per_period');
    });

    it('keeps one unit to one entry: an items account takes exactly 1, a money account exactly the line’s unit price', function () {
        $insert = fn (int $account, int $line, int $quantity) => ledgerRefusal(fn () => DB::table('allowance_entries')->insert([
            'contract_id' => $this->w['contract']->id, 'allowance_account_id' => $account, 'type' => 'reserve', 'quantity' => $quantity,
            'order_line_id' => $line, 'period_start' => '2026-01-01', 'effective_on' => '2026-01-01', 'created_at' => now(),
        ]));
        $money = moneyLimit(5000);
        app(Allowances::class)->start($this->person);
        $moneyAccount = allowanceAccount($this->person, $money)->id;
        $priced = StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 2, ['unit_cents' => 1100]);

        expect($insert($this->entry->allowance_account_id, $this->reserved, -5))->toContain('an items allowance entry is exactly one unit')
            ->and($insert($moneyAccount, $priced, -5))->toContain('exactly the line')
            ->and($insert($moneyAccount, $priced, -1100))->toBeNull();
    });

    it('lets a release reverse only an unreleased reserve of the same account and line', function () {
        $grant = AllowanceEntry::query()->where('type', 'grant')->sole();
        $release = fn (int $reverses, int $line) => ledgerRefusal(fn () => DB::table('allowance_entries')->insert([
            'contract_id' => $this->w['contract']->id, 'allowance_account_id' => $this->entry->allowance_account_id, 'type' => 'release',
            'quantity' => 1, 'reverses_entry_id' => $reverses, 'order_line_id' => $line,
            'period_start' => '2026-01-01', 'effective_on' => '2026-01-01', 'created_at' => now(),
        ]));

        expect($release($grant->id, $this->reserved))->toContain('can\'t reverse a grant entry')
            ->and($release($this->entry->id, 999))->toContain('can\'t reverse a reserve entry')
            ->and($release($this->entry->id, $this->reserved))->toBeNull()
            ->and($release($this->entry->id, $this->reserved))->toContain('allowance_entries_one_reversal');
    });

    it('refuses an entry on another contract’s account (composite key)', function () {
        $other = clientWorld();
        $group = allowanceGroup('Other tops');
        app(Allowances::class)->start($other['eastUser']);
        $foreignAccount = allowanceAccount($other['eastUser'], $group);

        expect(ledgerRefusal(fn () => DB::table('allowance_entries')->insert([
            'contract_id' => $this->w['contract']->id, 'allowance_account_id' => $foreignAccount->id, 'type' => 'adjust', 'quantity' => 5,
            'reason' => 'forged', 'requested_by' => 'nobody', 'period_start' => '2026-01-01', 'effective_on' => '2026-01-01', 'created_at' => now(),
        ])))->toContain('foreign key');
    });

    it('refuses an order line of another contract', function () {
        $other = clientWorld();
        $theirProduct = inContract($other['contract'], fn () => contractProduct());
        $theirLine = StubOrderLines::line($other['contract']->id, $other['eastUser']->id, $theirProduct, 1);

        inContract($this->w['contract'], fn () => expect(fn () => $this->allowances->reserve($this->person, $this->tops->id, 1, $theirLine))->toThrow(ModelNotFoundException::class));
    });
});
