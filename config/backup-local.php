<?php

/*
| The backup config with the destination limited to the local disk. `backup:clean` runs with
| --config=backup-local, because the R2 key is write-only: the server cannot list or delete there.
| R2 copies expire through an R2 lifecycle rule instead (see docs/operations.md).
*/
$config = require __DIR__.'/backup.php';
$config['backup']['destination']['disks'] = ['local'];

return $config;
