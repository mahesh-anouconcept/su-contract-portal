<?php

use App\Models\Contract;
use Filament\Facades\Filament;

/*
 * The content policy only trusts inline scripts that carry the request's nonce. Filament's own layout still
 * renders three inline scripts without one (dark mode, sidebar state, page data). TASKS.md tracks this as the
 * blocker for enforcing the policy. This test allows those three and fails on any other bare inline script,
 * so the app's own views, Livewire and charts can never add one unseen.
 */

const FILAMENT_BARE_SCRIPTS = ['loadDarkMode', "window.Alpine?.store('sidebar')", 'window.filamentData'];

it('adds no inline script on the contract hub without the nonce, except the three known Filament ones', function () {
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $contract = Contract::factory()->create(['name' => 'Alpha']);
    signedIn(staffWith(['ViewAny:Contract']));

    $response = $this->get('/admin/contracts/'.$contract->slug)->assertOk();
    preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy-Report-Only'), $nonce);
    preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $response->getContent(), $scripts, PREG_SET_ORDER);

    $unknown = collect($scripts)
        ->filter(fn (array $s): bool => trim($s[2]) !== '' && ! str_contains($s[1], ' src=') && ! str_contains($s[1], 'application/json'))
        ->reject(fn (array $s): bool => str_contains($s[1], 'nonce="'.($nonce[1] ?? '').'"'))
        ->reject(fn (array $s): bool => collect(FILAMENT_BARE_SCRIPTS)->contains(fn (string $known): bool => str_contains($s[2], $known)))
        ->map(fn (array $s): string => mb_substr(trim($s[2]), 0, 120))->values()->all();

    expect($nonce)->not->toBeEmpty()->and($unknown)->toBe([]);
});
