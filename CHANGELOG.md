# Changelog

Dalla 1.0.0 le versioni sono numerate: il primo numero cambia se per aggiornare
serve un intervento a mano, il secondo per le novità, il terzo per le correzioni.

## 1.1.0 (2026-12-26) — L'app Android

L'app in cinque tappe: l'ingresso sul server, la 0.1.0 che legge e scrive, la 0.2.0 con
quello che il browser non fa, la 0.3.0 che ritrova e modifica, la 1.0.0 per i tablet.
Schema del database dalla versione 11 alla 12, con la solita copia prima di migrare. Il bot non cambia.

### Nuovo
- `app-android/`: app nativa per Android 9 o successivo. Pagina Oggi, diario, lettura
  di una voce con foto, audio, video e documenti; scrittura con vocali, scatti, foto e
  file. Ciò che si scrive senza rete parte da solo quando la rete torna. Se si vuole,
  blocco con impronta o PIN e copia cifrata del diario da leggere senza rete.
- App 0.2.0: registrazione a schermo spento; vocale al volo da tendina, widget e
  scorciatoie; «Condividi» da altre app; umore e luogo; promemoria e ricordi, da accendere.
  Con l'app bloccata su un telefono rimasto senza PIN, ora si spiega come riaprirla.
- App 0.3.0: ricerca per parole e per significato, calendario, tag, persone, temi,
  statistiche; modifica con cronologia, cestino, note, umore e luogo. Se una voce cambia
  altrove mentre la si modifica, l'app lo dice prima di sostituirla.
- App 1.0.0: su tablet e schermi larghi la voce si apre accanto all'elenco. In «Scrivi»,
  sul tablet, gli strumenti non finiscono più sotto la barra di Android. Con i caratteri
  grandi l'ora e i nomi degli strumenti restano interi; righe e pulsanti bassi sono ora
  di almeno 48 dp; il grafico dell'umore si legge anche con TalkBack.
- `app-android/README.en.md`: il README dell'app in inglese.
- `webapp/app.php`: API per l'app, con un gettone per ogni telefono. Il server ne
  conserva solo l'impronta.
- In **Accesso e sicurezza**, la scheda «App Android»: un codice a uso singolo per
  collegare un telefono e l'elenco di quelli collegati, da scollegare.
- Le voci scritte dall'app si cercano con `fonte:app`.

### Cambiato
- «Disconnetti tutti gli altri» e il cambio della password scollegano anche le app.
- Una persona non può più prendere il nome di un'altra già in elenco.
- `webapp/lib_browse.php`: le funzioni di tag, persone, temi, note e statistiche, prima
  dentro le pagine, ora comuni al sito e all'app.
- Servizio ML: lo script d'installazione elenca subito i programmi che mancano,
  invece di fermarsi uno alla volta, e il README dice quali installare. Provato da
  zero su Debian 13.

## 1.0.0 (2026-12-25) — Prima versione ufficiale

Terza parte della quinta tappa. Lo schema del database non cambia. Il bot
funziona come prima: reinstallarlo è facoltativo.

### Nuovo
- `README.en.md`: il README in inglese.
- Il numero di versione, in fondo alla pagina Profilo.
- Un controllo automatico che installa snippet da zero con i comandi del README.

### Corretto
Seguendo il README su un Debian appena installato:
- Apache su Debian ignora `.htaccess`: `schema.sql` e gli script in `bin/`
  erano leggibili da chiunque e gli allegati si fermavano a 2 MB. Alla prima
  installazione ora `deploy/install.sh` lo attiva, con i moduli che servono. A
  ogni aggiornamento controlla che i file interni siano protetti e, se non lo
  sono, avvisa senza toccare Apache.
- Mancava l'elenco dei pacchetti da installare: è nel README e nel messaggio
  dello script.
- L'installazione a mano dimenticava `bin/`, `schema.sql` e i permessi.
- Con un `BOT_TOKEN` sbagliato il bot risultava in funzione: ora lo script e il
  log lo dicono.
- `bot/.env.example` dava per presente il servizio ML.

## 2026-12-25 (notte, 2) — Copia cifrata su un altro computer

Seconda parte della quinta tappa. Webapp, bot e schema del database non cambiano:
sul server non c'è niente da installare.

### Nuovo
- `bin/snippet_offsite.py`: dal computer che la conserva, preleva via SSH
  database, allegati e `config.php` e li cifra con una chiave pubblica GnuPG.
  Rotazione, verifica senza chiave, prova di ripristino, timer notturno e avvisi
  sul desktop.

### Corretto
- Il promemoria della prova di ripristino compariva già alla prima copia, come
  avviso urgente che restava sullo schermo. Ora è una notifica normale, non prima
  di 7 giorni.

## 2026-12-25 (notte) — Accesso: passkey, codici di recupero, registro

Prima parte della quinta tappa. Schema del database dalla versione 10 alla 11,
con la solita copia prima di migrare. Il bot non cambia.

