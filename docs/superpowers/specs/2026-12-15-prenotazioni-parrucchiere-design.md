# Prenotazioni per parrucchieri — Documento di progetto

Data: 15 dicembre 2026
Stato: in attesa di approvazione

## 1. Intento e perché

Un prodotto da vendere ai parrucchieri, partendo dalla Lombardia: un sistema di prenotazione appuntamenti online, installato sull'hosting del salone. Il salone deve poterlo personalizzare con il proprio marchio.

Il mercato giustifica il pacchetto. In Lombardia ci sono circa 11.000-12.000 saloni e la stima è che solo uno su quattro, o uno su tre, abbia un sito vero. Quasi tutti usano i social, pochi usano un software di gestione. Il pacchetto base comprende quindi anche una **pagina vetrina brandizzata con la prenotazione integrata**, da mettere online in poche ore. Al salone dà una vetrina in più e il modo di raggiungere una clientela più giovane, che prenota dal telefono e arriva da Instagram. Chi ha già un sito riceve solo il motore di prenotazione, collegato al sito esistente.

I concorrenti sono Treatwell e Fresha. Rispetto a loro gli argomenti di vendita sono tre: nessuna commissione sulle prenotazioni, il cliente prenota sul sito del salone e non su un portale accanto ai concorrenti, assistenza locale di persona.

## 2. Obiettivi

- Il cliente finale prenota dal telefono in pochi passaggi: servizio, operatore (facoltativo), orario libero, conferma.
- Il titolare gestisce tutta la giornata da un'agenda che tiene aperta su tablet o computer alla cassa. Durante una telefonata vede le disponibilità e inserisce, sposta o cancella un appuntamento in pochi secondi.
- Online non si può mai prenotare un orario già occupato: gli appuntamenti web e quelli inseriti a mano vivono nella stessa agenda.
- Un solo codice per tutti i saloni. Un nuovo cliente si attiva con configurazione e contenuti, senza toccare il codice.
- Gira su un normale hosting condiviso Linux di Aruba o Hostinger, cioè PHP e MySQL, senza accesso SSH.

## 3. Non obiettivi (fuori dalla prima versione)

Pagamenti online, caparre e acconti. Programmi fedeltà, buoni regalo, campagne marketing. Più sedi per lo stesso salone. App native per iOS e Android. Magazzino prodotti, fatturazione, cassa. Login cliente con email e password o con Apple. Invio automatico di SMS e WhatsApp, che va previsto come estensione ma non implementato. Più lingue: solo italiano, ma con i testi raccolti in modo da poterli tradurre in futuro.

## 4. Anti-obiettivi (cose che lo renderebbero un fallimento anche se funziona)

- Una prenotazione dal telefono che richiede più di qualche tocco, o che obbliga a una registrazione lunga.
- Un'agenda più lenta da usare dell'agenda di carta durante una telefonata.
- Un software che impedisce al titolare di fare quello che vuole nel suo negozio, come inserire un cliente fuori schema.
- Commissioni per prenotazione o dati dei clienti che finiscono su piattaforme di terzi. I dati restano sull'hosting del salone; gli unici servizi esterni sono Google per il login e il server di posta per le email.
- Un'installazione per cliente che richiede ore di lavoro tecnico.

## 5. Vincoli

- **Hosting**: hosting condiviso Linux (Aruba, Hostinger) con PHP 8.1 o superiore e MySQL/MariaDB. Accesso tipico solo via FTP e pannello web, spesso senza SSH né Composer sul server: le dipendenze vanno incluse nel pacchetto di rilascio.
- **Operazioni pianificate (cron)**: Hostinger le offre dal pannello. Su alcuni piani base Aruba potrebbero non esserci. Serve un ripiego che esegue i compiti pianificati quando arrivano visite al sito (pseudo-cron, come fa WordPress).
- **Login Google dentro un iframe**: Google non permette di completare il login dentro un iframe (un riquadro che mostra un'altra pagina web), e Safari blocca i cookie di un dominio diverso caricato in un iframe. Questo determina come funziona il widget (vedi 7.3).
- **Fuso orario** Europe/Rome, con il passaggio all'ora legale e solare gestito correttamente.
- **GDPR**: il salone è titolare del trattamento dei dati dei suoi clienti. Servono informativa privacy e consenso esplicito al momento della prima prenotazione.

## 6. Approcci considerati

**A) Plugin WordPress.** Tutto dentro WordPress. Comodo per chi ha già WordPress, ma esclude siti statici e altre piattaforme e lega il prodotto agli aggiornamenti e ai conflitti con altri plugin.

