#!/usr/bin/env bash
# Turn off MySQL's binary log. MySQL 8 enables it by default and keeps it for
# 30 days, but nothing uses it: there are no replicas and backups are SQL
# dumps. Since the ClearPass netevents endpoint (#276), every netevent passes
# through the Doctrine messenger_messages table, and each one is logged three
# times with its full ~7 KB payload (insert, delivered_at update, delete) -
# about 1 GB of binlog a day. That filled the disk on 2026-12-14.
#
# Takes effect when the db container is recreated, which the upgrade's
# "docker compose up -d --build" does because the service changed. Binlog files
# already in the mysql_data volume are left in place; once logging is off
# MySQL won't purge them. To reclaim the space, before the upgrade run
#   docker compose -f <compose file> exec db sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "RESET MASTER"'
# or after it delete binlog.* from the volume.
set -euo pipefail

COMPOSE_FILE_PATH="${COMPOSE_FILE_PATH:?}"
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

if [ "$(yq '.services.db' "$COMPOSE_FILE_PATH")" = "null" ]; then
    echo "    [skip] no db service in $COMPOSE_FILE_PATH"
    exit 0
fi

if yq '.services.db.command' "$COMPOSE_FILE_PATH" | grep -q -- '--disable-log-bin'; then
    echo "    [skip] MySQL binary log already disabled"
    exit 0
fi

if [ "$(yq '.services.db.command' "$COMPOSE_FILE_PATH")" != "null" ]; then
    echo "    [skip] db service has a custom command; add --disable-log-bin to it by hand"
    exit 0
fi

yq_edit '.services.db.command = ["mysqld", "--disable-log-bin"]' "$COMPOSE_FILE_PATH"
echo "    [done] Disabled the MySQL binary log (applies when the db container is recreated)"
