<?php

use App\Audit\AuditChain;
use App\Auth\ClientInvitations;
use App\Auth\StepUp;
use App\Jobs\PurgeLeavers;
use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use App\People\LeaverRefused;
use App\People\Leavers;
use App\People\PersonalData;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
 * Task 11C: what is removed, and when. Addresses after 90 days, name and email after 2 years,
 * never while something is open, never touching orders, money or old audit rows, and always
 * leaving a valid audit chain.
 */

/** Runs the daily purge for the current contract at the given Sydney time. */
function purgeAt(string $sydney): array
{
    test()->travelTo(CarbonImmutable::parse($sydney, 'Australia/Sydney'));

    return app(PersonalData::class)->purgeDue();
}

/** A one-time code for "remove personal data now" on this person. */
function eraseCode(Authenticatable $staff, Membership $person, int $steps = 0): void
{
    test()->travel($steps * 30)->seconds();
    expect(app(StepUp::class)->confirm('staff', PersonalData::STEP_UP, PersonalData::target($person), totp($staff)))->toBeTrue();
}

/** Money and order tables, to prove the purge leaves them alone. */
function moneyData(): string
{
    return json_encode([
        DB::table('order_details')->orderBy('id')->get(), DB::table('lunar_order_lines')->orderBy('id')->get(),
        DB::table('allowance_entries')->orderBy('id')->get(), DB::table('refund_requests')->orderBy('id')->get(),
        DB::table('order_state_changes')->orderBy('id')->get(),
    ]);
}

/**
 * An invoice in the contract with one line for this order, written as set-up (the database locks sent
 * invoices, so it goes draft, then sent, then paid or void). A credit note must say which invoice it credits.
 */
function invoiceCovering(int $orderId, int $contractId, string $status, int $paid = 0, ?int $credits = null): int
{
    $invoice = DB::table('invoices')->insertGetId([
        'contract_id' => $contractId, 'kind' => $credits === null ? 'invoice' : 'credit_note', 'status' => 'draft', 'billing_day' => '2026-12-14', 'buyer_name' => 'Employer',
        'contract_version_id' => DB::table('order_details')->where('order_id', $orderId)->value('contract_version_id'),
        'credits_invoice_id' => $credits, 'credit_reason' => $credits === null ? null : 'return',
        'total_cents' => 1100, 'gst_cents' => 100, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('invoice_lines')->insert([
        'contract_id' => $contractId, 'invoice_id' => $invoice, 'order_id' => $orderId, 'order_line_id' => lineIdOf($orderId, 'employer'),
        'line_type' => 'product', 'description' => 'Top', 'units' => 1, 'unit_price_cents' => 1100, 'total_cents' => 1100, 'gst_cents' => 100,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    if (in_array($status, ['sent', 'void'], true)) {
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'sent', 'number' => 'T-'.$invoice]);

        if ($paid > 0) {
            DB::table('invoice_payments')->insert([
                'contract_id' => $contractId, 'invoice_id' => $invoice, 'kind' => 'payment', 'amount_cents' => $paid, 'paid_on' => '2026-12-14',
                'recorded_by_label' => 'Test', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    if ($status === 'void') {
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'void']);
    } elseif ($status === 'discarded') {
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'discarded']);
    }

    return $invoice;
}

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00', 'Australia/Sydney'));
    $this->w = leaverWorld();
    $this->person = $this->w['eastUser'];
    $this->name = User::query()->findOrFail($this->person->user_id)->name;
    $this->email = User::query()->findOrFail($this->person->user_id)->email;
    leaverAddress($this->person);
    $this->order = leaverOrder($this->w, $this->person);
    markAsClient($this->w['eastAdmin'], $this->person);
    settleRefunds(); // the card refund for the cancelled order is paid out, so nothing is open
    $this->user = fn (): User => User::query()->findOrFail($this->person->user_id);
});