### Nuovo
- **Passkey** (`lib_passkey.php`, `passkey.php`): accesso con impronta, volto o
  PIN. La password continua a funzionare.
- Pagina **Accesso e sicurezza** (`security.php`): passkey, codici di recupero,
  doppio passo facoltativo (spento finché non lo si accende), dispositivi,
  password e registro degli accessi. Password e dispositivi non sono più nel
  profilo.
- `bin/snippet_access.php`: accesso d'emergenza dal server.

### Corretto
- La conferma prima di eliminare tag, persone e altro non compariva se il nome
  conteneva un apostrofo, e l'eliminazione partiva subito.
- Disconnettere un dispositivo ne chiude anche la sessione aperta, non solo il
  «Ricordami».

### Cambiato
- `deploy/htaccess.sample`: la CSP non ammette più script in linea; aggiunti
  `Permissions-Policy` e `Cross-Origin-Opener-Policy`; HSTS documentato ma spento.
- PHP richiede anche il modulo `openssl`.

## 2026-12-25 (sera) — Umore, luogo, modelli, domanda del giorno, importazione

Terza e ultima parte della terza tappa. Schema del database dalla versione 9
alla 10, con la solita copia prima di migrare. **Aggiornare prima la webapp, poi
il bot.**

### Nuovo
- **Umore e luogo** (`lib_meta.php`): nel testo grezzo come `!umore:` e
  `!luogo:`, quindi compresi in cronologia, cestino, modifiche ed esportazione.
  Una voce può essere di solo umore o solo luogo. Filtri `umore:` e `luogo:`
  nella ricerca, andamento nelle statistiche.
- **Modelli** e **domanda del giorno** (`templates.php`, `lib_prompts.php`).
- **Importazione** da Obsidian, da Markdown e dallo ZIP di snippet, dal web
  (`import.php`) e da riga di comando (`bin/snippet_import.php`).
- **Bot**: `/umore`, `/domanda`, `/modelli`, pulsante «umore» sulla scheda,
  posizioni e luoghi di Telegram. La domanda del giorno programmata è spenta
  finché non la si accende.
- Nel testo delle voci: collegamenti `[testo](https://…)`, caselle `- [ ]` e
  `- [x]`, titoli di ogni livello.

### Cambiato
- L'esportazione include umore, luogo e coordinate, nei metadati e nel JSON.
- `!umore:` e `!luogo:` scritti nelle voci già presenti restano testo finché la
  voce non viene modificata.
- `deploy/htaccess.sample`: negati i nuovi file interni.

## 2026-12-25 (pomeriggio) — Telegram: album e modifiche

Seconda parte della terza tappa. Schema del database dalla versione 8 alla 9,
con la solita copia prima di migrare. **Aggiornare prima la webapp, poi il bot.**

### Nuovo
- **Album in un'unica voce**: Telegram manda un messaggio per ogni file; il bot
  li raccoglie, risponde una volta sola e la webapp li riunisce, anche se un
  pezzo arriva più tardi o dopo un riavvio.
- **Modifiche ai messaggi riportate nel diario** (`lib_tg.php`, comando
  `tg_edit`): cambia solo il testo di quel messaggio, anche quello aggiunto
  rispondendo a una scheda; la scheda in chat si aggiorna sul posto. Se la voce
  è stata riscritta altrove il bot chiede. Un allegato sostituito in chat si
  aggiunge, il precedente resta.
- Le modifiche aspettano come i messaggi: a webapp ferma, dopo un riavvio, e
  finché il bot è bloccato dal PIN.
- Rispondere a una qualsiasi foto di un album riconosce la sua voce.

### Cambiato
- Tabella `tg_messages`: messaggi di ogni voce. Del testo tiene solo
  l'impronta, così ciò che si toglie da una voce non resta copiato altrove.
- Un messaggio corretto prima di essere salvato si salva già corretto.

## 2026-12-25 — Scrivere con tutto: allegati, voce, condivisione

Prima parte della terza tappa. Nessuna modifica allo schema del database.

### Nuovo
- **Foto, file e registrazioni dal web** (`lib_files.php`, `assets/files.js`), in
  Oggi, in Scrivi e nella scheda di una voce già scritta; anche incollando o
  trascinando. Una voce può essere fatta di soli allegati.
- **Vocali caricati dal web trascritti in locale** appena la voce si apre; se il
  servizio non risponde ci riprova la manutenzione notturna.
- **Condivisione da altre app** (`share_target` nel manifest, `sw.js`,
  `share.php`): testo, link e file arrivano nel modulo e si salvano a mano.
- Allegati e registrazioni in corso restano sul dispositivo finché la voce non è
  salvata; senza rete partono insieme alla voce (`assets/store.js`).
- Un allegato si può eliminare dalla scheda della voce; i video si vedono in pagina.

