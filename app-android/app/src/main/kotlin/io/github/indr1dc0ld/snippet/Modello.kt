package io.github.indr1dc0ld.snippet

import android.app.Application
import android.content.Context
import android.graphics.Bitmap
import android.graphics.ImageDecoder
import android.net.Uri
import android.os.SystemClock
import android.provider.OpenableColumns
import androidx.compose.runtime.*
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.*
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.Semaphore
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.sync.withPermit
import java.io.File
import java.io.IOException
import java.nio.ByteBuffer
import java.util.UUID

enum class Scheda(val nome: String, val icona: String) { OGGI("Oggi", "oggi"), DIARIO("Diario", "diario"), SCRIVI("Scrivi", "scrivi"), ALTRO("Altro", "altro") }

sealed interface Schermata {
    /** Per ritrovare lo scorrimento. Senza nomi ne' testi: finisce fuori dall'app, nello stato salvato da Android. */
    val chiave: String get() = "${this::class.simpleName}-${hashCode()}"
    /** Riguarda una voce sola: sugli schermi larghi sta a destra, accanto all'elenco da cui si e' aperta. */
    val dettaglio: Boolean get() = this is Leggi || this is Foto || this is Modifica || this is Cronologia
    data class Leggi(val slug: String) : Schermata
    data class Foto(val allegato: Allegato) : Schermata
    data class Cerca(val testo: String = "") : Schermata
    data object Calendario : Schermata
    data object Etichette : Schermata
    data object Persone : Schermata
    data object Temi : Schermata
    data object Statistiche : Schermata
    data object Cestino : Schermata
    /** Voci con dei filtri, quelli dell'azione «list». */
    data class Elenco(val titolo: String, val filtri: Map<String, String>) : Schermata
    data class Modifica(val slug: String, val grezzo: String, val base: String) : Schermata
    data class Cronologia(val slug: String) : Schermata
}

/** L'elenco che resta togliendo le voci aperte sopra: l'ultima schermata e' quella a sinistra. */
fun senzaDettagli(p: List<Schermata>): List<Schermata> = p.dropLastWhile { it.dettaglio }

/** Una lettura: quella in corso, l'esito, e da quando e' la copia se il server non risponde. */
class Lettura<T>(val dati: T? = null, val errore: String? = null, val copia: Long? = null, val carica: Boolean = false)

class Modello(app: Application) : AndroidViewModel(app) {
    private val ctx: Context get() = getApplication()
    val api = Api.di(app)
    val magazzino = Magazzino.di(app)

    var collegato by mutableStateOf(api.collegato); private set
    var avviato by mutableStateOf(Preferenze.avviato); private set
    var bloccata by mutableStateOf(Preferenze.blocco); private set
    var scheda by mutableStateOf(Scheda.OGGI); private set
    val pila = mutableStateListOf<Schermata>()
    val avvisi = Channel<String>(Channel.BUFFERED)
    fun avvisa(s: String) { avvisi.trySend(s) }

    /** Le operazioni che un'attivita' deve lanciare: scelta di foto e file, scatto, microfono. */
    val richieste = Channel<Richiesta>(Channel.BUFFERED)
    enum class Richiesta { FOTO, FILE, SCATTO, MICROFONO, SBLOCCA, ATTIVA_BLOCCO, POSIZIONE, AVVISI }

    init {
        api.alloScollegamento = { viewModelScope.launch { azzera(); collegato = false; accesso = "Questo telefono è stato scollegato dal sito. Le voci non inviate sono ancora qui." } }
        viewModelScope.launch {
            withContext(Dispatchers.IO) { magazzino.orfani() }
            ricarica(); ripesca()
            launch { magazzino.cambi.collect { ricarica() } }
            launch { Vocale.pronte.drop(1).collect { ripesca(false) } }
            // arrivata al diario, da qui o dall'invio in sottofondo
            Coda.arrivi.drop(1).collect { postiLetti = false; versione++; leggiOggi(); if (voci.isNotEmpty()) leggiDiario(sopra = true) }
        }
    }

    /* ------------------------------------------------------- navigazione */

    /** Cresce quando una scheda deve tornare in cima: toccata di nuovo, o dopo un salvataggio. */
    var inCima by mutableIntStateOf(0); private set