describe('addresses after 90 days', function () {
    it('keeps them on day 89 and deletes them for good on day 90, by the Sydney date', function () {
        expect(purgeAt('2027-03-13 12:00'))->toBe(['addresses' => 0, 'people' => 0])
            ->and(DB::table('person_addresses')->count())->toBe(1);

        // 01:00 on 14 March in Sydney is still 13 March in UTC: the Sydney date counts.
        $moneyBefore = moneyData();
        expect(purgeAt('2027-03-14 01:00'))->toBe(['addresses' => 1, 'people' => 0])
            ->and(DB::table('person_addresses')->count())->toBe(0)
            ->and(moneyData())->toBe($moneyBefore)
            ->and(leaverAudits('addresses_deleted'))->toHaveCount(1)
            ->and(leaverAudits('addresses_deleted')[0]->new_values)->toBe(['count' => 1])
            ->and(app(AuditChain::class)->problem())->toBeNull();
    });

    it('does nothing the second time', function () {
        purgeAt('2027-03-20 10:00');
        $before = leaverData();

        expect(app(PersonalData::class)->purgeDue())->toBe(['addresses' => 0, 'people' => 0])->and(leaverData())->toBe($before);
    });
});

describe('name and email after 2 years', function () {
    it('de-identifies the person, keeps the row, orders and money, and keeps the audit chain valid', function () {
        $moneyBefore = moneyData();
        $lastAudit = (int) Audit::query()->withoutGlobalScopes()->max('id');
        $oldHash = $this->user->__invoke()->password;

        expect(purgeAt('2028-12-14 10:00'))->toBe(['addresses' => 1, 'people' => 1]);

        $user = ($this->user)();
        expect($user->name)->toBe('[removed]')
            ->and($user->email)->toBe("leaver-{$user->id}@removed.invalid")
            ->and($user->password)->not->toBe($oldHash)
            ->and($user->app_authentication_secret)->toBeNull()
            ->and($user->app_authentication_recovery_codes)->toBeNull()
            ->and(leaverRow($this->person)->personal_data_removed_at)->not->toBeNull()
            ->and(leaverRow($this->person)->left_on)->toBe('2026-12-14')
            ->and(moneyData())->toBe($moneyBefore)
            ->and(app(AuditChain::class)->problem())->toBeNull();

        // No new audit row holds the old name or email (old rows cannot be redacted, and are not touched).
        $new = Audit::query()->withoutGlobalScopes()->where('id', '>', $lastAudit)->get();
        $text = json_encode($new->map->only(['old_values', 'new_values', 'event', 'contract_id'])->all());
        expect($new->isNotEmpty())->toBeTrue()
            ->and($text)->not->toContain($this->name)->not->toContain($this->email)->not->toContain('Parramatta')
            ->and($new->pluck('event')->all())->toContain('personal_data_removed');
        $removed = $new->firstWhere('event', 'personal_data_removed');
        expect($removed->contract_id)->toBe($this->w['contract']->id)
            ->and($removed->new_values)->toBe(['fields' => ['name', 'email', 'password', 'app_authentication_secret', 'app_authentication_recovery_codes']]);
    });

    it('changes nothing when run again', function () {
        purgeAt('2028-12-14 10:00');
        $before = leaverData();

        expect(app(PersonalData::class)->purgeDue())->toBe(['addresses' => 0, 'people' => 0])->and(leaverData())->toBe($before);
    });

    it('waits while the person has an open order or an unfinished refund', function () {
        // An order already with the warehouse stays open after leaving: it blocks the removal.
        $open = $this->order;
        forceState($open, 'sent_to_shipstation');
        expect(app(PersonalData::class)->blockers($this->person))->toBe(['This person still has an open order.']);
        expect(purgeAt('2028-12-14 10:00')['people'])->toBe(0)->and(($this->user)()->name)->toBe($this->name);

        forceState($open, 'delivered');
        DB::table('refund_requests')->update(['status' => 'failed']);
        expect(app(PersonalData::class)->blockers($this->person))->toBe(['A refund for this person’s orders is not finished.'])
            ->and(purgeAt('2028-12-15 10:00')['people'])->toBe(0);

        settleRefunds();
        expect(purgeAt('2028-12-16 10:00')['people'])->toBe(1);
    });

    it('skips a person whose sign-in has another live membership', function () {
        $w = $this->w;
        DB::statement('drop index contract_user_one_per_person');
        $other = Contract::factory()->create();
        inContract($other, function (): void {
            $account = Account::factory()->create();
            (new Membership)->forceFill(['user_id' => $this->person->user_id, 'account_id' => $account->id, 'is_main_admin' => true])->save();
        });

        expect(purgeAt('2028-12-14 10:00')['people'])->toBe(0)->and(($this->user)()->name)->toBe($this->name);
    });

    it('de-identifies both memberships of one sign-in when both have left, and still skips a live one', function () {
        $w = $this->w;
        DB::statement('drop index contract_user_one_per_person');
        $other = Contract::factory()->create();
        $otherId = inContract($other, function (): int {
            $account = Account::factory()->create();

            $membership = (new Membership)->forceFill(['user_id' => $this->person->user_id, 'account_id' => $account->id, 'is_main_admin' => true]);
            $membership->save();

            return $membership->getKey();
        });

        // A live other membership: skipped.
        expect(purgeAt('2028-12-14 10:00')['people'])->toBe(0)->and(($this->user)()->name)->toBe($this->name);

        // The other one has left too: neither waits on the other any more.
        DB::table('contract_user')->where('id', $otherId)->update(['left_on' => '2026-12-14', 'left_by_type' => 'staff', 'deactivated_at' => now()]);

        expect(purgeAt('2028-12-15 10:00')['people'])->toBe(1)->and(($this->user)()->name)->toBe('[removed]');
        inContract($other, fn () => purgeAt('2028-12-15 10:00'));

        expect(DB::table('contract_user')->whereIn('id', [$this->person->id, $otherId])->whereNotNull('personal_data_removed_at')->count())->toBe(2);
    });

    it('reaches people behind a long run of blocked ones, and stops at the limit', function () {
        $w = $this->w;
        forceState($this->order, 'sent_to_shipstation'); // the first person is blocked by an open order
        $leaver = function (bool $blocked) use ($w): int {
            $member = clientMember($w['east'], $w['eastUser']->role);

            if ($blocked) {
                $open = placeOrder($w['eastAdmin'], $member, []);
                forceState($open, 'sent_to_shipstation');
                DB::table('order_details')->where('order_id', $open)->update(['wearer_membership_id' => $member->id]);
            }

            DB::table('contract_user')->where('id', $member->id)->update(['left_on' => '2026-12-14', 'left_by_type' => 'client', 'deactivated_at' => now()]);

            return $member->id;
        };
        $blockedIds = [$this->person->id, $leaver(true), $leaver(true)];
        $free = [$leaver(false), $leaver(false), $leaver(false)];

        // Limit 2: the first page is all blocked people, yet the free ones are still reached, and only two are done.
        test()->travelTo(CarbonImmutable::parse('2028-12-14 10:00', 'Australia/Sydney'));
        expect(app(PersonalData::class)->purgeDue(2)['people'])->toBe(2);

        $removed = fn (array $ids): int => DB::table('contract_user')->whereIn('id', $ids)->whereNotNull('personal_data_removed_at')->count();
        expect($removed($free))->toBe(2)->and($removed($blockedIds))->toBe(0);
    });

    it('touches only its own contract', function () {
        $a = $this->w;
        $b = leaverWorld();
        $personB = $b['eastUser'];
        leaverAddress($personB);
        markAsClient($b['eastAdmin'], $personB);
        $nameB = User::query()->findOrFail($personB->user_id)->name;

        inContract($a['contract'], fn () => purgeAt('2028-12-14 10:00'));

        expect(($this->user)()->name)->toBe('[removed]')
            ->and(User::query()->findOrFail($personB->user_id)->name)->toBe($nameB)
            ->and(DB::table('person_addresses')->where('membership_id', $personB->id)->count())->toBe(1);
    });

    it('refuses to undo leaving once the person is de-identified', function () {
        purgeAt('2028-12-14 10:00');
        $staff = signedIn(leaverStaff());
        $before = leaverData();

        expect(fn () => app(Leavers::class)->undo($this->person, $staff))->toThrow(LeaverRefused::class, 'removed')
            ->and(leaverData())->toBe($before);
    });
});

