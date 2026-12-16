# Scarta e Vinci M&m

Gioco multiplayer di carte napoletane con puntate in fiches virtuali, in Laravel 12, Blade, CSS e JavaScript. Interfaccia italiana responsive, senza registrazione e senza dipendenze frontend da compilare.

## Avvio locale

Richiede PHP 8.5 con SQLite e Composer. Il Dockerfile usa la stessa versione di PHP del lock file.

```sh
composer install
cp .env.example .env
php artisan key:generate
php -r "file_exists('database/database.sqlite') || touch('database/database.sqlite');"
php artisan migrate
php artisan serve
```

Apri http://127.0.0.1:8000. Per simulare più giocatori usa browser o profili separati: ogni sessione identifica un giocatore per stanza. Le schede dello stesso browser condividono il giocatore.

## Flusso

- Crea una stanza inserendo il nome; ricevi un codice di 6 caratteri e un link da condividere.
- Gli amici entrano dal link o incollando il codice nella landing page.
- La stanza accoglie da 2 a 8 persone. Dopo la distribuzione, gli ingressi sono chiusi fino alla prossima mano.
- Il capotavolo distribuisce e scopre una carta centrale alla volta. Prima di ogni scoperta tutti i giocatori completano un giro di puntate; gli scarti sono automatici per tutti.
- Dopo la terza carta vengono mostrati risultati e mani finali. Il capotavolo può aprire una nuova mano nella stessa stanza.
- Si può lasciare la stanza nella lobby. Se esce il capotavolo, il controllo passa al primo giocatore rimasto. La stanza si elimina quando esce l'ultima persona.

## Puntate stile poker

Ogni nuovo giocatore riceve **1.000 fiches virtuali**, senza acquisti o prelievi. A ogni mano ogni partecipante paga una **quota di 10**; se il saldo è inferiore paga tutto e va all-in. Il saldo si conserva tra le mani. Con zero fiches si resta spettatori; per distribuire servono almeno due giocatori con saldo positivo.

Ci sono tre giri di puntate: dopo la distribuzione, dopo la prima scoperta e dopo la seconda. La terza scoperta chiude la mano. Nessuna carta può essere scoperta mentre ci sono azioni da completare.

Il segnalino mazziere (D) ruota tra i partecipanti a ogni mano. Si agisce in ordine dal giocatore successivo al mazziere; il capotavolo continua a gestire distribuzione e scoperte.

- **Check:** passa l'azione quando non ci sono fiches da chiamare.
- **Punta / rilancia:** minimo iniziale 10. Un rilancio completo deve almeno eguagliare l'ultimo rilancio completo. L'importo indicato è il totale impegnato nel giro, esclusa la quota iniziale.
- **Chiama:** aggiunge quanto manca per pareggiare la puntata, fino al saldo disponibile.
- **Passa:** rinuncia ai piatti della mano e conserva le fiches non ancora puntate.
- **All-in:** impegna il saldo residuo. Un aumento inferiore al minimo non riapre il rilancio a chi ha già agito finché gli aumenti cumulati non raggiungono il minimo. Chi aveva fatto check può rilanciare su un'apertura all-in incompleta.

Le puntate non chiamate vengono restituite. Se resta un solo giocatore, la mano termina e quel giocatore incassa senza mostrare le carte. Se tutti tranne uno sono all-in, non si aprono puntate senza un avversario che possa chiamare: si procede alle scoperte.

Ogni piatto viene assegnato **metà al Minimo e metà al Massimo**, oppure tutto al **Bingo**. Gli all-in con contributi diversi creano piatti separati: ciascuno viene assegnato soltanto tra i partecipanti non passati che hanno contribuito al relativo livello. Un Bingo con poche fiches non può vincere un piatto separato a cui non ha contribuito. I pareggi dividono la quota; la fiche dispari della divisione Minimo/Massimo va al Minimo, mentre quelle residue nei pareggi vengono assegnate in ordine dopo il mazziere.

La risposta finale elenca piatto principale, piatti separati, beneficiari e importi. Le mani passate restano riservate agli altri giocatori anche alla fine.

