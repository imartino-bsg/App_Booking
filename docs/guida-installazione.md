# Guida all'installazione

Questa guida è per chi installa le prenotazioni online per conto di un salone. Accompagna passo passo dall'acquisto di dominio e hosting fino al primo appuntamento, e spiega come aggiornare il programma a una nuova versione. Non serve saper programmare: bastano il pannello di controllo dell'hosting, un programma per il trasferimento dei file e un browser.

Un principio vale per tutta la guida: **tutto ciò che si acquista o si crea va intestato al salone**, non all'installatore. Dominio, hosting, casella email e progetto Google sono del salone; l'installatore ne riceve l'accesso per configurarli e gestirli. Così, se un giorno il salone cambia fornitore, non perde nulla e non deve chiedere niente a nessuno.

## Prima di cominciare: cosa serve

- Un indirizzo email del titolare, da usare per gli acquisti e per l'account Google del salone.
- I dati di fatturazione del salone (ragione sociale, partita IVA, indirizzo) e un metodo di pagamento intestato al salone.
- Il logo del salone in formato JPG, PNG o WebP (facoltativo, si può aggiungere anche dopo).
- Il pacchetto di rilascio, cioè il file `app-booking-<versione>.zip`.
- Un programma FTP (File Transfer Protocol, il sistema per trasferire file su un server) come FileZilla, oppure il file manager del pannello dell'hosting.

Tempo indicativo: un'ora e mezza la prima volta, escluse le attese per l'attivazione del dominio e del certificato.

## 1. Acquisto di dominio e hosting

Il dominio è l'indirizzo del sito (per esempio `salonerosa.it`); l'hosting è lo spazio sul server dove il programma gira. Si comprano di solito insieme, dallo stesso fornitore. Le istruzioni seguono Aruba e Hostinger, i due fornitori più usati; con altri il procedimento è simile.

Il piano da scegliere deve essere **Linux, con PHP 8.1 o superiore e almeno un database MySQL o MariaDB**. Non servono piani "WordPress" o costruttori di siti: va bene il piano di hosting condiviso più semplice che offra PHP e MySQL.

1. Accedi al sito del fornitore con l'email del titolare e crea l'account cliente **a nome del salone**, con i suoi dati di fatturazione.
2. Cerca il dominio desiderato e verificane la disponibilità. Per un salone italiano un dominio `.it` è la scelta più naturale.
3. Aggiungi al carrello un piano di hosting Linux:
   - su **Aruba**, un piano "Hosting Linux" (per esempio Easy o Advanced) con database MySQL incluso;
   - su **Hostinger**, un piano di web hosting condiviso (per esempio Premium o Business), che comprende sempre PHP e MySQL.
4. Completa l'acquisto. Per i domini `.it` il registro italiano può chiedere di confermare i dati dell'intestatario via email: avvisa il titolare di controllare la posta e di cliccare sul link.
5. Fatti dare dal titolare l'accesso al pannello, oppure, se il fornitore lo prevede, aggiungi il tuo account come collaboratore o gestore tecnico. Non chiedere di trasferire l'intestazione a te.

L'attivazione richiede da pochi minuti a qualche ora. Nel frattempo si può preparare il progetto Google (capitolo 7), che non dipende dall'hosting.

## 2. Indirizzo del sito: dominio, sottodominio o cartella

Il programma può stare in tre posti diversi. Decidilo adesso, perché da questa scelta dipende l'indirizzo da inserire nella procedura guidata e nella console di Google.