### Cambiato
- `deploy/htaccess.sample`: file fino a 25 MB e invii fino a 105 MB con
  mod_php (di fabbrica PHP si ferma a 2 e 8), ascolto delle registrazioni
  prima dell'invio, `lib_files.php` negato. Il limite vale anche per il bot.
- Il tipo dei file caricati dal web si legge dal contenuto, non da ciò che
  dichiara il browser.
- Un titolo dato a un vocale senza testo resta quando arriva la trascrizione.

### Corretto
- Allegati oltre 2 MB rifiutati, anche dal bot, sui server con i limiti di
  fabbrica di PHP.
- Ricerca rapida: `**` e gli altri segni di formattazione visibili negli estratti.

## 2026-12-24 (notte) — Quaderno

Seconda tappa della revisione: rileggere il diario è semplice quanto scriverlo.
Nessuna modifica allo schema del database.

### Nuovo
- **Veste "Quaderno"** su tutte le pagine (`assets/style.css`): carta, inchiostro
  blu, riga rossa del margine, icone in pixel art (`lib_icons.php`).
- **Struttura comune** (`nav.php`): sezioni a sinistra sul computer, barra in
  basso sul telefono, il resto in `more.php`. Anche una voce che non esiste
  mostra ora una pagina con la navigazione.
- **Oggi** (`today.php`), nuova pagina iniziale: scrittura rapida, voci del
  giorno, ricordi, fissate, temi in movimento. I ricordi sono gli stessi del bot.
- **Diario** (`diary.php`): testo, foto e audio in linea, calendario, filtri a un
  tocco. Senza parametri mostra tutto, dalla voce più recente (prima: il mese).
- **Ricerca rapida** (`quick.php`, `assets/app.js`) con `/` o `Ctrl+K`.
- **Tema** automatico, chiaro o scuro, scelto per dispositivo (`assets/theme.js`).

### Cambiato
- Accessibilità: titoli in ordine, nomi per campi, immagini, giorni e icone,
  salto al contenuto, fuoco sempre visibile, contrasti verificati.
- Nella scheda di una voce foto e audio stanno sotto il testo.
- `bin/make_icons.php` disegna il quaderno e non richiede più GD.
- `deploy/htaccess.sample` nega anche `lib_icons.php` e `lib_view.php`.

### Corretto
- Statistiche: un mese senza voci aveva comunque una piccola barra.

## 2026-12-24 — Niente si perde

Prima tappa della revisione: nessun testo, titolo o allegato deve più sparire.
Schema del database dalla versione 6 alla 8. Prima di migrare viene creata una
copia (`snippet.prima-di-v8.db`, accanto al database); se la copia non riesce,
la migrazione non parte.

### Nuovo
- **Cronologia** (`webapp/history.php`, `lib_history.php`): ogni modifica
  conserva la versione precedente; confronto parola per parola, ripristino,
  cancellazione di una o di tutte le versioni.
- **Cestino** (`webapp/trash.php`, `/cestino` e «↩ ripristina» nel bot): una
  voce eliminata si recupera entro `trash_days` giorni (30) con lo stesso
  permalink, note, allegati e cronologia. La manutenzione notturna lo svuota.
- **Bozze automatiche** (`assets/pwa.js`) per voci, modifiche e note. Con la
  sessione scaduta il testo resta e il token si rinnova da solo (`session.php`).
- **Coda offline** visibile: si può inviare, riprendere o eliminare; conserva la
  data di scrittura e non crea doppioni (`entries.client_id`).
- **Modifiche concorrenti**: se la voce è cambiata altrove, snippet avvisa.
- **Coda del bot** (`bot/snippet_bot.py`): messaggi su disco prima dell'invio,
  nuovi tentativi con pause da 15 secondi a 15 minuti, conferma alla consegna.
- **Script** che il README citava ma che nel repo mancavano: `deploy/install.sh`,
  `bot/deploy/install-bot.sh`, `bin/snippet_backup.sh`. Aggiornando rispettano
  il server: proprietario e permessi dei file, unità systemd modificate, timer
  spenti. Codice e `.env` del bot restano di root. Funzionano anche lanciati da una
  cartella chiusa all'utente del webserver, come la propria home.
- **Controlli su GitHub** a ogni push (`.github/workflows/test.yml`).

### Corretto
- Il titolo scritto nel campo del modulo spariva alla prima modifica: ora entra
  nel testo grezzo come `# Titolo` (massimo 200 caratteri).
- Un tag aggiunto a un pensiero di una riga lo trasformava in titolo.
- `casa mia` e `#casa_mia` erano due tag diversi e il primo non si toglieva più.
- Persone: parole comuni scritte anche in minuscolo («Rosa», «Mercato») venivano
  proposte come persone, perché il filtro era finito dentro un commento.
- Una data impossibile in `!data:` veniva cambiata in un'altra senza dirlo; ora
  la riga resta nel testo.
- Voce e allegati si salvano insieme o per niente. Un file oltre i 20 MB, che
  Telegram non passa ai bot, viene segnalato invece di sparire in silenzio.
