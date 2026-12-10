<?php

it('fails when debug mode is on', function () {
    config(['app.debug' => true, 'boost.enabled' => false]);

    $this->artisan('ops:check-production')
        ->expectsOutputToContain('APP_DEBUG is true')
        ->assertFailed();
});

it('fails when Boost is enabled', function () {
    config(['app.debug' => false, 'boost.enabled' => true]);

    $this->artisan('ops:check-production')
        ->expectsOutputToContain('BOOST_ENABLED is true')
        ->assertFailed();
});

it('flags dev packages when they are installed (always true under test)', function () {
    config(['app.debug' => false, 'boost.enabled' => false]);

    $this->artisan('ops:check-production')
        ->expectsOutputToContain('Dev package present')
        ->doesntExpectOutputToContain('APP_DEBUG')
        ->doesntExpectOutputToContain('BOOST_ENABLED')
        ->assertFailed();
});

it('is run by the release script before the site comes back up', function () {
    $script = file_get_contents(base_path('scripts/release.sh'));

    expect(strpos($script, 'ops:check-production'))->toBeLessThan(strpos($script, 'artisan up'));
});