- **Dominio principale** (`https://www.salonerosa.it`): la scelta più comune per un salone che non ha già un sito. I file vanno nella cartella principale del sito (di solito `public_html` su Hostinger, `www.salonerosa.it` o la radice dello spazio su Aruba).
- **Sottodominio** (`https://prenota.salonerosa.it`): utile se il salone ha già un sito sul dominio principale e vuole tenerlo. Va creato dal pannello e richiede una voce DNS (Domain Name System, l'"elenco telefonico" che collega un nome di dominio al server giusto).
- **Cartella** (`https://www.salonerosa.it/prenota`): i file vanno in una sottocartella del sito esistente. Non richiede modifiche al DNS.

Per creare un sottodominio:

1. Nel pannello cerca la voce "Sottodomini" (su Hostinger è in "Domini › Sottodomini"; su Aruba nel pannello di gestione del dominio, sezione DNS o "Gestione sottodomini", a seconda del piano).
2. Scrivi il nome (per esempio `prenota`) e indica come cartella di destinazione una cartella nuova e vuota.
3. Se il dominio è gestito dallo stesso fornitore, il pannello crea da solo la voce DNS. Se il dominio è registrato altrove, aggiungi presso quel fornitore un record di tipo A (o CNAME) che punta all'hosting, con i valori indicati dal pannello.
4. Le modifiche al DNS possono richiedere fino a 24 ore per propagarsi, anche se di solito bastano pochi minuti.

## 3. Certificato SSL gratuito

L'SSL (Secure Sockets Layer, oggi più precisamente TLS) è il certificato che fa comparire il lucchetto nel browser e l'indirizzo che inizia con `https://`. Il programma funziona **solo in HTTPS** (HyperText Transfer Protocol Secure, la versione cifrata del protocollo con cui il browser scarica le pagine): il file `.htaccess` incluso nel pacchetto reindirizza in automatico ogni visita in chiaro verso la versione sicura, e i cookie dell'area riservata viaggiano solo su connessioni cifrate. Per questo il certificato va attivato **prima** di avviare la procedura guidata.

1. **Hostinger**: nel pannello apri "Sicurezza › SSL" (o la scheda del sito) e installa il certificato gratuito sul dominio e, se c'è, sul sottodominio. Di solito è già attivo dopo l'acquisto.
2. **Aruba**: nel pannello di controllo dell'hosting cerca la voce "Certificati SSL" e attiva il certificato gratuito DV (Domain Validation, cioè a convalida del solo dominio: è il tipo gratuito e basta per questo uso) per il dominio. Su alcuni piani va richiesto esplicitamente e l'emissione può richiedere qualche ora.
3. Verifica aprendo `https://` seguito dal tuo indirizzo: il browser deve mostrare il lucchetto senza avvisi.

Se il certificato copre solo `www.salonerosa.it` e non `salonerosa.it` (o viceversa), usa nella procedura guidata la forma coperta dal certificato.

## 4. Creazione del database

1. Nel pannello cerca la voce "Database MySQL" (Hostinger: "Database › Gestione"; Aruba: "Database MySQL" o "MySQL Manager").
2. Crea un nuovo database e un utente con una password lunga e casuale. Annota quattro dati, che serviranno al passo 2 della procedura guidata:
   - **server** (o host): su Hostinger di solito `localhost`; su Aruba il pannello indica un indirizzo specifico, per esempio `sql123.aruba.it` o simile — usa esattamente quello mostrato;
   - **nome del database**;
   - **utente**;
   - **password**.
3. Assicurati che l'utente abbia tutti i permessi sul database (sul pannello di Hostinger è automatico; su Aruba controlla che l'utente sia associato al database).

Il database deve essere vuoto: le tabelle le crea la procedura guidata.

## 5. Caricamento dei file

