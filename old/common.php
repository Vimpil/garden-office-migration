<?php
// Garden office, (c) 2009
error_reporting(0);
$db = mysqli_init();
mysqli_report(MYSQLI_REPORT_OFF);
mysqli_real_connect($db, getenv('DB_HOST'), getenv('DB_USER'), getenv('DB_PASSWORD'), getenv('DB_NAME'), (int) getenv('DB_PORT'));
mysqli_query($db, "SET NAMES utf8mb4");
mysqli_query($db, "SET sql_mode = ''");

$RATE = 0.35;       // per m2
$RATE_BIG = 0.28;   // per m2 above 300
$EXTRAS = array('water' => 18.5, 'shed' => 12, 'power' => 24.9);

function head($title) {
    echo "<html><head><title>$title</title></head><body><h1>$title</h1>\n";
}

function foot() {
    echo "</body></html>\n";
}

function q($sql) {
    global $db;
    $r = mysqli_query($db, $sql);
    if (!$r) {
        die("<p>Database error</p></body></html>");
    }
    return $r;
}