    fun vai(s: Scheda) { if (scheda == s && pila.isEmpty()) inCima++; pila.clear(); lascia(); scheda = s; if (s == Scheda.OGGI) leggiOggi(); if (s == Scheda.DIARIO && voci.isEmpty()) leggiDiario() }
    fun apri(s: Schermata) { if (pila.lastOrNull() != s) pila.add(s); if (s is Schermata.Leggi) leggiVoce(s.slug) }
    /** Un giorno al posto di un altro: tornando indietro non si ripassano tutti. */
    fun sostituisci(s: Schermata) { chiudiDettagli(); if (pila.isNotEmpty()) pila.removeAt(pila.lastIndex); pila.add(s); lascia() }

    /** L'elenco in vista, da solo o accanto a una voce; null = una delle schede. */
    val elenco: Schermata? get() = senzaDettagli(pila).lastOrNull()
    /** La voce aperta accanto all'elenco. */
    val scelta: String? get() = (pila.lastOrNull { it is Schermata.Leggi } as? Schermata.Leggi)?.slug.takeIf { pila.lastOrNull()?.dettaglio == true }
    private fun chiudiDettagli() { while (pila.lastOrNull()?.dettaglio == true) pila.removeAt(pila.lastIndex) }
    /** Da un elenco: la voce prende il posto di quella gia' aperta accanto. */
    fun scegli(slug: String) { if (scelta == slug && pila.lastOrNull() is Schermata.Leggi) return; chiudiDettagli(); lascia(); apri(Schermata.Leggi(slug)) }
    /** Indietro dall'elenco, anche con una voce aperta accanto. */
    fun esci() { chiudiDettagli(); indietro() }

    /** Lo stato delle schermate aperte: resta girando il telefono e andando avanti e indietro. */
    private val stati = HashMap<Schermata, Any>()
    @Suppress("UNCHECKED_CAST")
    fun <T : Any> stato(s: Schermata, crea: () -> T): T = stati.getOrPut(s, crea) as T
    private fun lascia() { val vive = pila.toSet(); stati.filterKeys { it !in vive }.values.forEach { (it as? Modifica)?.fissa() }; stati.keys.retainAll(vive) }

    /** Cresce a ogni modifica del diario: chi e' aperto si rilegge. */
    var versione by mutableIntStateOf(0); private set

    fun indietro() { if (pila.isNotEmpty()) { pila.removeAt(pila.lastIndex); lascia(); (pila.lastOrNull() as? Schermata.Leggi)?.let { leggiVoce(it.slug) } } else vai(Scheda.OGGI) }

    /* ------------------------------------------------------------ blocco */

    private var uscita = 0L
    fun nascosta() { uscita = SystemClock.elapsedRealtime() }
    fun mostrata() {
        if (Preferenze.blocco && uscita > 0 && SystemClock.elapsedRealtime() - uscita >= Preferenze.attesaBlocco * 1000L) bloccata = true
        uscita = 0
        if (collegato && avviato) risveglio()
    }
    fun sbloccata() { bloccata = false; if (collegato && avviato) risveglio(); dopoLoSblocco?.invoke(); dopoLoSblocco = null }

    /** Quello che si e' chiesto da fuori e che ha senso solo ad app aperta. */
    private var dopoLoSblocco: (() -> Unit)? = null
    private fun quandoSiPuo(f: () -> Unit) { if (bloccata) dopoLoSblocco = f else f() }

    fun arrivo(a: Apertura, domanda: String?) {
        if (!avviato) return
        when (a) {
            Apertura.OGGI -> { pila.clear(); scheda = Scheda.OGGI; inCima++; if (collegato) leggiOggi() }
            Apertura.SCRIVI -> if (domanda.isNullOrBlank()) vai(Scheda.SCRIVI) else rispondi(domanda)
            Apertura.SCATTA -> { vai(Scheda.SCRIVI); quandoSiPuo { richieste.trySend(Richiesta.SCATTO) } }
        }
    }

    /** Da «Condividi». Si copia subito, anche ad app chiusa a chiave: il permesso di leggere quei file dura poco. */
    fun ricevi(testo: String, titolo: String, uri: List<Uri>) {
        val aveva = !bozza.vuota || bozza.titolo.isNotBlank()
        val t = accoda(bozza.testo, testo)
        // il titolo di una pagina gia' ripetuto nel testo non serve due volte
        scrivi(testo = t, titolo = bozza.titolo.ifBlank { titolo.replace("\n", " ").trim().take(200).takeIf { it.isNotEmpty() && !testo.contains(it) } ?: "" })
        aggiungi(uri, true)
        vai(Scheda.SCRIVI)
        if (aveva) avvisa("Aggiunto alla bozza che avevi già")
    }

