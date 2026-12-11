<?php

use App\Enums\RefundStatus;
use App\Filament\Staff\Pages\StaffReports;
use App\Reports\ReportLines;
use App\Reports\ReportRefused;
use App\Reports\ReportsExport;
use App\Reports\StaffReportReader;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * Task 11B: the staff reports (spend, allowance use, refunds, people) and their CSV exports. They read
 * money across contracts, so the tests prove the totals to the cent, and that a limited person never
 * gets another contract's row.
 */

beforeEach(function () {
    $this->w = reportWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    usePanel('lunar');
});

function reportBody(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

describe('who may open the reports (both directions)', function () {
    it('opens for a holder of View:Reports and for a super admin', function () {
        foreach ([staffWith([StaffReports::PERMISSION]), superAdmin()] as $holder) {
            $this->flushSession();
            signedIn($holder);
            $this->get('/admin/reports')->assertOk()->assertSee('Reports');
        }
    });

    it('is refused to every other role, to the same permission without an authenticator app, and to a client user', function () {
        foreach ([
            staffMember(mfa: false, roles: [roleWith([StaffReports::PERMISSION])->name]),
            staffWith(['Export:Reports', 'ViewAny:Audit', 'ViewAny:OrderDetail', 'ViewAny:Membership']),
            staffMember(),
        ] as $refused) {
            $this->flushSession();
            signedIn($refused);
            expect($this->get('/admin/reports')->status())->not->toBe(200);
            Livewire::test(StaffReports::class)->assertForbidden();
        }

        $this->flushSession();
        actAs($this->w['a']['owner']);
        expect($this->get('/admin/reports')->status())->not->toBe(200);
    });

    it('ends the page when the permission is taken away mid-session', function () {
        $staff = limitedStaff([StaffReports::PERMISSION], [$this->a]);
        signedIn($staff);
        $page = Livewire::test(StaffReports::class);
        $staff->forceFill(['deactivated_at' => now()])->save();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertForbidden();
    });
});

describe('spend, to the cent, across two contracts', function () {
    it('totals each contract’s own orders, employer against card', function () {
        $rows = app(StaffReportReader::class)->spend(signedIn(superAdmin()), null);
        $byContract = collect($rows)->groupBy('contract_id');

        expect($byContract->keys()->all())->toEqualCanonicalizing([$this->a->id, $this->b->id])
            ->and($byContract[$this->a->id]->sum('employer_cents'))->toBe(3300)
            ->and($byContract[$this->a->id]->sum('card_cents'))->toBe(1100)
            ->and($byContract[$this->a->id]->sum('orders'))->toBe(3)
            ->and($byContract[$this->b->id]->sum('employer_cents'))->toBe(1100)
            ->and($byContract[$this->b->id]->sum('card_cents'))->toBe(0)
            ->and($byContract[$this->b->id]->sum('orders'))->toBe(1);
    });

    it('nets card spend against refunds that are done or repaid another way, and counts nothing else', function () {
        refundOn($this->a, $this->w['a']['mixed']->order_id, 400, RefundStatus::Done);
        refundOn($this->b, $this->w['b']['order']->order_id, 999, RefundStatus::Pending);
        $rows = collect(app(StaffReportReader::class)->spend(signedIn(superAdmin()), null))->groupBy('contract_id');

        expect($rows[$this->a->id]->sum('card_cents'))->toBe(700)->and($rows[$this->a->id]->sum('refunded_cents'))->toBe(400)
            ->and($rows[$this->b->id]->sum('refunded_cents'))->toBe(0);
    });

    it('reads every contract’s refunds even when a contract is set for the request (the scope is lifted, not borrowed)', function () {
        refundOn($this->a, $this->w['a']['mixed']->order_id, 300, RefundStatus::Done);
        $other = $this->w['b']['order'];
        DB::table('order_details')->where('order_id', $other->order_id)->update(['card_total_cents' => 500]); // test set-up: a card part to refund
        refundOn($this->b, $other->order_id, 200, RefundStatus::Done);

        app(ContractContext::class)->set($this->a);
        $rows = collect(app(StaffReportReader::class)->spend(signedIn(superAdmin()), null))->groupBy('contract_id');

        expect($rows[$this->a->id]->sum('refunded_cents'))->toBe(300)->and($rows[$this->b->id]->sum('refunded_cents'))->toBe(200)
            ->and($rows[$this->b->id]->sum('card_cents'))->toBe(300);
    });

    it('never counts more refunded than was paid by card', function () {
        refundOn($this->a, $this->w['a']['mixed']->order_id, 400, RefundStatus::Done);
        DB::table('order_details')->where('order_id', $this->w['a']['mixed']->order_id)->update(['card_total_cents' => 300]); // test set-up: less paid than refunded
        $rows = collect(app(StaffReportReader::class)->spend(signedIn(superAdmin()), $this->a->id));

        expect($rows->sum('card_cents'))->toBe(0)->and($rows->sum('refunded_cents'))->toBe(300);
    });

    it('counts a failed refund as refunded only once it is repaid another way', function () {
        refundOn($this->a, $this->w['a']['mixed']->order_id, 400, RefundStatus::Failed);
        $reader = app(StaffReportReader::class);
        signedIn(superAdmin());
        expect(collect($reader->spend(null, $this->a->id))->sum('refunded_cents'))->toBe(0);

        DB::table('refund_requests')->update(['alternative_refund_recorded_at' => now(), 'alternative_refund_reference' => 'bank-1']);
        expect(collect($reader->spend(null, $this->a->id))->sum('refunded_cents'))->toBe(400);
    });

    it('groups by the Sydney month, across the daylight-saving changes', function () {
        $ids = [
            $this->w['a']['funded']->order_id => '2026-10-31 12:59:59', // 23:59:59 on 31 October (UTC+11)
            $this->w['a']['mixed']->order_id => '2026-10-31 13:00:00',  // midnight, 1 November
            $this->w['a']['west']->order_id => '2026-04-30 13:59:59',   // 23:59:59 on 30 April (UTC+10, after daylight saving ended)
            $this->w['b']['order']->order_id => '2026-04-30 14:00:00',  // midnight, 1 May
        ];

        foreach ($ids as $orderId => $at) {
            DB::table('order_details')->where('order_id', $orderId)->update(['created_at' => $at]);
        }

        $rows = collect(app(StaffReportReader::class)->spend(signedIn(superAdmin()), null));

        expect($rows->pluck('month')->unique()->values()->all())->toBe(['2026-04', '2026-05', '2026-10', '2026-11'])
            ->and($rows->firstWhere('month', '2026-04')['orders'])->toBe(1)
            ->and($rows->firstWhere('month', '2026-05')['contract_id'])->toBe($this->b->id)
            ->and($rows->firstWhere('month', '2026-10')['employer_cents'])->toBe(2200)
            ->and($rows->firstWhere('month', '2026-11')['card_cents'])->toBe(1100);

        $october = app(StaffReportReader::class)->spend(null, null, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
        expect(collect($october)->sum('orders'))->toBe(1);
    });

    it('leaves out orders that are not going ahead', function () {
        forceState($this->w['a']['west']->order_id, 'rejected');
        forceState($this->w['b']['order']->order_id, 'awaiting_payment');
        $rows = collect(app(StaffReportReader::class)->spend(signedIn(superAdmin()), null));

        expect($rows->sum('orders'))->toBe(2)->and($rows->sum('employer_cents'))->toBe(2200);
    });
});

describe('limited staff and two clients', function () {
    it('shows a staff member limited to A only A’s spend, and nothing for a contract id they ask for in B', function () {
        $staff = signedIn(limitedStaff([StaffReports::PERMISSION], [$this->a]));
        $reader = app(StaffReportReader::class);

        expect(collect($reader->spend($staff, null))->pluck('contract_id')->unique()->all())->toBe([$this->a->id])
            ->and($reader->spend($staff, $this->b->id))->toBe([])
            ->and($reader->allowanceUse($staff, $this->b->id))->toBe([])
            ->and($reader->refunds($staff, $this->b->id)->count())->toBe(0);

        $page = Livewire::test(StaffReports::class)->assertSee($this->a->name)->assertSee('$33.00')->assertDontSee($this->b->name);
        $page->set('data.contract', $this->b->id)->assertDontSee($this->b->name)->assertSee('No orders in this period');

        $options = $page->instance()->getSchema('form')->getFlatComponents();
        expect(json_encode(collect($options)->map(fn ($c) => method_exists($c, 'getOptions') ? $c->getOptions() : [])->all()))->not->toContain($this->b->name);
    });

    it('shows a limited person with no contracts nothing at all', function () {
        $staff = signedIn(limitedStaff([StaffReports::PERMISSION]));
        $reader = app(StaffReportReader::class);

        expect($reader->spend($staff, null))->toBe([])->and($reader->allowanceUse($staff, null))->toBe([])
            ->and($reader->people($staff, null)->count())->toBe(0);
    });

    it('shows a super admin and an all-contracts person both contracts', function () {
        foreach ([superAdmin(), staffWith([StaffReports::PERMISSION], ['contracts_limited' => false])] as $staff) {
            $this->flushSession();
            signedIn($staff);
            Livewire::test(StaffReports::class)->assertSee($this->a->name)->assertSee($this->b->name);
        }
    });

    it('follows access taken away: the contract drops out of the report at once', function () {
        $staff = limitedStaff([StaffReports::PERMISSION], [$this->a]);
        signedIn($staff);
        $page = Livewire::test(StaffReports::class)->assertSee($this->a->name);
        DB::table('staff_contract_access')->where('staff_id', $staff->id)->delete();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertDontSee($this->a->name);
    });
});

describe('allowance use', function () {
    it('totals people, units left, reserved and used per contract and group, inside each contract', function () {
        signedIn(superAdmin());
        $rows = collect(app(StaffReportReader::class)->allowanceUse(null, null))->keyBy('contract_id');

        expect($rows[$this->a->id])->toMatchArray(['group' => 'Tops', 'people' => 4, 'available' => 5, 'reserved' => 3, 'used' => 0])
            ->and($rows[$this->b->id])->toMatchArray(['people' => 4, 'available' => 7, 'reserved' => 1]);
        expect(app(ContractContext::class)->has())->toBeFalse();
    });

    it('shows a limited person only their contract’s figures on the page', function () {
        signedIn(limitedStaff([StaffReports::PERMISSION], [$this->a]));

        Livewire::test(StaffReports::class)->set('data.report', 'allowances')->assertSee('Tops')->assertSee($this->a->name)->assertDontSee($this->b->name);
    });
});

describe('refunds and people', function () {
    it('lists refunds from the contracts the person may see, with no Stripe ids', function () {
        $mine = refundOn($this->a, $this->w['a']['mixed']->order_id, 400, RefundStatus::Failed, ['stripe_refund_id' => 're_SECRET1234567', 'failure_reason' => 'Stripe refused pi_SECRET1234567 for cus_SECRET1234567']);
        $theirs = refundOn($this->b, $this->w['b']['order']->order_id, 100, RefundStatus::Done);
        signedIn(limitedStaff([StaffReports::PERMISSION], [$this->a]));

        $page = Livewire::test(StaffReports::class)->set('data.report', 'refunds');
        $page->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs])
            ->assertSee('[hidden]')->assertDontSee('pi_SECRET1234567')->assertDontSee('cus_SECRET1234567')->assertDontSee('re_SECRET1234567');
    });

    it('lists people only to someone who may also see the people directory, and only from their contracts', function () {
        signedIn(limitedStaff([StaffReports::PERMISSION, 'ViewAny:Membership'], [$this->a]));
        $page = Livewire::test(StaffReports::class)->set('data.report', 'people');

        $page->assertCanSeeTableRecords([$this->w['a']['eastUser'], $this->w['a']['owner']])->assertCanNotSeeTableRecords([$this->w['b']['eastUser']])
            ->assertDontSee($this->w['b']['eastUser']->user->email);
        expect($page->instance()->report())->toBe('people');

        $this->flushSession();
        signedIn(limitedStaff([StaffReports::PERMISSION], [$this->a]));
        $without = Livewire::test(StaffReports::class)->set('data.report', 'people');
        expect($without->instance()->report())->toBe('spend');
        $without->assertDontSee($this->w['a']['eastUser']->user->email);
    });

    it('has no last-sign-in column', function () {
        expect(implode(' ', ReportLines::heads('people')))->not->toContain('sign-in');
    });
});

