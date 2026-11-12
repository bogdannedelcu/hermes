<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * PerfLog: instrumentare usoara pentru masurarea timpilor de executie per request.
 * Scrie o linie compacta (pipe-delimited) in writable/logs/perf-YYYY-MM-DD.log:
 *   ts | user | elapsed_ms | mem_mb | METHOD | path | action
 * Nu arunca niciodata (try/catch) — nu poate strica raspunsul.
 * Analiza: agregare per 'action'/'path' (count, avg, p95, max) ca sa vedem ce merge greu.
 */
class PerfLog implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        try {
            $start   = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
            $elapsed = (int) round((microtime(true) - $start) * 1000);   // ms
            $mem     = (int) round(memory_get_peak_usage(true) / 1048576); // MB

            $method = $request->getMethod(true) ?: 'CLI';
            $uri    = $_SERVER['REQUEST_URI'] ?? '';
            $path   = strtok($uri, '?');                                  // fara query string

            // actiune relevanta pt ecranele prin /api (subject/type/action)
            $action = (string) ($request->getGet('action') ?? '');
            if ($action === '') $action = (string) ($request->getGet('subject') ?? '');

            $user = '';
            try { $user = (string) (session()->get('user') ?? ''); } catch (\Throwable $e) {}

            $line = sprintf(
                "%s|%s|%d|%d|%s|%s|%s\n",
                date('Y-m-d H:i:s'),
                $user !== '' ? $user : '-',
                $elapsed,
                $mem,
                $method,
                $path,
                $action !== '' ? $action : '-'
            );

            @file_put_contents(
                WRITEPATH . 'logs/perf-' . date('Y-m-d') . '.log',
                $line,
                FILE_APPEND | LOCK_EX
            );

            // auto-rotatie: o data pe zi (ghidat de marker), sterge perf-*.log mai vechi de 30 zile
            $marker = WRITEPATH . 'logs/.perf_cleanup';
            $today  = date('Y-m-d');
            if (@file_get_contents($marker) !== $today) {
                @file_put_contents($marker, $today, LOCK_EX);
                $cutoff = time() - 30 * 86400;
                foreach (glob(WRITEPATH . 'logs/perf-*.log') ?: [] as $old) {
                    if (@filemtime($old) < $cutoff) @unlink($old);
                }
            }
        } catch (\Throwable $e) {
            // instrumentarea nu trebuie sa afecteze aplicatia
        }
    }
}