describe('the daily command and job', function () {
    it('queues one job per contract that is not archived', function () {
        Queue::fake();
        $archived = Contract::factory()->create(['status' => 'archived']);

        $this->artisan('leavers:purge')->assertSuccessful();

        Queue::assertPushed(PurgeLeavers::class, fn (PurgeLeavers $job): bool => $job->contractId() === $this->w['contract']->id);
        Queue::assertNotPushed(PurgeLeavers::class, fn (PurgeLeavers $job): bool => $job->contractId() === $archived->id);
    });

    it('works inside the carried contract only', function () {
        $b = leaverWorld();
        leaverAddress($b['eastUser']);
        markAsClient($b['eastAdmin'], $b['eastUser']);
        app(ContractContext::class)->clear();
        $this->travelTo(CarbonImmutable::parse('2028-12-14 10:00', 'Australia/Sydney'));

        PurgeLeavers::dispatchSync($this->w['contract']->id);

        expect(DB::table('person_addresses')->where('membership_id', $this->person->id)->count())->toBe(0)
            ->and(DB::table('person_addresses')->where('membership_id', $b['eastUser']->id)->count())->toBe(1);
    });

    it('is on the schedule, once a day', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains($e->command, 'leavers:purge'));

        expect($event)->not->toBeNull()->and($event->expression)->toBe('45 3 * * *')->and($event->timezone)->toBe('Australia/Sydney');
    });
});

