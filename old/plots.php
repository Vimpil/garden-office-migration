<?php
include 'common.php';
head('Plots');
$q = $_GET['q'];
$sql = "SELECT * FROM plots LEFT JOIN members ON members.id = plots.member";
if ($q != '') $sql .= " WHERE name LIKE '%$q%' OR extras LIKE '%$q%'";
$r = q($sql . " ORDER BY nr");
echo "<table>\n";
$n = 0;
$free = 0;
while ($p = mysqli_fetch_array($r)) {
    echo "<tr><td>$p[nr]</td><td>" . number_format($p['area'], 1) . " m2</td><td>";
    if ($p['member'] == 0) {
        echo "free";
        $free++;
    } else echo "$p[name] since $p[since]";
    echo "</td><td>$p[extras]</td></tr>\n";
    $n++;
}
echo "</table>\n<p>$n plots, $free free</p>\n";
foot();
