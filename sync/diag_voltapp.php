<?php
/**
 * Diagnostic VoltApp: trimite UN lot (POD, an, luna) cu dryRun=true si afiseaza raspunsul COMPLET.
 * Nu commit-eaza nimic (dryRun). Replica exact constructia din sync_citiri.php.
 * Usage:
 *   php8.2 diag_voltapp.php <POD> <AN> <LUNA>
 *   php8.2 diag_voltapp.php           (ruleaza un set implicit de loturi respinse)
 */
require __DIR__ . '/lib.php';

function diag_one($pod, $year, $m) {
    $mm = sprintf('%02d', $m);
    $batchId = "ebs-real-$pod-$year-$mm";

    // customer_id din api_cdr_status
    $cid = null;
    $rs = db()->query("SELECT customer_id FROM api_cdr_status WHERE pod='" . db()->real_escape_string($pod) . "' AND customer_id IS NOT NULL LIMIT 1");
    if ($rs && ($r = $rs->fetch_assoc())) $cid = (int)$r['customer_id'];
    if (!$cid) { echo "[$batchId] NU gasesc customer_id in api_cdr_status\n\n"; return; }

    $tbl   = "customer_daily_readings_$cid";
    $start = sprintf('%04d-%02d-01 00:00:00', $year, $m);
    $end   = ($m === 12) ? sprintf('%04d-01-01 00:00:00', $year + 1)
                         : sprintf('%04d-%02d-01 00:00:00', $year, $m + 1);

    $rs = db()->query("SELECT reading_datetime, reading_ea FROM $tbl
                       WHERE pod='" . db()->real_escape_string($pod) . "'
                         AND reading_datetime >= '$start' AND reading_datetime < '$end'
                       ORDER BY reading_datetime");
    if (!$rs || $rs->num_rows === 0) { echo "[$batchId] 0 randuri in $tbl\n\n"; return; }

    $rowsByTs = [];
    while ($x = $rs->fetch_assoc()) {
        $kwh = max(0.0, (float)$x['reading_ea']) * 1000.0;
        $ts  = ro_to_utc_z($x['reading_datetime']);
        $rowsByTs[$ts] = ['pod' => $pod, 'timestamp' => $ts,
                          'valoare' => round($kwh, 3), 'tip' => 'INTERVAL', 'registru' => '1.8.0'];
    }
    $rows = array_values($rowsByTs);

    echo "=== $batchId | cid=$cid | nr_citiri=" . count($rows) . " ===\n";
    echo "  primul: " . json_encode($rows[0]) . "\n";
    echo "  ultimul: " . json_encode($rows[count($rows)-1]) . "\n";

    $resp = volt_readings($batchId, $rows, true);   // dryRun=true -> NU commit
    echo "  RASPUNS VoltApp: " . json_encode($resp, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . "\n\n";
}

if ($argc >= 4) {
    diag_one($argv[1], (int)$argv[2], (int)$argv[3]);
} else {
    // set implicit: 2 loturi octombrie (luna curenta) + 1 vechi
    diag_one('594020600000826655', 2026, 10);
    diag_one('594020600000826044', 2026, 10);
    diag_one('RO002E210729165', 2026, 3);
}