- «Ricordami»: due richieste contemporanee venivano prese per un furto e
  scollegavano tutti i dispositivi. Il gettone precedente vale ora per 2 minuti.
- Bot senza rete: ritentava senza pausa; ora aspetta da 2 a 60 secondi. Il token
  non finisce più nei log. Un servizio di trascrizione fermo non segna più il
  vocale come fallito. Modificare dal bot un testo oltre i 3000 caratteri avvisa
  che la parte non mostrata andrebbe persa.
- Mappa: il filtro per tag o tema veniva ignorato quando c'erano più parametri.
- Temi: il numero di un tema resta lo stesso dopo la ricostruzione notturna.
- Telefono: i campi Titolo e Tag erano alti 280 px e spingevano Salva fuori
  dallo schermo.
- Audio e video: `attachment.php` accetta le richieste parziali, necessarie per
  spostarsi nell'audio e per Safari su iPhone.
- Le anteprime dei link si scaricano dopo il salvataggio, che non aspetta più.
- Il messaggio originale di una voce modificata restava nascosto nel log di
  ricezione: ora sta nella cronologia, dove si può leggere e cancellare.

### Riparazione dei dati esistenti (migrazione 8)
- Riporta nel corpo i pensieri di una riga finiti nel titolo, salva nel testo i
  titoli scritti nel modulo, unisce i tag con `_` a quelli con lo spazio. I
  titoli già sovrascritti in passato non sono recuperabili.

## 2026-10-08 (sera) — Trascrizione con Whisper small, correzioni

- **Whisper small predefinito** (`ml/deploy/install-ml.sh`, `ml/.env.example`,
  `ml/snippet_ml.py`): misurato sullo stesso server e nelle stesse condizioni
  (4 thread, priorità minima), 44 s di audio in 37 s contro 124 s del modello
  turbo; 11 s in 14 s contro 69 s. Il turbo resta selezionabile
  (`WHISPER_MODEL=ggml-large-v3-turbo-q5_0.bin`), più preciso sui nomi propri.
  `install-ml.sh` aggiorna il modello anche in un `.env` già esistente.
  Con 8 thread su 4 core carichi la trascrizione è 3 volte più lenta: il
  default resta 4.
- **`bin/snippet_maintenance.php`**: le anteprime dei link si scaricano dopo
  la ricostruzione, che registra gli URL; prima un link poteva restare in
  attesa fino alla notte successiva.
- **`webapp/api/bot.php`** (`links_fetch`): conteggi restituiti come
  `fetched`/`failed`; il campo `ok` dell'esito sovrascriveva il conteggio.
- `README.md`: sezione del servizio ML con le misure.

## 2026-10-08 — Roadmap: analisi del testo, bot proattivo, web completo

Revisione dell'intero progetto basata sull'uso reale (15 voci, tutte da
Telegram; 130 tag di cui 112 usati una sola volta; 2 soli archi da keyword;
login web ripetuto a ogni visita dal telefono) e quattro blocchi di lavoro.
Schema del database dalla versione 1 alla 6 tramite migrazioni automatiche.
Test: 99 controlli PHP (`tests/run.php`) e 22 scenari del bot
(`tests/bot_harness.py`), tutti verdi.

### Fondamenta
- **Migrazioni di schema** (`webapp/migrations.php` nuovo, `webapp/lib.php`):
  passi numerati applicati da `db_migrate()` secondo `PRAGMA user_version`,
  ognuno in transazione. `schema.sql` resta la base (v1). Nuove tabelle: `kv`,
  `entry_terms`, `persons`, `entry_persons`, `entity_ignore`, `clusters`,
  `entry_vectors`, `link_previews`, `auth_tokens`, `tag_aliases`.
- **Test automatici** (`tests/` nuovo): runner senza dipendenze su DB
  temporaneo; `SNIPPET_CONFIG` in `lib.php` permette una configurazione di prova.
- **Backup**: `bin/snippet_backup.sh` legge il DB in `mode=ro` (vede anche il
  WAL; `immutable` lo ignorava, rischiando di perdere scritture recenti).
- **`.htaccess`** (`deploy/htaccess.sample`): negati anche `tests/`,
  `migrations.php` e qualunque copia `*.bak`, `*.orig`, `*~`.

### Analisi del testo (`webapp/lib_nlp.php`, `lib_stem.php` nuovo)
- **Stemmer italiano** Snowball in PHP puro, identico all'implementazione di
  riferimento su 1.843 parole (oracolo nei test).
- **Termini e TF-IDF**: le keyword si pesano sull'intero diario; in corpo e
  titolo, con premio al titolo. Nuova tabella `entry_terms`.
- **Auto-tag convergenti**: riuso dei tag esistenti per radice; tag nuovi solo
  per termini ripetuti e distintivi (`autotags_new_per_entry`, default 3).
  Su dati reali: da 95 a 15 associazioni automatiche.
