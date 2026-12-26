<?php
include 'common.php';
head('Rent a plot');
$nr = $_POST['nr'];
$member = $_POST['member'];
$since = $_POST['since'];
$extras = is_array($_POST['extras']) ? join(',', $_POST['extras']) : $_POST['extras'];
$p = mysqli_fetch_array(q("SELECT * FROM plots WHERE nr = '$nr'"));
if (!$p) {
    echo "<p>No such plot</p>";
} else {
    q("UPDATE plots SET member = '$member', since = '$since', extras = '$extras' WHERE nr = '$nr'");
    echo "<p>Plot $nr saved</p>";
}
foot();
