# Snippet per Android

App nativa per il proprio [Snippet](../README.md): si scrive, si allegano foto e
vocali e si rilegge il diario, anche quando manca la rete.

**In preparazione (0.2.0), circa 4 MB.** Si legge, si scrive e si registra. Ricerca, calendario, tag,
modifica e cestino sono sul sito. Serve Snippet 1.1.0 o successivo sul server.

Kotlin e Jetpack Compose, Android 9 o successivo. Nessun servizio esterno: l'app
parla soltanto con l'indirizzo che le si dà, in HTTPS. Niente Firebase, niente
statistiche, niente pubblicità.

![Oggi, il diario, una voce, la scrittura](schermate/telefono.webp)

![Umore e luogo, il vocale al volo, gli avvisi](schermate/fuori.webp)

## Che cosa fa

- **Collegamento** con un codice a uso singolo, preso dal sito in «Accesso e
  sicurezza». In alternativa utente e password, più un codice di recupero se il
  doppio passo è acceso.
- **Oggi**: ciò che si è scritto, la domanda del giorno, i ricordi, le voci fissate.
- **Diario** da scorrere, con testo e foto. Dentro una voce: audio e video, documenti,
  note e voci vicine.
- **Scrivi**: titolo se si vuole, testo, vocali, scatti, foto e file, umore e luogo. La
  bozza si salva mentre si scrive e resta anche se l'app si chiude.
- **Vocale a schermo spento.** La registrazione va avanti con lo schermo spento o con
  un'altra app davanti; si finisce anche dalla notifica.
- **Vocale al volo** dalla tendina, dal widget o tenendo premuta l'icona dell'app: si
  parla, si tocca «Fatto» e il vocale parte da solo per il diario, senza passare dalla
  bozza. Tendina e widget si aggiungono da «Altro».
- **Luogo**: un nome, fra quelli già usati o nuovo. «Dove sono» aggiunge il punto e
  riconosce i luoghi già usati entro 200 metri.
- **Condividi** da un'altra app: testo, link, foto e documenti finiscono nella bozza.
- **Avvisi**, spenti finché non si accendono: un promemoria all'ora scelta, con la domanda
  del giorno, che tace se si è già scritto; i ricordi dei mesi e degli anni passati.
- **Scrivere senza rete.** La voce va prima sul telefono, poi parte, anche ad app chiusa.
  Ha la data di quando la si è salvata, e un invio ripetuto non crea doppioni. Se il
  server la rifiuta, l'app dice perché e permette di correggerla.
- **Leggere senza rete**, se lo si accende: gli ultimi 90 giorni più le voci aperte,
  oppure tutto il diario.
- **Blocco** con impronta, volto o PIN del telefono.
- Tema chiaro, scuro o come il telefono, con i colori e le icone del sito.

Le foto scelte con «Foto» e gli scatti vengono ridotti a 2560 px e perdono i dati della
fotocamera, posizione compresa. Con «File» tutto passa com'è.

## Che cosa resta sul telefono

| | |
|---|---|
| Voci non ancora inviate e bozza | cifrate, finché non arrivano al diario |
| Copia del diario | solo se la si accende; cifrata, con gli allegati aperti (al massimo 400 MB) |
| Gettone del dispositivo | cifrato; la password non si conserva |

La cifratura è AES-256-GCM, con una chiave avvolta da quella del Keystore di Android,
che non esce dal telefono. In chiaro restano solo date e numeri delle voci. Tutto è
escluso dai backup. Lasciata l'app, la sua anteprima fra quelle recenti è vuota.

Tre limiti da conoscere:

- Il blocco chiude l'app, non aggiunge un'altra cifratura: le voci in attesa devono
  poter partire anche ad app chiusa.
- Un vocale è in chiaro, nella cartella privata dell'app, mentre lo si registra. Un
  documento aperto con un'altra app lo è finché Snippet non si riavvia.
- **Scollegando il telefono dall'app** si cancella tutto. **Scollegandolo dal sito** la
  copia si cancella al primo contatto con il server; le voci non inviate restano, e
  partono quando ci si ricollega.

## Permessi

Si chiedono solo quando servono; anche negandoli l'app funziona.

| | |
|---|---|
| Microfono | per i vocali |
| Posizione precisa | solo quando si tocca «Dove sono», mai in sottofondo. La chiede ad Android, senza servizi di Google; parte solo salvando la voce |
| Notifiche | registrazione in corso, avvisi, voci che il diario non ha accettato |

Le notifiche e il widget non mostrano mai il testo di una voce. Il vocale al volo non
chiede lo sblocco di Snippet: chi ha in mano il telefono sbloccato può aggiungere un
vocale, non leggere il diario.

Gli avvisi possono tardare di qualche minuto, o di più se il telefono è fermo da ore:
l'app non chiede il permesso delle sveglie esatte.

## Compilare

Servono JDK 21 e Android SDK (piattaforma 37, build-tools).

```bash
./gradlew testDebugUnitTest assembleDebug     # app/build/outputs/apk/debug/
```

Per una versione firmata, la prima volta si crea la chiave, poi si compila:

```bash
./compila.sh --chiave        # in ~/.config/snippet-android: conservarne una copia
./compila.sh                 # dist/
```

Con `SNIPPET_SERVER=https://…` nel file `ambiente` l'indirizzo compare già scritto al
primo avvio. `./compila.sh --pubblica` ne fa uno senza alcun indirizzo.

Le icone si disegnano in `webapp/lib_icons.php` e in `strumenti/icone.py`, che le porta
nell'app: `python3 strumenti/icone.py`.

## Com'è fatta

| File | Che cosa |
|---|---|
| `Api.kt` | richieste a `webapp/app.php` |
| `Cifra.kt` · `Base.kt` | cifratura, chiave, preferenze, date |
| `Magazzino.kt` | archivio sul telefono: copia, bozza, coda |
| `Postino.kt` | invio delle voci in attesa, copia del diario |
| `Vocale.kt` | registrazione, vocale al volo, tendina |
| `Avvisi.kt` | notifiche, promemoria, widget |
| `Dintorni.kt` | posizione |
| `Modello.kt` | stato dell'app |
| `Testo.kt` | il Markdown leggero, con le regole del sito |
| `Schermate.kt` · `Scrivi.kt` · `Media.kt` · `Ui.kt` · `Tema.kt` | interfaccia |

Licenza GPL-3.0, come il resto di Snippet.
