<?php
/**
 * Distributor load-profile -> ebs.actual_readings (measured curves).
 *
 * Pulls the PREVIOUS DAY 15-min curve for ALL meters allocated to us (paginated),
 * SUMS devloc per POD, converts kWh -> MWh (/1000), and upserts into
 * actual_readings_<month> — the same target as "Realizat -> Import Date Orare".
 * Read-only against the distributor; the only writes are into ebs.actual_readings.
 *
 * Mapping (validated against the 24-Sep test, matched to the source curves):
 *   reading_datetime = timeStamp local RO (direct, NO tz conversion; actual_readings stores local)
 *   actual_ea (MWh)  = SUM_devloc( wi_1_8_0 ) / 1000        (wi_1_8_0 = active import, kWh)
 *   curve_id/customer_id from POD (curve_type='masurata', curve_name = POD), supplier_id = 1
 *
 * Window: the API answers ONLY 10:15-23:00 EEST -> schedule cron inside it.
 * Safety: stops immediately on 401 (avoids the 15-min auth block).
 *
 * Idempotent: INSERT ... ON DUPLICATE KEY UPDATE actual_ea -> re-runs & corrections converge.
 *
 * Daily log: sync/logs/distributie-YYYY-MM-DD.log
 * Usage: php8.2 sync_distributie.php [--dry]
 */

require __DIR__ . '/lib.php';
job_begin('DEER');

$GLOBALS['LOGFILE'] = __DIR__ . '/logs/distributie-' . date('Y-m-d') . '.log';
$dryOnly = in_array('--dry', $argv, true);

// Scrierea in actual_readings (ecranul ExportRaportOrar) a fost OPRITA la cererea clientului:
// datele din API merg doar in customer_daily_readings (per-POD). actual_readings ramane alimentat
// exclusiv de importul din fisier. Pune true doar daca se doreste reactivarea dual-write-ului.
$WRITE_ACTUAL_READINGS = false;

logline('=== sync distributie start' . ($dryOnly ? ' (DRY)' : '') . ' ===');

// 0) health (no auth) — if the service itself is down, don't hammer auth
[$hc, $hb] = distrib_get('/health');
logline("health HTTP $hc " . trim((string)$hb));

