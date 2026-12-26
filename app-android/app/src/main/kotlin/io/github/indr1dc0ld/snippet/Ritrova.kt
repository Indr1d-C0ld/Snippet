package io.github.indr1dc0ld.snippet

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import org.json.JSONObject
import java.text.Normalizer
import java.time.LocalDate
import java.time.YearMonth

/*
 * Cio' che serve a ritrovare: le letture di ricerca, calendario, tag, persone, temi e statistiche.
 * Ogni schermata aperta ha il suo oggetto, tenuto dal modello finche' la schermata e' nella pila.
 */

/* ------------------------------------------------- parole, senza Android */

/** Minuscole e senza accenti: «Perché» si trova anche scrivendo «perche». */
fun piega(s: String): String = Normalizer.normalize(s.lowercase(), Normalizer.Form.NFD).replace(Regex("\\p{Mn}+"), "")

private val FILTRO = Regex("""(?<!\S)(?:tag|persona|p|da|dal|a|al|tema|fonte|umore|luogo):(?:"[^"]+"|\S+)""", RegexOption.IGNORE_CASE)

/** Le parole di una ricerca fatta sul telefono, e se c'erano filtri, che qui non valgono. */
fun paroleCercate(q: String): Pair<List<String>, Boolean> {
    val senza = FILTRO.replace(q, " ")
    val p = Regex("[\\p{L}\\p{N}]+").findAll(piega(senza)).map { it.value }.toList()
    return p to (senza != q)
}

/** Ci sono tutte le parole, anche come pezzi di altre. */
fun contiene(testo: String, parole: List<String>): Boolean = parole.isNotEmpty() && piega(testo).let { t -> parole.all { it in t } }

/** Quello che di una voce si cerca sul telefono. */
val Voce.cercabile get() = "$titolo\n$testo\n$luogo\n${tag.joinToString(" ") { it.first }}"

/** Il pezzo di testo trovato, con le parole fra \u0002 e \u0003: i tratti, e quali evidenziare. */
fun tratti(s: String): List<Pair<String, Boolean>> = buildList {
    var dentro = false; val b = StringBuilder()
    fun chiudi() { if (b.isNotEmpty()) add(b.toString() to dentro); b.clear() }
    for (c in s) when (c) { '\u0002' -> { chiudi(); dentro = true }; '\u0003' -> { chiudi(); dentro = false }; else -> b.append(c) }
    chiudi()
}

/** Un nome dentro un filtro di ricerca: con gli spazi va fra virgolette. */
fun filtro(chiave: String, nome: String): String = "$chiave:" + if (nome.any { it.isWhitespace() }) "\"${nome.replace("\"", "")}\"" else nome

/** Se si puo' decidere sul telefono quali voci passano questi filtri: persone e temi li sa solo il server. */
fun filtriLocali(f: Map<String, String>) = "person" !in f && "theme" !in f

fun passa(f: Map<String, String>, giorno: String, tag: List<String>, archiviata: Boolean = false, fissata: Boolean = false, foto: Boolean = false, audio: Boolean = false): Boolean =
    (when (f["archived"]) { "1" -> archiviata; "all" -> true; else -> !archiviata }) &&
    (f["from"]?.let { giorno >= it } ?: true) && (f["to"]?.let { giorno <= it } ?: true) && (f["tag"]?.let { it in tag } ?: true) &&
    (f["pinned"] != "1" || fissata) && (f["photo"] != "1" || foto) && (f["audio"] != "1" || audio)

fun passa(f: Map<String, String>, v: Voce) = passa(f, v.giorno, v.tag.map { it.first }, v.archiviata, v.fissata, v.allegati.any { it.foto }, v.allegati.any { it.audio })