Il pacchetto zip contiene tutti i file del programma direttamente alla sua radice (non c'è una cartella in più da aprire), comprese le librerie necessarie: sull'hosting non serve installare nient'altro.

**Con il file manager del pannello** (il modo più rapido):

1. Apri il file manager e vai nella cartella scelta al capitolo 2.
2. Carica il file zip e usa la funzione "Estrai" del file manager.
3. Controlla che nella cartella ci siano `index.php`, `.htaccess` e le cartelle `assets`, `data`, `src`, `templates`, `vendor`. Il file `.htaccess` inizia con un punto e alcuni file manager lo nascondono: attiva la visualizzazione dei file nascosti per verificarne la presenza.
4. Cancella il file zip dalla cartella del sito.

**Con un programma FTP**:

1. Estrai lo zip sul tuo computer.
2. Collegati all'hosting con i dati FTP mostrati nel pannello (server, utente, password; preferisci la connessione cifrata FTPS (FTP protetto da SSL/TLS) o SFTP (SSH File Transfer Protocol, il trasferimento file su connessione SSH, Secure Shell), se disponibile).
3. Carica tutto il contenuto della cartella estratta nella cartella del sito, compreso il file nascosto `.htaccess`.

> **Attenzione: avvia la procedura guidata subito dopo il caricamento.** Finché l'installazione non è completata, chiunque apra l'indirizzo del sito può avviare la procedura guidata `/install` e configurare il programma al posto tuo. Appena finito il caricamento passa al capitolo 6 senza pause: tieni a portata di mano i dati del database (capitolo 4), della casella email (capitolo 8) e, se già pronti, di Google (capitolo 7). Se devi interrompere, non lasciare i file sull'hosting: cancellali e ricaricali quando sei pronto a completare l'installazione.

La cartella `data/` deve essere scrivibile dal programma: lì vengono salvati la configurazione, i loghi, le foto e il file che coordina i promemoria. Su quasi tutti gli hosting i permessi predefiniti vanno bene; se la procedura guidata segnala il contrario, imposta la cartella a 755 (o 775) dal file manager o dal programma FTP. La cartella contiene un proprio `.htaccess` che impedisce di aprirne i file dal browser: non cancellarlo.

## 6. Procedura guidata `/install`

Apri nel browser l'indirizzo del sito seguito da `/install` (per esempio `https://www.salonerosa.it/install`). Visitando un qualunque altro indirizzo del sito prima dell'installazione si viene comunque portati lì. I dati inseriti sono conservati sul server, nella sessione di lavoro, fino alla fine della procedura (non nel browser, che tiene solo il cookie tecnico della sessione), e si può tornare ai passi già completati cliccandone il nome in alto. La configurazione viene scritta solo all'ultimo passo.

1. **Requisiti del server.** Il programma controlla la versione di PHP (almeno 8.1), le estensioni `pdo_mysql`, `openssl`, `mbstring`, `curl` e `fileinfo`, che la cartella `data/` sia scrivibile e che la riscrittura degli indirizzi (il modulo `mod_rewrite` del server web) funzioni. Ogni punto mancante è segnato in rosso con l'indicazione su cosa fare; il pulsante «Avanti» compare solo quando è tutto a posto. Versione di PHP ed estensioni si scelgono nel pannello (Hostinger: "Avanzate › Configurazione PHP"; Aruba: "Versione PHP" nel pannello dell'hosting).
2. **Database.** Inserisci i quattro dati annotati al capitolo 4. Al clic su «Avanti» il programma prova a collegarsi; se non ci riesce mostra il messaggio «Connessione al database non riuscita» seguito dalla spiegazione tecnica (per esempio «Access denied», che indica utente o password sbagliati). Se la connessione riesce, crea subito le tabelle.
3. **Account.** Crea due account per l'area riservata, ognuno con la sua email e una password di almeno 10 caratteri: quello dell'**installatore**, che vede anche la sezione tecnica, e quello del **titolare**. Le due email devono essere diverse. Comunica al titolare la sua password di persona o per telefono, mai nella stessa email che contiene l'indirizzo del sito; potrà cambiarla quando vuole con «Password dimenticata?».
4. **Salone.** Nome del salone, colore principale, colore d'accento, font (Moderno, Elegante o Classico), logo facoltativo, indirizzo del sito e fuso orario. L'indirizzo è quello scelto al capitolo 2, con `https://` e senza barra finale (`https://www.salonerosa.it` oppure `https://www.salonerosa.it/prenota`); il programma lo propone già compilato. Il fuso orario predefinito è `Europe/Rome`.
5. **Email.** I dati del server SMTP della casella del salone (vedi capitolo 8). Prima di proseguire usa «Invia email di prova»: arriva un messaggio all'email dell'installatore. Se non arriva entro qualche minuto controlla anche lo spam, poi rivedi server, porta e password. Il campo password si svuota dopo ogni invio per sicurezza: se lo lasci vuoto resta valida quella già inserita.
6. **Accesso con Google.** Incolla il client ID e il client secret creati al capitolo 7. La pagina mostra l'indirizzo di reindirizzamento da copiare nella console di Google. Se il progetto Google non è ancora pronto puoi lasciare vuoti i campi e completarli più tardi dalla sezione tecnica, ma fino ad allora i clienti non possono prenotare online.
7. **Riepilogo e cron.** Controlla i dati e annota il comando mostrato per il cron (capitolo 9). Il pulsante «Completa installazione» crea gli account, salva la configurazione in `data/config.php` e porta alla pagina di accesso dell'area riservata.

