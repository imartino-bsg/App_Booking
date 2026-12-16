-- Promemoria (decisione U3): momento dell'ultimo spostamento fatto dal salone e chiave di deduplica
-- legata all'orario di inizio, così un promemoria già inviato si riarma per il nuovo orario.
ALTER TABLE appointments ADD COLUMN rescheduled_at DATETIME NULL AFTER created_at;

ALTER TABLE notification_log
    ADD COLUMN ref VARCHAR(32) NOT NULL DEFAULT '' AFTER channel,
    DROP INDEX uq_notification,
    ADD UNIQUE KEY uq_notification (appointment_id, kind, channel, status, ref);
