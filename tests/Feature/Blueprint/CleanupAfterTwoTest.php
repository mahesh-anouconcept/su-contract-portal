<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Blocks\AllowanceBlock;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\ContractEngine\Blocks\OptionHints;
use App\ContractEngine\Components\RetiredCustomFields;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractSnapshot;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Invoicing\Billables;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    config(['ops.add_required_groups_on_open' => true]);
    $this->contract = Contract::factory()->create(['name' => 'Delta Dental', 'status' => ContractStatus::Draft]);
    $this->other = Contract::factory()->create(['name' => 'Echo Energy', 'status' => ContractStatus::Draft]);
    $this->admin = staffWith(['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract', 'ViewAny:Audit']);
    $this->in = fn (Closure $do) => app(ContractContext::class)->run($this->contract, $do);
});

function details(Contract $contract, string $step)
{
    return Livewire::withQueryParams(['step' => $step])->test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

function partBlocks(Contract $contract, string $part): array
{
    return app(ContractContext::class)->run($contract, fn () => ContractPart::query()->where('part', $part)->first()?->blocks ?? []);
}

describe('explanations are (i) tooltips', function () {
    it('puts a section explanation and a field explanation in tooltips, and keeps no text under the title', function () {
        ($this->in)(fn () => completeContract($this->admin));
        signedIn($this->admin);

        $html = $this->get(ContractBlueprint::urlFor($this->contract->slug).'?tab=details&step=client_details')->assertOk()->getContent();

        expect($html)->toContain('x-tooltip')->and($html)->not->toContain('fi-section-description');
        $this->get(ContractBlueprint::urlFor($this->contract->slug).'?tab=details&step=client_details')->assertDontSeeHtml('>The company’s trading name, as its people know it.<');
    });
});

describe('each choice has its own (i)', function () {
    it('shows what each “Who signs in and orders?” answer does in a tooltip, escaped, with no text under it', function () {
        ($this->in)(fn () => completeContract($this->admin, ['people_accounts' => [...builderBlocks()['people_accounts'], ['type' => 'structure_limits', 'data' => limitsBlock()]]]));
        signedIn($this->admin);

        $html = $this->get(ContractBlueprint::urlFor($this->contract->slug).'?tab=details&step=structure_limits')->assertOk()->getContent();

        expect($html)->toContain('aria-label="Staff get no sign-in. Managers order for them, and staff can’t pay by card."')
            ->and($html)->toContain('Only managers, for their staff')->and($html)->toContain('x-tooltip')->and($html)->toContain('tabindex="0"')
            ->and($html)->not->toContain('fi-fo-radio-label-description');
        expect((string) OptionHints::label('A <b>label</b>', 'A "tip" <script>'))->not->toContain('<b>')->not->toContain('<script>');
    });
});

describe('invoice Send to', function () {
    it('keeps no name or email for Main contact, and asks for both for Someone else', function () {
        $block = app(BlockRegistry::class)->forPart(ContractPartName::Invoices)['invoice_schedule'];
        $base = ['billing_cycle_days' => 30, 'payment_terms_days' => 14];

        expect($block->validate([...$base, 'recipient_mode' => 'main_contact', 'recipient_name' => 'X', 'recipient_email' => 'x@example.com']))->toMatchArray(['recipient_mode' => 'main_contact', 'recipient_name' => null, 'recipient_email' => null])
            ->and($block->validate([...$base, 'recipient_mode' => 'someone_else', 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com']))->toMatchArray(['recipient_mode' => 'someone_else', 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com'])
            ->and($block->validate([...$base, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com']))->not->toHaveKey('recipient_mode');
        expect(fn () => $block->validate([...$base, 'recipient_mode' => 'someone_else']))->toThrow(ValidationException::class)
            ->and(fn () => $block->validate([...$base, 'recipient_mode' => 'nobody']))->toThrow(ValidationException::class)
            ->and(fn () => $block->validate([...$base, 'recipient_name' => 'Accounts']))->toThrow(ValidationException::class);
    });

    it('maps stored values onto the choice without losing anything, and sending resolves the same address', function () {
        $client = ['client_name' => 'Delta Dental Pty Ltd', 'contact_name' => 'Dee Lee', 'contact_email' => 'Dee@Delta.example'];
        $legacy = fn (string $name, string $email): array => ['billing_cycle_days' => 30, 'recipient_name' => $name, 'recipient_email' => $email, 'payment_terms_days' => 14];

        expect(InvoiceScheduleBlock::modeOf($legacy('Dee Lee', 'dee@delta.example'), $client))->toBe('main_contact')
            ->and(InvoiceScheduleBlock::modeOf($legacy('Accounts', 'ap@delta.example'), $client))->toBe('someone_else')
            ->and(InvoiceScheduleBlock::modeOf($legacy('Accounts', 'dee@delta.example'), $client))->toBe('someone_else')
            ->and(InvoiceScheduleBlock::recipient($legacy('Accounts', 'ap@delta.example'), $client))->toBe(['mode' => 'someone_else', 'name' => 'Accounts', 'email' => 'ap@delta.example']);

        $snapshot = fn (array $schedule): array => ['parts' => ['basic_info' => [['type' => 'client_details', 'data' => $client]], 'invoices' => [['type' => 'invoice_schedule', 'data' => $schedule]]]];

        expect(Billables::termsIn($snapshot(['recipient_mode' => 'main_contact', 'recipient_name' => null, 'recipient_email' => null, 'payment_terms_days' => 21])))->toBe(['name' => 'Dee Lee', 'email' => 'Dee@Delta.example', 'days' => 21])
            ->and(Billables::termsIn($snapshot($legacy('Accounts', 'ap@delta.example'))))->toBe(['name' => 'Accounts', 'email' => 'ap@delta.example', 'days' => 14]);
    });

    it('stops go live while the main contact has no email, and shows the two choices on Details', function () {
        ($this->in)(fn () => completeContract($this->admin, [
            'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Delta Dental Pty Ltd']], ['type' => 'contract_dates', 'data' => ['ends_on' => null]]],
            'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 30, 'recipient_mode' => 'main_contact', 'payment_terms_days' => 14]]],
        ]));
        signedIn($this->admin);

        expect(($this->in)(fn () => app(ContractPublisher::class)->missing()['invoices'] ?? []))->toContain(InvoiceScheduleBlock::NO_CONTACT_EMAIL);
        details($this->contract, 'invoice_schedule')->assertSet('data.invoice_schedule.recipient_mode', 'main_contact')->assertSee('Main contact')->assertSee('Someone else')
            ->set('data.invoice_schedule.recipient_mode', 'someone_else')->set('data.invoice_schedule.recipient_name', 'Accounts')->set('data.invoice_schedule.recipient_email', 'ap@delta.example')
            ->call('saveDetails', 'invoice_schedule')->assertNotified('Invoices saved');

        expect(partBlocks($this->contract, 'invoices')[0]['data'])->toMatchArray(['recipient_mode' => 'someone_else', 'recipient_email' => 'ap@delta.example'])
            ->and(($this->in)(fn () => app(ContractPublisher::class)->missing()['invoices'] ?? []))->toBe([]);
    });

    it('shows an older schedule as the choice its values already make', function () {
        ($this->in)(function () {
            completeContract($this->admin, ['basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Delta Dental Pty Ltd', 'contact_name' => 'Dee Lee', 'contact_email' => 'dee@delta.example']], ['type' => 'contract_dates', 'data' => ['ends_on' => null]]]]);
            // A schedule stored before the choice existed: no mode.
            $part = ContractPart::query()->where('part', 'invoices')->first();
            $blocks = $part->blocks;
            $blocks[0]['data'] = ['billing_cycle_days' => 30, 'recipient_name' => 'Dee Lee', 'recipient_email' => 'dee@delta.example', 'payment_terms_days' => 14];
            $part->forceFill(['blocks' => $blocks])->save();
        });
        signedIn($this->admin);

        details($this->contract, 'invoice_schedule')->assertSet('data.invoice_schedule.recipient_mode', 'main_contact');
    });
});