    private fun risveglio() {
        spedisci()
        if (SystemClock.elapsedRealtime() - ultimoOggi > 300_000) leggiOggi()
        viewModelScope.launch { try { Specchio.aggiorna(ctx) } catch (_: ApiErrore) { } }
    }

    /* ----------------------------------------------------------- accesso */

    /** null = fermo, "" = in corso, altrimenti il messaggio da mostrare. */
    var accesso by mutableStateOf<String?>(null); private set
    var serveRecupero by mutableStateOf(false); private set

    fun collega(server: String, vararg campi: Pair<String, String>) {
        val s = indirizzo(server)
        if (s == null) { accesso = "Scrivi l'indirizzo completo, con https, per esempio https://esempio.org/snippet"; return }
        accesso = ""
        viewModelScope.launch {
            try {
                api.collega(s, *campi)
                accesso = null; serveRecupero = false; collegato = true
                scheda = Scheda.OGGI; pila.clear()
                if (avviato) { risveglio(); Postino.invia(ctx) }
            } catch (e: ApiErrore) { if (e.codice == "two_step") serveRecupero = true; accesso = e.message }
        }
    }

    fun comincia() { Preferenze.avviato = true; avviato = true; risveglio(); if (attesa.isNotEmpty()) Postino.invia(ctx) }

    private fun azzera() { oggi = Lettura(); voci = emptyList(); dopo = null; diario = Lettura(); voce = Lettura(); pila.clear(); stati.clear(); versione++; scheda = Scheda.OGGI; ultimoOggi = 0; figure.evictAll() }

    fun scollega() = viewModelScope.launch {
        bozzaInCorso?.cancelAndJoin()
        Vocale.ferma(ctx, false)
        api.scollega()
        withContext(Dispatchers.IO) { magazzino.tutto(); Meta.entries.forEach { m -> magazzino.cartella(m.cartella).deleteRecursively() }; File(ctx.cacheDir, "allegati").deleteRecursively() }
        Preferenze.blocco(false); Preferenze.copia(Copia.NO); Preferenze.avviato = false
        promemoria(-1); ricordi(-1); posti = emptyList(); postiLetti = false
        azzera(); bozza = magazzino.bozza(); avviato = false; collegato = false; accesso = null
    }

    fun copia(c: Copia) {
        if (c == Preferenze.copia) return
        Preferenze.copia(c)
        viewModelScope.launch {
            withContext(Dispatchers.IO) { magazzino.svuotaCopia() }
            if (c == Copia.NO) return@launch
            try { Specchio.aggiorna(ctx, true); if (avviato) avvisa("Copia pronta: ${withContext(Dispatchers.IO) { magazzino.quante() }} voci") }
            catch (e: ApiErrore) { avvisa("Copia rimandata: ${e.message}") }
        }
    }

    /* -------------------------------------------------------------- oggi */

    var oggi by mutableStateOf(Lettura<Oggi>()); private set
    private var ultimoOggi = 0L
    private var leggendoOggi: Job? = null

    /** Una richiesta nuova prende il posto di quella in corso, che potrebbe essere partita prima di un salvataggio. */
    fun leggiOggi() {
        leggendoOggi?.cancel()
        val prima = oggi
        oggi = Lettura(prima.dati, null, prima.copia, true)
        leggendoOggi = viewModelScope.launch {
            val tieni = Preferenze.copia != Copia.NO
            if (prima.dati == null && tieni) withContext(Dispatchers.IO) { magazzino.copia("oggi") }?.let { (j, q) -> oggi = Lettura(Oggi(j), null, q, true) }
            oggi = try {
                val j = api.leggi("today")
                if (tieni) withContext(Dispatchers.IO) { magazzino.copia("oggi", j) }
                ultimoOggi = SystemClock.elapsedRealtime()
                Lettura(Oggi(j))
            } catch (e: ApiErrore) { if (!collegato || e.codice == "auth") Lettura() else Lettura(oggi.dati, e.message, oggi.copia) }
        }
    }

