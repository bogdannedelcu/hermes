#!/usr/bin/env python3
"""
SmartMeter (Retele Electrice, Kafka _lpo) -> ebs.

DOUA lucruri, in fiecare rulare:
 1) ARHIVA DURABILA: toate mesajele (orice energyType) din fereastra -> tabela `smartmeter_lpo`
    (raw sampleValues). Asa nu pierdem datele curbelor AGREGATE chiar daca decizia de import
    intarzie peste retentia Kafka (~6 sapt). Cand clientul decide, importam din arhiva.
 2) IMPORT 1:1: doar A1 pentru PODuri cu curba MASURATA 1:1 -> actual_readings_<luna>
    (kWh->MWh, freq 15/60, upsert idempotent).

Kafka: assign manual de la cel mai vechi offset, ZERO commit (offset productie group_ro24760429
NEATINS -> nu deranjam nimic, putem reciti oricand).

Uz: python3 sync_smartmeter.py [--env=PROD] [--from=2026-09-01] [--to=YYYY-MM-DD] [--dry] [--no-import]
"""
import os, sys, io, json, time, argparse, subprocess
from collections import defaultdict
from datetime import datetime, timedelta
import fastavro, pymysql
from confluent_kafka import Consumer, KafkaError, TopicPartition

BASE = '/var/www/ebsv2/sync'
ap = argparse.ArgumentParser()
ap.add_argument('--env', default='PROD')
ap.add_argument('--from', dest='dfrom', default='2026-09-01')
ap.add_argument('--to', dest='dto', default='2999-12-31')
ap.add_argument('--dry', action='store_true')
ap.add_argument('--no-import', action='store_true', help='doar arhiva, fara actual_readings')
a = ap.parse_args()

import atexit
LOGBUF = []
def log(m):
    line = time.strftime('%Y-%m-%d %H:%M:%S') + ' | ' + str(m)
    LOGBUF.append(line + '\n'); print(line, flush=True)

db = json.loads(subprocess.check_output(
    ['php8.2', '-r', f"echo json_encode((require '{BASE}/config.php')['db']);"]))
conn = pymysql.connect(host=db['host'], user=db['user'], password=db['pass'], database=db['name'],
                       charset='utf8mb4', autocommit=False)

# --- tabela arhiva durabila ---
with conn.cursor() as cur:
    cur.execute("""CREATE TABLE IF NOT EXISTS smartmeter_lpo (
        pod VARCHAR(40) NOT NULL,
        sample_date DATE NOT NULL,
        energy_type VARCHAR(12) NOT NULL,
        meter_serial VARCHAR(40) NOT NULL,
        sample_frequency VARCHAR(5) DEFAULT NULL,
        read_date DATETIME DEFAULT NULL,
        sample_values MEDIUMTEXT,
        captured_at DATETIME NOT NULL,
        PRIMARY KEY (pod, sample_date, energy_type, meter_serial),
        KEY k_date (sample_date), KEY k_type (energy_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4""")
conn.commit()

# --- jurnal job (sync_job_runs) — best-effort, nu strica jobul ---
_JOB = {'id': None}
def _job_begin():
    try:
        with conn.cursor() as c:
            c.execute("""CREATE TABLE IF NOT EXISTS sync_job_runs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, job VARCHAR(40) NOT NULL,
                started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL,
                status ENUM('running','ok','fail') NOT NULL DEFAULT 'running',
                summary VARCHAR(255) DEFAULT NULL, details MEDIUMTEXT,
                PRIMARY KEY (id), KEY k_job (job), KEY k_started (started_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4""")
            c.execute("INSERT INTO sync_job_runs (job, started_at, status) VALUES ('Retele Electrice', NOW(), 'running')")
            _JOB['id'] = c.lastrowid
        conn.commit()
    except Exception: pass
def _job_end():
    try:
        if not _JOB['id']: return
        parts = []
        for kw in ('ARHIVA', 'IMPORT 1:1', 'result'):
            for ln in reversed(LOGBUF):
                if kw in ln: parts.append(ln.split('| ', 1)[-1].strip()); break
        summary = ' | '.join(parts)[:255]
        status = 'fail' if any(('err' in l.lower() or 'traceback' in l.lower()) for l in LOGBUF) else 'ok'
        with conn.cursor() as c:
            c.execute("UPDATE sync_job_runs SET finished_at=NOW(), status=%s, summary=%s, details=%s WHERE id=%s",
                      (status, summary, ''.join(LOGBUF[-60:]), _JOB['id']))
        conn.commit()
    except Exception: pass
