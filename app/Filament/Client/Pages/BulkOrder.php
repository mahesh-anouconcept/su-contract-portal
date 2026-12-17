<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Auth\Recipients;
use App\ContractEngine\CheckoutFields;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\StructureLimits;
use App\Enums\CheckoutFieldType;
use App\Filament\Outcome;
use App\Lunar\Cart\CartRefused;
use App\Lunar\Storefront;
use App\Models\Account;
use App\Models\Membership;
use App\Orders\BulkOrders;
use App\Orders\OrderRefused;
use App\Orders\OrderSummary;
use App\Orders\OrderViews;
use App\Orders\WhoMayOrder;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\View;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Override;

/**
 * Order for several people at once: one product list, a quantity of each item per person, and one
 * order per person (their own allowance, address and approval). Only for people holding "Order for
 * other people", and only for the people they may see (see down, never sideways). Also where a
 * sub-agent adds a recipient: someone they order for who never signs in. App\Orders\BulkOrders
 * does the work and decides everything; this page only collects what to order and for whom.
 */
class BulkOrder extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected static ?string $slug = 'bulk-order';

    protected static ?string $title = 'Order for several people';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 4;

    protected ?string $subheading = 'One order is placed for each person, so their allowance, address and approval stay their own.';

    /** One per page load: submitting the same page twice places each person's order once. */
    #[Locked]
    public string $batchKey = '';

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** @var list<array{wearer: string, ok: bool, order_id: int|null, message: string, needs_payment: bool}> */
    #[Locked]
    public array $results = [];

    public static function canAccess(): bool
    {
        $me = app(ClientAccess::class)->current();

        return $me !== null && $me->isActive() && app(ClientAccess::class)->can($me, ClientPermissions::ORDER_FOR_OTHERS);
    }

    public function mount(): void
    {
        $this->batchKey = (string) Str::uuid();
        $this->getSchema('form')->fill(['rows' => [['wearer_id' => null, 'items' => [['variant_id' => null, 'quantity' => 1]]]]]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Repeater::make('rows')->label('People')->addActionLabel('Add a person')->minItems(1)->maxItems(BulkOrders::MAX_WEARERS)
                ->schema([
                    Select::make('wearer_id')->label('Who is it for?')->required()->searchable()
                        ->options(fn (): array => $this->people())->distinct(),
                    Repeater::make('items')->label('Items')->addActionLabel('Add an item')->minItems(1)->maxItems(BulkOrders::MAX_ITEMS)
                        ->table([
                            Repeater\TableColumn::make('Item'),
                            Repeater\TableColumn::make('Quantity'),
                        ])
                        ->schema([
                            Select::make('variant_id')->label('Item')->required()->searchable()->options(fn (): array => $this->variants()),
                            TextInput::make('quantity')->label('Quantity')->required()->integer()->minValue(1)->maxValue(99)->default(1),
                        ]),
                ]),
            ...$this->fieldInputs(),
        ]);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('bulk-order')
                ->livewireSubmitHandler('place')
                ->footer([Actions::make([Action::make('place')->label('Place the orders')->submit('place')])]),
            View::make('filament.orders.bulk-results')->viewData(fn (): array => ['results' => $this->results]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addRecipient')
                ->label('Add a recipient')
                ->icon('heroicon-m-user-plus')
                ->color('gray')
                ->visible(fn (): bool => $this->recipientAccounts() !== [])
                ->modalDescription('For someone you order for who doesn’t sign in. They get their own allowance and orders.')
                ->schema([
                    TextInput::make('name')->label('Name')->required()->minLength(2)->maxLength(Recipients::MAX_NAME),
                    Select::make('account_id')->label('Where')->required()->options(fn (): array => $this->recipientAccounts()),
                ])
                ->action(fn (array $data) => Outcome::run(
                    fn () => app(Recipients::class)->add((string) $data['name'], (int) $data['account_id'], app(ClientAccess::class)->current() ?? throw new AuthorizationException),
                    'Recipient added',
                )),
        ];
    }

    public function place(): void
    {
        $data = $this->getSchema('form')->getState();
        $rows = array_values(array_map(fn (array $row): array => [
            'wearer_id' => (int) $row['wearer_id'],
            'items' => array_values(array_map(fn (array $item): array => ['variant_id' => (int) $item['variant_id'], 'quantity' => (int) $item['quantity']], $row['items'] ?? [])),
        ], $data['rows'] ?? []));

        try {
            $this->results = app(BulkOrders::class)->place($rows, (array) ($data['fields'] ?? []), $this->batchKey);
        } catch (ValidationException|OrderRefused|AuthorizationException $refused) {
            Notification::make()->danger()->title('Nothing was ordered')->body($refused instanceof ValidationException ? $refused->validator->errors()->first() : $refused->getMessage())->persistent()->send();

            return;
        } catch (CartRefused $refused) {
            Notification::make()->danger()->title('Nothing was ordered')->body($refused->getMessage())->persistent()->send();

            return;
        }

        $placed = count(array_filter($this->results, fn (array $result): bool => $result['ok']));
        $note = Notification::make()->title($placed === 1 ? '1 order placed' : "{$placed} orders placed");
        $placed === count($this->results) ? $note->success()->send() : $note->warning()->body('Some people were not ordered for. See the list below.')->persistent()->send();
    }

    /** @return array<int, string> the people this person may order for */
    private function people(): array
    {
        if (! app(WhoMayOrder::class)->kindsAllowedBy(app(ContractVersions::class)->live())['others']) {
            return [];
        }

        $ids = app(OrderViews::class)->visibleIds(app(ClientAccess::class)->current(), ClientPermissions::ORDER_FOR_OTHERS);

        return Membership::query()->with('user')->whereKey($ids)->get()
            ->mapWithKeys(fn (Membership $person): array => [$person->getKey() => (string) $person->user?->name])->sort()->all();
    }

    /** @return array<int, string> sub-agent accounts (and what is under them) this person may add recipients to; every account of theirs when only managers log in */
    private function recipientAccounts(): array
    {
        $me = app(ClientAccess::class)->current();

        if ($me === null || ! $me->isActive() || ! app(ClientAccess::class)->can($me, ClientPermissions::ORDER_FOR_OTHERS)
            || ! app(WhoMayOrder::class)->kindsAllowedBy(app(ContractVersions::class)->live())['others']) {
            return [];
        }

        $accounts = Account::query()->get(['id', 'name', 'parent_id', 'is_sub_agent'])->keyBy('id');
        $mine = app(ClientAccess::class)->subtreeOf($me);

        // With only managers signing in, staff have no sign-in anywhere, so any of this person's own accounts may hold them.
        if (app(StructureLimits::class)->managersOnly()) {
            return $accounts->filter(fn (Account $account): bool => in_array($account->id, $mine, true))->map(fn (Account $account): string => $account->name)->all();
        }

        return $accounts->filter(function (Account $account) use ($accounts, $mine): bool {
            for ($up = $account, $seen = []; $up !== null && ! in_array($up->id, $seen, true); $seen[] = $up->id, $up = $accounts->get($up->parent_id)) {
                if ($up->is_sub_agent) {
                    return in_array($account->id, $mine, true);
                }
            }

            return false;
        })->map(fn (Account $account): string => $account->name)->all();
    }

    /** @return array<int, string> every item the contract sells that can be added now, by variant */
    private function variants(): array
    {
        $shop = app(Storefront::class);
        $options = [];

        for ($page = 1; $page <= 20; $page++) {
            $cards = $shop->page('', null, $page, 'oldest');

            foreach ($cards->items() as $card) {
                $product = $shop->product($card['id']);

                foreach ($product['variants'] as $variant) {
                    if ($variant['can_add']) {
                        $options[$variant['id']] = $product['name'].($variant['option'] === '' ? '' : " ({$variant['option']})").' — '.OrderSummary::dollars($variant['cents']);
                    }
                }
            }

            if (! $cards->hasMorePages()) {
                break;
            }
        }

        return $options;
    }

    /** @return list<mixed> the contract's own checkout fields, asked once for every order */
    private function fieldInputs(): array
    {
        $version = app(ContractVersions::class)->live();
        $inputs = [];

        foreach ($version === null ? [] : CheckoutFields::forOrderer($version) as $field) {
            $name = "fields.{$field['key']}";
            $input = match (CheckoutFieldType::from($field['type'])) {
                CheckoutFieldType::Text => TextInput::make($name)->maxLength(CheckoutFields::MAX_LENGTH),
                CheckoutFieldType::Number => TextInput::make($name)->numeric(),
                CheckoutFieldType::Date => DatePicker::make($name)->format('Y-m-d'),
                CheckoutFieldType::Choice => Select::make($name)->options(array_combine($field['choices'], $field['choices'])),
                CheckoutFieldType::YesNo => Toggle::make($name),
            };
            $inputs[] = $input->label($field['label'])->required($field['required'] && $field['type'] !== CheckoutFieldType::YesNo->value);
        }

        return $inputs;
    }
}
