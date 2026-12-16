-- Telefoni salvati con la regola precedente: "39 333 1234567" scritto senza "+" diventava +39393331234567
-- (39 raddoppiato). Si correggono solo i valori che, tolto il 39 in più, sono un cellulare italiano plausibile:
-- +39 seguito da 3 e da altre 8–9 cifre (9–10 cifre dopo il 39). Un cellulare nazionale che inizia per 393
-- (+39 393 1234567) ha solo 7 cifre dopo "+39393" e non viene toccato; nemmeno fissi ed esteri.
-- Nessuna unione automatica: se la correzione rende uguali i numeri di due clienti, restano due schede e vale
-- la più vecchia (id più basso), come per ogni numero condiviso. Rieseguibile: dopo la correzione il valore
-- non corrisponde più al modello.
UPDATE customers
    SET phone = CONCAT('+39', SUBSTRING(phone, 6))
    WHERE phone REGEXP '^[+]39393[0-9]{8,9}$';

UPDATE appointments
    SET customer_phone = CONCAT('+39', SUBSTRING(customer_phone, 6))
    WHERE customer_phone REGEXP '^[+]39393[0-9]{8,9}$';
