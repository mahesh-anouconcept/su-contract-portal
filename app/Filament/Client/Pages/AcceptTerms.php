<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Exceptions\ActingRefused;
use App\Auth\TermsAcceptance;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Override;

/**
 * First sign-in: the person reads and accepts the terms of use and the privacy notice before they
 * use the portal. The acceptance (version and time) is saved on their user through the audited
 * model. It asks again whenever TermsAcceptance::VERSION changes.
 */
class AcceptTerms extends Page
{
    protected static ?string $slug = 'terms';

    protected static ?string $title = 'Terms of use and privacy';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return app(ClientAccess::class)->current()?->isActive() === true;
    }

    public function accept(): void
    {
        $user = Auth::guard(ClientAccess::GUARD)->user();

        if (! $user instanceof User) {
            abort(403);
        }

        try {
            app(TermsAcceptance::class)->accept($user);
        } catch (ActingRefused $refused) {
            Notification::make()->danger()->title('Not accepted')->body($refused->getMessage())->persistent()->send();

            return;
        }

        Notification::make()->success()->title('Thank you')->send();
        $this->redirect(Shop::getUrl());
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $user = Auth::guard(ClientAccess::GUARD)->user();

        return $schema->components([View::make('filament.client.terms')->viewData([
            'accepted' => $user instanceof User && app(TermsAcceptance::class)->hasAccepted($user),
            'privacyUrl' => PrivacyNotice::getUrl(),
            'version' => TermsAcceptance::VERSION,
        ])]);
    }
}
