<?php
include 'common.php';
$year = $_GET['year'] ? $_GET['year'] : date('Y');
$m = mysqli_fetch_array(q("SELECT * FROM members WHERE id = '" . $_GET['member'] . "'"));
head("Bill $year");
echo "<p>$m[name]</p>\n<table>\n";
$sum = 0;
$r = q("SELECT * FROM plots WHERE member = '" . $_GET['member'] . "' ORDER BY nr");
if (mysqli_num_rows($r) == 0) {
    echo "</table><p>No plots</p>";
    foot();
    exit;
}
while ($p = mysqli_fetch_array($r)) {
    if ($p['area'] > 300) $price = 300 * $RATE + ($p['area'] - 300) * $RATE_BIG;
    else $price = $p['area'] * $RATE;
    echo "<tr><td>Plot $p[nr]</td><td>" . number_format($price, 2) . "</td></tr>\n";
    $sum += $price;
    $list = explode(',', $p['extras']);
    foreach ($EXTRAS as $name => $x) {
        if (in_array($name, $list)) {
            echo "<tr><td>$name</td><td>" . number_format($x, 2) . "</td></tr>\n";
            $sum += $x;
        }
    }
}
// 10 % off after ten years
if ($year - substr($m['joined'], 6) >= 10) {
    echo "<tr><td>Long membership</td><td>-" . number_format($sum * 0.1, 2) . "</td></tr>\n";
    $sum = $sum * 0.9;
}
echo "<tr><td>Total</td><td>" . number_format($sum, 2) . "</td></tr>\n</table>\n";
foot();
