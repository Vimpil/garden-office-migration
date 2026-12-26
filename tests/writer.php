<?php

declare(strict_types=1);

/*
 * Keeps renting plots over HTTP until the stop file appears, then prints what it was told was saved last:
 * the promise that the migration must keep. Every writer has its own plots.
 */

use Garden\Tests\Site;

require __DIR__ . '/bootstrap.php';

[, $newPages, $firstPlot, $stopFile] = $_SERVER['argv'];
$site = new Site($newPages);
$extras = ['', 'water', 'water,shed', 'power', 'shed,water,power'];
$promised = [];
$writes = 0;
$end = microtime(true) + 60;
while (!file_exists($stopFile) && microtime(true) < $end) {
    $nr = (int) $firstPlot + mt_rand(0, 19);
    $form = ['nr' => (string) $nr, 'member' => (string) ($nr % 5 + 1), 'since' => sprintf('%02d.%02d.2026', mt_rand(1, 28), mt_rand(1, 12)), 'extras' => $extras[mt_rand(0, 4)]];
    $answer = $site->post('rent', $form);
    if ($answer->status !== 200 || !str_contains($answer->html, 'saved')) {
        fwrite(STDERR, "writer of plots from $firstPlot: {$answer->status} {$answer->text()}\n");
        exit(1);
    }
    $promised[$nr] = $form;
    ++$writes;
}
echo json_encode(['writes' => $writes, 'promised' => $promised], JSON_THROW_ON_ERROR);
