<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Filament\Staff\QuickAddProduct;
use App\Lunar\Models\Product;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ContractProductGroups;
use Filament\Actions\Action;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The Products and prices step's own actions: browse the whole catalogue and tick several products at once, put them in the contract's
 * own groups, add a product without leaving the step, and (after go live) give the reason and proof every product or price change needs.
 * The host uses EditsContractDetails (`priceState()`, `ensureProductsBlock()`) and EditsContractBoard (`enterContract()`, `openContract()`).
 */
trait EditsContractProducts
{
    /** The catalogue search of the step. */
    public string $productSearch = '';

    /** @var list<int|string> the catalogue products ticked to be added */
    public array $ticked = [];

    /** The contract group the ticked products go into ('' for none). */
    public string|int|null $tickGroup = '';

    public string $newGroupName = '';

    /** After go live: why the product or price changes. */
    public string $proofReason = '';

    /** After go live: the proof (a PDF or an image), kept privately. */
    public mixed $proof = null;

    private function canBrowseCatalogue(): bool
    {
        return self::permits('ViewAny:ContractCatalogue') && self::permits('Update:ContractProduct') && $this->contract()->status !== ContractStatus::Archived;
    }

    /**
     * What the step's view draws.
     *
     * @return array<string, mixed>
     */
    protected function productsView(): array
    {
        $see = self::permits('ViewAny:ContractCatalogue');
        $open = $this->contract()->status !== ContractStatus::Archived;
        $canAdd = $see && $open && self::permits('Update:ContractProduct');
        $writes = app(ContractCatalogueWrites::class);
        $groupsFor = app(ContractProductGroups::class);
        $overview = $see ? $writes->overview($this->openContract()) : ['products' => [], 'variants' => [], 'prices' => []];
        $sold = array_flip($overview['products']);
        $choices = $canAdd ? $writes->productChoices(trim($this->productSearch)) : [];
        $names = $canAdd && $overview['products'] !== [] ? $writes->productChoices('', $overview['products']) : [];
        $assigned = $see ? $groupsFor->assignments($this->openContract()) : [];
        $count = count($overview['variants']);

        return [
            'see' => $see, 'count' => $count, 'capped' => $count === self::PRICE_ROWS, 'canAdd' => $canAdd, 'live' => $this->contract()->status === ContractStatus::Live,
            'canCreate' => self::permits('Create:Product') && $open,
            'canGroup' => $see && $open && self::permits(ContractProductGroups::PERMISSION),
            'groups' => $see ? $groupsFor->all($this->openContract()) : [],
            'catalogue' => array_map(fn (int $id, string $name): array => ['id' => $id, 'name' => $name, 'sold' => isset($sold[$id])], array_keys($choices), array_values($choices)),
            'sold' => array_map(fn (int $id): array => ['id' => $id, 'name' => $names[$id] ?? 'Product '.$id, 'group' => $assigned[$id] ?? null], $overview['products']),
        ];
    }

    /** "Quick add product" inside the step: the new product appears ticked in the catalogue list. */
    public function quickAddProductAction(): Action
    {
        return QuickAddProduct::make(function (Product $product): void {
            $this->ticked = array_values(array_unique([...$this->ticked, (string) $product->getKey()]));
            $this->productSearch = '';
        });
    }

    /** Adds every ticked product (all its variants) to the contract, into the chosen group. */
    public function addTicked(): void
    {
        abort_unless($this->canBrowseCatalogue(), 403);
        $this->enterContract();
        $ids = array_values(array_unique(array_map('intval', $this->ticked)));

        if ($ids === []) {
            return;
        }

        $group = $this->tickGroup === '' || $this->tickGroup === null ? null : (int) $this->tickGroup;
        $added = Outcome::run(function () use ($ids, $group): void {
            $reason = $this->productChangeReason('Added in the contract builder');
            $sold = app(ContractCatalogueWrites::class)->overview($this->openContract())['products'];
            app(ContractCatalogueWrites::class)->addProducts($this->openContract(), $ids, $reason);
            $this->ensureProductsBlock();
            $group === null || app(ContractProductGroups::class)->assign($this->openContract(), array_values(array_diff($ids, $sold)), $group, $reason);
        }, 'Products added');

        if ($added) {
            $this->ticked = [];
            $this->afterProductChange();
        }
    }

    public function addGroup(): void
    {
        abort_unless(self::permits(ContractProductGroups::PERMISSION), 403);
        $this->enterContract();
        $name = $this->newGroupName;

        Outcome::run(fn () => app(ContractProductGroups::class)->add($this->openContract(), $name), 'Group added') && $this->newGroupName = '';
    }

    public function renameGroup(int $group, string $name): void
    {
        abort_unless(self::permits(ContractProductGroups::PERMISSION), 403);
        $this->enterContract();
        Outcome::run(fn () => app(ContractProductGroups::class)->rename($this->openContract(), $group, $name), 'Group renamed');
    }

    public function moveGroup(int $group, int $by): void
    {
        abort_unless(self::permits(ContractProductGroups::PERMISSION), 403);
        $this->enterContract();
        Outcome::run(fn () => app(ContractProductGroups::class)->move($this->openContract(), $group, $by), 'Group moved');
    }

    public function removeGroup(int $group): void
    {
        abort_unless(self::permits(ContractProductGroups::PERMISSION), 403);
        $this->enterContract();
        Outcome::run(fn () => app(ContractProductGroups::class)->remove($this->openContract(), $group), 'Group removed');
    }

    /** Puts one of the contract's products in one of its groups ('' for none). */
    public function assignGroup(int $product, string $group): void
    {
        abort_unless(self::permits(ContractProductGroups::PERMISSION), 403);
        $this->enterContract();
        Outcome::run(fn () => app(ContractProductGroups::class)->assign($this->openContract(), [$product], $group === '' ? null : (int) $group), 'Group saved');
    }

    /**
     * The reason a product or price change is stored with. On a live contract it must come with a written reason and proof: the proof
     * is kept on the private disk, and its path goes into the reason, which the audit rows of the change carry.
     */
    protected function productChangeReason(string $default): string
    {
        if ($this->contract()->status !== ContractStatus::Live) {
            return $default;
        }

        $valid = Validator::make(['proofReason' => trim($this->proofReason), 'proof' => $this->proof], [
            'proofReason' => ['required', 'string', 'min:3', 'max:110'],
            'proof' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:5120'],
        ], ['proofReason.required' => 'After go live, write the reason for the change.', 'proof.required' => 'After go live, attach proof (a PDF or an image) for the change.']);

        if ($valid->fails()) {
            foreach ($valid->errors()->messages() as $key => $messages) {
                $this->addError($key, (string) $messages[0]);
            }

            throw ValidationException::withMessages(['proof' => (string) $valid->errors()->first()]);
        }

        abort_unless($this->proof instanceof TemporaryUploadedFile, 422);
        $path = $this->proof->store('contract-proofs/'.$this->contractId, 'local');
        $this->proofReason = '';
        $this->proof = null;

        return trim($valid->validated()['proofReason']).' [proof: '.$path.']';
    }

    private function afterProductChange(): void
    {
        $state = (array) $this->getSchema('form')?->getRawState();
        $state['prices'] = $this->priceState();
        $this->getSchema('form')?->fill($state);
    }
}
