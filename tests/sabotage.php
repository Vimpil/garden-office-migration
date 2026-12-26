<?php

declare(strict_types=1);

/*
 * Tests that never fail prove nothing. This script removes one safeguard at a time in a temporary
 * copy of the project and checks that the tests of the migration notice each of them.
 *
 * "php tests/sabotage.php 2/3" does the second third, so that several databases can share the work.
 */

$changes = [
    'the switch does not wait for changes under way' => ['new/Migration.php', 'INTO side FROM migration LOCK IN SHARE MODE', 'INTO side FROM migration'],
    'a forgotten old page loses its change silently' => ['new/Migration.php', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The old columns are read only since the switch';", 'SET @ignored = 1;'],
    'extras are compared like words, not like bytes' => ['new/Migration.php', 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL', 'CHARACTER SET utf8mb4 NOT NULL'],
    'a date may end with a line break' => ['new/Migration.php', " AND \$value NOT REGEXP '[^0-9.]'", ''],
    'triggers of the old side do not take turns' => ['new/Migration.php', "'{turn} DELETE", "'DELETE"],
    'an unrelated change erases an unreadable date' => ['new/Migration.php', 'IF NOT NEW.joined_on <=> OLD.joined_on THEN', 'IF TRUE THEN'],
    'expand says too early that it is finished' => ['new/Migration.php', "VALUES ('expanding', 'old')", "VALUES ('expanded', 'old')"],
    'expand cannot meet its own leftovers' => ['new/Migration.php', '$this->db->exec("DROP TRIGGER IF EXISTS $name");' . "\n            \$this->db->exec(\"CREATE", '$this->db->exec("CREATE'],
    'contract does not remember that it has begun' => ['new/Migration.php', "\$this->proceed('switched', 'contracting', 'new');", ''],
    'unreadable dates are not kept' => ['new/Migration.php', "\$this->db->exec(\"REPLACE INTO unreadable_dates SELECT 'plots'", "strlen(\"REPLACE INTO unreadable_dates SELECT 'plots'"],
    'the switch does not look for differences' => ['new/Migration.php', "\$this->requireNoDifferences();\n            \$this->proceed('backfilled'", "\$this->proceed('backfilled'"],
    'two steps may run at the same time' => ['new/Migration.php', "->fetchColumn() !== 1) {\n            throw new \\LogicException('Another", "->fetchColumn() === -1) {\n            throw new \\LogicException('Another"],
    'the new code always writes the old side' => ['new/Office.php', "->fetchColumn() === 'new'", "->fetchColumn() === 'never'"],
];

[$part, $parts] = array_map(intval(...), explode('/', $argv[1] ?? '1/1'));
$names = array_keys($changes);
$changes = array_filter($changes, static fn (string $name): bool => array_search($name, $names, true) % $parts === $part - 1, ARRAY_FILTER_USE_KEY);
$root = dirname(__DIR__);
$copy = sys_get_temp_dir() . '/garden-sabotage-' . bin2hex(random_bytes(6));
mkdir($copy);
passthru(sprintf('cd %s && cp -R phpunit.xml.dist new old public schema tests vendor %s', escapeshellarg($root), escapeshellarg($copy)), $status);
if ($status !== 0) {
    exit(1);
}

$run = static function () use ($copy): ?string {
    exec('cd ' . escapeshellarg($copy) . ' && timeout 90 ' . escapeshellarg(PHP_BINARY) . ' vendor/bin/phpunit --order-by=defects,duration --stop-on-defect --filter MigrationTest 2>&1', $output, $status);
    preg_match('/^1\) \S+::(\w+)/m', implode("\n", $output), $by);

    return $status === 0 ? null : $by[1] ?? 'time limit';
};

$missed = 0;
try {
    if (($by = $run()) !== null) {
        echo "The unchanged tests fail ($by). Fix that first.\n";
        exit(1);
    }
    foreach ($changes as $name => [$file, $from, $to]) {
        $original = (string) file_get_contents("$copy/$file");
        if (substr_count($original, $from) !== 1) {
            echo "OUTDATED  $name: the code to change was not found once in $file\n";
            ++$missed;
            continue;
        }
        file_put_contents("$copy/$file", str_replace($from, $to, $original));
        $by = $run();
        file_put_contents("$copy/$file", $original);
        $missed += $by === null ? 1 : 0;
        echo $by === null ? "NOT NOTICED  $name\n" : "noticed  $name\n         by $by\n";
    }
} finally {
    exec('rm -rf ' . escapeshellarg($copy));
}
echo $missed === 0 ? 'All ' . count($changes) . " were noticed.\n" : "$missed problems.\n";
exit($missed === 0 ? 0 : 1);
