-- Invio in corso: la riga 'pending' si scrive prima di passare il messaggio al server SMTP e si toglie dopo
-- l'esito ('sent' o 'failed'). Se il processo viene interrotto a metà invio (limite di tempo dell'hosting),
-- la riga resta e si vede. MODIFY è rieseguibile così com'è.
ALTER TABLE notification_log MODIFY COLUMN status ENUM('sent','failed','pending') NOT NULL;
