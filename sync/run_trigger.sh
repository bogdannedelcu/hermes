#!/bin/bash
# Watcher pentru importuri API declansate manual din ecranul Sincronizari.
#
# Butonul din UI ruleaza ca www-data, care NU poate citi config.php / cheile API (0600 hermes).
# De aceea butonul doar SCRIE un fisier-trigger in sync/triggers/ (dir 0777), iar acest script,
# rulat de hermes din cron la fiecare minut, detecteaza trigger-ul, ruleaza importul potrivit
# (aceleasi comenzi ca in cron) si consuma trigger-ul. Un singur rulaj concurent (flock).
set -u
DIR="/var/www/ebsv2/sync"
TRG="$DIR/triggers"
PHP=/usr/bin/php8.2
PY=/usr/bin/python3

[ -d "$TRG" ] || exit 0
exec 9>"$TRG/.lock" || exit 0
flock -n 9 || exit 0          # daca ruleaza deja, iesim

shopt -s nullglob
for f in "$TRG"/trigger_*; do
  what="$(basename "$f")"; what="${what#trigger_}"
  rm -f "$f"                  # consuma intai (evita reprocesare la urmatorul minut)
  echo "[$(date '+%F %T')] trigger primit: $what"
  case "$what" in
    deer)
      "$PHP" "$DIR/sync_distributie.php" ;;
    retele)
      "$PY" "$DIR/smartmeter/sync_smartmeter.py" --env=PROD --from="$(date -d '7 days ago' +%F)" ;;
    *)
      echo "  trigger necunoscut, ignorat: $what" ;;
  esac
done