- **Persone**: candidati dai nomi propri non a inizio frase, ordinati con un
  elenco di nomi di battesimo (`webapp/firstnames.php` nuovo) e filtrati
  (luoghi, `-ismo`, parole che compaiono anche in minuscolo). Una persona
  confermata è riconosciuta ovunque (alias e `#hashtag`), non diventa mai
  auto-tag e conta nelle correlazioni.
- **Correlazioni**: punteggio 0–1 che combina coseno TF-IDF, coseno degli
  embedding, Jaccard sui tag e persone in comune; tipo dell'arco = componente
  prevalente (`keyword`, `semantic`, `tag`, `person`). Archi `temporal` per le
  voci a meno di 24 h. Soglie calibrate sul diario reale.
- **Temi**: propagazione deterministica delle etichette sul grafo, etichette
  dai termini caratterizzanti (`graph_clusters()`).
- **Suggerimenti** di tag esistenti per voce e di **fusioni** di doppioni
  (stessa radice, stessa famiglia `-ista/-ismo`, nome con/senza spazi,
  refusi); la fusione riscrive gli `#hashtag` e crea un **alias** permanente.
- **Correzioni**: il filtro dei verbi scartava i nomi in `-isti` (nazisti,
  artisti); "bene", "reale" e altri aggettivi di giudizio ora sono stopword
  (`webapp/stopwords.php`).
- `webapp/tags.php`: **Rinomina/unisci** ed **Elimina** ora agiscono anche sul
  testo delle voci (prima il vecchio tag rinasceva alla modifica successiva).

### Servizio ML locale (`ml/` nuovo, `webapp/lib_ml.php` nuovo)
- `ml/snippet_ml.py`: `/embed` (multilingual-e5-small, ONNX quantizzato) e
  `/transcribe` (whisper.cpp, una trascrizione alla volta, `nice 19`). Solo
  127.0.0.1, token, e l'unità systemd vieta qualunque rete esterna.
- `ml/deploy/install-ml.sh`: installazione idempotente (scarica o riusa venv,
  modelli e binario).

### Bot (`bot/snippet_bot.py`, `webapp/api/bot.php`, `webapp/api/ingest.php`)
- **Trascrizione dei vocali** in background; il testo diventa la voce (o si
  accoda alla didascalia) ed è cercabile e correlato.
- **Notifiche**: ricordi (una settimana, uno/tre/sei mesi, N anni fa),
  riepilogo settimanale (temi, persone, tag, "dal passato"), promemoria dopo N
  giorni di silenzio. `/notifiche` per attivarle e regolarne gli orari;
  segnalibri nel DB (niente doppioni dopo un riavvio). Con il PIN attivo il
  contenuto resta in coda e arriva allo sblocco; in chat va solo un avviso.
- **Risposta a una scheda** (o al proprio messaggio originale): aggiungi al
  testo (datato) / come nota / voce nuova.
- Dopo il salvataggio: "è una persona?" e tag suggeriti, a un tocco.
- Nuovi comandi: `/sig`, `/persone`, `/p`, `/temi`, `/ricordi`, `/digest`,
  `/notifiche`; `/search` con filtri e modalità mista; bottoni 🧭 simili,
  👤 persona, 🗂 tema; formattazione Markdown nelle schede; `/lock` cancella
  anche liste e riepiloghi.
- API: `persons`, `person`, `person_add`, `person_ignore`, `themes`, `theme`,
  `semantic`, `similar`, `hints`, `append`, `by_tg`, `transcript`,
  `links_fetch`, `memories`, `digest`, `idle`, `settings_get/set`.

### Web
- **"Ricordami"** (`webapp/lib.php`, `login.php`, `logout.php`,
  `profile.php`): token selector/validator con hash nel DB, rotazione a ogni
  uso, furto rilevato, 30 giorni dall'ultimo uso, elenco dispositivi e revoca;
  il cambio password revoca gli altri dispositivi.
- **Markdown leggero** sicuro (`entry_render_body()`, `md_inline()`): tutto
  il testo passa da `h()` prima di ogni trasformazione; link solo http/https.
- **Ricerca** (`webapp/lib_search.php` nuovo, `search.php`): filtri nel testo,
  modalità parole / significato / mista (Reciprocal Rank Fusion), soglia
  semantica relativa alla query, ripiego automatico per la sintassi FTS.
- **Pagine nuove**: `people.php`, `themes.php`, `export.php`; in `entry.php`
  persone, tema, voci vicine per significato, tag suggeriti, fonti citate,
  lettore audio e stato delle trascrizioni; in `stats.php` il calendario
  dell'anno; in `map.php` sei tipi di arco e nodi colorati per tema.
- **Anteprime dei link** (`webapp/lib_links.php` nuovo): solo IP pubblici
  (DNS verificato e imposto a curl), redirect ricontrollati, 2 MB / 8 s.