describe('questions asked only when they mean something', function () {
    it('asks who approves past the allowance only with an allowance, and defaults to Southern Uniforms without one', function () {
        ($this->in)(fn () => completeContract($this->admin, ['ordering' => [
            ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
            ['type' => 'approval', 'data' => ['mode' => 'su', 'expiry_days' => 14]],
        ]], withLimit: false));
        signedIn($this->admin);

        expect(($this->in)(fn () => AllowanceBlock::contractHasAllowance()))->toBeFalse();
        details($this->contract, 'approval')->set('data.approval.mode', 'over_allocation_only')->assertDontSee('Who approves an order over the limit?')
            ->call('saveDetails', 'approval')->assertNotified('Approval saved');
        expect(collect(partBlocks($this->contract, 'ordering'))->firstWhere('type', 'approval')['data'])->toMatchArray(['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su']);

        // Opening the Approval step above stored the required cards (People and places among them, with its settings), so this rewrite keeps them.
        ($this->in)(fn () => completeContract($this->admin, [
            'people_accounts' => [
                ['type' => 'staff_details', 'data' => ['departments' => ['Kitchen'], 'job_titles' => [], 'employment_types' => []]],
                ['type' => 'branches', 'data' => ['label' => 'Branch']],
                ['type' => 'structure_limits', 'data' => ['levels' => 5, 'level_names' => [], 'clients_add_branches' => true, 'max_branches' => null, 'max_users' => null, 'max_users_per_branch' => null]],
            ],
            'ordering' => [
                ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
                ['type' => 'approval', 'data' => ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14]],
                ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'cover_days' => 60]],
            ],
        ], withLimit: false));

        // A saved Allowance block is not an allowance: the limit is. Without rules the question is still not asked.
        expect(($this->in)(fn () => AllowanceBlock::contractHasAllowance()))->toBeFalse();
        ($this->in)(fn () => allowanceGroup('Tops', [], [['kind' => 'replacement', 'quantity' => 2]]));
        expect(($this->in)(fn () => AllowanceBlock::contractHasAllowance()))->toBeTrue();
        details($this->contract, 'approval')->assertSee('Who approves an order over the limit?');
    });

    it('asks who approves past the limit when there is a limit but no period, because an allowance may never reset', function () {
        ($this->in)(fn () => completeContract($this->admin, ['ordering' => [
            ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
            ['type' => 'approval', 'data' => ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14]],
        ]], withLimit: false));
        ($this->in)(fn () => allowanceGroup('Tops', [], [['kind' => 'replacement', 'quantity' => 2]]));
        signedIn($this->admin);

        expect(($this->in)(fn () => AllowanceBlock::contractHasAllowance()))->toBeTrue();
        details($this->contract, 'approval')->assertSee('Who approves an order over the limit?');
    });

    it('keeps the server rule: a block saved with no approver for over-allowance orders is still refused', function () {
        $block = app(BlockRegistry::class)->forPart(ContractPartName::Ordering)['approval'];

        expect(fn () => $block->validate(['mode' => 'over_allocation_only', 'expiry_days' => 14]))->toThrow(ValidationException::class);
    });

    it('asks for the first delivery place only when two or more are ticked, and uses the one place otherwise', function () {
        ($this->in)(fn () => completeContract($this->admin));
        signedIn($this->admin);

        details($this->contract, 'delivery')->set('data.delivery.destinations', ['branch'])->assertDontSee('Which is offered first at checkout?')
            ->set('data.delivery.default_destination', null)->call('saveDetails', 'delivery')->assertNotified('Delivery saved');
        expect(partBlocks($this->contract, 'delivery')[0]['data'])->toMatchArray(['destinations' => ['branch'], 'default_destination' => 'branch']);

        details($this->contract, 'delivery')->set('data.delivery.destinations', ['branch', 'person'])->assertSee('Which is offered first at checkout?');
    });
});

