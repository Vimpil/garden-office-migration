<?php

declare(strict_types=1);

/*
 * The only entry point. Each page is served by the old or the new code, and NEW_PAGES decides which.
 * Moving a page, or moving it back, is a change of configuration and not a release.
 */

use Garden\App;

$page = trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (!in_array($page, ['plots', 'bill', 'rent'], true)) {
    http_response_code(404);
    exit('Not found');
}

if (in_array($page, explode(',', getenv('NEW_PAGES') ?: ''), true)) {
    require __DIR__ . '/../vendor/autoload.php';
    App::fromEnvironment()->handle($page, $_SERVER['REQUEST_METHOD'], $_GET, $_POST)->send();
} else {
    chdir(__DIR__ . '/../old');
    require __DIR__ . "/../old/$page.php";
}
