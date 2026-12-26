# snippet

**Italiano** · [English](README.en.md)

Diario e raccolta di pensieri brevi, **self-hosted e privato**, che si organizza
da solo. Scrivi dal telefono, su Telegram o dal web, anche a voce: snippet
riconosce di cosa parli, chi nomini e con quali altre voci il pensiero è
collegato, e te lo restituisce come mappa, temi, ricordi e ricerche "per
significato". Tutta l'analisi gira sul tuo server: nessun testo, nessun audio
esce verso servizi esterni.

Stack: **PHP 8.1+** e **SQLite** (FTS5) per la webapp, **Python 3.11+** per il
bot Telegram e per il servizio ML locale (facoltativo: ONNX Runtime +
whisper.cpp). Nessun framework, nessun database server, nessuna build.
Ispirato per molte meccaniche a [RSSIntel](https://github.com/Indr1d-C0ld/RSSIntel).

## Cosa fa

**Scrivere**
- Un messaggio al bot (o il form web) diventa una voce. Foto, documenti e
  **note vocali** vengono allegati; i vocali sono **trascritti in locale**
  (whisper.cpp) e il testo entra nella voce, cercabile e correlato come il resto.
- Dal web, **foto, file e registrazioni** si aggiungono a una voce nuova o già
  scritta: con i pulsanti, incollando o trascinando. Le foto oltre 2560 px
  vengono ridotte prima dell'invio; con «File» passano intatte.
- **Condividi** da un'altra app Android (testo, link, foto, documenti): con
  snippet installato come app, il contenuto arriva nel modulo di scrittura e si
  salva quando premi Salva. Funziona anche senza rete.
- Un **album** di Telegram diventa una voce sola, con tutte le foto e le
  didascalie, anche se un pezzo arriva in ritardo.
- **Modificare un messaggio** in chat corregge la voce. Cambia solo il testo
  arrivato da quel messaggio: trascrizioni, aggiunte e tag restano, e la versione
  di prima va nella cronologia. Se nel frattempo la voce è stata riscritta
  altrove, il bot chiede prima di sostituirla.
- **Rispondere a una scheda** nel bot aggiunge testo a quella voce (datato), o
  una nota: un pensiero si può riprendere nel tempo.
- Markdown leggero: `**grassetto**`, `*corsivo*`, elenchi, citazioni, link.
- Direttive: titolo `Titolo :: testo`, `#tag`, `[[123]]` collega, `!data:`,
  `!pin`, `!nolink`, `!tag:a, b`, `!umore:bene`, `!luogo:Casa`.

**Trovare lo spunto**

![Pagina Oggi con la scelta dell'umore e la domanda del giorno, sul telefono; andamento dell'umore nelle statistiche, in tema scuro; anteprima di un'importazione da Obsidian](docs/img/spunti.png)

- **Umore**, cinque facce da pessimo a ottimo: insieme a una voce o da solo, con
  un tocco. Le statistiche mostrano l'andamento per settimana e per giorno, e la
  media nelle voci con un certo tag, luogo o persona.
- **Luogo**: scritto a mano o preso dal dispositivo («Dove sono»), dal bot
  mandando una posizione. Il nome si scrive una volta: poi snippet riconosce il
  posto entro 200 metri. Le coordinate non vanno a nessun servizio esterno.
- **Modelli** di voce da completare (giornata, sogno, riunione, viaggio…), da
  cambiare o aggiungere. Il bot li propone un passo alla volta.
- **Domanda del giorno**: cento di serie più le proprie, senza ripeterne nessuna
  finché non sono passate tutte, con le risposte date in passato. Si può
  spegnere; nel bot arriva solo se la si accende (`/notifiche domanda 18:00`).

![Una voce con due foto e una registrazione in corso, sul telefono; la stessa voce salvata, con il vocale trascritto, sul computer](docs/img/allegati.png)

**Capire** (pipeline unica in `webapp/lib_nlp.php`)
- Termini ridotti alla radice con uno **stemmer italiano** (Snowball, PHP puro):
  "nazista", "nazisti" contano come lo stesso termine.
- **Keyword TF-IDF** sull'intero diario: pesa ciò che distingue una voce, non
  ciò che compare ovunque.
- **Auto-tag convergenti**: si riusano i tag che hai già (stessa radice) e se
  ne creano di nuovi solo per termini ripetuti e distintivi, così il vocabolario
  non esplode. Suggerimenti di **fusione** dei doppioni (con alias permanenti).
- **Persone**: i nomi propri vengono proposti dopo il salvataggio ("Nathan è
  una persona?"); confermata una volta, la persona è riconosciuta in tutto il
  diario (anche alias e `#hashtag`) e ha una pagina con la sua cronologia.
- **Correlazioni** combinate: stesse parole (coseno TF-IDF), stesso significato
  (embedding locale multilingual-e5-small), tag e persone in comune.
- **Temi**: gruppi di voci fortemente collegate, con un'etichetta automatica.
- **Anteprime dei link** citati: titolo ed estratto salvati (contro il
  link-rot), con protezioni anti-SSRF.

**Ritrovare**
- Ricerca unica con filtri nel testo (`tag:` `persona:` `da:` `a:` `tema:`
  `fonte:` `umore:` `luogo:`) e tre modalità: **parole** (FTS5), **significato** (embedding),
  **mista** (le due classifiche fuse).
- Mappa forza-diretta (archi colorati per tipo, nodi per tema), pagine Persone
  e Temi, statistiche con calendario annuale dell'attività.
- Il bot **ti cerca**: ricordi ("un mese fa / un anno fa scrivevi…"),
  riepilogo settimanale, promemoria dopo qualche giorno di silenzio
  (`/notifiche`). Con il PIN attivo, finché il bot è bloccato arrivano solo
  avvisi senza contenuto.
- **Esporta**: ZIP in Markdown (una voce per file, metadati YAML, allegati,
  JSON completo; leggibile in Obsidian/Logseq), un "libro" stampabile per
  periodo e il suo PDF (Chromium headless).
- **Importa** un vault di Obsidian, note Markdown di altre app o lo ZIP di
  snippet, con un'anteprima prima di scrivere. Date, tag, titoli, umore e luogo
  dai metadati o dal nome del file; `[[collegamenti]]` fra note diventano
  collegamenti fra voci, i file citati diventano allegati. Ripetere
  un'importazione non crea doppioni.

**Proteggere**

![Pagina di accesso con il pulsante per la passkey, sul telefono; pagina Accesso e sicurezza in tema scuro; codici di recupero appena generati](docs/img/accesso.png)

- **Passkey**: si entra con impronta, volto o PIN del dispositivo. La verifica è
  in PHP puro, senza librerie né servizi esterni. La password resta come riserva.
- **Doppio passo** facoltativo: con la password serve anche una passkey o uno dei
  dieci **codici di recupero**, validi una volta sola.
- **[App Android](app-android/README.md)**: legge e scrive, con foto
  e vocali, anche senza rete, e si blocca con l'impronta. Registra a schermo spento,
  parte dalla tendina o da un widget e, se si vuole, ricorda di scrivere. Cerca per
  parole e per significato, ha calendario, tag, persone, temi e statistiche; le voci si
  modificano, con cronologia e cestino. Sul tablet la voce si apre accanto all'elenco.
  L'APK è fra le [versioni pubblicate](https://github.com/Indr1d-C0ld/Snippet/releases). Un telefono si collega con un codice a uso
  singolo e si scollega dal sito.

  ![L'app Android: Oggi, il diario, una voce con due foto, la scrittura con umore e luogo](app-android/schermate/telefono.webp)

  ![Nell'app: la ricerca, il calendario, le statistiche](app-android/schermate/ritrovare.webp)

  ![L'app su un tablet: il diario a sinistra, la voce aperta a destra](app-android/schermate/tablet.webp)

- **Registro degli accessi**, riusciti e falliti, tenuto un anno; dispositivi
  ricordati da disconnettere uno per uno o tutti insieme. Per cambiare passkey,
  codici o password bisogna aver confermato da poco la propria identità.
- Mono-utente; sessione isolata dalle altre app del dominio; login con
  throttling; "Ricordami" a token ruotati (selector/validator, furto rilevato);
  CSRF, `.htaccess` restrittivo e una CSP che non ammette script in linea.
- Bot vincolato agli ID ammessi, con gate PIN a finestra fissa.
- API del bot solo da loopback con bearer token; servizio ML senza accesso alla rete.

**Rileggere**

![Diario con calendario e filtri sul computer; pagina Oggi e diario in tema scuro sul telefono](docs/img/quaderno.png)

- **Oggi**, la pagina iniziale: scrittura rapida, ciò che hai scritto in
  giornata, ricordi dello stesso giorno (da una settimana a dieci anni fa), voci
  fissate, temi in movimento.
- **Diario** da leggere di seguito: testo, foto e audio in linea, con calendario
  e filtri a un tocco (periodo, fissate, con foto, con audio, archiviate, tag).
- **Ricerca rapida** da ogni pagina con `/` o `Ctrl+K`: voci, tag, persone e
  sezioni mentre scrivi. Frecce per scegliere, Invio per aprire.
- **Tema** chiaro, scuro o automatico, scelto per dispositivo.
- **Accessibile**: tutto si raggiunge da tastiera, campi e immagini hanno un
  nome per i lettori di schermo, il testo ha contrasto di almeno 4,5:1.
- Sul telefono, barra in basso con Oggi, Diario, Scrivi, Cerca, Altro. Icone in
  pixel art disegnate nel codice (`lib_icons.php`); nessuna risorsa esterna.

**Non perdere niente**

![Bozza salvata sul dispositivo, cronologia di una voce e cestino, da telefono](docs/img/niente-si-perde.png)

- **Bozze**: ciò che scrivi nel web (voci, modifiche, note) viene salvato sul
  dispositivo mentre digiti e ritrovato dopo un ricaricamento o un accesso
  scaduto. Resta su quel dispositivo finché non lo salvi o lo scarti, anche
  dopo l'uscita: su un computer non tuo, scartalo.
- **Senza rete** la voce va in attesa con i suoi allegati e parte da sola, con
  la data in cui l'hai scritta. Un invio ripetuto non crea doppioni.
- **Registrazioni** messe al sicuro sul dispositivo ogni 10 secondi: se la
  pagina si chiude a metà, si ritrova quello che era già stato detto.
- **Cronologia** di ogni voce: versioni precedenti, differenze parola per
  parola, ripristino. Il testo tolto resta lì finché non cancelli la versione.
- Se una voce cambia altrove mentre la modifichi, snippet te lo dice e mostra
  le due versioni prima di sovrascrivere.
- **Cestino** per 30 giorni (`trash_days`), dal web e dal bot (`/cestino`), con
  note, allegati e cronologia; lo stesso permalink torna a funzionare.
- **Bot**: ogni messaggio viene scritto su disco prima dell'invio. Se la webapp
  è ferma, il bot avvisa, riprova da solo (anche dopo un riavvio) e conferma.
- **Copia di sicurezza** quotidiana di database e allegati, e una prima di ogni
  aggiornamento dello schema.
- **Copia cifrata su un altro computer**, ogni notte, con prova di ripristino e
  avviso se si ferma. Chi trova la copia non può leggerla.

## Componenti

| Percorso | Ruolo |
|---|---|
| `webapp/compose.php` · `edit.php` | scrittura e modifica (mobile-first) |
| `webapp/today.php` · `diary.php` · `entry.php` | pagina iniziale; diario con calendario e filtri; scheda voce con persone, tema, correlati, vicine per significato, fonti, allegati |
| `webapp/search.php` | ricerca con filtri e modalità parole/significato/mista, ricerche salvate |
| `webapp/tags.php` · `people.php` · `themes.php` | tag (fusioni suggerite), persone (conferme, alias, cronologia), temi |
| `webapp/map.php` · `stats.php` · `export.php` | mappa, statistiche, esportazione ZIP/libro/PDF |
| `webapp/templates.php` · `lib_prompts.php` · `questions.php` | modelli di voce, domanda del giorno, domande di serie |
| `webapp/lib_meta.php` · `place.php` | umore e luogo; riconoscimento di un luogo già usato |
| `webapp/import.php` · `lib_import.php` · `bin/snippet_import.php` | importazione dal web e da riga di comando |
| `webapp/quick.php` · `assets/app.js` | ricerca rapida da tastiera |
| `webapp/nav.php` · `more.php` · `lib_view.php` · `lib_icons.php` | struttura comune delle pagine, menu del telefono, voci da leggere e ricordi, icone |
| `webapp/assets/style.css` · `assets/theme.js` | veste "Quaderno", tema chiaro e scuro |
| `webapp/history.php` · `trash.php` | cronologia di una voce, cestino |
| `webapp/security.php` · `login.php` · `lib_access.php` | accesso e sicurezza: codici, doppio passo, dispositivi, password, registro |
| `webapp/passkey.php` · `lib_passkey.php` · `assets/passkey.js` | passkey (WebAuthn): registrazione e verifica |
| `webapp/lib.php` | configurazione, DB, **migrazioni**, sessione, "Ricordami", utenti |
| `webapp/lib_nlp.php` | **unica** pipeline: direttive, termini, TF-IDF, tag, persone, correlazioni, temi, rendering |
| `webapp/lib_stem.php` · `lib_ml.php` · `lib_links.php` · `lib_search.php` · `lib_export.php` | stemmer, client ML, anteprime link, motore di ricerca, esportazione |
| `webapp/lib_browse.php` | tag, persone, temi, note, ricerche salvate e statistiche: funzioni comuni al sito e all'app |
| `webapp/lib_history.php` | versioni, confronto fra testi, cestino |
| `webapp/migrations.php` · `lib_repair.php` | migrazioni numerate (`PRAGMA user_version`) e riparazioni una tantum dei dati |
| `webapp/assets/pwa.js` · `sw.js` · `session.php` | bozze, coda offline, rinnovo del token |
| `webapp/lib_files.php` · `assets/files.js` · `assets/store.js` | allegati: controllo, salvataggio, trascrizione; pulsanti, registratore, archivio sul dispositivo |
| `webapp/share.php` | destinazione di «Condividi» (di norma la gestisce `sw.js`) |
| `webapp/lib_tg.php` | quali messaggi Telegram stanno in ogni voce: album e modifiche in chat |
| `webapp/app.php` | API per l'app Android, con un gettone per ogni telefono |
| `app-android/` | app Android nativa (Kotlin, Jetpack Compose) |
| `webapp/api/ingest.php` · `api/bot.php` | endpoint locali (bearer token) per il bot |
| `bot/snippet_bot.py` | bot Telegram: cattura, navigazione, modifica, trascrizione, notifiche |
| `ml/snippet_ml.py` | servizio locale: `/embed` (e5-small ONNX) e `/transcribe` (whisper.cpp) |
| `bin/snippet_maintenance.php` | manutenzione notturna: cestino scaduto, vocali in sospeso, anteprime, ricostruzione completa |
| `bin/snippet_access.php` | accesso d'emergenza dal server |
| `bin/make_icons.php` | icone dell'app, dal disegno in `lib_icons.php` |
| `bin/snippet_backup.sh` | copia locale di database e allegati, verificata, con rotazione |
| `bin/snippet_offsite.py` | copia cifrata su un altro computer, verifica e ripristino |
| `tests/` · `.github/workflows/test.yml` | test automatici, eseguiti anche da GitHub a ogni push |
| `schema.sql` | schema di base (versione 1); il resto arriva da `migrations.php` |
| `deploy/` · `bot/deploy/` · `ml/deploy/` | `.htaccess`, unit e timer systemd, script di installazione |

## Installazione

Su **Debian 12 o 13** (o derivate) con Apache. Servono PHP 8.1 o successivo e
SQLite con FTS5, che i pacchetti di Debian hanno già.

```bash
sudo apt install git apache2 libapache2-mod-php php-sqlite3 php-mbstring php-xml php-curl php-zip
git clone https://github.com/Indr1d-C0ld/Snippet.git snippet && cd snippet
sudo bash deploy/install.sh            # APP_DIR=, DATA_DIR=, WEB_USER= per cambiare i percorsi
```

Poi aprire `http://indirizzo-del-server/snippet/`: la prima volta la pagina chiede
di creare l'unico account. **Farlo subito**: finché l'account non c'è, può crearlo
chiunque raggiunga la pagina.

**HTTPS.** Senza, funzionano la scrittura e la lettura, ma il browser non permette
passkey, registrazione vocale, posizione e uso senza rete. Con un nome di dominio
che punta al server:

```bash
sudo apt install certbot python3-certbot-apache
sudo certbot --apache -d diario.example.org
```

**Per aggiornare**, dalla stessa cartella: `git pull`, poi di nuovo
`sudo bash deploy/install.sh`. Prima di tutto copia dati e codice; mantiene
proprietario e permessi dei file, `config.php`, le unità systemd già presenti e i
timer spenti; aggiorna `.htaccess` solo se non è stato modificato. La
configurazione di Apache la scrive solo la prima volta
(`/etc/apache2/conf-available/snippet.conf`).

<details>
<summary>Installazione a mano, o con un altro webserver</summary>

```bash
# 1. L'app: il contenuto di webapp/, più bin/ e schema.sql
sudo cp -r webapp /var/www/html/snippet
sudo cp -r bin schema.sql /var/www/html/snippet/

# 2. Configurazione: impostare almeno ingest_token
sudo cp config.sample.php /var/www/html/snippet/config.php
sudo chown root:www-data /var/www/html/snippet/config.php && sudo chmod 640 /var/www/html/snippet/config.php
sudo nano /var/www/html/snippet/config.php

# 3. Cartelle dei dati, fuori dalla document root
sudo install -d -o www-data -g www-data -m 750 /var/lib/snippet /var/lib/snippet/attachments /var/lib/snippet/logs

# 4. Apache: protezioni e limiti stanno in .htaccess, che Debian di norma ignora
sudo cp deploy/htaccess.sample /var/www/html/snippet/.htaccess
printf '<Directory /var/www/html/snippet>\n    AllowOverride All\n</Directory>\n' | sudo tee /etc/apache2/conf-available/snippet.conf
sudo a2enmod headers rewrite && sudo a2enconf snippet && sudo systemctl restart apache2
```

Il database si crea da solo alla prima visita. Con PHP-FPM serve anche un file
`.user.ini` nella cartella dell'app, con `upload_max_filesize = 25M` e
`post_max_size = 105M`. Con un altro webserver vanno tradotte le regole di
`deploy/htaccess.sample`. Controllo: `…/snippet/schema.sql` deve rispondere 403.

</details>

### Servizio ML (facoltativo)

Ricerca per significato, correlazioni semantiche, trascrizione dei vocali.

```bash
sudo apt install ffmpeg curl git cmake g++ make python3-venv
sudo bash ml/deploy/install-ml.sh      # scarica pacchetti e modelli, compila whisper.cpp
# poi in config.php:  'ml_url' => 'http://127.0.0.1:8765', 'ml_token' => '<ML_TOKEN di /opt/snippet-ml/.env>'
```

Modelli: multilingual-e5-small ONNX quantizzato (≈135 MB) e Whisper **small**
(488 MB, predefinito: su un i7-4770TE carico trascrive 44 s di audio in 37 s).
Il turbo (`WHISPER_MODEL=ggml-large-v3-turbo-q5_0.bin`) è più preciso sui nomi
ma 3–5 volte più lento; `ml/.env.example` riporta le misure. La trascrizione
gira comunque in background e a bassa priorità.

### Bot Telegram

1. Creare il bot con [@BotFather](https://t.me/BotFather), che dà il `BOT_TOKEN`.
   Il proprio ID numerico lo dice, per esempio, [@userinfobot](https://t.me/userinfobot).
2. Compilare `bot/.env`: `BOT_TOKEN`, `ALLOWED_IDS` (il proprio ID), `INGEST_TOKEN`
   (lo stesso `ingest_token` di `/var/www/html/snippet/config.php`),
   `PUBLIC_BASE_URL`; facoltativi `SNIPPET_PIN`, `ML_URL` e `ML_TOKEN`.
3. Installare e associare il proprio ID all'account del web:

```bash
sudo apt install python3-venv
cp bot/.env.example bot/.env && nano bot/.env
sudo bash bot/deploy/install-bot.sh                # /opt/snippet-bot + servizio systemd; anche per aggiornare
sudo -u www-data php /var/www/html/snippet/bin/snippet_tg.php --allow <tg_user_id> <username_web>
```

I messaggi in attesa di consegna stanno in `/var/lib/snippet-bot/in-attesa`
(`StateDirectory=` nell'unità systemd). Un file `.abbandonato` è un messaggio
non consegnato per una settimana: il bot lo segnala e non lo cancella. Codice e
`.env` in `/opt/snippet-bot` sono di root: il servizio li legge soltanto.

Quando una versione cambia sia la webapp sia il bot, aggiornare prima la webapp.

### Manutenzione e copie di sicurezza

Alla prima installazione `deploy/install.sh` attiva due timer notturni: `snippet-backup` (03:30) e
`snippet-maintenance` (04:30). A mano: `deploy/snippet-*.{service,timer}.sample`
in `/etc/systemd/system/`, senza `.sample`. Se le copie le fa già un altro
sistema, basta `sudo systemctl disable --now snippet-backup.timer`: gli
aggiornamenti non lo riaccendono.

Le copie stanno in `backups/` accanto al database (`BACKUP_DIR`, `KEEP=14`). Per
ripristinarne una: fermare bot e webserver, rimettere `snippet.db` e
`attachments/` al loro posto, togliere `snippet.db-wal` e `snippet.db-shm`.
Sono sullo stesso disco: contro un guasto serve anche la copia esterna, qui
sotto. Una voce eliminata per sempre resta nelle copie finché non ruotano, e
nella copia `snippet.prima-di-v*.db` fatta prima di un aggiornamento, che si
può cancellare quando tutto è a posto.

### Copia cifrata su un altro computer

`bin/snippet_offsite.py` si usa sul computer che **riceve** la copia, non sul
server. Entra con SSH, legge database, allegati e `config.php` e li conserva
cifrati con GnuPG. Sul server non installa niente e non serve root: basta che
l'utente SSH entri senza password e possa leggere i dati (per esempio perché è
nel gruppo `www-data`). Richiede Linux, Python 3.9 e GnuPG.

```bash
python3 bin/snippet_offsite.py prepara --host mioserver --dest ~/copie-snippet   # crea la chiave, chiede una frase
python3 bin/snippet_offsite.py copia          # la prima copia
python3 bin/snippet_offsite.py prova          # la decifra e la controlla per intero
python3 bin/snippet_offsite.py timer          # da adesso, ogni notte alle 4:00
```

**La chiave.** Ogni notte si usa solo la parte pubblica. Per rileggere servono
`~/.config/snippet-offsite/chiave-segreta.asc` e la sua frase: se si perdono, le
copie non si recuperano. Conservarne un altro esemplare fuori da quel computer,
per esempio in un gestore di password.

**Che cosa resta.** Le ultime 14 versioni e la prima di ogni mese per 6 mesi
(`impostazioni.ini`, nella stessa cartella della chiave). Gli allegati viaggiano e
si conservano una volta sola. Una voce eliminata per sempre resta nelle copie
finché non ruotano. `--limite 500` in `prepara` limita la rete a 500 KiB/s.

**Controlli.** Prima di accettare una copia ne verifica il database. Se le voci si
sono più che dimezzate avvisa e non cancella le versioni vecchie. Sul desktop
avvisa anche se da 3 giorni non riesce una copia. Se da 90 giorni non si fa una
prova di ripristino la ricorda, al massimo una volta alla settimana. `verifica` controlla i file senza bisogno della chiave;
`elenco` mostra le versioni. La cartella si può copiare anche in uno spazio online:
in chiaro ci sono solo date, conteggi e impronte dei file cifrati.

#### Ripristinare una copia esterna

```bash
python3 bin/snippet_offsite.py ripristina ~/ripristino            # o anche: ripristina ~/ripristino 20261225
rsync -a ~/ripristino/ mioserver:ripristino/
```

Poi sul server, con snippet già installato (`deploy/install.sh`):

```bash
sudo systemctl stop snippet-bot apache2
sudo rm -f /var/lib/snippet/snippet.db-wal /var/lib/snippet/snippet.db-shm
sudo install -o www-data -g www-data -m 0640 ripristino/snippet.db /var/lib/snippet/snippet.db
sudo rsync -a --chown=www-data:www-data ripristino/attachments/ /var/lib/snippet/attachments/
sudo install -o root -g www-data -m 0640 ripristino/config.php /var/www/html/snippet/config.php
sudo systemctl start apache2 snippet-bot
```

Alla fine cancellare le due cartelle `ripristino`: contengono il diario in chiaro.
Il file `.env` del bot non è nella copia.

### Passkey, HTTPS e accesso d'emergenza

Le passkey richiedono HTTPS e il modulo `openssl` di PHP, e valgono solo per il
nome di dominio su cui sono state create: se il dominio cambia, si entra con la
password e se ne creano di nuove. `deploy/htaccess.sample` contiene, commentata,
la riga HSTS: vale per tutto il dominio e tutte le sue porte, quindi va attivata
solo se nient'altro lì risponde in HTTP.

Se non si riesce più a entrare, dal server:

```bash
sudo -u www-data php /var/www/html/snippet/bin/snippet_access.php --status          # passkey, codici, ultimi accessi
sudo -u www-data php /var/www/html/snippet/bin/snippet_access.php --password-only   # spegne il doppio passo
sudo -u www-data php /var/www/html/snippet/bin/snippet_access.php --new-password    # nuova password, chiude tutte le sessioni
```

### Importare un archivio grande

Dal web si importano fino a 25 MB per file. Oltre, dal server:

```bash
sudo -u www-data php /var/www/html/snippet/bin/snippet_import.php /percorso/del/vault          # solo l'anteprima
sudo -u www-data php /var/www/html/snippet/bin/snippet_import.php --yes /percorso/del/vault    # importa
```

Accetta cartelle, ZIP e singoli file, leggibili dall'utente `www-data`. Gli ZIP
richiedono il modulo `zip` di PHP. Le voci entrano tutte insieme o nessuna.
Limiti: i tag annidati diventano semplici (`#a/b` → `#a-b`), i campi YAML che
snippet non conosce vengono segnalati e non importati.

### Test

```bash
php tests/run.php                  # logica: DB temporaneo, nessun dato reale toccato
python3 tests/test_http.py         # pagine e API su un'istanza temporanea (php -S)
python3 tests/test_bot_offline.py  # il bot quando rete, webapp o Telegram non rispondono
python3 tests/test_offsite.py      # copia cifrata e ripristino, con chiavi usa e getta
BOT_API_URL=... INGEST_URL=... INGEST_TOKEN=... python3 tests/bot_harness.py   # contro un'istanza di prova
```

## Configurazione (`config.php`)

| Chiave | Significato |
|---|---|
| `db_path` · `attachments_dir` · `log_dir` | percorsi dei dati, fuori dalla document root |
| `ingest_token` · `ingest_allow_ip` · `ingest_bootstrap_from` | accesso del bot alle API locali |
| `session_name` · `session_cookie_path` | isolamento della sessione dalle altre app del dominio |
| `trash_days` | giorni di permanenza nel cestino (30) |
| `keywords_per_entry` · `autotags_new_per_entry` | keyword per voce; tag automatici *nuovi* per voce |
| `link_min_score` · `correlate_max_links` | affinità minima (0–1) e numero massimo di correlazioni automatiche |
| `ml_url` · `ml_token` · `ml_embed_model` | servizio ML locale (vuoto = disattivato) |
| `semantic_floor` · `semantic_query_k` | soglie per affinità di significato fra voci e nella ricerca |
| `link_fetch` | anteprime dei link citati (`false` = mai in rete) |
| `chromium_bin` | dove cercare Chromium per il PDF del libro |
| `timezone` · `site_name` | fuso di visualizzazione (il DB è in UTC), nome nell'intestazione |

## Licenza

GPL-3.0-or-later — vedi [`LICENSE`](LICENSE).