- **Esportazione** (`webapp/lib_export.php` nuovo): ZIP Markdown con front
  matter + allegati + JSON; libro stampabile; PDF con Chromium headless.

### Manutenzione
- `bin/snippet_maintenance.php`: vocali in sospeso, anteprime in attesa,
  ricostruzione completa con i vettori mancanti
  (`deploy/snippet-maintenance.service.sample` aggiornato).
- `config.sample.php`: chiavi nuove documentate (`autotags_new_per_entry`,
  `link_min_score`, `ml_*`, `semantic_*`, `link_fetch`, `chromium_bin`);
  `autotags_per_entry` e `correlate_min_score` non sono più usate.

## 2026-09-14 — Audit completo: sicurezza, ciclo di vita dei dati, operativita'

Revisione integrale della piattaforma (webapp, API, bot, script, deploy,
configurazione, storia git). Risultati puliti su: SQL injection, XSS, CSRF,
path traversal, efficacia dell'`.htaccess`, gate bearer+IP delle API, gate PIN
del bot, integrita' del database, assenza di segreti nella storia git.
Di seguito i difetti trovati e corretti.

### Sicurezza
- **Isolamento della sessione** (`webapp/lib.php`, `config.sample.php`). La
  sessione usava il nome di default `PHPSESSID` su path `/`: ogni altra
  applicazione PHP sullo stesso dominio condivideva lo stesso file di sessione
  e le stesse chiavi (`uid`, `uname`, `role`), quindi autenticarsi su una
  valeva come autenticarsi su snippet. Ora il nome del cookie e il path sono
  configurabili (`session_name`, `session_cookie_path`) e il flag `secure`
  viene attivato da solo quando la richiesta arriva in HTTPS.
- **Nessuna sessione negli endpoint API** (`webapp/api/_guard.php`): definisce
  `SNIPPET_NO_SESSION`, cosi' le chiamate del bot non creano file di sessione.
- **`webapp/attachment.php`**: il `Content-Type` non viene piu' rimandato tale
  e quale dal database (dato che proviene dal client di ingest). Solo i tipi in
  whitelist vengono serviti inline; tutto il resto diventa un download opaco.
  In particolare `image/svg+xml` non e' in whitelist: un SVG servito inline
  sulla stessa origine puo' eseguire script.
- **Throttling del login** (`webapp/login.php`, `webapp/lib.php`, `schema.sql`):
  nuova tabella `login_throttle`; oltre 8 tentativi falliti in 15 minuti l'IP
  resta bloccato 15 minuti e le credenziali non vengono nemmeno valutate.
  Prima l'unico freno era un `usleep(0.3s)`.

### Ciclo di vita dei dati
- **`ingest_log` non conserva piu' il testo delle voci cancellate**
  (`schema.sql`): nuovo trigger `entries_ad_purge_log` che a ogni
  `DELETE` su `entries` azzera `raw_json` e marca la riga come `purged`.
  "Elimina" ora elimina davvero.
- **I file degli allegati vengono rimossi dal disco** (`webapp/lib_nlp.php`,
  `entry.php`, `api/bot.php`): nuova `entry_delete()` che legge i percorsi
  prima della cancellazione, elimina la voce e poi rimuove i file (con lo
  stesso prefix-check di `attachment.php`) e la cartella se vuota. Prima il
  `CASCADE` rimuoveva solo le righe, lasciando i file orfani per sempre.
- **Il pin non viene piu' azzerato da una modifica** (`webapp/lib_nlp.php`):
  `entry_update()` preservava `archived` ma resettava `pinned`, quindi ogni
  modifica, `+tag` o `tag_del` spinnava la voce. Il pin e' uno stato della
  voce, non del testo: la direttiva `!pin` puo' solo attivarlo.

### Qualita' dell'auto-tagging
- `webapp/lib_nlp.php`, `webapp/stopwords.php`: esclusi anche gli avverbi in
  `-mente` (>= 9 lettere, per non toccare *clemente/veemente/demente*) e il
  futuro semplice (`-ra'`, `-ro'`, `-rai`, `-remo`, `-rete`, `-ranno`);
  aggiunte ~30 forme verbali. Il suffisso nominale `-iere` e' ora escluso
  dalla regola sugli infiniti (*mestiere, quartiere, carrozziere* restano
  keyword) e `parere`/`volere` sono in whitelist.

### Bot
- Un messaggio non testuale (foto, vocale, documento) inviato mentre il bot e'
  bloccato non viene piu' cancellato e non consuma un tentativo di PIN: veniva
  perso senza essere salvato.

### Operativita'
- `bin/snippet_backup.sh` (nuovo): snapshot locale di database (`VACUUM INTO`
  da sorgente `immutable`) e allegati, con verifica di leggibilita' e rotazione
  degli ultimi N. `deploy/snippet-backup.{service,timer}.sample` (giornaliero).
- `deploy/install.sh`: installa e abilita anche i timer `snippet-maintenance`
  (ricostruzione del grafo) e `snippet-backup`, che finora non erano mai stati
  messi in servizio.