    /* ------------------------------------------------------------ diario */

    var diario by mutableStateOf(Lettura<Unit>()); private set
    var voci by mutableStateOf<List<Voce>>(emptyList()); private set
    private var dopo: String? = null
    var altre by mutableStateOf(false); private set

    private var leggendoDiario: Job? = null

    /** [seguito]: la pagina dopo. [sopra]: solo le novita' in cima, senza perdere il punto in cui si legge. */
    fun leggiDiario(seguito: Boolean = false, sopra: Boolean = false) {
        if (seguito && (diario.carica || !altre)) return
        leggendoDiario?.cancel()
        val dalTelefono = diario.copia != null
        diario = Lettura(null, null, diario.copia, true)
        leggendoDiario = viewModelScope.launch {
            try {
                if (seguito && dalTelefono) { pagina(false); return@launch }
                val j = api.leggi("list", buildMap { put("limit", "30"); if (seguito) dopo?.let { put("after", it) } })
                val n = j.optJSONArray("entries").oggetti().map(::Voce)
                val sotto = if (sopra && !dalTelefono && n.isNotEmpty()) voci.filter { v -> v.creata < n.last().creata || (v.creata == n.last().creata && v.id < n.last().id) } else emptyList()
                voci = if (seguito) (voci + n).distinctBy { it.id } else n + sotto
                if (sotto.isEmpty()) { dopo = j.strNull("next"); altre = dopo != null }
                diario = Lettura()
            } catch (e: ApiErrore) {
                if (e.assente && Preferenze.copia != Copia.NO && !seguito) pagina(true)
                else diario = Lettura(null, e.message, diario.copia)
            }
        }
    }

    /** Una pagina dalla copia sul telefono. */
    private suspend fun pagina(daCapo: Boolean) {
        val n = withContext(Dispatchers.IO) { magazzino.voci(if (daCapo) null else voci.lastOrNull(), 30) }
        voci = if (daCapo) n else voci + n
        altre = n.size == 30
        diario = Lettura(null, null, Preferenze.ultimaCopia.takeIf { it > 0 } ?: 1)
    }

    /* -------------------------------------------------------------- voce */

    var voce by mutableStateOf(Lettura<VocePiena>()); private set
    private var leggendo: Job? = null

    /** C'e' una modifica cominciata e non ancora salvata, per la voce aperta. */
    var sospesa by mutableStateOf(false); private set
    fun leggiVoce(slug: String) {
        viewModelScope.launch { sospesa = withContext(Dispatchers.IO) { magazzino.copia(Modifica.chiave(slug)) != null } }
        leggendo?.cancel()
        val stessa = voce.dati?.voce?.slug == slug
        voce = Lettura(if (stessa) voce.dati else null, null, null, true)
        leggendo = viewModelScope.launch {
            val tieni = Preferenze.copia != Copia.NO
            try {
                val j = api.leggi("entry", mapOf("e" to slug))
                val v = VocePiena(j)
                if (tieni) withContext(Dispatchers.IO) { magazzino.metti(v.voce, true); magazzino.copia("voce-${v.voce.slug}", j) }
                voce = Lettura(v)
            } catch (e: ApiErrore) {
                if (e.codice == "missing") withContext(Dispatchers.IO) { magazzino.togliVoce(slug) }
                val c = if (e.assente && tieni) withContext(Dispatchers.IO) {
                    magazzino.copia("voce-$slug")?.let { VocePiena(it.first) to it.second }
                        ?: magazzino.voce(slug)?.let { VocePiena(org.json.JSONObject().put("entry", it.json)) to Preferenze.ultimaCopia }
                } else null
                voce = if (c != null) Lettura(c.first, null, c.second) else Lettura(null, e.message)
            }
        }
    }

    /** Un'azione del server e' in corso: i comandi aspettano. */
    var occupato by mutableStateOf(false); private set

    /** Un'azione che cambia il diario. [detto]: che cosa dire se riesce. [rileggi]: se tocca anche le altre pagine. */
    fun cambia(azione: String, campi: Map<String, String>, detto: String? = null, rileggi: Boolean = true, dopo: (org.json.JSONObject) -> Unit = {}) {
        if (occupato) return
        occupato = true
        viewModelScope.launch {
            try {
                val j = api.chiedi(azione, campi, lenta = true)
                if (rileggi) { versione++; leggiOggi() }
                dopo(j)
                if (detto != null) avvisa(detto)
            } catch (e: ApiErrore) { avvisa(e.message ?: "Non riuscito") } finally { occupato = false }
        }
    }