Le stanze si aggiornano ogni 2,5 secondi, senza WebSocket o processi worker. Con la pagina in background il polling rallenta. I giocatori restano nella stanza anche se chiudono il browser; al rientro dallo stesso browser recuperano il posto finché la sessione è valida. Se un giocatore si disconnette durante il proprio turno di puntata, occorre attendere il suo ritorno; non sono previsti timeout o fold automatici. Lo stesso vale per il capotavolo prima di una scoperta. In alternativa si può creare un'altra stanza.

## Regole concordate

Mazzo da 40 carte. Asso = 11; 2–7 = valore nominale; Fante = 8; Cavallo = 9; Re = 10. Ogni giocatore riceve 3 carte; altre 4 sono poste coperte al centro. Se una carta centrale appena scoperta ha lo stesso valore di una già scoperta sul tavolo, viene scartata e sostituita con una carta del mazzo residuo. Il controllo si ripete fino a ottenere un valore diverso da tutti quelli già scoperti, indipendentemente dal seme. Le sostituzioni non aggiungono giri di puntate: sul tavolo restano quattro carte scoperte con valori diversi. Ad ogni scoperta vengono scartate **tutte** le carte in mano con lo stesso valore, indipendentemente dal seme.

Totale = somma delle carte centrali scoperte + somma delle carte rimaste in mano.

Alla fine vincono il totale minimo e il massimo, come categorie separate. Se le tre carte iniziali di un giocatore corrispondono ai valori delle tre carte centrali, comprese le ripetizioni, quel giocatore fa **Bingo**, che prevale su entrambe le categorie. Tutti i pareggi condividono la vittoria.

Le mani altrui e le carte centrali ancora coperte non vengono inviate al client. Lo stato e le azioni sono verificati sul server, con controllo del capotavolo, protezione CSRF, limiti alle richieste e transazioni con blocco della stanza per ingressi e azioni. La scoperta include il numero di carte atteso, per impedire che un doppio clic scopra due carte.

## Deploy su Render Free

Sono inclusi `Dockerfile`, `render.yaml` e configurazione Apache. Non occorre eseguire npm. Non è stato eseguito alcun deploy da questo workspace.

1. Carica il progetto in un repository Git.
2. Non occorre creare un database esterno: questa versione usa un file SQLite nel container.
3. In Render crea un **Blueprint** collegato al repository, oppure un **Web Service** con runtime Docker, piano Free e health check `/up`.
4. Imposta queste variabili:

| Variabile | Valore |
| --- | --- |
| `APP_KEY` | Genera una volta con `php artisan key:generate --show` e conserva il valore. |
| `APP_URL` | URL HTTPS assegnato da Render, senza slash finale. |
| `DB_CONNECTION` | `sqlite` (già impostato nel Dockerfile e nel Blueprint). |
| `DB_DATABASE` | `/var/www/html/storage/app/min-max.sqlite` (già impostato nel Blueprint; è il percorso predefinito dell'entrypoint). |
| `SESSION_SECURE_COOKIE` | `true` (già impostato nel Blueprint). |

Il container ascolta sulla variabile `PORT` fornita da Render. All'avvio crea il file SQLite se non esiste, imposta i permessi di scrittura per Apache, compila la configurazione e le viste, applica le migrazioni e avvia Apache. Un file esistente non viene svuotato. Se usi un Web Service manuale, inserisci anche le variabili elencate come già impostate nel Blueprint.

**Aggiornamento di un servizio già configurato:** in Render → Environment cambia `DB_CONNECTION` da `pgsql` a `sqlite`, imposta `DB_DATABASE` al percorso indicato e rimuovi `DB_URL` e `DB_SSLMODE`. Le variabili già salvate su Render prevalgono sui valori del Dockerfile: caricare il nuovo codice da solo non cambia `DB_CONNECTION`. Se presente, un vecchio `DB_URL` viene comunque ignorato quando il driver scelto è SQLite. Il file locale `render-variables.env` è aggiornato per l'importazione; completa `APP_URL` e conserva l'eventuale `APP_KEY` già impostata su Render.

**Persistenza su Render Free:** SQLite è una scelta temporanea per provare il gioco. Il filesystem è effimero: stanze, partite e fiches si perdono quando il container riparte, viene aggiornato o sospeso. Documentazione: https://render.com/docs/free. In locale il file rimane disponibile tra gli avvii. SQLite usa WAL, attesa dei blocchi di 5 secondi e transazioni `IMMEDIATE` per serializzare gli accessi simultanei e proteggere posti e puntate.

Per passare successivamente a PostgreSQL, imposta `DB_CONNECTION=pgsql` e `DB_URL` con una connection string reale; imposta `DB_SSLMODE` secondo il provider e rimuovi `DB_DATABASE` di SQLite. Il driver PostgreSQL è già presente nell'immagine Docker. Questo cambio crea le tabelle nel nuovo database ma non trasferisce automaticamente i dati del file SQLite.

Le stanze occupate restano archiviate nel database: non è prevista una scadenza automatica. Questa versione non include account, chat, puntate in denaro, ricariche di fiches o classifiche persistenti.

## Verifica

```sh
php artisan test
node --check public/js/game.js
```

I test coprono lobby, limite di otto giocatori, carte riservate e senza duplicati, scarti, punteggi, Bingo e pareggi. Le puntate sono verificate per turni, importi invalidi, richieste duplicate o fuori sequenza, quote iniziali, tutti i tre giri, saldo persistente, fold, restituzioni, all-in, piatti separati, Bingo limitato ai piatti pertinenti, riapertura dei rilanci, fiches dispari e spettatori. Sono incluse 24 simulazioni con otto giocatori che controllano la conservazione delle fiches dopo ogni azione.

La versione precedente alle puntate è stata verificata anche nel browser a 390 px e 1440 px. La prova browser aggiuntiva per le puntate non è stata eseguita perché l'autorizzazione è stata rifiutata. I test automatizzati usano SQLite in memoria; il cambio di configurazione a SQLite è verificato anche con un file e processi separati. Docker non è installato in questo ambiente, quindi la build del container va verificata su Render.

## File principali

- `app/Http/Controllers/GameController.php`: lobby, autorizzazioni, transazioni e API.
- `app/Services/BettingGame.php`: turni di puntata, scarti, punteggi, piatti separati e assegnazione delle fiches.
- `resources/views/game.blade.php`: landing, tavolo, inviti e regolamento.
- `public/css/game.css`: layout desktop e smartphone.
- `public/js/game.js`: interazione e sincronizzazione.
- `tests/Feature/GameTest.php`: test del gioco.
- `tests/Feature/BettingTest.php`: test di puntate, saldi e piatti.

La nuova migrazione aggiunge i campi per fiches e puntate. In locale applicarla con `php artisan migrate`; su Render l’entrypoint Docker la esegue automaticamente al deploy.

## Statistiche admin

Imposta `ADMIN_PASSWORD` (almeno 16 caratteri, una password lunga e casuale) nelle variabili ambiente di Render, poi esegui il deploy. Non modificare `APP_KEY`. Apri `https://TUO-SITO/admin` e accedi con la password scelta. In locale configura la stessa variabile in `.env`. Senza password valida il pannello è disabilitato. Il login è limitato a 5 tentativi al minuto per IP, dura un’ora e viene revocato se cambi password.

Il pannello mostra ingressi, stanze create e mani avviate per giorno italiano; elenca nickname, stanza, ingresso, ultima attività, uscita esplicita e mani cumulative per partecipazione. Puoi filtrare per giorno e nickname, con 50 righe per pagina. Il conteggio degli attivi considera le richieste al gioco negli ultimi 60 secondi: una scheda in background potrebbe non risultare attiva. Chi chiude il browser non registra un’uscita esplicita.

Lo storico resta dopo l’uscita dal tavolo e l’eliminazione della stanza. Nessun IP o token dei giocatori viene incluso nello storico. I nickname non identificano persone uniche. I record già presenti vengono importati dalla migrazione, senza ricostruire mani o attività passate. Su Render Free tutto lo storico si perde insieme al file SQLite ai riavvii/deploy. Non occorre un disco persistente per la modalità scelta.