/** Il giorno o il mese accanto. null se i filtri non sono un giorno o un mese intero. */
fun periodoVicino(f: Map<String, String>, segno: Long): Map<String, String>? {
    val a = f["from"]?.let { LocalDate.parse(it) } ?: return null; val b = f["to"]?.let { LocalDate.parse(it) } ?: return null
    return when {
        a == b -> a.plusDays(segno).toString().let { f + mapOf("from" to it, "to" to it) }
        a == YearMonth.from(a).atDay(1) && b == YearMonth.from(a).atEndOfMonth() -> YearMonth.from(a).plusMonths(segno).let { f + mapOf("from" to "${it.atDay(1)}", "to" to "${it.atEndOfMonth()}") }
        else -> null
    }
}

/* ------------------------------------------------------------ una lettura */

/** Una pagina che si legge in una volta sola. [copia]: il nome con cui tenerla sul telefono, se la copia e' accesa. */
class Pagina(private val vm: Modello, private val azione: String, private val campi: Map<String, String> = emptyMap(), private val copia: String? = null) {
    var lettura by mutableStateOf(Lettura<JSONObject>()); private set
    private var letta = -1
    private var lavoro: Job? = null

    /** Da chiamare a ogni apertura: rilegge solo se nel frattempo qualcosa e' cambiato. */
    fun aggiorna() { if (letta != vm.versione) leggi() }

    fun leggi() {
        letta = vm.versione
        lavoro?.cancel()
        lettura = Lettura(lettura.dati, null, lettura.copia, true)
        lavoro = vm.viewModelScope.launch {
            val tieni = copia != null && Preferenze.copia != Copia.NO
            lettura = try {
                val j = vm.api.chiedi(azione, campi)
                if (tieni) withContext(Dispatchers.IO) { vm.magazzino.copia(copia!!, j) }
                Lettura(j)
            } catch (e: ApiErrore) {
                val c = if (tieni && e.assente) withContext(Dispatchers.IO) { vm.magazzino.copia(copia!!) } else null
                if (c != null) Lettura(c.first, null, c.second) else Lettura(lettura.dati, e.message)
            }
        }
    }

    /** La risposta di un'azione che contiene gia' la pagina nuova. */
    fun metti(j: JSONObject) { lavoro?.cancel(); lettura = Lettura(j) }
}

/** Un elenco di voci con dei filtri: un giorno, un tag, una persona, un tema. */
class Raccolta(private val vm: Modello, private val filtri: Map<String, String>) {
    var lettura by mutableStateOf(Lettura<Unit>()); private set
    var voci by mutableStateOf<List<Voce>>(emptyList()); private set
    var totale by mutableStateOf<Int?>(null); private set
    var altre by mutableStateOf(false); private set
    private var dopo: String? = null
    private var letta = -1
    private var lavoro: Job? = null

    val dettagli: Pagina? = filtri["tag"]?.let { Pagina(vm, "tag", mapOf("name" to it)) } ?: filtri["person"]?.let { Pagina(vm, "person", mapOf("id" to it)) }

    fun aggiorna() { dettagli?.aggiorna(); if (letta != vm.versione) leggi() }

    fun leggi(seguito: Boolean = false) {
        if (seguito && (lettura.carica || !altre)) return
        letta = vm.versione
        lavoro?.cancel()
        lettura = Lettura(null, null, null, true)
        lavoro = vm.viewModelScope.launch {
            try {
                val quante = if (seguito) 30 else voci.size.coerceIn(30, 100)   // dopo una modifica non si perde il punto
                val j = vm.api.chiedi("list", filtri + buildMap { put("limit", "$quante"); if (seguito) dopo?.let { put("after", it) } })
                // un server piu' vecchio ignora i filtri, e darebbe tutto il diario
                if (!seguito && !j.has("total")) throw ApiErrore("unknown", 200, SERVER_VECCHIO)
                val n = j.optJSONArray("entries").oggetti().map(::Voce)
                voci = if (seguito) (voci + n).distinctBy { it.id } else n
                dopo = j.strNull("next"); altre = dopo != null
                if (!seguito) totale = j.optInt("total")
                lettura = Lettura()
            } catch (e: ApiErrore) {
                if (e.assente && !seguito && Preferenze.copia != Copia.NO && filtriLocali(filtri)) {
                    voci = withContext(Dispatchers.IO) { vm.magazzino.quali(300) { passa(filtri, it) } }
                    altre = false; totale = voci.size
                    lettura = Lettura(null, null, Preferenze.ultimaCopia.takeIf { it > 0 } ?: 1)
                } else lettura = Lettura(null, e.message)
            }
        }
    }
}