    /** Un'azione sulla voce aperta: il server risponde con la voce com'e' adesso. */
    fun sullaVoce(azione: String, detto: String?, vararg campi: Pair<String, String>) {
        val slug = voce.dati?.voce?.slug ?: return
        cambia(azione, mapOf("e" to slug) + campi, detto) { arrivata(it) }
    }

    private fun arrivata(j: org.json.JSONObject) {
        val v = VocePiena(j)
        if ((pila.lastOrNull() as? Schermata.Leggi)?.slug == v.voce.slug || voce.dati?.voce?.slug == v.voce.slug) { leggendo?.cancel(); voce = Lettura(v) }
        val sotto = voci.lastOrNull()
        voci = if (!v.voce.archiviata && sotto != null && v.voce.creata >= sotto.creata && voci.none { it.id == v.voce.id }) emptyList()   // e' tornata: si rilegge
            else if (v.voce.archiviata) voci.filter { it.id != v.voce.id } else voci.map { if (it.id == v.voce.id) v.voce else it }
        if (Preferenze.copia != Copia.NO) viewModelScope.launch(Dispatchers.IO) { magazzino.metti(v.voce, true); magazzino.copia("voce-${v.voce.slug}", j) }
        postiLetti = false
    }

    fun modificata(j: org.json.JSONObject, m: Modifica) {
        versione++; arrivata(j); leggiOggi(); sospesa = false
        val s = pila.lastOrNull()
        if (s is Schermata.Modifica && s.slug == m.slug) { pila.removeAt(pila.lastIndex); lascia() }
        avvisa("Voce aggiornata")
    }

    fun elimina(v: Voce) = cambia("delete", mapOf("e" to v.slug), "Nel cestino: la ripristini da «Altro»") {
        voci = voci.filter { x -> x.id != v.id }
        pila.removeAll { s -> (s as? Schermata.Leggi)?.slug == v.slug }; lascia()
        (pila.lastOrNull() as? Schermata.Leggi)?.let { s -> leggiVoce(s.slug) }
        viewModelScope.launch(Dispatchers.IO) { magazzino.togliVoce(v.slug); magazzino.togliCopia(Modifica.chiave(v.slug)) }
    }

    /** Riportata dal cestino: il diario si rilegge dall'inizio. */
    fun rileggiDiario() { voci = emptyList(); leggiDiario() }

    fun trascrivi(v: Voce) { Postino.trascrivi(ctx, v.slug); avvisa("Trascrizione chiesta: tira giù la pagina fra poco per vederla") }

    /* ---------------------------------------------------------- immagini */

    private val figure = object : android.util.LruCache<String, ImageBitmap>((Runtime.getRuntime().maxMemory() / 6).toInt()) {
        override fun sizeOf(key: String, value: ImageBitmap) = value.width * value.height * 4
    }
    private val poche = Semaphore(3)

    suspend fun figura(a: Allegato, lato: Int): ImageBitmap = figure["${a.id}-$lato"] ?: poche.withPermit {
        val f = api.allegato(a)
        withContext(Dispatchers.IO) { decodifica(f, lato) }.also { figure.put("${a.id}-$lato", it) }
    }

    suspend fun figura(a: AllegatoLocale, lato: Int): ImageBitmap = figure["${a.file}-$lato"] ?: withContext(Dispatchers.IO) { decodifica(magazzino.file(a), lato) }.also { figure.put("${a.file}-$lato", it) }

    private fun decodifica(f: File, lato: Int): ImageBitmap {
        val b = Chiave.cifra(ctx).flusso(f).use { it.readBytes() }
        return rimpicciolita(ImageDecoder.createSource(ByteBuffer.wrap(b)), lato, true).asImageBitmap()
    }

    /** Il lato lungo al massimo [lato]; la rotazione della fotocamera e' gia' applicata. */
    private fun rimpicciolita(s: ImageDecoder.Source, lato: Int, schermo: Boolean = false): Bitmap = ImageDecoder.decodeBitmap(s) { d, i, _ ->
        val m = maxOf(i.size.width, i.size.height)
        if (m > lato) d.setTargetSize(maxOf(1, (i.size.width.toLong() * lato / m).toInt()), maxOf(1, (i.size.height.toLong() * lato / m).toInt()))
        if (!schermo) d.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
    }