describe('contract start', function () {
    it('shows when orders open, read-only, next to the last day of ordering', function () {
        ($this->in)(fn () => completeContract($this->admin));
        signedIn($this->admin);

        details($this->contract, 'contract_dates')->assertSee('Chosen when you press Go live')->assertSee('Last day of ordering');
    });
});

describe('the retired custom fields block', function () {
    function oldFields(Contract $contract, $admin, array $fields, string $part = 'ordering', array $blocks = []): void
    {
        app(ContractContext::class)->run($contract, function () use ($admin, $fields, $part, $blocks) {
            completeContract($admin);
            $existing = ContractPart::query()->where('part', $part)->first()->blocks;
            saveBuilderPart($part, [...$existing, ...$blocks, ['type' => 'custom_fields', 'data' => ['fields' => $fields]]], $admin);
        });
    }

    $fields = [
        ['label' => 'PO number', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['order_form', 'invoice'], 'required' => true],
        ['label' => 'Cost centre', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'choices' => ['A', 'B']],
    ];

    it('moves its fields into a field group, keeping keys, and checkout reads the same fields', function () use ($fields) {
        oldFields($this->contract, $this->admin, $fields);
        $before = ContractSnapshot::customFields(['parts' => ['ordering' => partBlocks($this->contract, 'ordering')]]);
        $audits = DB::table('audits')->where('contract_id', $this->contract->id)->count();

        expect(($this->in)(fn () => app(RetiredCustomFields::class)->pending()))->toBeTrue();
        $moved = ($this->in)(fn () => asStaff($this->admin, fn () => app(RetiredCustomFields::class)->move($this->admin)));

        $ordering = partBlocks($this->contract, 'ordering');
        $after = ContractSnapshot::customFields(['parts' => ['ordering' => $ordering]]);

        expect($moved)->toBe(2)->and(collect($ordering)->pluck('type')->all())->not->toContain('custom_fields')
            ->and(array_column($after, 'key'))->toBe(array_column($before, 'key'))
            ->and(array_column($after, 'label'))->toBe(['PO number', 'Cost centre'])
            ->and(array_column($after, 'choices'))->toBe([[], ['A', 'B']])
            ->and(array_column($after, 'required'))->toBe([true, false])
            ->and(DB::table('audits')->where('contract_id', $this->contract->id)->count())->toBeGreaterThan($audits)
            ->and(DB::table('audits')->where('contract_id', $this->contract->id)->where('user_id', $this->admin->getKey())->exists())->toBeTrue();

        // A second run changes nothing.
        $audits = DB::table('audits')->where('contract_id', $this->contract->id)->count();
        expect(($this->in)(fn () => app(RetiredCustomFields::class)->pending()))->toBeFalse()
            ->and(($this->in)(fn () => asStaff($this->admin, fn () => app(RetiredCustomFields::class)->move($this->admin))))->toBe(0)
            ->and(DB::table('audits')->where('contract_id', $this->contract->id)->count())->toBe($audits);
    });

    it('moves them when staff open the contract, leaves a viewer and another contract alone, and a published version keeps working', function () use ($fields) {
        oldFields($this->other, $this->admin, $fields);
        $version = ($this->in)(fn () => publishContractVersion(contractParts(['branch'], $fields), by: $this->admin));
        $published = ContractSnapshot::customFields($version->snapshot);

        signedIn(staffWith(['ViewAny:Contract']));
        Livewire::test(ContractBlueprint::class, ['contract' => $this->contract->slug]);
        expect(collect(partBlocks($this->contract, 'ordering'))->pluck('type')->all())->toContain('custom_fields');

        signedIn($this->admin);
        Livewire::test(ContractBlueprint::class, ['contract' => $this->contract->slug]);

        expect(collect(partBlocks($this->contract, 'ordering'))->pluck('type')->all())->not->toContain('custom_fields')
            ->and(collect(partBlocks($this->other, 'ordering'))->pluck('type')->all())->toContain('custom_fields')
            ->and(ContractSnapshot::customFields($version->fresh()->snapshot))->toEqual($published)
            ->and(array_column($published, 'label'))->toBe(['PO number', 'Cost centre']);

        // The next version is made from the draft: it holds the same fields under the same keys.
        $draft = ContractSnapshot::customFields(['parts' => ['ordering' => partBlocks($this->contract, 'ordering')]]);
        expect(array_column($draft, 'key'))->toBe(array_column($published, 'key'));
    });

    it('stays readable by the registry, so older versions and drafts keep working', function () {
        expect(collect(app(BlockRegistry::class)->forPart(ContractPartName::Ordering))->has('custom_fields'))->toBeTrue();
    });
});
