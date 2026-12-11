<?php

/*
 * The other side of the lock race tests (tests/Feature/Audit/LockRaceTest.php): a second database
 * session, in its own process, so it really runs at the same time as the test. Plain PDO, no app
 * boot. It prints READY once it holds its first lock, then COMMIT <unix time> just before it commits.
 *
 * Usage: php lock_race_worker.php <mode> <contract id> <account id>
 *   audited-write  holds the audit chain head, then inserts an audited child row of the contract
 *                  (the order the app's audited writes take: head first, then the contract's foreign key check)
 *   contract-write holds the contract row for write, then soft deletes the account under it
 *
 * Connection settings come from the RACE_* environment variables.
 */

[, $mode, $contractId, $accountId] = $argv + [null, null, null, null];

$pdo = new PDO(
    sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('RACE_HOST'), getenv('RACE_PORT'), getenv('RACE_DATABASE')),
    getenv('RACE_USER'),
    getenv('RACE_PASSWORD') ?: null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

try {
    $pdo->exec("set lock_timeout = '20s'");
    $pdo->beginTransaction();

    if ($mode === 'audited-write') {
        $pdo->exec('select hash from audit_chain_head where id = 1 for no key update');
        fwrite(STDOUT, "READY\n"); // not echo: output buffering would hold it back until exit
        $pdo->prepare("insert into allowance_groups (contract_id, name, created_at, updated_at) values (?, 'Audited child', now(), now())")->execute([$contractId]);
    } elseif ($mode === 'contract-write') {
        $pdo->prepare('select id from contracts where id = ? for no key update')->execute([$contractId]);
        fwrite(STDOUT, "READY\n"); // not echo: output buffering would hold it back until exit
        $pdo->prepare('update accounts set deleted_at = now() where id = ?')->execute([$accountId]);
    } else {
        fwrite(STDERR, "Unknown mode\n");
        exit(2);
    }

    usleep(500_000); // long enough for the test to be waiting on this session
    fwrite(STDOUT, 'COMMIT '.number_format(microtime(true), 4, '.', '')."\n");
    $pdo->commit();
} catch (PDOException $e) {
    fwrite(STDOUT, 'ERROR '.$e->getCode()."\n");
    $pdo->inTransaction() && $pdo->rollBack();
    exit(1);
}