/* --------------------------------------------------------------- ricerca */

class Trovata(val voce: Voce, val pezzo: String, val affinita: Int?)

enum class Modo(val chiave: String, val nome: String) { TUTTO("auto", "Parole e significato"), PAROLE("parole", "Solo parole"), SIGNIFICATO("significato", "Per significato") }

class Ricerca(private val vm: Modello, inizio: String) {
    var testo by mutableStateOf(inizio)
    var modo by mutableStateOf(Modo.TUTTO); private set
    var perData by mutableStateOf(false); private set
    var archiviate by mutableStateOf(false); private set
    /** Quella a cui si riferiscono i risultati; null = non si e' ancora cercato. */
    var cercata by mutableStateOf<String?>(null); private set
    var lettura by mutableStateOf(Lettura<Unit>()); private set
    var trovate by mutableStateOf<List<Trovata>>(emptyList()); private set
    var totale by mutableStateOf(0); private set
    var altre by mutableStateOf(false); private set
    var nota by mutableStateOf(""); private set
    private var pagina = 1
    private var letta = vm.versione
    private var lavoro: Job? = null
    val salvate = Pagina(vm, "saved", copia = "ricerche")

    fun modo(m: Modo) { modo = m; ancora() }
    fun perData(s: Boolean) { perData = s; ancora() }
    fun archiviate(s: Boolean) { archiviate = s; ancora() }
    private fun ancora() { if (cercata != null) cerca() }
    fun aggiorna() { salvate.aggiorna(); if (cercata == null) { if (testo.isNotBlank()) cerca() } else if (letta != vm.versione) cerca(cima = false) }

    fun cerca(q: String) { testo = q; cerca() }

    /** Risultati nuovi da leggere dall'inizio; lo schermo lo spegne quando e' tornato in cima. */
    var inCima by mutableStateOf(false)

    fun cerca(seguito: Boolean = false, cima: Boolean = true) {
        if (seguito && (lettura.carica || !altre)) return
        val q = if (seguito) cercata ?: return else testo.trim()
        if (q.isEmpty()) { pulisci(); return }
        if (!seguito) { if (q != cercata) { trovate = emptyList(); totale = 0 }; pagina = 1; altre = false; nota = "" }
        letta = vm.versione
        cercata = q
        lavoro?.cancel()
        lettura = Lettura(null, null, null, true)
        lavoro = vm.viewModelScope.launch {
            try {
                val p = if (seguito) pagina + 1 else 1
                val j = vm.api.chiedi("search", mapOf("q" to q, "mode" to modo.chiave, "sort" to if (perData) "date" else "rel", "archived" to if (archiviate) "1" else "0", "page" to "$p"))
                val n = j.optJSONArray("entries").oggetti().map { Trovata(Voce(it), it.str("snip").replace(Regex("\\s+"), " ").trim(), if (it.isNull("sim")) null else it.optInt("sim")) }
                trovate = if (seguito) (trovate + n).distinctBy { it.voce.id } else n
                if (!seguito && cima) inCima = true
                pagina = p; totale = j.optInt("total"); altre = j.optBoolean("more")
                nota = listOf(j.str("filters"), j.str("note")).filter { it.isNotEmpty() }.joinToString(". ")
                lettura = Lettura()
            } catch (e: ApiErrore) {
                if (e.assente && !seguito && Preferenze.copia != Copia.NO) {
                    val (parole, filtri) = paroleCercate(q)
                    trovate = withContext(Dispatchers.IO) { vm.magazzino.quali(200) { contiene(it.cercabile, parole) } }.map { Trovata(it, "", null) }
                    totale = trovate.size
                    nota = "Solo parole, nelle voci che sono sul telefono" + if (filtri) ". I filtri qui non valgono" else ""
                    lettura = Lettura(null, null, Preferenze.ultimaCopia.takeIf { it > 0 } ?: 1)
                } else lettura = Lettura(null, e.message)
            }
        }
    }