**B) App PHP autonoma con widget da incorporare. Scelta.** Un motore di prenotazione PHP + MySQL con il suo pannello, installato sull'hosting del salone. Si collega a qualsiasi sito (statico, WordPress, Wix) tramite widget, e comprende una pagina vetrina per chi non ha un sito. Copre tutti i casi con un solo codice, gira su qualunque hosting condiviso e in futuro può essere spostato su un server centrale. Il prezzo da pagare: un'installazione per cliente e gli aggiornamenti da portare su ogni hosting.

**C) Servizio centralizzato multi-cliente su un server proprio.** Un solo aggiornamento per tutti e un modello a canone naturale, ma richiede di gestire infrastruttura, uptime e backup, e di fare da responsabile del trattamento per i dati di tutti i saloni. Troppo per la fase iniziale.

Scelta B perché copre siti WordPress, siti statici e saloni senza sito con lo stesso codice e sugli hosting che i saloni usano già. Il codice va scritto in modo che il passaggio futuro a C non richieda di riscriverlo (vedi sezione 9).

## 7. Il prodotto

### 7.1 Componenti

1. **Motore di prenotazione**: applicazione PHP + MySQL che contiene i dati, le regole di disponibilità, le pagine di prenotazione del cliente, l'area riservata del salone e le notifiche.
2. **Pagina vetrina**: tema servito dalla stessa applicazione, quindi sullo stesso dominio del motore. Prende servizi, prezzi, orari e operatori direttamente dal database, così quando il titolare cambia un orario dal pannello la vetrina si aggiorna da sola.
3. **Widget per siti esistenti**: uno snippet da incollare nel sito del salone, più un plugin WordPress minimo che lo inserisce tramite shortcode (il codice tra parentesi quadre che WordPress sostituisce con un contenuto).
4. **Installatore e guida di setup**: procedura guidata via browser per la prima installazione, più una guida passo passo per l'installatore, cioè chi vende e installa il prodotto.

### 7.2 Esperienza del cliente finale

Tutto è progettato prima per il telefono.

1. Il cliente arriva sulla vetrina, ad esempio dal link nella bio di Instagram, oppure dal pulsante "Prenota" sul sito del salone.
2. Sceglie **uno o più servizi** (es. taglio + colore + piega). Ogni servizio ha nome, durata e prezzo indicativo ("da 25 €") impostati dal salone; i servizi sono raggruppati per categoria. Il riepilogo mostra la durata totale e il prezzo indicativo totale.
3. Sceglie l'**operatore** oppure "Nessuna preferenza". Vede solo gli operatori che sanno fare tutti i servizi scelti. Tutta la prenotazione è svolta da un solo operatore: il caso "colore con Giulia, piega con Marco" è fuori dalla prima versione.
4. Vede i **giorni e gli orari liberi**, calcolati dalle regole al punto 7.4. I giorni senza disponibilità appaiono disattivati.
5. Per confermare **accede con Google**. È l'unico metodo di accesso nella prima versione, ed è una scelta consapevole: chi non ha un account Google telefona. Alla prima prenotazione inserisce il **numero di telefono, obbligatorio**, e accetta l'informativa privacy. Per le volte successive telefono e consenso restano salvati.
6. **Conferma**: schermata di riepilogo con il link "aggiungi al calendario" (file .ics, il formato che calendario di Google, iPhone e Outlook sanno importare) ed email di conferma.
7. **Le mie prenotazioni**: da loggato il cliente vede gli appuntamenti futuri e può disdirli fino al limite di disdetta (predefinito 24 ore prima). Oltre il limite vede il numero del salone da chiamare.

