-- Richiesta di cancellazione dei dati dall'area cliente: momento dell'ultima richiesta inviata al salone,
-- per accettarne al massimo una ogni 24 ore per cliente.
--
-- Rieseguibile come la 002: l'ALTER parte solo se la colonna non c'è ancora (information_schema), con
-- PREPARE/EXECUTE perché MySQL 5.7 non ha ADD COLUMN IF NOT EXISTS.

SET @migr = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE customers ADD COLUMN deletion_requested_at DATETIME NULL AFTER privacy_consent_at',
    'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'deletion_requested_at');
PREPARE migr FROM @migr;
EXECUTE migr;
DEALLOCATE PREPARE migr;