// 1) POD -> curve_id + customer_id (measured curves only; curve_name = POD)
$map = [];
$r = db()->query("SELECT ac.curve_id, ac.curve_name AS pod, p.customer_id
                  FROM actual_curves ac
                  JOIN pods p ON p.pod_no = ac.curve_name
                  WHERE ac.curve_type='masurata'");
while ($x = $r->fetch_assoc())
    $map[$x['pod']] = ['curve_id' => (int)$x['curve_id'], 'customer_id' => (int)$x['customer_id']];
logline('curbe masurate (POD->curve): ' . count($map));

// 2) fetch previous-day load profile (paginated, 401-safe)
$lp = distrib_loadprofile();
if (!$lp['ok']) { logline('FETCH FAIL: ' . $lp['reason']); logline('=== aborted ==='); exit(1); }
$date   = $lp['date'];
$meters = $lp['meters'];
logline("loadprofile date=$date | contoare=" . count($meters));

// arhiva RAW ca dovada (raspunsul brut, cu NULL/0 exact) + curatare > 31 zile
$rawDir = __DIR__ . '/rawapi/deer';
@mkdir($rawDir, 0775, true);
@file_put_contents("$rawDir/deer-$date.json.gz",
    gzencode(json_encode(['date' => $date, 'meters' => $meters], JSON_UNESCAPED_UNICODE)));
foreach (glob("$rawDir/*.json.gz") as $f) if (@filemtime($f) < time() - 31 * 86400) @unlink($f);
logline("raw arhivat: $rawDir/deer-$date.json.gz");

// 3) aggregate: SUM wi_1_8_0 across devloc per (POD, timestamp) — TOATE PODurile din feed
$agg = [];                       // pod => [ 'Y-m-d H:i:s' => kWh_sum ]
$podsSeen = [];                  // POD cu curba 1:1 -> merg SI in actual_readings
$noCurve  = [];                  // POD fara curba 1:1 -> doar in customer_daily
foreach ($meters as $m) {
    $pod = $m['pod'] ?? '';
    if ($pod === '') continue;
    if (isset($map[$pod])) $podsSeen[$pod] = true; else $noCurve[$pod] = true;
    foreach (($m['readings'] ?? []) as $rd) {
        if (empty($rd['timeStamp'])) continue;
        // API-ul e aliniat DIRECT cu stocarea noastra (confirmat: valorile din mijlocul zilei se
        // potrivesc exact cu importul din fisier). NU se aplica shift. Nota: unele contoare mari
        // raporteaza 00:00 = 0.000 (primul interval lipsa in API) - problema de date, nu de aliniere.
        $ts = str_replace('T', ' ', substr($rd['timeStamp'], 0, 19));
        $agg[$pod][$ts] = ($agg[$pod][$ts] ?? 0.0) + (float)($rd['wi_1_8_0'] ?? 0);
    }
}
// feed durabil: TOATE PODurile vazute in feed, pt raportul Sincronizari
$allFeed = array_filter(array_map(fn($p) => preg_replace('/[^A-Za-z0-9]/', '', (string)$p),
    array_keys($agg)));
if ($allFeed) {
    $vals = implode(',', array_map(fn($p) => sprintf("('%s','deer','%s','%s')", $p, $date, $date), $allFeed));
    db()->query("INSERT INTO api_feed_pods (pod,source,first_seen,last_seen) VALUES $vals
                 ON DUPLICATE KEY UPDATE first_seen=LEAST(first_seen,VALUES(first_seen)), last_seen=GREATEST(last_seen,VALUES(last_seen))");
}
logline('POD cu curba 1:1 (actual_readings): ' . count($podsSeen) . ' | POD fara curba (doar customer_daily): ' . count($noCurve));
if ($noCurve) logline('  fara curba: ' . implode(',', array_slice(array_keys($noCurve), 0, 20)) . (count($noCurve) > 20 ? ' ...' : ''));

// 4) build rows grouped by month-partition (doar PODurile cu curba 1:1)
$SUP = 1;
$byMonth = [];                   // month(int) => ["(...)","(...)", ...]
$rowsTotal = 0;
foreach ($agg as $pod => $series) {
    if (!isset($map[$pod])) continue;            // fara curba -> nu in actual_readings
    $cv = $map[$pod];
    foreach ($series as $ts => $kwh) {
        $mwh   = sprintf('%.8f', max(0.0, $kwh) / 1000.0);   // kWh -> MWh, consum activ >= 0
        $month = (int)substr($ts, 5, 2);
        // NB: `year` e coloana generata (STORED) din reading_datetime -> NU o inseram.
        $byMonth[$month][] = sprintf("(%d,'%s',%d,%d,%s)", $SUP, $ts, $cv['customer_id'], $cv['curve_id'], $mwh);
        $rowsTotal++;
    }
}
logline("randuri de scris: $rowsTotal (in " . count($byMonth) . ' partitii lunare)');

if ($dryOnly) {
    foreach ($byMonth as $mo => $vals) logline("  DRY actual_readings_$mo: " . count($vals) . ' randuri');
    logline('=== dry done ==='); exit(0);
}

// 5) upsert into actual_readings_<month>, chunked — OPRIT (vezi $WRITE_ACTUAL_READINGS)
$written = 0;
if ($WRITE_ACTUAL_READINGS) {
    foreach ($byMonth as $mo => $vals) {
        $tbl = 'actual_readings_' . $mo;
        foreach (array_chunk($vals, 2000) as $chunk) {
            // garda: nu suprascrie o valoare reala cu 0 (API DEER omite uneori 00:00 -> 0)
            $sql = "INSERT INTO $tbl (supplier_id,reading_datetime,customer_id,curve_id,actual_ea) VALUES "
                 . implode(',', $chunk)
                 . ' ON DUPLICATE KEY UPDATE actual_ea=IF(VALUES(actual_ea)=0 AND actual_ea>0, actual_ea, VALUES(actual_ea))';
            if (!db()->query($sql)) { logline("  ERR $tbl: " . db()->error); continue; }
            $written += count($chunk);
        }
        logline("  $tbl: $written/" . $rowsTotal . ' scrise (cumulat)');
    }
} else {
    logline('actual_readings: OPRIT (datele API merg doar in customer_daily_readings)');
}
api_pod_reads_record('distributie', $date, array_keys($podsSeen));   // acoperire zilnica

// 6) DUAL-WRITE: customer_daily_readings pentru TOATE PODurile din feed (per-POD, independent de curbe).
//    UPSERT pur (fara DELETE pe zi) ca sa nu pierdem date existente (ex. din importul de fisier).
$cdrSeries = [];                 // pod => [ ts => MWh ]
foreach ($agg as $pod => $series)
    foreach ($series as $ts => $kwh) $cdrSeries[$pod][$ts] = max(0.0, $kwh) / 1000.0;   // kWh -> MWh
$cdr = write_customer_daily($cdrSeries, 'deer');
logline("customer_daily: POD scrise=" . $cdr['ok'] . " | fara customer=" . $cdr['fara_customer'] . " | randuri=" . $cdr['rows']);

logline("result: date=$date actual_readings_poduri=" . count($podsSeen) . " randuri_scrise=$written | cdr_poduri=" . $cdr['ok']);

// Chaining: oglindeste customer_daily -> customer_far imediat dupa import (forecast citeste customer_far).
$farOut = (string)shell_exec('/usr/bin/php8.2 ' . escapeshellarg(__DIR__ . '/sync_far.php') . ' 2>&1');
if (preg_match('/result:[^\n]*/', $farOut, $fm) && strpos($fm[0], 'err=0') !== false)
    logline('sync_far -> ' . trim($fm[0]));
else
    logline('sync_far FAIL -> ' . trim(preg_replace('/\s+/', ' ', $farOut !== '' ? $farOut : 'fara output')));
logline('=== done ===');
