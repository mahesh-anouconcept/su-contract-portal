<?php

/*
 * Lead-reviewed raw SQL: Audit trail. Format:
 * 'relative/path.php' => [
 *     ['the exact trimmed line of code', 'why raw SQL is needed here'],
 * ],
 * A line that appears twice needs two entries. A path belongs in one file only.
 */
return [
    'app/Models/Concerns/AuditedWrites.php' => [
        ['return $this->getConnection()->transaction(function () use ($options): bool {', 'Connection used only to open a transaction around save and its audit row.'],
        ['return $this->getConnection()->transaction(function (): ?bool {', 'Connection used only to open a transaction around delete and its audit row.'],
        ['return $this->getConnection()->transaction(fn (): mixed => parent::incrementOrDecrement($column, $amount, $extra, $method));', 'Transaction around increment/decrement and its audit row.'],
        ['return $this->getConnection()->transaction(fn (): mixed => parent::incrementOrDecrementEach($columns, $extra, $method));', 'Transaction around incrementEach/decrementEach and its audit row.'],
    ],
    'app/Audit/RowLock.php' => [
        ['return $this->getConnection()->getDriverName() === \'pgsql\'', 'Reads the driver name only, to choose FOR NO KEY UPDATE on PostgreSQL. No SQL is built from input.'],
    ],
    'app/Audit/AuditChain.php' => [
        ['$connection = $audit->getConnection();', 'Needed to check the transaction level and lock the chain head on the audit connection.'],
        ['$connection = (new Audit)->getConnection();', 'Audit connection for the verification snapshot.'],
        ['$connection->statement(\'set transaction isolation level repeatable read, read only\');', 'Static statement: verification reads rows and head from one consistent, read-only snapshot.'],
        ['$head = (new Audit)->getConnection()->table(\'audit_chain_head\')->where(\'id\', 1)->value(\'hash\');', 'Query builder read of the chain head on the audit connection. No raw SQL.'],
    ],
    'database/migrations/2026_12_09_080200_create_audits_table.php' => [
        ['DB::connection($connection)->table(\'audit_chain_head\')->insert([\'id\' => 1, \'hash\' => \'\']);', 'Query builder insert of the single chain head row. No raw SQL.'],
    ],
    'database/migrations/2026_12_09_080300_make_audits_append_only.php' => [
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in up(): append-only trigger function and triggers. No user input.'],
        ['DB::unprepared(<<<\'SQL\'', 'Static DDL in down(): removes the triggers and function. No user input.'],
        ['if (DB::scalar(\'select count(*) from pg_roles where rolname = ?\', [$role]) === 0) {', 'Checks the configured app role exists. Bound parameter.'],
        ['DB::unprepared(<<<SQL', 'Grants for the app role. Role name comes from config, quoted by the query grammar.'],
    ],
];
