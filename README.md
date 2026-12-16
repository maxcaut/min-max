# Min-Max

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

Mazzo da 40 carte. Asso = 11; 2–7 = valore nominale; Fante = 8; Cavallo = 9; Re = 10. Ogni giocatore riceve 3 carte; altre 3 sono poste coperte al centro. Ad ogni scoperta vengono scartate **tutte** le carte in mano con lo stesso valore, indipendentemente dal seme.

Totale = somma delle carte centrali scoperte + somma delle carte rimaste in mano.

Alla fine vincono il totale minimo e il massimo, come categorie separate. Se le tre carte iniziali di un giocatore corrispondono ai valori delle tre carte centrali, comprese le ripetizioni, quel giocatore fa **Bingo**, che prevale su entrambe le categorie. Tutti i pareggi condividono la vittoria.

Le mani altrui e le carte centrali ancora coperte non vengono inviate al client. Lo stato e le azioni sono verificati sul server, con controllo del capotavolo, protezione CSRF, limiti alle richieste e transazioni con blocco della stanza per ingressi e azioni. La scoperta include il numero di carte atteso, per impedire che un doppio clic scopra due carte.

## Deploy su Render Free

Sono inclusi `Dockerfile`, `render.yaml` e configurazione Apache. Non occorre eseguire npm. Non è stato eseguito alcun deploy da questo workspace.

1. Carica il progetto in un repository Git.
2. Crea un database PostgreSQL esterno e copia la sua connection string. Puoi utilizzare il servizio che preferisci; verifica disponibilità e limiti del suo piano gratuito.
3. In Render crea un **Blueprint** collegato al repository, oppure un **Web Service** con runtime Docker, piano Free e health check `/up`.
4. Imposta queste variabili:

| Variabile | Valore |
| --- | --- |
| `APP_KEY` | Genera una volta con `php artisan key:generate --show` e conserva il valore. |
| `APP_URL` | URL HTTPS assegnato da Render, senza slash finale. |
| `DB_URL` | Connection string PostgreSQL completa, comprese credenziali e database. |
| `DB_CONNECTION` | `pgsql` (già impostato nel Dockerfile). |
| `DB_SSLMODE` | `require` (già impostato nel Blueprint). |
| `SESSION_SECURE_COOKIE` | `true` (già impostato nel Blueprint). |

Il container ascolta sulla variabile `PORT` fornita da Render. All'avvio verifica le variabili obbligatorie, compila la configurazione e le viste, applica le migrazioni e avvia Apache. Se usi un Web Service manuale, inserisci anche le variabili elencate come già impostate nel Blueprint.

**Non usare SQLite su Render Free:** il filesystem è effimero e i dati locali si perdono a ogni riavvio, redeploy o sospensione. Render sospende un servizio Free dopo 15 minuti senza traffico; il primo accesso successivo può richiedere circa un minuto. Documentazione: https://render.com/docs/free. Il PostgreSQL esterno conserva stanze e mani; la stessa `APP_KEY` mantiene leggibili le sessioni cookie attraverso i deploy. Cambiarla disconnette i giocatori.

Le stanze occupate restano archiviate nel database: non è prevista una scadenza automatica. Questa versione non include account, chat, puntate in denaro, ricariche di fiches o classifiche persistenti.

## Verifica

```sh
php artisan test
node --check public/js/game.js
```

I test coprono lobby, limite di otto giocatori, carte riservate e senza duplicati, scarti, punteggi, Bingo e pareggi. Le puntate sono verificate per turni, importi invalidi, richieste duplicate o fuori sequenza, quote iniziali, tutti i tre giri, saldo persistente, fold, restituzioni, all-in, piatti separati, Bingo limitato ai piatti pertinenti, riapertura dei rilanci, fiches dispari e spettatori. Sono incluse 24 simulazioni con otto giocatori che controllano la conservazione delle fiches dopo ogni azione.

La versione precedente alle puntate è stata verificata anche nel browser a 390 px e 1440 px. La prova browser aggiuntiva per questa modifica non è stata eseguita perché l'autorizzazione è stata rifiutata. I test automatizzati usano SQLite in memoria; Docker non è installato in questo ambiente, quindi il container PostgreSQL va verificato su Render.

## File principali

- `app/Http/Controllers/GameController.php`: lobby, autorizzazioni, transazioni e API.
- `app/Services/BettingGame.php`: turni di puntata, scarti, punteggi, piatti separati e assegnazione delle fiches.
- `resources/views/game.blade.php`: landing, tavolo, inviti e regolamento.
- `public/css/game.css`: layout desktop e smartphone.
- `public/js/game.js`: interazione e sincronizzazione.
- `tests/Feature/GameTest.php`: test del gioco.
- `tests/Feature/BettingTest.php`: test di puntate, saldi e piatti.

La nuova migrazione aggiunge i campi per fiches e puntate. In locale applicarla con `php artisan migrate`; su Render l’entrypoint Docker la esegue automaticamente al deploy.
