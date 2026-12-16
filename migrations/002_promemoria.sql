-- Promemoria (decisione U3): momento dell'ultimo spostamento fatto dal salone e chiave di deduplica
-- legata all'orario di inizio, così un promemoria già inviato si riarma per il nuovo orario.
--
-- Ogni passo si può rieseguire: MySQL fa commit a ogni ALTER, quindi se la migrazione si interrompe a metà
-- (timeout dell'hosting) i passi già fatti restano e "Aggiorna database" la rilancia dall'inizio senza errori.
-- Ogni ALTER parte solo se la colonna o l'indice non c'è ancora (information_schema), con PREPARE/EXECUTE
-- perché MySQL 5.7 non ha ADD COLUMN IF NOT EXISTS.

SET @migr = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE appointments ADD COLUMN rescheduled_at DATETIME NULL AFTER created_at',
    'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND COLUMN_NAME = 'rescheduled_at');
PREPARE migr FROM @migr;
EXECUTE migr;
DEALLOCATE PREPARE migr;

SET @migr = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE notification_log ADD COLUMN ref VARCHAR(32) NOT NULL DEFAULT '''' AFTER channel',
    'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_log' AND COLUMN_NAME = 'ref');
PREPARE migr FROM @migr;
EXECUTE migr;
DEALLOCATE PREPARE migr;

SET @migr = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE notification_log DROP INDEX uq_notification, ADD UNIQUE KEY uq_notification (appointment_id, kind, channel, status, ref)',
    'DO 0')
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_log' AND INDEX_NAME = 'uq_notification' AND COLUMN_NAME = 'ref');
PREPARE migr FROM @migr;
EXECUTE migr;
DEALLOCATE PREPARE migr;

-- I promemoria registrati prima di questa versione valgono per l'orario attuale dell'appuntamento:
-- senza questo passo, dopo l'aggiornamento partirebbe un secondo promemoria. IGNORE: se la migrazione viene
-- rilanciata dopo un'interruzione e nel frattempo è già stato registrato un promemoria con la chiave nuova, la
-- riga vecchia resta senza ref invece di fermare tutto con l'errore 1062 (chiave duplicata).
UPDATE IGNORE notification_log nl
    JOIN appointments a ON a.id = nl.appointment_id
    SET nl.ref = DATE_FORMAT(a.start_at, '%Y-%m-%d %H:%i')
    WHERE nl.kind = 'reminder' AND nl.ref = '';
