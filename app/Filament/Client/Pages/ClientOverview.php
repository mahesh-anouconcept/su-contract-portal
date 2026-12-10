<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Reports\ClientFigures;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Override;

/**
 * The client's own overview. Every active member sees their own open orders and allowance; what else
 * shows depends on their role (see ClientFigures). Nobody sees a person outside the ones they may see.
 */
class ClientOverview extends Page
{
    protected static ?string $slug = 'overview';

    protected static ?string $title = 'Overview';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-home';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return (bool) app(ClientAccess::class)->current()?->isActive();
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([View::make('filament.reports.overview')->viewData(fn (): array => app(ClientFigures::class)->for(app(ClientAccess::class)->current()))]);
    }
}
