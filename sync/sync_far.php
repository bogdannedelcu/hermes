<?php
/**
 * sync_far: oglindeste customer_daily_readings_<cid> -> customer_far_<cid>.
 *
 * De ce: estimarea/forecast-ul (ForecastModel) citeste ISTORICUL din customer_far_<cid>.
 * Importul din fisier scrie ambele tabele, dar sync-ul API scrie DOAR customer_daily.
 * Fara pasul asta, customer_far ingheata pt clientii API -> "0 valori estimate / Lipsa date istorice".
 * customer_far si customer_daily sunt 1:1 (pod, datetime, ea); customer_far are UNIQUE(pod, far_datetime).
 *
 * Idempotent: INSERT ... ON DUPLICATE KEY UPDATE far_ea. Nu sterge nimic.
 * Default: gap-fill (reumple de la max(far_datetime) - marginDays). --full = toata seria.
 *
 * Usage:
 *   php8.2 sync_far.php                  # gap-fill toti clientii (margin 10 zile) - potrivit pt cron
 *   php8.2 sync_far.php --days=30        # margin mai mare
 *   php8.2 sync_far.php --full           # oglindeste toata seria (backfill complet)
 *   php8.2 sync_far.php --customer=744   # doar un client
 *
 * Daily log: sync/logs/far-YYYY-MM-DD.log
 */
require __DIR__ . '/lib.php';
job_begin('far');

$GLOBALS['LOGFILE'] = __DIR__ . '/logs/far-' . date('Y-m-d') . '.log';
$opts       = getopt('', ['days::', 'full', 'customer::']);
$marginDays = isset($opts['days']) ? max(0, (int)$opts['days']) : 10;
$full       = isset($opts['full']);
$onlyCid    = isset($opts['customer']) ? (int)$opts['customer'] : 0;

logline('=== sync far start' . ($full ? ' (FULL)' : " (gap-fill, margin={$marginDays}z)") . ($onlyCid ? " customer=$onlyCid" : '') . ' ===');

// clienti cu tabel customer_daily_readings_<cid>
$cids = [];
if ($onlyCid) {
    $cids[] = $onlyCid;
} else {
    $res = db()->query("SELECT table_name FROM information_schema.tables
                         WHERE table_schema=SCHEMA() AND table_name REGEXP '^customer_daily_readings_[0-9]+$'");
    while ($r = $res->fetch_assoc()) {
        if (preg_match('/_(\d+)$/', $r['table_name'], $m)) $cids[] = (int)$m[1];
    }
    sort($cids);
}

$nCust = 0; $nRows = 0; $nSkip = 0; $nErr = 0;

foreach ($cids as $cid) {
    $far   = "customer_far_$cid";
    $daily = "customer_daily_readings_$cid";

    // sursa trebuie sa existe
    $chk = db()->query("SELECT 1 FROM information_schema.tables WHERE table_schema=SCHEMA() AND table_name='$daily' LIMIT 1");
    if (!$chk || !$chk->num_rows) { $nSkip++; continue; }

    // asigura tabelul far (dupa template)
    db()->query("CREATE TABLE IF NOT EXISTS $far LIKE customer_far");

    // de unde reumplem
    if ($full) {
        $from = '1000-01-01';
    } else {
        $r = db()->query("SELECT DATE(MAX(far_datetime)) d FROM $far WHERE far_datetime > '0001-01-01'");
        $fmax = ($r && ($x = $r->fetch_assoc())) ? $x['d'] : null;
        $from = $fmax ? date('Y-m-d', strtotime("$fmax -{$marginDays} day")) : '1000-01-01';
    }
    $fromE = db()->real_escape_string($from);

    // oglindire (exclude randurile junk 0000-00-00 prin $from real)
    $ok = db()->query("INSERT INTO $far (pod, far_datetime, far_ea)
                       SELECT pod, reading_datetime, reading_ea FROM $daily
                       WHERE reading_datetime >= '$fromE'
                       ON DUPLICATE KEY UPDATE far_ea=VALUES(far_ea)");
    if (!$ok) { $nErr++; logline("  ERR $far: " . db()->error); continue; }

    $aff = db()->affected_rows;              // ~ inserturi + 2*update-uri
    if ($aff > 0) { $nCust++; $nRows += $aff; }
}

logline("result: far actualizat pt $nCust clienti | randuri_afectate=$nRows | skip=$nSkip err=$nErr");
if ($nErr > 0) logline("FAIL: $nErr clienti cu eroare la oglindire customer_far");
logline('=== done ===');
