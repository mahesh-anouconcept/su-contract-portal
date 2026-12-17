<?php

namespace App\Filament\Client\Pages;

use App\Allowances\Allowances;
use App\Auth\ClientAccess;
use App\Models\AllowanceAccount;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Override;

/**
 * "My allowance": the signed-in person's own balance in each group, and when it resets. Every
 * active member sees their own, and nobody else's. The shop home page (13A) shows the same
 * figures.
 */
class MyAllowance extends Page
{
    protected static ?string $slug = 'my-allowance';

    protected static ?string $title = 'My allowance';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-gift';

    protected static ?int $navigationSort = 5;

    public static function canAccess(): bool
    {
        return (bool) app(ClientAccess::class)->current()?->isActive();
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([View::make('filament.allowances.balances')->viewData(['rows' => $this->rows()])]);
    }

    /** @return list<array{group: string, available: string, reserved: string, used: string, until: string}> amounts as a person reads them: items, or dollars for a money limit */
    private function rows(): array
    {
        $person = app(ClientAccess::class)->current();

        if ($person === null || ! $person->isActive()) {
            return [];
        }

        $accounts = AllowanceAccount::query()->with('group')->where('membership_id', $person->getKey())->orderBy('allowance_group_id')->get();
        $balances = app(Allowances::class)->balances($accounts->modelKeys());

        return $accounts->map(fn (AllowanceAccount $account): array => [
            'group' => $account->group->name,
            'available' => $account->group->show($balances[$account->getKey()]->available),
            'reserved' => $account->group->show($balances[$account->getKey()]->reserved),
            'used' => $account->group->show($balances[$account->getKey()]->used),
            'until' => $account->neverResets() ? 'No reset' : $account->period_end->format('j F Y'),
        ])->all();
    }
}