Il cliente non può spostare un appuntamento: disdice e riprenota. Così l'interfaccia resta semplice.

Il login Google richiede per ogni salone un progetto su Google Cloud Console, con nome e dominio del salone e solo i permessi di base (openid, email, profile), che non richiedono la revisione di Google. La guida di setup deve descrivere questa procedura passo passo.

### 7.3 Come il widget si collega a un sito esistente

Siccome il login Google non funziona dentro un iframe e Safari blocca i cookie tra domini diversi, il percorso di prenotazione **gira sempre come pagina intera sul dominio del motore** (es. `prenota.nomesalone.it` o `nomesalone.it/prenota`).

Il widget sul sito esistente è quindi un punto d'ingresso: un pulsante "Prenota" con lo stile del salone, eventualmente con l'elenco dei servizi. Al clic apre il percorso di prenotazione, nella stessa scheda o in una nuova, con il servizio già selezionato se il cliente ne ha scelto uno. Il widget deve:
- funzionare incollando una sola riga di codice (un tag script) in qualunque sito HTML, WordPress compreso tramite il plugin minimo, e su Wix e simili tramite l'elemento "codice personalizzato";
- non rompere lo stile del sito che lo ospita, per esempio isolando il proprio CSS con lo Shadow DOM (una tecnica del browser per tenere separato lo stile di un componente dal resto della pagina);
- leggere colori e testi dalla configurazione del salone, servita dal motore.

Con la pagina vetrina il problema non esiste, perché vetrina e motore sono sullo stesso dominio.

### 7.4 Regole di disponibilità

- **Orari di apertura** settimanali del salone, con più fasce al giorno (es. 9:00-12:30 e 14:30-19:00).
- **Turni per operatore** settimanali, contenuti negli orari del salone. Un operatore può avere giorni liberi.
- **Servizi per operatore**: ogni operatore ha l'elenco dei servizi che sa fare.
- **Durata**: la durata di un appuntamento è la somma delle durate dei servizi scelti, così come le ha impostate il salone. L'appuntamento occupa l'operatore per tutta la durata e deve finire entro la fine del turno. Un colore da 90 minuti non compare alle 18:00 se l'operatore finisce alle 19:00.
- **Griglia orari**: gli orari di inizio proposti al cliente seguono una griglia configurabile, predefinita a 15 minuti.
- **Chiusure ed eccezioni**: chiusure del salone (ferie, festivi, giorni singoli) e assenze o pause del singolo operatore, impostabili per giorno o per fascia oraria.
- **Anticipo minimo** per prenotare online (predefinito 2 ore) e **finestra massima** (predefinita 60 giorni).
- **"Nessuna preferenza"**: il sistema assegna l'appuntamento a un operatore libero che fa quel servizio. Chi scegliere tra più operatori liberi lo decide il costruttore; un criterio ragionevole è chi ha meno appuntamenti quel giorno.
- **Nessuna sovrapposizione online**: due prenotazioni web non possono mai occupare lo stesso operatore nello stesso momento, nemmeno se arrivano contemporaneamente. Il controllo va fatto lato database con una transazione o un lock, non solo nell'interfaccia.
- **Sovrapposizione manuale**: dall'agenda il titolare può forzare una sovrapposizione, dopo un avviso esplicito.

Tutti i valori predefiniti sono modificabili dal pannello del salone.

### 7.5 Area riservata del salone

È lo strumento di lavoro quotidiano: aperta tutto il giorno su tablet o computer alla cassa. Deve funzionare bene al tocco e con il mouse, con pulsanti grandi e senza menu nascosti.

**Agenda del giorno (schermata principale dopo il login)**: una colonna per ogni operatore, ore in verticale. Gli appuntamenti web e quelli manuali si vedono allo stesso modo, i primi con un'etichetta "web". Navigazione tra giorni con frecce e pulsante "Oggi", più una **vista settimanale** per rispondere velocemente a domande come "giovedì ha posto?".

