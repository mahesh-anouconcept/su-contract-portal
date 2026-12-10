<?php

namespace App\Filament\Client\Pages;

use App\Emails\ContractEmails;
use App\Enums\EmailType;
use App\Support\ContractContext;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/** The main admin sees which emails the contract sends. Read only: Southern Uniforms staff change them. */
class EmailSettingsPage extends Page
{
    protected static ?string $slug = 'emails';

    protected static ?string $title = 'Emails';

    protected static ?string $navigationLabel = 'Emails';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.pages.client-email-settings';

    public static function canAccess(): bool
    {
        return app(ContractEmails::class)->mayView(Filament::auth()->user());
    }

    /** @return list<array{label: string, required: bool, enabled: bool}> */
    public function rows(): array
    {
        abort_unless(self::canAccess(), 403);

        $states = app(ContractEmails::class)->states(app(ContractContext::class)->contract());

        return array_map(fn (EmailType $type): array => [
            'label' => $type->label(),
            'required' => $type->required(),
            'enabled' => $states[$type->value],
        ], EmailType::contractTypes());
    }
}
