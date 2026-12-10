<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Override;

/** The privacy notice: what the portal keeps about a person, why, and who sees it. Open to every signed-in person. */
class PrivacyNotice extends Page
{
    protected static ?string $slug = 'privacy';

    protected static ?string $title = 'Privacy notice';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return app(ClientAccess::class)->current()?->isActive() === true;
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([View::make('filament.client.privacy')]);
    }
}