**Aggiungere un appuntamento**: si tocca uno spazio libero e si apre una scheda con uno o più servizi (che impostano la durata, modificabile a mano dal titolare per il singolo appuntamento), l'operatore (già scelto in base alla colonna), il nome del cliente e il telefono. Nome e telefono non sono obbligatori per gli appuntamenti manuali: al telefono a volte basta "la signora Rossi". Durante la digitazione del nome il sistema suggerisce i clienti già presenti in archivio, così telefono ed email si compilano da soli.

**Modificare, spostare, cancellare**: si tocca l'appuntamento e si cambiano orario, operatore o servizio, oppure lo si cancella. Se l'appuntamento era stato preso online, alla cancellazione o allo spostamento il cliente riceve un'email.

**Pulsante WhatsApp manuale**: su ogni appuntamento con un telefono, il pulsante "Invia promemoria" apre WhatsApp (su tablet o computer, tramite link wa.me) con il messaggio già scritto: nome del salone, giorno, ora, servizio. Il titolare deve solo premere invio. È presente sempre, a costo zero.

**Blocchi**: dall'agenda si possono bloccare fasce orarie per un operatore o per tutto il salone (pausa, impegno, ferie).

**Clienti**: un cliente inserito a mano e uno che prenota con Google sono lo stesso record se hanno lo stesso numero di telefono. Quando un cliente Google inserisce un telefono già presente in archivio, il sistema collega il suo account a quel record e lo storico resta unico. Elenco consultabile dei clienti, con nome, email, telefono e storico appuntamenti, e ricerca per nome o telefono. Serve a recuperare in fretta un contatto in caso di problemi. Esportazione in CSV.

**Impostazioni** gestibili dal titolare: servizi (nome, categoria, durata, prezzo indicativo, attivo o no), operatori (nome, foto facoltativa, turni, servizi), orari del salone, chiusure, regole (griglia, anticipo minimo, finestra massima, limite di disdetta), testi della vetrina (descrizione, indirizzo, contatti, link social), foto della vetrina.

**Accesso**: due ruoli, entrambi con email e password (password salvata cifrata con hash, recupero via email).
- **Titolare**: un account per salone, accede a tutto quello descritto in questa sezione.
- **Installatore**: account tecnico di chi installa e gestisce l'operatività. In più vede la configurazione d'installazione (7.7), la procedura di aggiornamento e l'esportazione completa del database. Il titolare non vede quella sezione, così non rompe per errore SMTP o login Google.

Gli account separati per singolo operatore sono fuori dalla prima versione.

**Notifiche al salone**: email al titolare per ogni nuova prenotazione o disdetta web. Nell'agenda aperta, i nuovi appuntamenti web compaiono senza ricaricare la pagina; basta un aggiornamento periodico ogni minuto circa.

### 7.6 Notifiche al cliente

- **Email automatiche** (canale base, sempre attivo): conferma di prenotazione, promemoria (predefinito 24 ore prima), conferma di disdetta, avviso di modifica o cancellazione da parte del salone. Inviate via SMTP con la casella email del salone o quella fornita dall'hosting.
- **Appuntamenti inseriti a mano**: se il cliente ha un'email in archivio riceve anche lui conferma e promemoria. Nella scheda dell'appuntamento c'è la casella "Invia email al cliente", attiva di default quando l'email è presente, che il titolare può disattivare.
- **Pulsante WhatsApp manuale** nell'agenda (vedi 7.5).
- **SMS o WhatsApp automatici**: non implementati nella prima versione, ma il codice deve prevedere un'interfaccia "canale di notifica". Aggiungere un fornitore (un gateway SMS o l'API WhatsApp Business tramite un intermediario) deve voler dire scrivere un nuovo modulo, senza cambiare il resto. Saranno un'opzione a pagamento da attivare per il singolo salone.

Il promemoria parte dall'operazione pianificata: cron se l'hosting lo offre, altrimenti pseudo-cron. Il sistema deve evitare invii doppi.

