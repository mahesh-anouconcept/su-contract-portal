<?php

/*
 * Lead-reviewed raw SQL. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries.
 */
return [
    'app/Models/Concerns/AuditedWrites.php' => [
        ['return $this->getConnection()->transaction(function () use ($options): bool {', 'Connection used only to open a transaction around save and its audit row.'],
        ['return $this->getConnection()->transaction(function (): ?bool {', 'Connection used only to open a transaction around delete and its audit row.'],
        ['return $this->getConnection()->transaction(', 'Transaction around incrementOrDecrement.'],
        ['return $this->getConnection()->transaction(', 'Transaction around incrementOrDecrementEach.'],
    ],
    'app/Audit/AuditChain.php' => [
        ['$connection = $audit->getConnection();', 'Needed to check the transaction level and take the chain lock on the audit connection.'],
        ["\$connection->select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);", 'Transaction-scoped advisory lock: serialises audit appends so the hash chain cannot fork. Bound parameter, constant key.'],
    ],
    'database/migrations/2026_12_09_080300_make_audits_append_only.php' => [
        ["DB::unprepared(<<<'SQL'", 'Static DDL in up(): append-only trigger function and triggers. No user input.'],
        ["DB::unprepared(<<<'SQL'", 'Static DDL in down(): removes the triggers and function. No user input.'],
        ["if (DB::scalar('select count(*) from pg_roles where rolname = ?', [\$role]) === 0) {", 'Checks the configured app role exists. Bound parameter.'],
        ['DB::unprepared(<<<SQL', 'Grants for the app role. Role name comes from config, quoted by the query grammar.'],
    ],
];
