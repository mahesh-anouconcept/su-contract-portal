<?php

use App\Models\Concerns\RefusesDeletion;
use App\Models\Contracts\ContractOwned;
use App\Models\Contracts\MoneyRecord;
use App\Restore\Recoverable;
use App\Restore\RecycleBin;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @return list<class-string> every class in app/ */
function appClasses(): array
{
    $classes = [];
    foreach (array_keys(projectPhpFiles(['app'])) as $path) {
        $class = 'App\\'.str_replace('/', '\\', substr($path, 4, -4));
        if (class_exists($class)) {
            $classes[] = $class;
        }
    }

    return $classes;
}

/**
 * Contract-owned models that are deliberately not in the recycle bin yet, and why. A model another
 * task adds must be Recoverable (and listed in RecycleBin::TYPES) or a MoneyRecord, or be named here.
 */
const NOT_IN_RECYCLE_BIN = [
    'App\Models\Audit' => 'Append-only history: never deleted.',
    'App\Lunar\Models\Cart' => 'Scratch data; Lunar already soft deletes it. Decided by the checkout task.',
    'App\Lunar\Models\CartLine' => 'Belongs to a cart: decided with the cart.',
    'App\Lunar\Models\Price' => 'Catalogue price, not a ledger row: changes are audited, and the pricing task decides on restore.',
    'App\Lunar\Models\CustomerGroup' => 'Contract plumbing created with the contract: never deleted on its own.',
    'App\Models\ContractVersion' => 'Published versions are frozen and never deleted (model and database refuse it).',
    'App\Models\ContractPart' => 'Builder blocks: versioned by contract versions; no delete path. The builder task decides on restore.',
    'App\Models\ContractCanvasLayout' => 'BP2a: card positions on the Blueprint canvas: one row per contract, edited, never deleted; not part of a contract version.',
    'App\Models\FieldGroupControl' => 'Field group controls: one row per contract and group, edited, never deleted; not part of a contract version.',
    'App\Models\ContractEmailSetting' => 'Contract email switches: one row per contract, edited, never deleted.',
    'App\Models\OrderDetail' => 'Order record: never deleted (model and database refuse it).',
    'App\Models\OrderApproval' => 'Order approval history: no delete path; part of the order record.',
    'App\Models\OrderStateChange' => 'Append-only order state log (model and database refuse updates and deletes).',
    'App\Models\OrderBatch' => 'R5: bulk-order batch record: written once with its orders, no delete path; the audit holds its history.',
    'App\Models\OrderComment' => 'R5: an author soft-deletes their own comment within 15 minutes; it is not restorable (a correction is a new comment) and the audit keeps its text.',
    'App\Models\ActingSession' => 'R7: record of a staff member acting for a person: written once, closed once, no delete path; the audit holds its history.',
    'App\Models\RefundRequest' => 'Money record: refunds are corrected by a new request, never deleted.',
    'App\Models\AllowanceEntry' => 'Append-only allowance ledger (model and database refuse updates and deletes).',
    'App\Models\AllowanceAccount' => 'Allowance balance holder tied to the ledger: no delete path.',
    'App\Models\AllowanceAdjustmentRequest' => 'Money request history: no delete path.',
    'App\Models\AllowanceGroup' => 'DECIDED (Fable, 11/12/2026): stays a hard delete. AllowanceRules refuses deletion once anyone has an account, so a deleted group never held money. The audit holds its history.',
    'App\Models\AllowanceGroupProduct' => 'DECIDED (Fable, 11/12/2026): no soft delete. A publish replaces the whole set, and restoring one row could clash with the unique index. The audit holds the history.',
    'App\Models\AllowanceRule' => 'DECIDED (Fable, 11/12/2026): no soft delete. A publish replaces the whole set, and restoring one row could clash with the unique index. The audit holds the history.',
    'App\Models\InvoiceLine' => 'Invoice line: changes or goes only while its invoice is a draft (model and database refuse it afterwards).',
    'App\Models\ShipStationDispatch' => 'Task 16A: record of an order sent to ShipStation: no delete path; the audit holds its history.',
    'App\Models\Shipment' => 'Task 16A: shipment history that drives billing: no delete path; the audit holds its history.',
    'App\Models\ShipmentLine' => 'Task 16A: units in a shipment (an order line\'s shipped count is their sum): no delete path.',
    'App\Lunar\Models\Order' => 'Order: never deleted (model refuses it).',
    'App\Lunar\Models\OrderLine' => 'Order line: never deleted (model refuses it).',
    'App\Lunar\Models\OrderAddress' => 'Order address snapshot: never deleted (model refuses it).',
    'App\Lunar\Models\Transaction' => 'Payment transaction: never deleted (model refuses it).',
];

it('forces every contract-owned model to be recoverable, a money record, or named as not yet handled', function () {
    $undecided = [];

    foreach (appClasses() as $class) {
        if (! is_subclass_of($class, ContractOwned::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        $handled = is_subclass_of($class, Recoverable::class) || is_subclass_of($class, MoneyRecord::class) || isset(NOT_IN_RECYCLE_BIN[$class]);

        if (! $handled) {
            $undecided[] = $class;
        }
    }

    expect($undecided)->toBe([]);
});

it('lists every recoverable model in the recycle bin, soft deleting and never a money record', function () {
    $recoverable = array_values(array_filter(appClasses(), fn (string $class): bool => is_subclass_of($class, Recoverable::class)));

    expect($recoverable)->toEqualCanonicalizing(RecycleBin::TYPES);

    foreach (RecycleBin::TYPES as $class) {
        expect(class_uses_recursive($class))->toContain(SoftDeletes::class)
            ->and(is_subclass_of($class, MoneyRecord::class))->toBeFalse();
    }
});

it('makes every money record refuse deletes and keeps it out of soft deletes', function () {
    $broken = array_values(array_filter(
        array_filter(appClasses(), fn (string $class): bool => is_subclass_of($class, MoneyRecord::class)),
        fn (string $class): bool => ! in_array(RefusesDeletion::class, class_uses_recursive($class), true)
            || in_array(SoftDeletes::class, class_uses_recursive($class), true),
    ));

    expect($broken)->toBe([]);
});

it('bans permanent deletes in app/', function () {
    // The catalogue builder only guards the one call a model's own delete may make. PersonalData is
    // the one owner-approved permanent delete (Task 11C): a leaver's saved addresses, after 90 days.
    $found = array_keys(array_filter(
        projectPhpFiles(['app']),
        fn (string $code, string $path): bool => ! in_array($path, ['app/Lunar/Models/CatalogueBuilder.php', 'app/People/PersonalData.php'], true) && preg_match('/forceDelete\w*\s*\(/', $code) === 1,
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($found)->toBe([]);
});