_job_begin(); atexit.register(_job_end)

# --- mapare POD -> (curve_id, customer_id) DOAR curbe masurate 1:1 ---
POD2CURVE = {}
with conn.cursor() as cur:
    cur.execute("""
      SELECT pod, curve_id, customer_id FROM (
        SELECT ac.curve_name AS pod, ac.curve_id, p.customer_id, 1 pref
          FROM actual_curves ac JOIN pods p ON p.pod_no=ac.curve_name WHERE ac.curve_type='masurata'
        UNION ALL
        SELECT acv.pod, acv.curve_id, p.customer_id, 2 pref
          FROM actual_curves_variance acv
          JOIN actual_curves ac ON ac.curve_id=acv.curve_id AND ac.curve_type='masurata'
          JOIN pods p ON p.pod_no=acv.pod
         WHERE acv.curve_id IN (SELECT curve_id FROM actual_curves_variance
                                GROUP BY curve_id HAVING COUNT(DISTINCT pod)=1)
      ) t ORDER BY pref DESC""")
    for pod, cid, custid in cur.fetchall():
        POD2CURVE[pod] = (int(cid), int(custid) if custid is not None else None)
log(f'mapare 1:1: {len(POD2CURVE)} PODuri | interval [{a.dfrom}..{a.dto}] env={a.env} {"(DRY)" if a.dry else ""}')

# --- Kafka credentials: DB (sync_credentials source='retele') cu fallback la fisier ---
c = None
try:
    with conn.cursor() as cur:
        cur.execute("SELECT base_url, username, api_key, extra FROM sync_credentials WHERE source='retele'")
        row = cur.fetchone()
    if row and row[0] and row[1] and row[2]:
        ex = json.loads(row[3]) if row[3] else {}
        c = {'Host': row[0], 'User': row[1], 'Password': row[2],
             'Consumer Group': ex.get('group', ''), 'Topics': ex.get('topics', '')}
        log('kafka creds: din DB (sync_credentials)')
except Exception as e:
    log(f'kafka creds DB fail ({e}), fallback fisier'); c = None
if c is None:
    sec, ck = {}, None
    for raw in open(os.path.expanduser('~/.smartmeter/kafka_credentiale.txt'), encoding='utf-8'):
        s = raw.rstrip('\n')
        if s.strip() in ('PRE-PROD', 'PROD'): ck = s.strip(); sec[ck] = {}; continue
        if ck and ':' in s:
            k, v = s.split(':', 1); sec[ck][k.strip()] = v.strip()
    c = sec[a.env]
    log('kafka creds: din fisier')
topic = [t.strip() for t in c['Topics'].split(';') if 'lpo' in t][0]
consumer = Consumer({'bootstrap.servers': c['Host'], 'security.protocol': 'SASL_SSL',
    'sasl.mechanisms': 'SCRAM-SHA-512', 'sasl.username': c['User'], 'sasl.password': c['Password'],
    'group.id': c['Consumer Group'].strip(), 'enable.auto.commit': False, 'socket.timeout.ms': 15000})
md = consumer.list_topics(topic, timeout=15)
assign = []
for p in md.topics[topic].partitions.keys():
    lo, hi = consumer.get_watermark_offsets(TopicPartition(topic, p), timeout=10)
    if hi > lo: assign.append(TopicPartition(topic, p, lo))
consumer.assign(assign)

# --- consuma tot: per (pod, zi, energyType, contor) pastreaza mesajul cu offset maxim ---
arch = {}   # key -> (offset, freq, read_date, sample_values)
n_read = n_win = 0; empty = 0
while empty < 3:
    m = consumer.poll(4.0)
    if m is None: empty += 1; continue
    if m.error():
        if m.error().code() == KafkaError._PARTITION_EOF: continue
        log(f'  kafka err: {m.error()}'); continue
    empty = 0; n_read += 1
    try:
        schema = json.loads(m.key().decode('utf-8').rsplit('||', 1)[0])
        r = fastavro.schemaless_reader(io.BytesIO(m.value()), schema)
    except Exception:
        continue
    day = (r.get('sampleDate') or '')[:10]
    if not (a.dfrom <= day <= a.dto): continue
    n_win += 1
    key = (r.get('supplyPointId'), day, r.get('energyType'), r.get('meterSerialNumber') or '')
    if key not in arch or m.offset() > arch[key][0]:
        arch[key] = (m.offset(), str(r.get('sampleFrequency')), r.get('readDate'), r.get('sampleValues') or '')
