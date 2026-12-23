#!/bin/sh
# Простой планировщик для Docker-контейнера «scheduler»:
# напоминания — каждые 5 минут, еженедельные итоги — раз в час.
# На обычном сервере вместо этого скрипта используйте crontab (см. README).

cd "$(dirname "$0")/.." || exit 1
tick=0

while true; do
    php cron/reminders.php
    if [ $((tick % 12)) -eq 0 ]; then
        php cron/weekly_summary.php
    fi
    tick=$((tick + 1))
    sleep 300
done
