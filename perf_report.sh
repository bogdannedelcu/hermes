#!/bin/bash
# Analiza perf logs (writable/logs/perf-*.log). Format linie: ts|user|ms|mem_mb|METHOD|path|action
# Usage:
#   ./perf_report.sh                      # toate zilele
#   ./perf_report.sh perf-2026-11-12.log  # o zi anume
# Arata, per actiune/ecran: nr cereri, medie ms, p95 ms, max ms, timp total (s) - sortat dupa timp total.
cd "$(dirname "$0")/writable/logs" || exit 1
FILES="${1:-perf-*.log}"

echo "=== TOP dupa TIMP TOTAL consumat (cele mai costisitoare agregat) ==="
awk -F'|' '
{
  key = ($7!="-" ? $7 : $6);        # actiune daca exista, altfel path
  ms = $3+0;
  cnt[key]++; sum[key]+=ms; if (ms>max[key]) max[key]=ms;
  vals[key] = vals[key] " " ms;
}
END {
  printf "%-42s %7s %8s %8s %8s %10s\n","actiune/ecran","cereri","avg_ms","p95_ms","max_ms","total_s";
  for (k in cnt) {
    n=split(vals[k], a, " "); # a[1] gol
    # sorteaza a[] pt p95
    for(i=2;i<=n;i++){ for(j=i+1;j<=n;j++){ if(a[j]+0<a[i]+0){t=a[i];a[i]=a[j];a[j]=t} } }
    idx = 2 + int((n-1)*0.95); if(idx>n) idx=n; if(idx<2) idx=2;
    printf "%-42s %7d %8.0f %8d %8d %10.1f\n", k, cnt[k], sum[k]/cnt[k], a[idx]+0, max[k], sum[k]/1000;
  }
}' $FILES | (read h; echo "$h"; sort -k6 -rn) | head -40