### 7.7 Personalizzazione per salone

Due livelli:

1. **Configurazione d'installazione**, gestita da chi installa: nome del salone, logo, colori principali, font tra alcune opzioni predefinite, dominio, credenziali SMTP, credenziali Google OAuth (il protocollo con cui Google conferma l'identità di chi accede), fuso orario. Si imposta nella procedura guidata e resta modificabile in una sezione riservata.
2. **Contenuti e regole**, gestiti dal titolare dal pannello (vedi Impostazioni in 7.5).

La vetrina, le pagine di prenotazione, le email e il widget usano gli stessi colori e lo stesso logo. Un nuovo salone si attiva senza modificare il codice.

### 7.8 Pagina vetrina

Una sola pagina, prima per il telefono, con:
- intestazione con logo e nome, foto principale e pulsante "Prenota ora" sempre ben visibile;
- breve descrizione del salone;
- servizi con prezzi indicativi, presi dal database;
- il team (operatori con foto, facoltativo);
- orari, presi dal database, con le chiusure straordinarie evidenziate;
- indirizzo con mappa, telefono, link a WhatsApp e Instagram;
- piè di pagina con informativa privacy, dati legali del salone (ragione sociale, partita IVA) e link all'area riservata.

Per la mappa: un'immagine statica con un link a Google Maps, oppure una mappa interattiva che si carica solo dopo un clic. In questo modo il sito usa solo cookie tecnici e non serve un banner cookie.

### 7.9 Installazione e aggiornamenti

- **Chi fa cosa**: il salone acquista a proprio nome dominio e hosting (es. Aruba o Hostinger). L'installatore installa, configura e gestisce la parte operativa: aggiornamenti, assistenza, configurazione tecnica. Anche il progetto Google Cloud e la casella email usata per l'invio sono intestati al salone, preferibilmente, e configurati dall'installatore. Così, se il salone cambia fornitore, tutto resta suo. La guida di setup copre quindi anche l'acquisto del dominio e dell'hosting, la configurazione del DNS e l'attivazione del certificato SSL.

- **Pacchetto di rilascio**: un file zip con tutto incluso, dipendenze comprese, da caricare via FTP.
- **Procedura guidata via browser** al primo accesso: verifica dei requisiti (versione PHP, estensioni), dati del database, creazione delle tabelle, account amministratore, configurazione del salone, test di invio email, istruzioni per Google OAuth e per il cron.
- **Aggiornamenti**: si carica la nuova versione e le modifiche al database vengono applicate da una voce del pannello ("Aggiorna"), con versioni del database numerate. I dati e la configurazione del salone stanno fuori dalla cartella del codice, così un aggiornamento non li sovrascrive.
- **Backup**: si affida ai backup dell'hosting. In più, dal pannello si può esportare l'intero database.

### 7.10 Privacy e sicurezza