describe('who may export (both directions)', function () {
    it('lets a holder of both permissions download, and refuses every other role', function () {
        $holder = signedIn(limitedStaff([StaffReports::PERMISSION, 'Export:Reports'], [$this->a]));
        expect(app(ReportsExport::class)->download($holder, 'spend', null, null, null)->headers->get('content-type'))->toContain('text/csv');

        $noMfa = staffMember(mfa: false, roles: [roleWith([StaffReports::PERMISSION, 'Export:Reports'])->name]);
        foreach ([staffWith([StaffReports::PERMISSION]), staffWith(['Export:Reports']), staffWith(['ViewAny:Audit', 'ViewAny:OrderDetail']), $noMfa] as $refused) {
            signedIn($refused);
            expect(fn () => app(ReportsExport::class)->download($refused, 'spend', null, null, null))->toThrow(AuthorizationException::class);
        }

        expect(auditEvents('report_exported'))->toHaveCount(1);
    });

    it('needs the people-directory permission to export the people report', function () {
        $without = signedIn(staffWith([StaffReports::PERMISSION, 'Export:Reports']));
        expect(fn () => app(ReportsExport::class)->download($without, 'people', null, null, null))->toThrow(AuthorizationException::class);

        $with = signedIn(staffWith([StaffReports::PERMISSION, 'Export:Reports', 'ViewAny:Membership']));
        expect(reportBody(app(ReportsExport::class)->download($with, 'people', null, null, null)))->toContain($this->w['a']['eastUser']->user->email);
    });

    it('hides the button from people without the permission, and refuses a crafted call', function () {
        signedIn(limitedStaff([StaffReports::PERMISSION], [$this->a]));

        Livewire::test(StaffReports::class)->assertActionHidden('export');
        assertHeaderActionRefused(StaffReports::class, 'export');
        expect(auditEvents('report_exported'))->toBe([]);
    });

    it('downloads from the page for a holder, and writes the audit row', function () {
        signedIn(limitedStaff([StaffReports::PERMISSION, 'Export:Reports'], [$this->a]));

        Livewire::test(StaffReports::class)->assertActionVisible('export')->callAction('export')->assertFileDownloaded();
        $row = auditEvents('report_exported');

        expect($row)->toHaveCount(1)->and(json_decode($row[0]->new_values, true))->toMatchArray(['report' => 'spend', 'contract_id' => null]);
    });

    it('ignores a report name it does not know', function () {
        $holder = signedIn(staffWith([StaffReports::PERMISSION, 'Export:Reports']));

        expect(fn () => app(ReportsExport::class)->download($holder, 'everything', null, null, null))->toThrow(ReportRefused::class);
    });
});

