# Prenotazioni parrucchiere

Applicazione PHP per le prenotazioni online di un salone: percorso cliente con login Google, agenda del titolare, impostazioni, email automatiche.

## Requisiti

- PHP 8.1 o superiore (estensioni `pdo_mysql`, `curl`, `mbstring`)
- MySQL 5.7+ o MariaDB 10.3+
- Composer (solo in sviluppo)

## Sviluppo

```bash
composer install
bin/dev-db.sh                      # database di sviluppo
php bin/dev-config.php             # genera data/config.php
php -S 127.0.0.1:8080 index.php    # server integrato
```

## Test

```bash
vendor/bin/phpunit --testsuite unit
vendor/bin/phpunit --testsuite integration
```