- Testo modello di informativa privacy, con il salone come titolare, da personalizzare con i dati del salone.
- Consenso registrato con data alla prima prenotazione.
- Il cliente può chiedere dal suo profilo la cancellazione dei propri dati. Basta un pulsante che avvisa il salone via email: non serve una cancellazione automatica.
- Siccome l'installatore gestisce l'operatività e può accedere ai dati, ai fini GDPR è **responsabile del trattamento** per conto del salone. Va preparato un modello di nomina a responsabile (accordo di trattamento dati) da far firmare al salone. È un documento, non codice.
- Solo HTTPS (i certificati gratuiti degli hosting bastano), protezione CSRF sui moduli (contro le richieste inviate a nome dell'utente da un altro sito), query parametrizzate contro le SQL injection, limiti ai tentativi di login nell'area riservata.

### 7.11 Rilascio a tappe

Non c'è ancora un salone pilota né una scadenza, quindi si costruisce a tappe, ognuna utilizzabile da sola:

1. **Tappa 1, il pacchetto base**: motore di prenotazione con regole di disponibilità, percorso di prenotazione con login Google, agenda del giorno con inserimento e modifica manuale, impostazioni del titolare, email automatiche con cron o pseudo-cron, pulsante WhatsApp manuale, pagina vetrina, procedura guidata d'installazione. Basta per un salone senza sito.
2. **Tappa 2, i siti esistenti**: widget e plugin WordPress minimo.
3. **Tappa 3, le rifiniture**: vista settimanale, archivio clienti con esportazione CSV, procedura di aggiornamento dal pannello, esportazione completa del database, aggiornamento automatico dell'agenda per i nuovi appuntamenti web.

## 8. Decisioni prese insieme

- Architettura B: app PHP autonoma con widget e pagina vetrina.
- Pacchetto base = pagina vetrina brandizzata con prenotazione, per conquistare i saloni senza sito e la clientela più giovane. Integrazione con siti esistenti come caso secondario.
- Area riservata pensata come strumento quotidiano alla cassa, su tablet o computer, dove il titolare gestisce anche le prenotazioni telefoniche.
- Notifiche: email automatica come base, pulsante WhatsApp manuale sempre presente, SMS e WhatsApp automatici come estensione opzionale scelta dal titolare.
- Login cliente solo con Google, telefono obbligatorio.
- Dominio e hosting acquistati dal salone; installazione e operatività a carico dell'installatore.
- Una prenotazione può contenere più servizi; le durate dei servizi le imposta il salone.
- Nessun pilota né scadenza: rilascio a tappe.

## 9. Scelte fatte dal progettista (da verificare)

- Percorso di prenotazione sempre a pagina intera sul dominio del motore; widget come punto d'ingresso, non come iframe (vincolo di Google e Safari).
- Vetrina servita dall'app stessa e non come file HTML statico, così servizi e orari si aggiornano da soli.
- Nessun pagamento, nessuna caparra.
- Il cliente non sposta, disdice e riprenota.
- Due ruoli nell'area riservata: titolare e installatore.
- Durata di una prenotazione con più servizi = somma delle durate, con un solo operatore per tutta la prenotazione; il titolare può correggere la durata del singolo appuntamento in agenda.
- Clienti manuali e clienti Google uniti tramite numero di telefono.
- Clienti inseriti a mano con email: conferma e promemoria automatici, disattivabili per singolo appuntamento. Base giuridica: esecuzione del servizio richiesto, senza consenso marketing. Da far verificare a chi segue la parte legale.
- Progetto Google Cloud e casella email intestati al salone.
- Nessuna protezione tecnica della licenza (nessun controllo verso un server esterno) nella prima versione: i rapporti con il salone si regolano con il contratto. Modello di vendita (una tantum o canone) da decidere a parte.
- Ordine delle tappe di rilascio (7.11).
- Valori predefiniti: griglia 15 minuti, anticipo minimo 2 ore, finestra 60 giorni, disdetta fino a 24 ore prima, promemoria 24 ore prima.
- Solo italiano, testi raccolti per una futura traduzione.
- Mappa senza cookie di terze parti, per evitare il banner cookie.
- Per rendere possibile il futuro passaggio a un server centrale (approccio C): tutte le letture e scritture passano da un livello di accesso ai dati, non da query sparse nel codice, e la configurazione del salone è un oggetto unico caricato all'avvio. In futuro si potrà aggiungere un identificativo del salone senza riscrivere tutto. Il codice multi-salone non va costruito ora.

## 10. Lasciato al costruttore

Scelta delle librerie (ad esempio per email e OAuth, purché incluse nel pacchetto e compatibili con hosting condiviso). Struttura del codice e uso o meno di un micro-framework. Approccio al CSS e al JavaScript, mantenendo pagine leggere e veloci su rete mobile. Schema dettagliato del database. Strategia di test, con test automatici obbligatori almeno sul calcolo delle disponibilità e sulla prevenzione delle sovrapposizioni. Aspetto grafico esatto del template, dentro le indicazioni di 7.5 e 7.8. Criterio di assegnazione per "Nessuna preferenza".