describe('what is exported', function () {
    it('holds only the contracts the person may see, whatever contract they ask for', function () {
        $holder = signedIn(limitedStaff([StaffReports::PERMISSION, 'Export:Reports', 'ViewAny:Membership'], [$this->a]));

        foreach (['spend', 'allowances', 'people'] as $report) {
            RateLimiter::clear('reports-export:'.$holder->getKey());
            $csv = reportBody(app(ReportsExport::class)->download($holder, $report, null, null, null));
            $asked = reportBody(app(ReportsExport::class)->download($holder, $report, $this->b->id, null, null));
            expect($csv)->toContain($this->a->name)->not->toContain($this->b->name)
                ->and($asked)->not->toContain($this->b->name)->not->toContain($this->a->name);
        }

        expect(reportBody(app(ReportsExport::class)->download($holder, 'people', null, null, null)))->not->toContain($this->w['b']['eastUser']->user->email);
    });

    it('writes spend as dollars with the contract and month', function () {
        $admin = signedIn(superAdmin());
        $csv = reportBody(app(ReportsExport::class)->download($admin, 'spend', $this->a->id, null, null));
        $month = now('Australia/Sydney')->format('Y-m');

        $lines = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim($csv)));

        expect($lines)->toBe([
            ['Contract', 'Month', 'Branch', 'Orders', 'Company account', 'Allowance', 'Employee card', 'Refunded', 'Total'],
            [$this->a->name, $month, 'East', '2', '0.00', '22.00', '11.00', '0.00', '33.00'],
            [$this->a->name, $month, 'West', '1', '0.00', '11.00', '0.00', '0.00', '11.00'],
        ]);
    });

    it('stops a spreadsheet running a cell as a formula', function () {
        DB::table('accounts')->where('contract_id', $this->a->id)->where('name', 'West')->update(['name' => '=HYPERLINK("http://evil.test")']);
        $csv = reportBody(app(ReportsExport::class)->download(signedIn(superAdmin()), 'spend', $this->a->id, null, null));

        expect($csv)->toContain("'=HYPERLINK")->not->toContain(',=HYPERLINK');
    });

    it('never writes a Stripe id into the refunds file', function () {
        refundOn($this->a, $this->w['a']['mixed']->order_id, 400, RefundStatus::Failed, ['stripe_refund_id' => 're_SECRET1234567', 'failure_reason' => 'Declined pi_SECRET1234567']);
        $csv = reportBody(app(ReportsExport::class)->download(signedIn(superAdmin()), 'refunds', null, null, null));

        expect($csv)->toContain('Failed')->toContain('4.00')->not->toContain('pi_SECRET')->not->toContain('re_SECRET');
    });
});

describe('limits', function () {
    it('refuses more than the cap instead of cutting the file short, and writes no audit row', function () {
        $admin = signedIn(superAdmin());
        $small = new ReportsExport(app(StaffReportReader::class), cap: 1);

        expect(fn () => $small->download($admin, 'spend', null, null, null))->toThrow(ReportRefused::class, 'at most 1')
            ->and(auditEvents('report_exported'))->toBe([]);
    });

    it('allows five downloads a minute and refuses the sixth, counting a refused one too', function () {
        $admin = signedIn(superAdmin());
        RateLimiter::clear('reports-export:'.$admin->getKey());

        foreach (range(1, 5) as $i) {
            app(ReportsExport::class)->download($admin, 'spend', null, null, null);
        }

        expect(fn () => app(ReportsExport::class)->download($admin, 'spend', null, null, null))->toThrow(ReportRefused::class, 'several times')
            ->and(auditEvents('report_exported'))->toHaveCount(5);
    });

    it('writes the audit row before the first byte is sent', function () {
        $response = app(ReportsExport::class)->download(signedIn(superAdmin()), 'spend', null, null, null);

        expect(auditEvents('report_exported'))->toHaveCount(1);
        reportBody($response);
    });
});