    fun pulisci() { lavoro?.cancel(); testo = ""; cercata = null; trovate = emptyList(); totale = 0; altre = false; nota = ""; lettura = Lettura() }
    fun salva(nome: String) { val q = cercata ?: return; vm.cambia("saved_put", mapOf("name" to nome, "q" to q), "Ricerca salvata", false) { salvate.metti(it) } }
    fun togli(id: Long) = vm.cambia("saved_delete", mapOf("id" to "$id"), null, false) { salvate.metti(it) }
}

/* -------------------------------------------------------------- modifica */

/**
 * La modifica di una voce. Cio' che si scrive resta sul telefono, cifrato, finche' il server non lo
 * accetta: senza rete, o se l'app si chiude, si riprende da li'.
 */
class Modifica(private val vm: Modello, val slug: String, raw: String, private var base: String) {
    private val prima = raw
    var testo by mutableStateOf(raw); private set
    var salva by mutableStateOf(false); private set
    /** Il testo che ora e' nel diario, se e' cambiato altrove mentre si scriveva. */
    var altrui by mutableStateOf<String?>(null); private set
    var errore by mutableStateOf<String?>(null); private set
    val cambiato get() = testo != prima || altrui != null
    private var lavoro: Job? = null
    private var chiusa = false

    init {
        vm.viewModelScope.launch { withContext(Dispatchers.IO) { vm.magazzino.copia(chiave(slug)) }?.first?.let { if (testo == prima) { testo = it.str("raw"); base = it.str("base") } } }
    }

    fun scrivi(s: String) {
        if (salva) return   // cio' che parte e' cio' che si vede
        testo = s
        lavoro?.cancel()
        lavoro = vm.viewModelScope.launch { delay(400); withContext(NonCancellable + Dispatchers.IO) { fissa() } }
    }

    fun fissa() { if (!chiusa) { if (cambiato) vm.magazzino.copia(chiave(slug), JSONObject().put("raw", testo).put("base", base)) else vm.magazzino.togliCopia(chiave(slug)) } }

    fun manda() {
        if (salva || testo.isBlank()) return
        salva = true; errore = null
        vm.viewModelScope.launch {
            withContext(Dispatchers.IO) { fissa() }
            try {
                val j = vm.api.chiedi("update", mapOf("e" to slug, "raw" to testo, "base" to base), lenta = true)
                chiusa = true; lavoro?.cancel()
                withContext(Dispatchers.IO) { vm.magazzino.togliCopia(chiave(slug)) }
                vm.modificata(j, this@Modifica)
            } catch (e: ApiErrore) {
                val d = e.dati
                if (e.codice == "changed" && d != null) {
                    base = d.str("base"); altrui = d.str("raw")
                    withContext(Dispatchers.IO) { fissa() }
                } else errore = if (e.assente) "Il server non risponde. La modifica resta sul telefono: riprova quando c'è rete." else e.message
            } finally { salva = false }
        }
    }

    /** Subito, prima di uscire: niente la deve riscrivere dopo. */
    fun scarta() { chiusa = true; lavoro?.cancel(); vm.viewModelScope.launch(Dispatchers.IO) { vm.magazzino.togliCopia(chiave(slug)) } }

    companion object { fun chiave(slug: String) = "modifica-$slug" }
}
