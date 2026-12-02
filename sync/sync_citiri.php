<?php
/**
 * Readings sync: ebs.customer_daily_readings_<customerID> (PER-POD) -> VoltApp POST /v1/readings.
 * UN lot per (POD, an, luna), o serie per POD (tip=INTERVAL, registru 1.8.0).
 *
 * Sursa e customer_daily_readings (per-POD), alimentat de importul din FISIER si de importul din
 * API (dual-write). NU mai folosim actual_readings / curbe / coeficienti: fiecare POD are deja seria
 * lui reala masurata, deci PODurile din curbe agregate se trimit cu FORMA LOR REALA (nu split pe cota).
 *
 * Resumable via sync_state (entity='citiri'); semnatura = md5(valori) -> retrimite doar la schimbare.
 * batchId = ebs-real-<pod>-<an>-<luna> (acelasi ca inainte -> VoltApp suprascrie lotul la corectie).
 *
 * Daily log: sync/logs/citiri-YYYY-MM-DD.log
 * Usage: php8.2 sync_citiri.php [--years=2026] [--dry]
 */

require __DIR__ . '/lib.php';
job_begin('citiri');

$GLOBALS['LOGFILE'] = __DIR__ . '/logs/citiri-' . date('Y-m-d') . '.log';
$opts    = getopt('', ['years::', 'dry']);
$years   = isset($opts['years']) ? array_map('intval', explode(',', $opts['years'])) : [2026];
$dryOnly = isset($opts['dry']);
$yList   = implode(',', array_map('intval', $years));

ensure_state_table();
logline('=== sync citiri start (sursa: customer_daily_readings) | years=' . implode(',', $years) . ($dryOnly ? ' (DRY)' : '') . ' ===');

// tabele customer_daily_readings_<id> existente (evita fatal pe tabel lipsa)
$existing = [];
$res = db()->query("SELECT table_name FROM information_schema.tables
                     WHERE table_schema=SCHEMA() AND table_name LIKE 'customer_daily_readings_%'");
while ($r = $res->fetch_assoc()) $existing[$r['table_name']] = true;

// clienti ACTIVI cu date in anii ceruti (din indexul customer_daily_readings_all)
$tasks = [];                       // [ [cid, year, month], ... ]
$res = db()->query(
    "SELECT DISTINCT cdra.customer_id cid, cdra.year y, cdra.month mo
       FROM customer_daily_readings_all cdra
       JOIN customers c ON c.customer_id=cdra.customer_id AND c.customer_status='Activ'
      WHERE cdra.year IN ($yList)
      ORDER BY cdra.customer_id, cdra.year, cdra.month");
while ($r = $res->fetch_assoc()) $tasks[] = [(int)$r['cid'], (int)$r['y'], (int)$r['mo']];
logline('taskuri (client activ, an, luna): ' . count($tasks));

$state = state_load('citiri');
$totSent = 0; $totBatches = 0; $skipped = 0; $failed = 0; $podsSent = 0;

foreach ($tasks as [$cid, $year, $m]) {
    $tbl = "customer_daily_readings_$cid";
    if (!isset($existing[$tbl])) continue;

    $mm    = sprintf('%02d', $m);
    $start = sprintf('%04d-%02d-01 00:00:00', $year, $m);
    $end   = ($m === 12) ? sprintf('%04d-01-01 00:00:00', $year + 1)
                         : sprintf('%04d-%02d-01 00:00:00', $year, $m + 1);

    $rs = db()->query("SELECT pod, reading_datetime, reading_ea FROM $tbl
                       WHERE reading_datetime >= '$start' AND reading_datetime < '$end'
                       ORDER BY pod, reading_datetime");
    if (!$rs || $rs->num_rows === 0) continue;

    // grupeaza seria pe POD (customer_daily are deja unic (pod, reading_datetime))
    $byPod = [];                   // pod => [ [ts, mwh], ... ]
    while ($x = $rs->fetch_assoc()) $byPod[$x['pod']][] = [$x['reading_datetime'], (float)$x['reading_ea']];

    foreach ($byPod as $pod => $series) {
        // PHP converteste cheile de array pur-numerice in int -> aici $pod ar fi int pt PODurile 5940...
        // La json_encode ar iesi ca NUMAR, iar VoltApp pierde ultimele cifre (18 cifre nu incap in double JS)
        // => POD trimis obligatoriu ca STRING.
        $pod = (string)$pod;
        // dedup pe timestamp UTC: in zilele cu schimbare de ora (DST) ro_to_utc_z poate produce
        // acelasi timestamp pt 2 sloturi locale -> VoltApp respinge DUPLICATE_KEY. Pastram ultimul.
        $rowsByTs = [];
        foreach ($series as $c) {
            $kwh = max(0.0, $c[1]) * 1000.0;   // MWh -> kWh, consum >=0
            $ts  = ro_to_utc_z($c[0]);
            $rowsByTs[$ts] = ['pod' => $pod, 'timestamp' => $ts,
                              'valoare' => round($kwh, 3), 'tip' => 'INTERVAL', 'registru' => '1.8.0'];
        }
        $rows = array_values($rowsByTs);
        $batchId = "ebs-real-$pod-$year-$mm";
        $sig = md5(json_encode(array_map(fn($r) => [$r['timestamp'], $r['valoare']], $rows)));
        if (($state[$batchId] ?? null) === $sig) { $skipped++; continue; }
        if ($dryOnly) { logline("  DRY $batchId (" . count($rows) . ' rows)'); continue; }

        $resp = volt_readings($batchId, $rows, false);
        if (!$resp || !in_array($resp['_http'] ?? 0, [200, 202], true) || ($resp['rejected'] ?? 0) > 0) {
            $raw = $resp['_raw'] ?? json_encode($resp);
            if (is_string($raw) && strlen($raw) > 1500) $raw = substr($raw, 0, 1500) . '...';
            logline("  FAIL $batchId http=" . ($resp['_http'] ?? '?') . ' rejected=' . ($resp['rejected'] ?? '?')
                    . ' accepted=' . ($resp['accepted'] ?? '?') . ' nr_citiri=' . count($rows) . ' | raspuns=' . $raw);
            $failed++; continue;
        }
        state_save('citiri', $batchId, $sig, null, $batchId);
        $totSent += (int)($resp['accepted'] ?? 0); $totBatches++; $podsSent++;
        if ($totBatches % 100 === 0) logline("  ... $totBatches loturi, $totSent citiri");
    }
}
logline("result: loturi=$totBatches citiri=$totSent | PODuri=$podsSent | skip=$skipped fail=$failed");
logline('=== done ===');