## 2026-09-04 — Gate PIN sul bot + rifiniture

### Gate PIN (bot/snippet_bot.py)
- PIN di sblocco opzionale (`SNIPPET_PIN` nel `.env`). Finché non lo si invia
  in chat, il bot **non mostra contenuti e non esegue comandi**; ogni messaggio
  è un tentativo di PIN e viene **cancellato subito** dalla chat (il PIN non
  resta in cronologia). Copre anche i tap sui pulsanti delle schede.
- Finestra di validità **fissa** (`SNIPPET_PIN_TIMEOUT`, default 1800 s): scaduta,
  il PIN va reinserito a prescindere dall'attività. Ogni riavvio del servizio
  ri-blocca (lo stato di sblocco vive solo in RAM).
- 5 tentativi errati → 5 minuti di blocco (durante i quali nemmeno il PIN
  corretto passa).
- Nuovo comando **`/lock`**: ri-blocca subito e cancella le schede voce ancora
  rimovibili (finestra di 48 h di Telegram).
- `bot/.env.example`: documentate `SNIPPET_PIN` / `SNIPPET_PIN_TIMEOUT`.

### Rifiniture bot
- Comandi registrati su Telegram con `setMyCommands` (compaiono nel menu «/»).
- Pulsante **«✕ annulla»** ora funzionante ovunque (conferme di eliminazione,
  `/rebuild`, prompt di modifica/nota/tag/ricerca): dà un feedback e rimuove
  il messaggio; prima era un `noop` silenzioso.
- `/e` accetta id, slug `AAAA-MM-GG-N`, slug italiano `GG/MM/AAAA-N` e una
  **data nuda** `GG/MM/AAAA` (apre la voce del giorno o la elenca).
  `entry_resolve_ref()` e i backlink `[[..]]` accettano lo slug italiano;
  il bot mostra lo slug come `GG/MM/AAAA-N` e l'id come `#N`.
- Read-timeout del long-poll portato a `timeout`+10 s (elimina i «Read timed
  out» spuri nel log).

## 2026-09-04 — Interfaccia bot Telegram completa

Il bot passa da semplice "cattura" a **client completo della piattaforma**.

### API
- `webapp/api/bot.php` (nuovo): endpoint di comando (guardia bearer + IP
  locale). Lettura: `recent`, `search`, `entry` (payload completo: keyword,
  tag, correlati, backlink, navigazione crono), `day`, `random`, `tags`,
  `tag`, `stats`, `saved_list`. Scrittura: `saved_add/del`, `update`, `set`
  (pin/archivia), `delete`, `note_add/del`, `tag_add/del`, `sw_add`,
  `rebuild`, `whoami`.
- `webapp/api/_guard.php`: nuovo `api_sender()` — risolve l'ID Telegram in
  username applicativo (whitelist `tg_allowed` + bootstrap da
  `ingest_bootstrap_from`). `webapp/api/ingest.php` rifattorizzato per usarlo.

### Bot
- `bot/snippet_bot.py`: riscritto. Long-polling grezzo su `requests` (nessun
  framework). Tastiere inline: naviga correlati/backlink, ◀▶ cronologico,
  pin, archivia, modifica, nota, +tag, elimina (con conferma), apri nel web.
  Prompt multi-step (modifica/nota/tag/ricerca) con pulsante «✕ annulla»
  funzionante — prima il pulsante di annullo era un `noop` silenzioso.
  Rispondere a una scheda con del testo = nuova nota. Cattura testo, foto,
  note vocali, audio, video, documenti. `setMyCommands` all'avvio (i comandi
  compaiono nel menu "/"). Timeout di lettura del long-poll = `timeout`+10s.
- `bot/requirements.txt`: solo `requests` (rimosso `python-telegram-bot`).
- `bot/deploy/install-bot.sh` (nuovo): deploy come servizio systemd
  (`snippet-bot.service`, utente dedicato, venv, `Restart=always`).

### Data/ora in formato italiano
- `GG/MM/AAAA` e fuso di Roma anche nelle risposte del bot; `stats.php` mesi
  come `MM/AAAA`; `offline.html` in `it-IT`/`Europe/Rome`.
- La direttiva `!data:` e i comandi `/day` e `/e` accettano `GG/MM/AAAA`
  (oltre all'ISO). `entry_resolve_ref()` e i backlink `[[..]]` accettano lo
  slug in forma italiana `GG/MM/AAAA-N`. `/e <data>` apre la voce di quel
  giorno (o le elenca).

### Titolo dal messaggio + auto-tag
- `nlp_parse_directives()`: nuovo separatore su una riga `Titolo :: corpo`
  (comodo su mobile, non spezza gli URL); un `
` letterale digitato/incollato
  viene convertito in a-capo (lato bot).
- `nlp_looks_like_verb()` + filtro in `nlp_extract_keywords()`: esclude le
  forme verbali dall'estrazione keyword e dagli auto-tag (infiniti anche con
  enclitico, gerundi, `-uto`, `-ono`, imperfetti `-ava/-eva/-avo/-evo`,
  participi `-ato` ≥7 lettere con whitelist di nomi comuni).
  `webapp/stopwords.php`: +~150 forme verbali frequenti.