Da questo momento l'indirizzo `/install` non esiste più (risponde «Pagina non trovata»): nessuno può rifare l'installazione sopra quella esistente. Le impostazioni dei passi 4, 5 e 6 restano modificabili dall'installatore nell'area riservata, voce «Tecnico».

Se il passo finale segnala che nel database ci sono già degli account, vuol dire che è stato usato un database non vuoto, per esempio dopo un tentativo interrotto: crea un database nuovo (oppure svuota quello esistente dal pannello) e ripeti il passo 2.

## 7. Accesso con Google: il progetto Google Cloud

I clienti prenotano entrando con il proprio account Google; il programma conserva solo il nome, l'email e un identificativo dell'account. Per farlo serve un "client OAuth" (OAuth è il protocollo con cui Google conferma l'identità di chi accede a un sito, senza che il sito veda mai la password). Si crea gratuitamente nella console di Google Cloud, **con l'account Google del salone**.

1. Accedi a `https://console.cloud.google.com` con l'account Google del salone (se non esiste, crealo con l'email del titolare). Accetta i termini di servizio.
2. Dal selettore in alto crea un **nuovo progetto** chiamato come il salone (per esempio "Salone Rosa prenotazioni").
3. Apri "API e servizi › Schermata consenso OAuth" (nelle versioni più recenti della console la voce si chiama "Google Auth Platform › Branding"):
   - tipo di utenti: **Esterno**;
   - nome dell'app: il **nome del salone**, così il cliente vede chiaramente a chi sta dando l'accesso;
   - email di assistenza: quella del salone;
   - logo: il logo del salone (facoltativo; caricare un logo può richiedere una verifica da parte di Google, che si può evitare lasciandolo vuoto);
   - **domini autorizzati**: il dominio del salone (per esempio `salonerosa.it`), senza `https://` e senza `www`;
   - link alla home page e all'informativa privacy: l'indirizzo del sito e l'indirizzo del sito seguito da `/privacy`;
   - email di contatto dello sviluppatore: quella dell'installatore o del salone.
4. Negli **ambiti** (scope) aggiungi soltanto `openid`, `email` e `profile`. Non serve altro: sono ambiti "non sensibili" e non richiedono la verifica di Google.
5. Apri "API e servizi › Credenziali" (o "Google Auth Platform › Client"), scegli «Crea credenziali › ID client OAuth» e come tipo di applicazione **Applicazione web**.
   - Nome: per esempio "Sito prenotazioni".
   - **URI di reindirizzamento autorizzati** (URI, Uniform Resource Identifier: qui significa semplicemente l'indirizzo web a cui Google rimanda il cliente dopo l'accesso): incolla l'indirizzo mostrato al passo 6 della procedura guidata, cioè l'indirizzo del sito seguito da `/auth/google/callback` (per esempio `https://www.salonerosa.it/auth/google/callback`). Deve coincidere esattamente, `https` e `www` compresi.
6. Salva: Google mostra il **client ID** e il **client secret**. Copiali nel passo 6 della procedura guidata (o nella sezione tecnica). Il client secret è una password: non inviarlo per email e non lasciarlo in documenti condivisi.
7. Torna alla schermata di consenso (o "Pubblico") e clicca **Pubblica app** per passare dallo stato "Test" a "In produzione". Finché l'app è in test possono accedere solo gli account aggiunti a mano come tester; dopo la pubblicazione chiunque abbia un account Google può prenotare.

Prova subito: apri il sito da un telefono, inizia una prenotazione e accedi con un account Google qualunque. Se Google risponde con l'errore `redirect_uri_mismatch`, l'URI del punto 5 non coincide con l'indirizzo del sito.

## 8. Casella email del salone per l'invio (SMTP)

Conferme, promemoria e avvisi partono dalla casella email del salone tramite SMTP (Simple Mail Transfer Protocol, il protocollo con cui i programmi inviano la posta). Conviene creare una casella sul dominio del salone, per esempio `prenotazioni@salonerosa.it` o `info@salonerosa.it`: le email arrivano più facilmente in posta in arrivo e non nello spam, e il cliente riconosce subito il mittente.

