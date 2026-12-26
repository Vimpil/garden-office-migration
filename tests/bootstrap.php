<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

foreach (['DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_USER' => 'garden', 'DB_PASSWORD' => 'garden', 'DB_NAME' => 'garden_test'] as $name => $default) {
    if (getenv($name) === false) {
        putenv("$name=$default");
    }
}