describe('unpaid invoices', function () {
    it('blocks while a draft or an unpaid sent invoice includes their order, and clears once paid', function () {
        $contract = $this->w['contract']->id;
        $block = ['An unpaid invoice includes this person’s orders.'];
        $staff = signedIn(leaverStaff(['Erase:Membership']));
        $draft = invoiceCovering($this->order, $contract, 'draft');

        expect(app(PersonalData::class)->blockers($this->person))->toBe($block);
        eraseCode($staff, $this->person);
        $before = leaverData();
        expect(fn () => app(PersonalData::class)->removeNow($this->person, $staff))->toThrow(LeaverRefused::class, 'unpaid invoice')
            ->and(leaverData())->toBe($before)
            ->and(purgeAt('2028-12-14 10:00')['people'])->toBe(0)->and(($this->user)()->name)->toBe($this->name);

        DB::table('invoices')->where('id', $draft)->update(['status' => 'discarded']);
        $sent = invoiceCovering($this->order, $contract, 'sent');
        expect(app(PersonalData::class)->blockers($this->person))->toBe($block);

        DB::table('invoice_payments')->insert([
            'contract_id' => $contract, 'invoice_id' => $sent, 'kind' => 'payment', 'amount_cents' => 1100, 'paid_on' => '2026-12-14',
            'recorded_by_label' => 'Test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        expect(app(PersonalData::class)->blockers($this->person))->toBe([]);

        // The purge now goes ahead, and the paid invoice stays untouched.
        expect(purgeAt('2028-12-15 10:00')['people'])->toBe(1)->and(DB::table('invoices')->where('id', $sent)->where('status', 'sent')->exists())->toBeTrue();
    });

    it('is not blocked by a paid, void, discarded or credit-note invoice, or by another person’s invoice', function () {
        $contract = $this->w['contract']->id;
        $paid = invoiceCovering($this->order, $contract, 'sent', paid: 1100);
        invoiceCovering($this->order, $contract, 'void');
        invoiceCovering($this->order, $contract, 'discarded');
        invoiceCovering($this->order, $contract, 'draft', credits: $paid);
        $other = leaverOrder($this->w, $this->w['westUser']);
        invoiceCovering($other, $contract, 'draft');

        expect(app(PersonalData::class)->blockers($this->person))->toBe([]);
    });
});

describe('remove personal data now', function () {
    it('takes FOR UPDATE on the user whose email it changes, and on the addresses it deletes for good', function () {
        $staff = signedIn(leaverStaff(['Erase:Membership']));
        eraseCode($staff, $this->person);
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update$/', $query->sql, $wording) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
                $locks[$table[1]][] = $wording[0];
            }
        });

        app(PersonalData::class)->removeNow($this->person, $staff);

        // The first lock on each row decides; a later, lighter re-lock inside an audited save changes nothing.
        expect($locks['users'][0])->toBe('for update')->and($locks['person_addresses'][0])->toBe('for update');
    });

    it('removes name, email and sign-in for staff with Erase:Membership and a fresh code, and frees the email', function () {
        $staff = signedIn(leaverStaff(['Erase:Membership']));
        // The only open order of the person ended when they left.
        eraseCode($staff, $this->person);

        app(PersonalData::class)->removeNow($this->person, $staff);

        expect(($this->user)()->name)->toBe('[removed]')->and(leaverRow($this->person)->personal_data_removed_at)->not->toBeNull()
            ->and(DB::table('person_addresses')->count())->toBe(0)
            ->and(app(AuditChain::class)->problem())->toBeNull();

        actAs($this->w['eastAdmin']);
        $invited = app(ClientInvitations::class)->inviteNew('Rehired', $this->email, $this->w['east']->id, $this->w['userRole']->id, $this->w['eastAdmin']);
        expect($invited->user->email)->toBe($this->email);
    });

    it('is refused without a code, with a used code, and to staff who lack the permission', function () {
        $staff = signedIn(leaverStaff(['Erase:Membership']));
        $before = leaverData();

        expect(fn () => app(PersonalData::class)->removeNow($this->person, $staff))->toThrow(LeaverRefused::class, 'fresh code')
            ->and(leaverData())->toBe($before);

        eraseCode($staff, $this->person);
        app(PersonalData::class)->removeNow($this->person, $staff);

        // The code works once, for one person.
        $second = $this->w['westUser'];
        markAsClient($this->w['westAdmin'], $second);
        signedIn($staff);
        expect(fn () => app(PersonalData::class)->removeNow($second, $staff))->toThrow(LeaverRefused::class, 'fresh code');

        $other = signedIn(leaverStaff(['Leave:Membership', 'Approve:Order']));
        eraseCode($other, $second);
        $beforeOther = leaverData();
        expect(fn () => app(PersonalData::class)->removeNow($second, $other))->toThrow(AuthorizationException::class)
            ->and(leaverData())->toBe($beforeOther);
    });

    it('is refused for someone who has not left, and while something is open, without using the code', function () {
        $staff = signedIn(leaverStaff(['Erase:Membership']));
        $active = $this->w['westUser'];
        eraseCode($staff, $active);

        expect(fn () => app(PersonalData::class)->removeNow($active, $staff))->toThrow(LeaverRefused::class, 'has left');

        $open = $this->order;
        forceState($open, 'sent_to_shipstation');
        eraseCode($staff, $this->person, steps: 1);
        $before = leaverData();

        expect(fn () => app(PersonalData::class)->removeNow($this->person, $staff))->toThrow(LeaverRefused::class, 'open order')
            ->and(leaverData())->toBe($before);

        // The refusal kept the code: closing the order lets the same grant work.
        forceState($open, 'delivered');
        app(PersonalData::class)->removeNow($this->person, $staff);
        expect(($this->user)()->name)->toBe('[removed]');
    });

    it('is refused for limited staff who may not see the contract', function () {
        $staff = signedIn(limitedStaff(['Erase:Membership'], []));
        $before = leaverData();

        expect(fn () => app(PersonalData::class)->removeNow($this->person, $staff))->toThrow(AuthorizationException::class)
            ->and(leaverData())->toBe($before);
    });
});