1. Crea la casella dal pannello (Hostinger: "Email"; Aruba: "Gestione email" / "Caselle PEO", dove PEO sta per Posta Elettronica Ordinaria, la normale casella email da non confondere con la PEC, Posta Elettronica Certificata), intestata al salone, con una password lunga.
2. Inserisci nella procedura guidata (passo 5) i parametri del fornitore. Questi sono i valori tipici, **da verificare nel pannello** perché i fornitori a volte li cambiano:

| | Aruba | Hostinger |
|---|---|---|
| Server SMTP | `smtps.aruba.it` | `smtp.hostinger.com` |
| Porta | 465 | 465 |
| Sicurezza | SSL/TLS | SSL/TLS |
| Utente | indirizzo email completo | indirizzo email completo |
| Password | password della casella | password della casella |

   L'email del mittente deve essere la stessa casella usata come utente: molti server rifiutano di inviare a nome di un indirizzo diverso. Come nome del mittente usa il nome del salone.
3. Usa «Invia email di prova» e controlla che il messaggio arrivi.
4. Se il dominio è gestito dallo stesso fornitore della casella, i record SPF e DKIM (che certificano ai destinatari che le email partono davvero dal dominio del salone) sono di solito già impostati. Se il DNS è gestito altrove, aggiungili seguendo le indicazioni del pannello email: riducono molto il rischio che le email finiscano nello spam.

## 9. Operazione pianificata (cron)

Il cron è il servizio dell'hosting che esegue un comando a orari fissi. Il programma lo usa per inviare i promemoria agli orari giusti. Il comando da pianificare è mostrato all'ultimo passo della procedura guidata e nella sezione tecnica, ed è del tipo:

```
php /percorso/del/sito/bin/cron.php
```

Va eseguito **ogni 15 minuti** (in formato cron: `*/15 * * * *`).

1. **Hostinger**: nel pannello apri "Avanzate › Cron Jobs", scegli il tipo "PHP" (o "Personalizzato"), incolla il comando o il percorso dello script `bin/cron.php` e imposta l'intervallo "ogni 15 minuti".
2. **Aruba**: sui piani che lo prevedono, la voce si trova nel pannello dell'hosting come "Operazioni pianificate" o "Cron". Imposta lo stesso comando ogni 15 minuti. **Su alcuni piani base Aruba la funzione non c'è**: in quel caso non serve fare nulla, perché il programma ha un ripiego (pseudo-cron) che invia i promemoria in coda quando qualcuno visita il sito o usa l'area riservata. In un salone con l'agenda aperta alla cassa le visite sono frequenti e il promemoria parte con pochi minuti di ritardo al massimo.

Il programma evita gli invii doppi anche quando cron e pseudo-cron lavorano insieme, quindi non c'è rischio a tenerli entrambi.

## 10. Primi passi del titolare

Accedi all'area riservata (`/admin/login`) con l'account del titolare insieme a lui, possibilmente sul tablet o sul computer della cassa, e compilate insieme le impostazioni nell'ordine indicato: ogni voce usa quelle precedenti.