- `webapp/lib_nlp.php`: i tag aggiunti fuori dal corpo (form web, bot) vengono
  fusi nel `raw` come `#hashtag`, così sopravvivono a `entry_update()`.

### Webapp
- `webapp/compose.php`: risposta JSON con `ajax=1` (usata dalla coda bozze
  offline della PWA); `<meta name="csrf">` e `id` sul form.

## 2026-09-03 — Primo rilascio

Prima versione pubblica di **snippet**: diario privato con tagging e
correlazione automatici, webapp PHP/SQLite + bot Telegram Python.
Molte meccaniche (sessione/CSRF/utenti, stoplist, estrazione keyword,
correlazione per tag, ricerca FTS5, ricerche salvate) derivano da
[RSSIntel](https://github.com/Indr1d-C0ld/RSSIntel).

### Webapp

- `schema.sql`: `entries` (con `raw`/`body`/`slug`), `entries_fts` (FTS5
  self-contained), `entry_keywords`, `tags`/`entry_tags` (manuali + auto),
  `links` (grafo: `manual`/`keyword`/`tag`), `notes`, `attachments`,
  `saved_searches`, `stopwords_custom`, `users`, `tg_allowed`, `ingest_log`.
- `webapp/lib.php`: configurazione `cfg()`, sessione + CSRF, utenti/ruoli
  (mono-utente), helper data nel fuso locale, `snippet_db_ensure()` (applica
  lo schema al primo avvio), flash PRG, `entry_url()`, `word_count()`.
- `webapp/lib_nlp.php`: **unica** pipeline di analisi — `nlp_parse_directives()`
  (`#tag`, `[[..]]`, `!data:`, `!nolink`, `!pin`, `!tag:`, titolo),
  `nlp_extract_keywords()` (logica RSSIntel, stoplist EN+IT + `stopwords_custom`),
  rilevamento lingua, auto-tag, `entry_reindex()` (keyword + tag +
  correlazioni + backlink), `entry_save()` / `entry_update()`, `graph_rebuild()`,
  rendering sicuro del corpo con backlink cliccabili.
- Pagine: `compose.php` (scrittura, mobile-first), `diary.php` (cronologico,
  filtri, raggruppamento per giorno), `entry.php` (dettaglio + correlati +
  backlink + note + allegati + pin/archivia/elimina), `edit.php`,
  `search.php` (FTS5, `snippet()` evidenziato, filtri, ordinamento data/bm25,
  ricerche salvate), `tags.php` (elenco/dettaglio, co-occorrenze,
  rinomina/unisci, auto↔manuale, "ignora"→stopword, gestione stopword),
  `stats.php` (numeri, streak, attivita' 12 mesi, heatmap ora×giorno, hub,
  voci isolate, vocabolario), `map.php` + `map_data.php` + `assets/map.js`
  (grafo forza-diretto su canvas, nessuna dipendenza esterna),
  `login/logout/profile.php`, `notes.php` (JSON), `attachment.php` (streamer).
- API locali (guardia IP + bearer, `api/_guard.php`): `api/ingest.php`
  (voci da Telegram, JSON o multipart, whitelist `tg_allowed` + bootstrap,
  idempotenza su `(tg_chat_id, tg_message_id)`, allegati su disco),
  `api/recent.php` (`/last` `/find` `/tag`).
- PWA: `manifest.php`, `sw.js` (precache + offline), `assets/pwa.js` (coda
  bozze offline in IndexedDB con sincronizzazione al ritorno online),
  `offline.html`, icone generate con GD.

### Bot Telegram

- `bot/snippet_bot.py`: listener sottile (python-telegram-bot), inoltra testo,
  caption e allegati (foto/voce/audio/video/documenti) a `api/ingest.php`.
  Comandi `/start` `/help` `/last` `/find` `/tag`. Nessuna logica di analisi.
- `bot/.env.example`, `bot/requirements.txt`,
  `bot/deploy/snippet-bot.service.sample`.

### Strumenti e deploy

- `bin/snippet_maintenance.php --graph` (ricostruzione grafo, per il timer),
  `bin/snippet_tg.php` (whitelist mittenti), `bin/make_icons.php` (icone PWA).
  Tutti con guard `PHP_SAPI === 'cli'`.
- `deploy/htaccess.sample` (CSP, deny `config.php`/`*.db`/`api/_*.php`/`bin/`,
  passaggio header `Authorization`, `Service-Worker-Allowed`),
  `deploy/snippet-maintenance.{service,timer}.sample`.
- `README.md`, `LICENSE` (GPL-3.0-or-later), `.gitignore`.