    /** In chiaro, per un'altra app: la cartella si svuota a ogni avvio. */
    suspend fun perAltri(a: Allegato): File {
        val f = api.allegato(a)
        return withContext(Dispatchers.IO) {
            val nome = a.nome.replace(Regex("[^\\p{L}\\p{N}._ -]"), "_").trimStart('.').ifEmpty { "allegato" }
            File(File(ctx.cacheDir, "aperti/${a.id}").apply { mkdirs() }, nome).also { o -> Chiave.cifra(ctx).flusso(f).use { i -> o.outputStream().use { i.copyTo(it) } } }
        }
    }

    /* ----------------------------------------------------------- scrivere */

    var bozza by mutableStateOf(magazzino.bozza()); private set
    var attesa by mutableStateOf<List<DaInviare>>(emptyList()); private set
    private var spedizioni by mutableIntStateOf(0)
    val spedendo get() = spedizioni > 0
    var aggiungendo by mutableIntStateOf(0); private set
    private var bozzaInCorso: Job? = null
    private val unaBozza = Mutex()

    private suspend fun ricarica() { attesa = withContext(Dispatchers.IO) { magazzino.coda(Stato.ATTESA, Stato.RIFIUTATA) } }

    fun scrivi(testo: String = bozza.testo, titolo: String = bozza.titolo) { bozza = bozza.copy(testo = testo, titolo = titolo); fissaBozza(400) }

    fun umore(n: Int) { bozza = bozza.copy(umore = if (bozza.umore == n) 0 else n); fissaBozza() }
    fun luogo(s: String) { bozza = bozza.copy(luogo = s); fissaBozza() }

    /** I luoghi gia' usati, per proporli e per riconoscerli dalla posizione. */
    var posti by mutableStateOf<List<Luogo>>(emptyList()); private set
    private var postiLetti = false
    fun leggiPosti() {
        if (postiLetti) return
        viewModelScope.launch {
            val tieni = Preferenze.copia != Copia.NO
            try {
                val j = api.leggi("places")
                if (tieni) withContext(Dispatchers.IO) { magazzino.copia("luoghi", j) }
                posti = luoghi(j); postiLetti = true
            } catch (_: ApiErrore) { if (tieni) withContext(Dispatchers.IO) { magazzino.copia("luoghi") }?.let { posti = luoghi(it.first) } }   // un server piu' vecchio non li da': si scrivono a mano
        }
    }

    /** null = ferma, "" = la sto cercando, altrimenti che cosa non va. */
    var cerca by mutableStateOf<String?>(null)
    var trovata by mutableStateOf<Pair<Double, Double>?>(null)
    private var cercando: Job? = null
    fun trova() {
        cercando?.cancel(); cerca = ""
        cercando = viewModelScope.launch {
            val l = posizione(ctx)
            // approssimativa vuol dire chilometri: segnerebbe un posto dove non si e' stati
            cerca = when { l == null -> "Non trovo la posizione. Scrivi il nome del luogo."; l.accuracy > PRECISA -> "La posizione è troppo approssimativa. Scrivi il nome del luogo."; else -> { trovata = l.latitude to l.longitude; null } }
        }
    }
    fun smettiDiCercare() { cercando?.cancel(); cerca = null; trovata = null }

    var promemoria by mutableIntStateOf(Preferenze.promemoria); private set
    var ricordi by mutableIntStateOf(Preferenze.ricordi); private set
    fun promemoria(m: Int) { Preferenze.promemoria = m; promemoria = m; Sveglia.punta(ctx) }
    fun ricordi(m: Int) { Preferenze.ricordi = m; ricordi = m; Sveglia.punta(ctx) }
    /** Da fare quando le notifiche sono permesse. */
    var conAvvisi: (() -> Unit)? = null

