<?php

use App\Filament\Staff\Pages\OrdersDesk;
use App\Orders\OrderRefused;
use App\Orders\OrdersExport;
use App\Orders\StaffOrderReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * Task 11A: the CSV export. It leaks personal data if it is wrong, so it is limited to the person's
 * contracts, capped, audited before it streams, rate limited, and safe to open in a spreadsheet.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    usePanel('lunar');
});

function exportBody(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

describe('who may export (both directions)', function () {
    it('lets a holder of Export:OrderDetail download, and refuses every other role', function () {
        $holder = signedIn(limitedStaff(['Export:OrderDetail'], [$this->a]));

        expect(app(OrdersExport::class)->download($holder, null, null, '')->headers->get('content-type'))->toContain('text/csv');

        $noMfa = staffMember(mfa: false, roles: [roleWith(['Export:OrderDetail'])->name]);
        foreach ([staffWith([OrdersDesk::PERMISSION, 'Refund:Order', 'Approve:Order']), $noMfa] as $refused) {
            signedIn($refused);
            expect(fn () => app(OrdersExport::class)->download($refused, null, null, ''))->toThrow(AuthorizationException::class);
        }

        expect(DB::table('audits')->where('event', 'orders_exported')->count())->toBe(1);
    });

    it('hides the button from people without the permission, and refuses a crafted call', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION], [$this->a]));

        Livewire\Livewire::test(OrdersDesk::class)->assertActionHidden('export');
        assertHeaderActionRefused(OrdersDesk::class, 'export');
        expect(DB::table('audits')->where('event', 'orders_exported')->count())->toBe(0);
    });

    it('downloads from the desk for a holder', function () {
        signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Export:OrderDetail'], [$this->a]));

        Livewire\Livewire::test(OrdersDesk::class)->assertActionVisible('export')->callAction('export')->assertFileDownloaded();
        expect(DB::table('audits')->where('event', 'orders_exported')->count())->toBe(1);
    });
});

describe('what is exported', function () {
    it('holds only the contracts the person may see, never another contract’s people or orders', function () {
        $holder = signedIn(limitedStaff(['Export:OrderDetail'], [$this->a]));
        $csv = exportBody(app(OrdersExport::class)->download($holder, null, null, ''));

        expect($csv)->toContain($this->a->name)->toContain($this->w['a']['eastUser']->user->name)
            ->not->toContain($this->b->name)->not->toContain($this->w['b']['eastUser']->user->name);

        // Asking for contract B's orders by filter changes nothing: the limit comes first.
        $asked = exportBody(app(OrdersExport::class)->download($holder, $this->b->id, null, ''));
        expect($asked)->not->toContain($this->b->name)->not->toContain($this->w['b']['eastUser']->user->name)
            ->and(exportBody(app(OrdersExport::class)->download($holder, null, null, $this->w['b']['eastUser']->user->email)))->not->toContain($this->b->name);
    });

    it('holds everything for a super admin, and follows the desk’s filters and search', function () {
        $admin = signedIn(superAdmin());
        $all = exportBody(app(OrdersExport::class)->download($admin, null, null, ''));
        $one = exportBody(app(OrdersExport::class)->download($admin, $this->b->id, 'awaiting_approval', ''));
        $none = exportBody(app(OrdersExport::class)->download($admin, null, 'shipped', ''));
        $searched = exportBody(app(OrdersExport::class)->download($admin, null, null, $this->w['a']['eastUser']->user->name));

        expect($all)->toContain($this->a->name)->toContain($this->b->name)
            ->and($one)->toContain($this->b->name)->not->toContain($this->a->name)
            ->and(trim($none))->toBe('Contract,Order,Person,Status,"Employer pays","Card pays","Delivered (portal time)","Billable from"')
            ->and($searched)->toContain($this->a->name)->not->toContain($this->b->name);
    });

    it('writes the money as dollars and the order number', function () {
        $admin = signedIn(superAdmin());
        $csv = exportBody(app(OrdersExport::class)->download($admin, $this->a->id, null, ''));

        expect($csv)->toContain((string) $this->w['orderA'])->toContain('22.00')->toContain('11.00')->toContain('Waiting for approval');
    });

    it('stops a spreadsheet running a cell as a formula', function () {
        foreach (['=SUM(A1)', '+1', '-1', '@x', "\tx", "\rx"] as $cell) {
            expect(OrdersExport::safe($cell))->toBe("'".$cell);
        }

        expect(OrdersExport::safe('Normal'))->toBe('Normal')->and(OrdersExport::safe(''))->toBe('');

        DB::table('users')->where('id', $this->w['a']['eastUser']->user_id)->update(['name' => '=HYPERLINK("http://evil.test")']);
        $csv = exportBody(app(OrdersExport::class)->download(signedIn(superAdmin()), $this->a->id, null, ''));
        expect($csv)->toContain("'=HYPERLINK")->not->toContain(',=HYPERLINK');
    });
});

describe('limits', function () {
    it('refuses more than the cap instead of cutting the list, and writes no audit row', function () {
        $admin = signedIn(superAdmin());
        $small = new OrdersExport(app(StaffOrderReader::class), cap: 1);

        expect(fn () => $small->download($admin, null, null, ''))->toThrow(OrderRefused::class, 'at most 1')
            ->and(DB::table('audits')->where('event', 'orders_exported')->count())->toBe(0)
            ->and(exportBody($small->download($admin, $this->a->id, null, '')))->toContain($this->a->name);
    });

    it('allows a few downloads a minute for one person, then refuses', function () {
        $admin = signedIn(superAdmin());
        RateLimiter::clear('orders-export:'.$admin->id);

        foreach (range(1, OrdersExport::PER_MINUTE) as $time) {
            app(OrdersExport::class)->download($admin, null, null, '');
        }

        expect(fn () => app(OrdersExport::class)->download($admin, null, null, ''))->toThrow(OrderRefused::class, 'Wait a moment')
            ->and(DB::table('audits')->where('event', 'orders_exported')->count())->toBe(OrdersExport::PER_MINUTE);
    });

    it('counts refused (over-cap) attempts towards the limit too', function () {
        $admin = signedIn(superAdmin());
        RateLimiter::clear('orders-export:'.$admin->id);
        $small = new OrdersExport(app(StaffOrderReader::class), cap: 1);

        foreach (range(1, OrdersExport::PER_MINUTE) as $time) {
            expect(fn () => $small->download($admin, null, null, ''))->toThrow(OrderRefused::class, 'at most 1');
        }

        expect(fn () => app(OrdersExport::class)->download($admin, $this->a->id, null, ''))->toThrow(OrderRefused::class, 'Wait a moment');
    });

    it('writes the audit row before the first byte, with who, the filters and the row count', function () {
        $admin = signedIn(superAdmin());
        $response = app(OrdersExport::class)->download($admin, $this->a->id, 'awaiting_approval', 'Zq-no-such-person');

        $row = DB::table('audits')->where('event', 'orders_exported')->first(); // before the response is sent
        expect($row->user_id)->toBe($admin->id)->and(json_decode($row->new_values, true))->toBe(['rows' => 0, 'contract_id' => $this->a->id, 'state' => 'awaiting_approval', 'tab' => 'all', 'search' => 'Zq-no-such-person']) // a search no faker name can match
            ->and($response)->not->toBeNull();
    });
});
