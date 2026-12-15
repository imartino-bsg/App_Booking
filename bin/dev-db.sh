#!/usr/bin/env bash
# Installa (se manca) e avvia MariaDB locale, crea l'utente di sviluppo/test.
# Idempotente: si puo' rilanciare senza effetti collaterali.
set -euo pipefail

DB_USER="${TEST_DB_USER:-booking}"
DB_PASS="${TEST_DB_PASS:-booking}"

if ! command -v mariadbd >/dev/null 2>&1 && ! command -v mysqld >/dev/null 2>&1; then
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -y
    apt-get install -y mariadb-server
fi

if ! mysqladmin ping --silent >/dev/null 2>&1; then
    service mariadb start
    for _ in $(seq 1 30); do
        mysqladmin ping --silent >/dev/null 2>&1 && break
        sleep 1
    done
fi

mysql -e "
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`booking\\_%\`.* TO '${DB_USER}'@'localhost';
GRANT ALL PRIVILEGES ON \`booking\\_%\`.* TO '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;
CREATE DATABASE IF NOT EXISTS booking_dev CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

echo "MariaDB pronto: utente ${DB_USER} con permessi su booking_% (database di sviluppo booking_dev)"