consumer.close()
log(f'citite={n_read} | in fereastra={n_win} | (pod,zi,tip,contor) unice={len(arch)}')

if a.dry:
    et = defaultdict(int)
    for (pod, day, etype, meter) in arch: et[etype] += 1
    log(f'  DRY arhiva: {len(arch)} inregistrari | pe tip={dict(et)}')
    a1_1to1 = sum(1 for (pod, day, etype, meter) in arch if etype == 'A1' and pod in POD2CURVE)
    log(f'  DRY import 1:1: {a1_1to1} (pod,zi,contor) A1 mapabile')
    log('=== dry done ==='); sys.exit(0)

# --- 1) ARHIVA: upsert tot in smartmeter_lpo ---
now = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
arows = [(pod, day, etype, meter, freq, rd, sv, now)
         for (pod, day, etype, meter), (off, freq, rd, sv) in arch.items()]
with conn.cursor() as cur:
    sql = ("INSERT INTO smartmeter_lpo (pod,sample_date,energy_type,meter_serial,sample_frequency,read_date,sample_values,captured_at) "
           "VALUES (%s,%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE "
           "sample_frequency=VALUES(sample_frequency), read_date=VALUES(read_date), "
           "sample_values=VALUES(sample_values), captured_at=VALUES(captured_at)")
    for i in range(0, len(arows), 1000):
        cur.executemany(sql, arows[i:i+1000])
conn.commit()
log(f'ARHIVA smartmeter_lpo: {len(arows)} inregistrari upsertate')

# feed durabil: PODurile A1 vazute in feed -> api_feed_pods (pt raportul Sincronizari: nepreluate din feed)
feed = [(pod, day) for (pod, day, etype, meter) in arch.keys() if etype == 'A1']
if feed:
    with conn.cursor() as cur:
        cur.execute("""CREATE TABLE IF NOT EXISTS api_feed_pods (
            pod VARCHAR(64) NOT NULL, source VARCHAR(16) NOT NULL,
            first_seen DATE NULL, last_seen DATE NULL,
            PRIMARY KEY (pod, source), KEY idx_source (source)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4""")
        cur.executemany(
            "INSERT INTO api_feed_pods (pod,source,first_seen,last_seen) VALUES (%s,'retele',%s,%s) "
            "ON DUPLICATE KEY UPDATE first_seen=LEAST(first_seen,VALUES(first_seen)), last_seen=GREATEST(last_seen,VALUES(last_seen))",
            [(pod, day, day) for (pod, day) in feed])
    conn.commit()
    log(f'feed api_feed_pods: {len(set(p for p,_ in feed))} PODuri A1 marcate')

# arhiva RAW ca dovada (in fisier, cu valorile exacte) + curatare > 31 zile
try:
    import gzip, glob
    rawdir = f'{BASE}/rawapi/retele_electrice'
    os.makedirs(rawdir, exist_ok=True)
    stamp = time.strftime('%Y%m%d-%H%M%S')
    recs = [{'pod': p, 'sample_date': d, 'energy_type': e, 'meter': mt,
             'freq': freq, 'read_date': rd, 'sample_values': sv}
            for (p, d, e, mt), (off, freq, rd, sv) in arch.items()]
    with gzip.open(f'{rawdir}/retele-{stamp}.json.gz', 'wt', encoding='utf-8') as fh:
        json.dump(recs, fh, ensure_ascii=False)
    for fp in glob.glob(f'{rawdir}/*.json.gz'):
        if os.path.getmtime(fp) < time.time() - 31 * 86400: os.remove(fp)
    log(f'raw arhivat: {len(recs)} inregistrari -> {rawdir}/retele-{stamp}.json.gz')
except Exception as e:
    log(f'raw archive skip: {e}')