    /** La bozza va sul telefono poco dopo l'ultima battuta. */
    private fun fissaBozza(attesa: Long = 0) {
        bozzaInCorso?.cancel()
        bozzaInCorso = viewModelScope.launch {
            delay(attesa)
            unaBozza.withLock { withContext(NonCancellable + Dispatchers.IO) { val b = bozza; if (b.vuota && b.titolo.isBlank()) magazzino.togli(b) else magazzino.salva(b) } }
        }
    }
    /** Subito: l'app sta uscendo di scena. */
    fun fissa() { stati.values.filterIsInstance<Modifica>().forEach { it.fissa() }; bozzaInCorso?.cancel(); val b = bozza; if (!b.vuota || b.titolo.isNotBlank()) magazzino.salva(b) }

    fun rispondi(domanda: String) { if (bozza.titolo.isBlank() && bozza.vuota) scrivi(titolo = domanda) else avvisa("Hai già una bozza: salvala, poi rispondi."); vai(Scheda.SCRIVI) }

    fun togli(a: AllegatoLocale) { bozza = bozza.copy(allegati = bozza.allegati - a); fissaBozza(); viewModelScope.launch(Dispatchers.IO) { magazzino.file(a).delete() } }

    fun scarta() {
        val b = bozza
        bozzaInCorso?.cancel()
        bozza = nuova()
        viewModelScope.launch { unaBozza.withLock { withContext(Dispatchers.IO) { magazzino.togli(b) } } }
    }
    private fun nuova() = DaInviare(UUID.randomUUID().toString(), Stato.BOZZA, "", "", emptyList(), 0)

    /** Prima si salva qui, poi si spedisce: da questo momento la voce non si puo' piu' perdere. */
    fun salva() {
        val b = bozza
        if (b.vuota || aggiungendo > 0) return
        if (b.allegati.sumOf { it.byte } + b.testo.length * 3L + 100_000 > Preferenze.maxInvio) { avvisa("Allegati troppo grandi insieme: il massimo per invio è ${peso(Preferenze.maxInvio)}."); return }
        bozzaInCorso?.cancel()
        viewModelScope.launch {
            try {
                unaBozza.withLock { withContext(Dispatchers.IO) { magazzino.salva(b.copy(stato = Stato.ATTESA, scritta = System.currentTimeMillis())) } }
            } catch (e: Exception) { avvisa("Non riesco a salvare sul telefono: ${e.message}"); return@launch }
            bozza = nuova()
            vai(Scheda.OGGI); inCima++
            Postino.invia(ctx)
            spedisci(b.id)
        }
    }

    /** [detta]: la voce di cui dire com'e' andata. Puo' averla spedita l'invio in sottofondo: si guarda dov'e' finita. */
    fun spedisci(detta: String? = null) {
        viewModelScope.launch {
            spedizioni++
            val g = try { Coda.invia(ctx) } finally { spedizioni-- }
            val sua = detta?.let { id -> withContext(Dispatchers.IO) { magazzino.coda(Stato.ATTESA, Stato.RIFIUTATA) }.find { it.id == id }?.stato }
            when {
                g.rifiutate > 0 || sua == Stato.RIFIUTATA -> avvisa("Una voce non è stata accettata: la trovi in Oggi, con il motivo.")
                detta == null -> {}
                sua == null -> avvisa("Salvata nel diario")
                else -> avvisa("Salvata sul telefono: parte da sola appena il server risponde")
            }
        }
    }

    fun riprova(d: DaInviare) = viewModelScope.launch { withContext(Dispatchers.IO) { magazzino.salva(d.copy(stato = Stato.ATTESA, motivo = "")) }; Postino.invia(ctx); spedisci(d.id) }
    fun elimina(d: DaInviare) = viewModelScope.launch(Dispatchers.IO) { magazzino.togli(d) }

    /** Una voce rifiutata torna nel modulo per correggerla. */
    fun correggi(d: DaInviare) {
        if (!bozza.vuota) { avvisa("Hai già una bozza: salvala o scartala, poi correggi questa."); vai(Scheda.SCRIVI); return }
        // un altro client_id: il contenuto cambia, e' un altro invio
        val b = d.copy(id = UUID.randomUUID().toString(), stato = Stato.BOZZA, motivo = "")
        bozza = b
        viewModelScope.launch { unaBozza.withLock { withContext(Dispatchers.IO) { magazzino.salva(b); magazzino.togli(d.copy(allegati = emptyList())) } } }
        vai(Scheda.SCRIVI)
    }

    /* ---------------------------------------------------------- allegati */

