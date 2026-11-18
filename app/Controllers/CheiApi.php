<?php

namespace App\Controllers;

/**
 * Chei API / Integrări — ecran dedicat pentru editarea credențialelor celor 2 integrări de import
 * (DEER = cheie API, Rețele Electrice = Kafka user/parolă) + VoltApp (push) + apih (feed).
 * Valorile se salvează în tabela `sync_credentials`; joburile le citesc prin cfg() (sync/lib.php)
 * cu fallback la fișier dacă DB e gol. Buton TEST = verificare read-only per serviciu.
 */
class CheiApi extends BaseController
{
    private function db() { return \Config\Database::connect(); }

    private function guard()
    {
        return \Config\Services::session()->get('user') !== NULL;
    }

    public function index()
    {
        if (!$this->guard()) return view('login.php');
        return view('chei_api', ['data' => ['title' => 'Chei API', 'menu' => '', 'card' => '', 'jsFiles' => []]]);
    }

    /** Lista credențialelor (HTML form, câmpuri specifice per serviciu). */
    public function list()
    {
        if (!$this->guard()) return $this->response->setStatusCode(403)->setBody('');
        $rows = $this->db()->query("SELECT source,label,base_url,username,api_key,extra,updated_at,updated_by
                                     FROM sync_credentials ORDER BY FIELD(source,'distributie','retele','voltapp','apih')")->getResultArray();
        $h = '';
        foreach ($rows as $r) {
            $src    = $r['source'];
            $hasKey = trim((string)$r['api_key']) !== '';
            $extra  = json_decode((string)$r['extra'], true) ?: [];
            $upd    = $r['updated_at'] ? '<span class="text-muted small">actualizat ' . esc($r['updated_at']) . ' de ' . esc($r['updated_by']) . '</span>' : '<span class="text-muted small">nemodificat încă</span>';
            $keyNote = $hasKey ? 'setată în DB ···' . esc(substr($r['api_key'], -4)) : '(se folosește valoarea din fișier/config)';

            $fields = '';
            if ($src === 'distributie') {
                $fields = $this->f('URL API', 'cr-base', esc($r['base_url']))
                        . $this->f('Cheie API (mtr_…, expiră 90 zile)', 'cr-key', '', 'password', $hasKey);
            } elseif ($src === 'retele') {
                $fields = $this->f('Host Kafka (host:port)', 'cr-base', esc($r['base_url']))
                        . $this->f('Utilizator', 'cr-user', esc($r['username']))
                        . $this->f('Parolă', 'cr-key', '', 'password', $hasKey)
                        . $this->f('Consumer Group', 'cr-x-group', esc($extra['group'] ?? ''))
                        . $this->f('Topics', 'cr-x-topics', esc($extra['topics'] ?? ''))
                        . $this->f('Env (PROD/PRE-PROD)', 'cr-x-env', esc($extra['env'] ?? 'PROD'));
            } elseif ($src === 'voltapp') {
                $fields = $this->f('URL API', 'cr-base', esc($r['base_url']))
                        . $this->f('Cheie API (vlt_…)', 'cr-key', '', 'password', $hasKey);
            } else { // apih
                $fields = $this->f('URL', 'cr-base', esc($r['base_url']))
                        . $this->f('Utilizator', 'cr-user', esc($r['username']))
                        . $this->f('Parolă', 'cr-key', '', 'password', $hasKey);
            }

            $h .= '<div class="card mb-3" data-src="' . esc($src) . '"><div class="card-body py-3">'
                . '<div class="d-flex justify-content-between align-items-start mb-2">'
                . '<h6 class="mb-0"><i class="fa-solid fa-plug me-1 text-secondary"></i> ' . esc($r['label']) . '</h6>'
                . '<div>' . $upd . '</div></div>'
                . '<div class="row g-2 align-items-end">' . $fields . '</div>'
                . '<div class="mt-2 d-flex align-items-center gap-2">'
                . '<button class="btn btn-sm btn-outline-primary" onclick="credTest(\'' . esc($src) . '\')"><i class="fa-solid fa-plug-circle-check me-1"></i>TEST</button>'
                . '<button class="btn btn-sm btn-success" onclick="credSave(\'' . esc($src) . '\')"><i class="fa-solid fa-floppy-disk me-1"></i>Salvează</button>'
                . '<span class="text-muted small">Cheie curentă: ' . $keyNote . '</span>'
                . '<span class="cr-result small ms-auto"></span>'
                . '</div></div></div>';
        }
        return $this->response->setBody($h);
    }

    private function f($label, $cls, $val, $type = 'text', $hasKey = false)
    {
        $ph = ($type === 'password') ? ($hasKey ? '•••• (nemodificat)' : 'introdu valoarea') : '';
        return '<div class="col-md-4"><label class="form-label small mb-0">' . esc($label) . '</label>'
             . '<input type="' . $type . '" class="form-control form-control-sm ' . $cls . '" value="' . $val . '" placeholder="' . esc($ph) . '" autocomplete="off"></div>';
    }

    /** Salvează o credențială (upsert). Cheia goală = păstrează cea existentă. */
    public function save()
    {
        if (!$this->guard()) return $this->response->setStatusCode(403)->setJSON(['ok' => false, 'msg' => 'neautentificat']);
        $src = $_POST['source'] ?? '';
        if (!in_array($src, ['distributie', 'retele', 'voltapp', 'apih'], true)) return $this->response->setJSON(['ok' => false, 'msg' => 'serviciu invalid']);
        $base = trim((string)($_POST['base_url'] ?? ''));
        $user = trim((string)($_POST['username'] ?? ''));
        $key  = trim((string)($_POST['api_key'] ?? ''));
        $extra = null;
        if ($src === 'retele') {
            $extra = json_encode([
                'group'  => trim((string)($_POST['x_group'] ?? '')),
                'topics' => trim((string)($_POST['x_topics'] ?? '')),
                'env'    => trim((string)($_POST['x_env'] ?? 'PROD')) ?: 'PROD',
            ], JSON_UNESCAPED_SLASHES);
        }
        $by = (string)\Config\Services::session()->get('user');
        $db = $this->db();
        if ($key === '') {
            $db->query("UPDATE sync_credentials SET base_url=?, username=?, extra=COALESCE(?,extra), updated_at=NOW(), updated_by=? WHERE source=?", [$base, $user, $extra, $by, $src]);
        } else {
            $db->query("UPDATE sync_credentials SET base_url=?, username=?, api_key=?, extra=COALESCE(?,extra), updated_at=NOW(), updated_by=? WHERE source=?", [$base, $user, $key, $extra, $by, $src]);
        }
        return $this->response->setJSON(['ok' => true, 'msg' => 'Salvat. Joburile folosesc noile valori de la următoarea rulare.']);
    }

    /** Test read-only per serviciu (valorile tastate sau cele din DB). */
    public function test()
    {
        if (!$this->guard()) return $this->response->setStatusCode(403)->setJSON(['ok' => false, 'msg' => 'neautentificat']);
        $src = $_POST['source'] ?? '';
        if (!in_array($src, ['distributie', 'retele', 'voltapp', 'apih'], true)) return $this->response->setJSON(['ok' => false, 'msg' => 'serviciu invalid']);

        $row  = $this->db()->query("SELECT base_url,username,api_key FROM sync_credentials WHERE source=?", [$src])->getRowArray() ?: [];
        $base = trim((string)($_POST['base_url'] ?? '')) ?: (string)($row['base_url'] ?? '');
        $user = trim((string)($_POST['username'] ?? '')) ?: (string)($row['username'] ?? '');
        $key  = trim((string)($_POST['api_key']  ?? '')) ?: (string)($row['api_key']  ?? '');

        try {
            if ($src === 'distributie') {
                if ($key === '') return $this->response->setJSON(['ok' => false, 'msg' => 'Introdu cheia în câmp pentru a testa (fișierul 0600 nu e citibil din web).']);
                [$code, $body] = $this->httpGet(rtrim($base, '/') . '/health', ['X-Api-Key: ' . $key]);
                $ok = ($code === 200 && stripos((string)$body, 'ok') !== false);
                return $this->response->setJSON(['ok' => $ok, 'msg' => $ok ? 'OK (HTTP 200) — cheie validă' : "Eșuat (HTTP $code): " . substr((string)$body, 0, 120)]);
            }
            if ($src === 'retele') {
                // test reachability TCP host:port (autentificarea Kafka se verifică la următorul import)
                $hp = explode(':', $base); $host = $hp[0] ?? ''; $port = (int)($hp[1] ?? 9000);
                $errno = 0; $errstr = '';
                $fp = @fsockopen('ssl://' . $host, $port, $errno, $errstr, 8) ?: @fsockopen($host, $port, $errno, $errstr, 8);
                if ($fp) { fclose($fp); return $this->response->setJSON(['ok' => true, 'msg' => "TCP OK — $host:$port răspunde (autentificarea Kafka se verifică la următorul import)"]); }
                return $this->response->setJSON(['ok' => false, 'msg' => "Eșuat — $host:$port inaccesibil ($errstr)"]);
            }
            if ($src === 'voltapp') {
                if ($key === '') return $this->response->setJSON(['ok' => false, 'msg' => 'Introdu cheia în câmp pentru a testa.']);
                $payload = json_encode(['batchId' => 'test-cheie', 'readings' => [], 'dryRun' => true]);
                [$code, $body] = $this->httpPost(rtrim($base, '/') . '/v1/readings', ['x-api-key: ' . $key, 'Content-Type: application/json'], $payload);
                $ok = in_array($code, [200, 202], true);
                return $this->response->setJSON(['ok' => $ok, 'msg' => $ok ? "OK (HTTP $code) — cheie validă" : "Eșuat (HTTP $code): " . substr((string)$body, 0, 120)]);
            }
            // apih
            if ($key === '') return $this->response->setJSON(['ok' => false, 'msg' => 'Introdu parola în câmp pentru a testa.']);
            $p = parse_url($base);
            $url = ($p['scheme'] ?? 'https') . '://' . rawurlencode($user) . ':' . rawurlencode($key) . '@' . ($p['host'] ?? '') . ($p['path'] ?? '');
            [$code, $body] = $this->httpGet($url, []);
            $ok = ($code >= 200 && $code < 400);
            return $this->response->setJSON(['ok' => $ok, 'msg' => $ok ? "OK (HTTP $code)" : "Eșuat (HTTP $code)"]);
        } catch (\Throwable $e) {
            return $this->response->setJSON(['ok' => false, 'msg' => 'Eroare: ' . $e->getMessage()]);
        }
    }

    private function httpGet($url, $headers)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_HTTPHEADER => $headers]);
        $b = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [(int)$code, $b];
    }

    private function httpPost($url, $headers, $body)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_HTTPHEADER => $headers]);
        $b = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [(int)$code, $b];
    }
}