# --- acoperire zilnica: marcheaza PODurile A1 citite pe zi (pt chart/lista) ---
try:
    reads = set((day, pod) for (pod, day, etype, meter) in arch if etype == 'A1')
    with conn.cursor() as cur:
        cur.execute("""CREATE TABLE IF NOT EXISTS api_pod_reads (
            read_date DATE NOT NULL, pod VARCHAR(40) NOT NULL, source VARCHAR(20) NOT NULL,
            captured_at DATETIME NOT NULL, PRIMARY KEY (read_date, pod, source), KEY k_date (read_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4""")
        nowc = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
        cur.executemany("INSERT IGNORE INTO api_pod_reads (read_date,pod,source,captured_at) VALUES (%s,%s,'smartmeter',%s)",
                        [(day, pod, nowc) for (day, pod) in reads])
    conn.commit()
    log(f'acoperire: {len(reads)} (zi,POD) marcate in api_pod_reads')
except Exception as e:
    log(f'acoperire skip: {e}')

if a.no_import:
    log('=== done (doar arhiva) ==='); sys.exit(0)

# --- 2) IMPORT 1:1: A1 mapate -> actual_readings ---
def fnum(x):
    try: return float(x)
    except: return 0.0

series = defaultdict(lambda: [0.0]*96)   # (pod, day) -> 96 MWh
for (pod, day, etype, meter), (off, freq, rd, sv) in arch.items():
    if etype != 'A1' or pod not in POD2CURVE: continue
    vals = sv.split('$')[1:1+96]
    if len(vals) < 96: vals += [''] * (96 - len(vals))
    acc = series[(pod, day)]
    if freq == '60':
        for h in range(24):
            v = fnum(vals[4*h]) / 4.0
            for j in range(4): acc[4*h+j] += v / 1000.0
    else:
        for k in range(96): acc[k] += fnum(vals[k]) / 1000.0

by_month = defaultdict(list)
for (pod, day), acc in series.items():
    cid, custid = POD2CURVE[pod]
    base = datetime.strptime(day, '%Y-%m-%d')
    for k in range(96):
        ts = (base + timedelta(minutes=15*k)).strftime('%Y-%m-%d %H:%M:%S')
        by_month[int(day[5:7])].append((ts, custid, cid, round(acc[k], 8)))

# Scrierea in actual_readings (ecranul ExportRaportOrar) a fost OPRITA la cererea clientului:
# datele din API merg doar in customer_daily_readings (per-POD). Pune True pt reactivare.
WRITE_ACTUAL_READINGS = False
written = 0
if WRITE_ACTUAL_READINGS:
    with conn.cursor() as cur:
        for mo, rows in by_month.items():
            # garda: nu suprascrie o valoare reala cu 0 (gap in feed)
            sql = (f"INSERT INTO actual_readings_{mo} (supplier_id,reading_datetime,customer_id,curve_id,actual_ea) "
                   f"VALUES (1,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE actual_ea=IF(VALUES(actual_ea)=0 AND actual_ea>0, actual_ea, VALUES(actual_ea))")
            for i in range(0, len(rows), 2000):
                cur.executemany(sql, rows[i:i+2000]); written += len(rows[i:i+2000])
    conn.commit()
    log(f'IMPORT 1:1 actual_readings: serii={len(series)} randuri={written}')
else:
    log('IMPORT 1:1 actual_readings: OPRIT (datele API merg doar in customer_daily_readings)')

