<?php

use App\Models\Contract;
use Filament\Facades\Filament;

/*
 * The content policy only trusts inline scripts that carry the request's nonce. Filament's own layout still
 * renders four inline scripts without one (the dark mode definition and its call, sidebar state, page data).
 * TASKS.md tracks this as the blocker for enforcing the policy. This test allows exactly those four, matched by
 * how each body begins, and fails on any other bare inline script, so the app's own views, Livewire and charts
 * can never add one unseen.
 */

/** How each known Filament script body begins, after trimming. A pattern, so the bodies' embedded data can vary. */
const FILAMENT_BARE_SCRIPTS = [
    '/^const loadDarkMode = \(\) => \{/',
    '/^loadDarkMode\(\)$/',
    "/^if \(! window\.Alpine\?\.store\('sidebar'\)\) \{/",
    '/^window\.filamentData = /',
];

it('adds no inline script on the contract hub without the nonce, except the four known Filament ones', function () {
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $contract = Contract::factory()->create(['name' => 'Alpha']);
    signedIn(staffWith(['ViewAny:Contract']));

    $response = $this->get('/admin/contracts/'.$contract->slug)->assertOk();
    preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy-Report-Only'), $nonce);
    preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $response->getContent(), $scripts, PREG_SET_ORDER);

    $bare = collect($scripts)
        ->filter(fn (array $s): bool => trim($s[2]) !== '' && ! str_contains($s[1], ' src=') && preg_match('/type=["\']application\/(ld\+)?json/i', $s[1]) !== 1)
        ->reject(fn (array $s): bool => str_contains($s[1], 'nonce="'.($nonce[1] ?? '').'"'));
    $isKnown = fn (array $s): bool => collect(FILAMENT_BARE_SCRIPTS)->contains(fn (string $start): bool => preg_match($start, trim($s[2])) === 1);

    $unknown = $bare->reject($isKnown)->map(fn (array $s): string => mb_substr(trim($s[2]), 0, 120))->values()->all();

    expect($nonce)->not->toBeEmpty()
        ->and($scripts)->not->toBeEmpty()
        ->and($unknown)->toBe([])
        ->and($bare->filter($isKnown)->count())->toBe(count(FILAMENT_BARE_SCRIPTS));
});
