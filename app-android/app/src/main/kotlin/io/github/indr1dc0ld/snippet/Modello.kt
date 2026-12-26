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
    data class Leggi(val slug: String) : Schermata
    data class Foto(val allegato: Allegato) : Schermata
}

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
    enum class Richiesta { FOTO, FILE, SCATTO, MICROFONO, SBLOCCA, ATTIVA_BLOCCO }

    init {
        api.alloScollegamento = { viewModelScope.launch { azzera(); collegato = false; accesso = "Questo telefono è stato scollegato dal sito. Le voci non inviate sono ancora qui." } }
        viewModelScope.launch {
            withContext(Dispatchers.IO) { magazzino.orfani() }
            ricarica(); ripesca()
            launch { magazzino.cambi.collect { ricarica() } }
            // arrivata al diario, da qui o dall'invio in sottofondo
            Coda.arrivi.drop(1).collect { leggiOggi(); if (voci.isNotEmpty()) leggiDiario(sopra = true) }
        }
    }

    /* ------------------------------------------------------- navigazione */

    /** Cresce quando una scheda deve tornare in cima: toccata di nuovo, o dopo un salvataggio. */
    var inCima by mutableIntStateOf(0); private set

    fun vai(s: Scheda) { if (scheda == s && pila.isEmpty()) inCima++; pila.clear(); scheda = s; if (s == Scheda.OGGI) leggiOggi(); if (s == Scheda.DIARIO && voci.isEmpty()) leggiDiario() }
    fun apri(s: Schermata) { if (pila.lastOrNull() != s) pila.add(s); if (s is Schermata.Leggi) leggiVoce(s.slug) }
    fun indietro() { if (pila.isNotEmpty()) { pila.removeAt(pila.lastIndex); (pila.lastOrNull() as? Schermata.Leggi)?.let { leggiVoce(it.slug) } } else vai(Scheda.OGGI) }

    /* ------------------------------------------------------------ blocco */

    private var uscita = 0L
    fun nascosta() { uscita = SystemClock.elapsedRealtime(); if (registra != null) fermaVocale() }
    fun mostrata() {
        if (Preferenze.blocco && uscita > 0 && SystemClock.elapsedRealtime() - uscita >= Preferenze.attesaBlocco * 1000L) bloccata = true
        uscita = 0
        if (collegato && avviato) risveglio()
    }
    fun sbloccata() { bloccata = false; if (collegato && avviato) risveglio() }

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

    private fun azzera() { oggi = Lettura(); voci = emptyList(); dopo = null; diario = Lettura(); voce = Lettura(); pila.clear(); scheda = Scheda.OGGI; ultimoOggi = 0; figure.evictAll() }

    fun scollega() = viewModelScope.launch {
        bozzaInCorso?.cancelAndJoin()
        api.scollega()
        withContext(Dispatchers.IO) { magazzino.tutto(); File(ctx.cacheDir, "allegati").deleteRecursively() }
        Preferenze.blocco(false); Preferenze.copia(Copia.NO); Preferenze.avviato = false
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

    fun leggiVoce(slug: String) {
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

    /** La bozza va sul telefono poco dopo l'ultima battuta. */
    private fun fissaBozza(attesa: Long = 0) {
        bozzaInCorso?.cancel()
        bozzaInCorso = viewModelScope.launch {
            delay(attesa)
            unaBozza.withLock { withContext(NonCancellable + Dispatchers.IO) { val b = bozza; if (b.vuota && b.titolo.isBlank()) magazzino.togli(b) else magazzino.salva(b) } }
        }
    }
    /** Subito: l'app sta uscendo di scena. */
    fun fissa() { bozzaInCorso?.cancel(); val b = bozza; if (!b.vuota || b.titolo.isNotBlank()) magazzino.salva(b) }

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

    var registra by mutableStateOf<Registratore?>(null); private set

    fun avviaVocale() {
        if (registra != null) return
        if (bozza.allegati.size >= Preferenze.maxQuanti) { avvisa("Il massimo è ${Preferenze.maxQuanti} allegati per voce."); return }
        registra = try { Registratore(ctx, magazzino.cartella("registrazioni")) } catch (e: Exception) { avvisa("Il microfono non risponde."); null }
    }

    fun fermaVocale(tieni: Boolean = true) {
        val r = registra ?: return
        registra = null
        val buona = r.ferma()
        if (!tieni) { r.file.delete(); return }
        if (!buona) { r.file.delete(); avvisa("Registrazione troppo breve."); return }
        viewModelScope.launch { accogli(r.file, r.secondi) }
    }

    private suspend fun accogli(f: File, secondi: Int) {
        aggiungendo++
        try {
            val a = withContext(Dispatchers.IO) {
                val o = magazzino.nuovoFile()
                val n = Chiave.cifra(ctx).chiudiFile(f.inputStream(), o, Preferenze.maxFile)
                AllegatoLocale(o.name, "vocale." + f.extension, if (f.extension == "ogg") "audio/ogg" else "audio/mp4", true, n, secondi)
            }
            attacca(a)
            withContext(Dispatchers.IO) { unaBozza.withLock { magazzino.salva(bozza) } }
            f.delete()   // solo ora: la copia cifrata e' nella bozza
        } catch (_: TroppoGrande) { avvisa("La registrazione supera il massimo di ${peso(Preferenze.maxFile)}."); f.delete() }
        catch (_: IOException) { avvisa("Non riesco a salvare la registrazione: la ritrovi alla prossima apertura.") }
        finally { aggiungendo-- }
    }

    /** Registrazioni rimaste a meta' perche' l'app si e' chiusa: si ritrova quello che era gia' stato detto. */
    private suspend fun ripesca() {
        val f = withContext(Dispatchers.IO) { magazzino.cartella("registrazioni").listFiles()?.sortedBy { it.lastModified() } ?: emptyList() }
        for (x in f) if (x.length() < 2000) x.delete() else { accogli(x, 0); avvisa("Ho ritrovato una registrazione: è nella bozza.") }
    }

    override fun onCleared() { registra?.ferma(); api.alloScollegamento = null }
}
