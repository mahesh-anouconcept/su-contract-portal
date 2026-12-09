<?php

// env() returns null once config is cached in production, so it is only read in config/.
it('reads env() only inside config files', function () {
    $found = array_keys(array_filter(
        projectPhpFiles(['app', 'bootstrap', 'database', 'routes', 'resources/views']),
        fn (string $code) => preg_match('/(?<![\w>:$])env\s*\(/', $code) === 1,
    ));

    expect($found)->toBe([]);
});