1. **Servizi**: nome, categoria (per esempio Donna, Uomo), durata in minuti e prezzo indicativo di ciascun servizio. La durata conta: è quella che il programma usa per calcolare gli orari liberi.
2. **Operatori**: le persone che lavorano in salone, con i servizi che ciascuno sa fare e, se il titolare vuole, una foto per la vetrina.
3. **Orari**: gli orari di apertura del salone per ogni giorno della settimana, poi i turni di ogni operatore (dalla pagina Operatori), che devono stare dentro gli orari del salone.
4. **Chiusure**: ferie e chiusure straordinarie già note.
5. **Regole**: griglia degli orari (predefinita 15 minuti), anticipo minimo per prenotare (2 ore), finestra massima (60 giorni), limite per la disdetta (24 ore prima) e anticipo del promemoria (24 ore prima).
6. **Vetrina**: descrizione del salone, indirizzo, telefono, WhatsApp, Instagram, dati legali (ragione sociale e partita IVA, che compaiono anche nell'informativa privacy) e foto principale.

Infine fate una prenotazione di prova dal telefono, come farebbe un cliente, e verificate che arrivino le email di conferma al cliente e al salone. Poi cancellatela dall'agenda.

Ricorda al titolare che l'informativa privacy (`/privacy`) è un modello: va letta e, se serve, adattata con il suo consulente. Prima di cominciare a gestire i dati per conto del salone, fai firmare la nomina a responsabile del trattamento (il modello è nel file `docs/modello-nomina-responsabile.md`).

## 11. Aggiornamento a una nuova versione

La configurazione, i loghi, le foto e tutti i dati del salone stanno nella cartella `data/` e nel database, mai tra i file del programma. Un aggiornamento sostituisce solo i file del programma.

1. Fai un backup: dal pannello dell'hosting scarica una copia del database (esportazione da phpMyAdmin o dalla funzione di backup del fornitore) e una copia della cartella `data/`.
2. Annota la versione installata e la versione del database, che trovi nell'area riservata alla voce «Tecnico».
3. Estrai sul tuo computer lo zip della nuova versione.
4. Carica via FTP o file manager tutti i file e le cartelle della nuova versione, sovrascrivendo quelli esistenti. La cartella `data/` del pacchetto contiene solo il file `.htaccess` e puoi saltarla, perché quella sul server ce l'ha già; caricarla non cancella nulla. Non eliminare mai la cartella `data/` del server e non sostituirla con quella del pacchetto.
5. Se nella nuova versione sono stati eliminati dei file, cancellali anche dal server: le note di rilascio li elencano.
6. Accedi all'area riservata con l'account dell'installatore e apri «Tecnico». Controlla che compaia la nuova versione.
7. Se la nuova versione porta modifiche al database, in «Tecnico» compare il riquadro «Aggiornamento del database disponibile» con l'elenco dei file e il pulsante «Aggiorna database»: premilo una volta e attendi l'esito («Database aggiornato: …»). Finché non lo fai, in cima a ogni pagina dell'area riservata resta l'avviso «Aggiornamento del database in sospeso» (il titolare legge «contatta il tecnico») e, ogni volta che un utente collegato apre una pagina dell'area riservata, il registro degli errori di PHP lo annota (le pagine pubbliche del sito non lo segnalano). Se l'aggiornamento si interrompe o dà errore, i dettagli sono nel registro degli errori: puoi premere di nuovo il pulsante, le modifiche già fatte non vengono ripetute.
8. Fai una prenotazione di prova.

Se qualcosa va storto, ricarica i file della versione precedente e, se il database è stato modificato, ripristina il backup del punto 1.

## Cartella delle sessioni (`data/sessions`)

Gli accessi all'area riservata e dei clienti sono tenuti in file dentro `data/sessions`, creata dal programma con permessi `0750` (leggibile solo dall'utente dell'hosting). È normale che contenga molti file piccoli: PHP cancella da solo quelli scaduti. Se la cartella diventa molto grande o vuoi far uscire tutti, puoi svuotarla via FTP o dal file manager (cancella i file dentro, non la cartella): chi era collegato dovrà solo accedere di nuovo. Se l'FTP non ti lascia cancellare quei file (sono stati creati dal server web con un altro utente), chiedi al supporto dell'hosting di svuotare la cartella o di correggerne i permessi.

## Problemi frequenti

- **La pagina mostra un elenco di file o un errore 500 subito dopo il caricamento**: manca il file `.htaccess` o il piano non usa Apache. Ricaricalo e verifica che sia visibile nel file manager.
- **Il browser segnala che il sito non è sicuro**: il certificato SSL non è ancora attivo o non copre l'indirizzo usato (capitolo 3).
- **«Connessione al database non riuscita»**: controlla server, nome, utente e password; su Aruba il server non è quasi mai `localhost`.
- **Le email non arrivano**: prova con «Invia email di prova» dalla sezione tecnica; controlla lo spam e che il mittente coincida con la casella usata come utente.
- **Google risponde `redirect_uri_mismatch`**: l'URI di reindirizzamento nella console di Google non coincide con l'indirizzo del sito più `/auth/google/callback`.
- **Google mostra «Accesso bloccato: l'app non è verificata» o accetta solo alcuni account**: l'app è ancora in stato "Test" oppure sono stati aggiunti ambiti diversi da `openid`, `email` e `profile` (capitolo 7, punti 4 e 7).
- **I promemoria arrivano in ritardo**: il cron non è pianificato e nelle ore senza visite lo pseudo-cron non parte. Pianifica il cron se il piano lo consente.
