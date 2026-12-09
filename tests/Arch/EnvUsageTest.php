<?php

// env() returns null once config is cached in production, so it is only read in config/.
it('reads env() only inside config files', function () {
    $root = dirname(__DIR__, 2);
    $found = [];

    foreach (['app', 'bootstrap', 'database', 'routes', 'resources/views'] as $dir) {
        if (! is_dir("$root/$dir")) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/bootstrap/cache/')) {
                continue;
            }
            if (preg_match('/(?<![\w>:$])env\s*\(/', file_get_contents($file->getPathname()))) {
                $found[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }

    expect($found)->toBe([]);
});