# --- 3) DUAL-WRITE customer_daily_readings: TOATE PODurile A1 (per-POD, independent de curbe) ---
#     UPSERT pur (fara DELETE pe zi) ca sa nu pierdem date existente (ex. din importul de fisier).
try:
    series_all = defaultdict(lambda: [0.0]*96)   # (pod, day) -> 96 MWh, TOATE A1
    for (pod, day, etype, meter), (off, freq, rd, sv) in arch.items():
        if etype != 'A1': continue
        vals = sv.split('$')[1:1+96]
        if len(vals) < 96: vals += [''] * (96 - len(vals))
        acc = series_all[(pod, day)]
        if freq == '60':
            for h in range(24):
                v = fnum(vals[4*h]) / 4.0
                for j in range(4): acc[4*h+j] += v / 1000.0
        else:
            for k in range(96): acc[k] += fnum(vals[k]) / 1000.0

    cdr_pods = sorted(set(pod for (pod, day) in series_all))
    # customer_id per POD
    pod2cust = {}
    if cdr_pods:
        with conn.cursor() as cur:
            ph = ','.join(['%s']*len(cdr_pods))
            cur.execute(f"SELECT pod_no, customer_id FROM pods WHERE pod_no IN ({ph})", cdr_pods)
            pod2cust = {r[0]: r[1] for r in cur.fetchall()}

    with conn.cursor() as cur:
        cur.execute("""CREATE TABLE IF NOT EXISTS api_cdr_status (
            source VARCHAR(16) NOT NULL, pod VARCHAR(64) NOT NULL, customer_id INT UNSIGNED DEFAULT NULL,
            last_date DATE DEFAULT NULL, rows_last INT UNSIGNED DEFAULT 0,
            status ENUM('ok','fara_customer') NOT NULL DEFAULT 'ok', updated_at DATETIME NOT NULL,
            PRIMARY KEY (source, pod), KEY k_status (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4""")

    # grupeaza randurile pe client
    per_cust = defaultdict(list)     # cid -> [(pod, ts, mwh)]
    all_idx = set()                  # (cid, year, month)
    noc = 0; nowc = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    for (pod, day), acc in series_all.items():
        cid = pod2cust.get(pod)
        if not cid:
            with conn.cursor() as cur:
                cur.execute("INSERT INTO api_cdr_status (source,pod,status,updated_at) VALUES ('retele',%s,'fara_customer',%s) "
                            "ON DUPLICATE KEY UPDATE status='fara_customer',updated_at=%s", (pod, nowc, nowc))
            noc += 1; continue
        base = datetime.strptime(day, '%Y-%m-%d')
        for k in range(96):
            ts = (base + timedelta(minutes=15*k)).strftime('%Y-%m-%d %H:%M:%S')
            per_cust[cid].append((pod, ts, round(acc[k], 12)))
        all_idx.add((cid, int(day[:4]), int(day[5:7])))

    ok_pods = set(); cdr_rows = 0
    for cid, rows in per_cust.items():
        tbl = f"customer_daily_readings_{cid}"
        with conn.cursor() as cur:
            cur.execute(f"CREATE TABLE IF NOT EXISTS {tbl} LIKE customer_daily_readings")
            # garda: nu suprascrie o valoare reala existenta cu 0 (gap in feed). Altfel = UPSERT normal.
            sql = f"INSERT INTO {tbl} (pod,reading_datetime,reading_ea) VALUES (%s,%s,%s) ON DUPLICATE KEY UPDATE reading_ea=IF(VALUES(reading_ea)=0 AND reading_ea>0, reading_ea, VALUES(reading_ea))"
            for i in range(0, len(rows), 2000):
                cur.executemany(sql, rows[i:i+2000]); cdr_rows += len(rows[i:i+2000])
        for (pod, ts, v) in rows: ok_pods.add(pod)
    # status ok per POD (ultima zi + nr randuri)
    with conn.cursor() as cur:
        for pod in ok_pods:
            days = [d for (p, d) in series_all if p == pod]
            ld = max(days) if days else None
            cur.execute("INSERT INTO api_cdr_status (source,pod,customer_id,last_date,rows_last,status,updated_at) "
                        "VALUES ('retele',%s,%s,%s,%s,'ok',%s) "
                        "ON DUPLICATE KEY UPDATE customer_id=VALUES(customer_id),last_date=VALUES(last_date),rows_last=VALUES(rows_last),status='ok',updated_at=VALUES(updated_at)",
                        (pod, pod2cust.get(pod), ld, 96*len(days), nowc))
        # index lunar _all (month numeric fara zero)
        for (cid, y, m) in all_idx:
            cur.execute("INSERT IGNORE INTO customer_daily_readings_all (customer_id,`year`,`month`) VALUES (%s,%s,%s)", (cid, y, str(m)))
    conn.commit()
    log(f'customer_daily: POD scrise={len(ok_pods)} | fara customer={noc} | randuri={cdr_rows}')
except Exception as e:
    conn.rollback(); log(f'customer_daily FAIL: {e}')

log('=== done ===')

# Chaining: oglindeste customer_daily -> customer_far imediat dupa import (forecast citeste customer_far)
try:
    _r = subprocess.run(['/usr/bin/php8.2', os.path.join(BASE, 'sync_far.php')],
                        capture_output=True, text=True, timeout=600)
    _res = next((l for l in _r.stdout.splitlines() if 'result:' in l), '')
    if _r.returncode == 0 and 'err=0' in _res:
        log('sync_far -> ' + _res[_res.find('result:'):].strip())
    else:
        log('sync_far FAIL -> ' + (_res.strip() or _r.stdout.strip() or _r.stderr.strip() or ('cod=' + str(_r.returncode))))
except Exception as e:
    log(f'sync_far FAIL: {e}')