    fun aggiungi(uri: List<Uri>, foto: Boolean, dopo: () -> Unit = {}) {
        if (uri.isEmpty()) return
        aggiungendo++
        viewModelScope.launch {
            try { for (u in uri) {
                if (bozza.allegati.size >= Preferenze.maxQuanti) { avvisa("Il massimo è ${Preferenze.maxQuanti} allegati per voce."); break }
                try { attacca(withContext(Dispatchers.IO) { copia(u, foto) }) }
                catch (_: TroppoGrande) { avvisa("Un file supera il massimo di ${peso(Preferenze.maxFile)}: non l'ho aggiunto.") }
                catch (_: Exception) { avvisa("Un file non si legge: non l'ho aggiunto.") }
            } } finally { aggiungendo--; dopo() }
        }
    }

    private fun attacca(a: AllegatoLocale) { bozza = bozza.copy(allegati = bozza.allegati + a); fissaBozza() }

    private fun copia(u: Uri, foto: Boolean): AllegatoLocale {
        val r = ctx.contentResolver
        val cifra = Chiave.cifra(ctx)
        val mime = r.getType(u) ?: "application/octet-stream"
        var nome = try { r.query(u, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { if (it.moveToFirst()) it.getString(0) else null } } catch (_: Exception) { null } ?: "allegato"
        val f = magazzino.nuovoFile()
        if (foto && mime.startsWith("image/") && mime != "image/gif") {
            // come il sito: al massimo 2560 px, senza i dati della fotocamera (posizione compresa)
            val b = try { rimpicciolita(ImageDecoder.createSource(r, u), 2560) } catch (_: IOException) { null }
            if (b != null) {
                val o = java.io.ByteArrayOutputStream(); b.compress(Bitmap.CompressFormat.JPEG, 88, o)
                val n = cifra.chiudiFile(o.toByteArray().inputStream(), f, Preferenze.maxFile)
                nome = nome.substringBeforeLast('.') + ".jpg"
                return AllegatoLocale(f.name, nome, "image/jpeg", false, n)
            }
        }
        val n = (r.openInputStream(u) ?: throw IOException("vuoto")).use { cifra.chiudiFile(it, f, Preferenze.maxFile) }
        if (n == 0L) { f.delete(); throw IOException("vuoto") }
        return AllegatoLocale(f.name, nome, mime, false, n)
    }

    /* ------------------------------------------------------------ vocali */

    /** La registrazione per la bozza. Quella al volo ha il suo pannello. */
    val registra: Registratore? get() = Vocale.corrente.takeIf { Vocale.meta == Meta.BOZZA }

    fun avviaVocale() {
        if (Vocale.corrente != null) { if (registra == null) avvisa("C'è già un vocale in corso: finiscilo dalla notifica."); return }
        if (bozza.allegati.size >= Preferenze.maxQuanti) { avvisa("Il massimo è ${Preferenze.maxQuanti} allegati per voce."); return }
        if (!Vocale.avvia(ctx, Meta.BOZZA)) avvisa("Il microfono non risponde.")
    }

    fun ferma(tieni: Boolean) = Vocale.ferma(ctx, tieni)

    private val unaPesca = Mutex()

    /** Le registrazioni finite vanno nella bozza. [vecchie]: le ha lasciate un avvio precedente, e si dice. */
    private suspend fun ripesca(vecchie: Boolean = true) = unaPesca.withLock {
        for (f in withContext(Dispatchers.IO) { Vocale.finite(ctx, Meta.BOZZA) }) { accogli(f); if (vecchie) avvisa("Ho ritrovato una registrazione: è nella bozza.") }
    }

    private suspend fun accogli(f: File) {
        aggiungendo++
        try {
            attacca(withContext(Dispatchers.IO) { Vocale.chiudi(ctx, f) })
            withContext(Dispatchers.IO) { unaBozza.withLock { magazzino.salva(bozza) } }
            f.delete()   // solo ora: la copia cifrata e' nella bozza
        } catch (_: TroppoGrande) { avvisa("La registrazione supera il massimo di ${peso(Preferenze.maxFile)}."); f.delete() }
        catch (_: IOException) { avvisa("Non riesco a salvare la registrazione: la ritrovi alla prossima apertura.") }
        finally { aggiungendo-- }
    }

    override fun onCleared() { api.alloScollegamento = null }
}
