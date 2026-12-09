<?php

/**
 * One concurrent writer for FloorRaceTest: runs RACE_SQL on its own connection to the throwaway
 * race database (autocommit) and prints "ok" or "refused: <message>". No application code runs,
 * so only the database triggers decide.
 */
$pdo = new PDO((string) getenv('RACE_DSN'), (string) getenv('RACE_USER'), (string) getenv('RACE_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("set application_name = 'floor-race-writer'");

try {
    $pdo->exec((string) getenv('RACE_SQL'));
    echo 'ok';
} catch (PDOException $exception) {
    echo 'refused: '.$exception->getMessage();
}
