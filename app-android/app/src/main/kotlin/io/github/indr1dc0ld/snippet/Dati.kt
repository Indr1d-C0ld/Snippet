package io.github.indr1dc0ld.snippet

import org.json.JSONArray
import org.json.JSONObject

class Allegato(val id: Long, val tipo: String, val nome: String, val mime: String, val byte: Long, val trascrizione: String) {
    val foto get() = tipo == "photo"
    val audio get() = tipo == "voice" || tipo == "audio"
    val video get() = tipo == "video"
}

/** Una voce come la manda il server. [json] e' l'originale, da conservare. */
class Voce(val json: JSONObject) {
    val id = json.optLong("id")
    val slug = json.str("slug")
    val titolo = json.str("title")
    val etichetta = json.str("label")
    val testo = json.str("text")
    val giorno = json.str("day")
    val creata = json.optLong("created")
    val aggiornata = json.optLong("updated")
    val fonte = json.str("source")
    val fissata = json.optBoolean("pinned")
    val archiviata = json.optBoolean("archived")
    val umore = json.optInt("mood")
    val luogo = json.str("place")
    val tag = json.optJSONArray("tags").oggetti().map { it.str("name") to it.optBoolean("auto") }
    val allegati = json.optJSONArray("files").oggetti().map {
        Allegato(it.optLong("id"), it.str("kind"), it.str("name"), it.str("mime"), it.optLong("bytes"), it.str("transcript"))
    }
}

class Nota(val id: Long, val testo: String, val creata: Long)
class Legame(val slug: String, val etichetta: String, val giorno: String, val citata: Boolean)

class VocePiena(j: JSONObject) {
    val voce = Voce(j.ogg("entry"))
    val note = j.optJSONArray("notes").oggetti().map { Nota(it.optLong("id"), it.str("text"), it.optLong("created")) }
    val legami = j.optJSONArray("related").oggetti().map { Legame(it.str("slug"), it.str("label"), it.str("day"), it.optBoolean("cited")) }
    val grezzo = j.ogg("entry").str("raw")
    /** Senza, il server e' piu' vecchio dell'app: la voce si legge e basta. */
    val base = j.ogg("entry").str("base")
    val persone = j.optJSONArray("people").oggetti().map { it.optLong("id") to it.str("name") }
    val tema = j.optJSONObject("theme")?.let { it.optLong("id") to it.str("label") }
    val versioni = j.optInt("versions")
}

class Ricordo(val etichetta: String, val giorno: String, val voci: List<Voce>)

class Oggi(j: JSONObject) {
    val giorno = j.str("day")
    val scritte = j.optJSONArray("written").oggetti().map(::Voce)
    val ricordi = j.optJSONArray("memories").oggetti().map { Ricordo(it.str("label"), it.str("day"), it.optJSONArray("entries").oggetti().map(::Voce)) }
    val fissate = j.optJSONArray("pinned").oggetti().map(::Voce)
    val domanda = j.optJSONObject("question")?.str("text")?.takeIf { it.isNotEmpty() }
    val risposto = j.ogg("question").optBoolean("answered")
}

/* --------------------------------------------------------- da inviare */

enum class Stato { BOZZA, ATTESA, RIFIUTATA }

/** Un file gia' copiato, cifrato, nella cartella della coda. */
data class AllegatoLocale(val file: String, val nome: String, val mime: String, val vocale: Boolean, val byte: Long, val secondi: Int = 0) {
    val foto get() = mime.startsWith("image/")
    fun json(): JSONObject = JSONObject().put("file", file).put("nome", nome).put("mime", mime).put("vocale", vocale).put("byte", byte).put("secondi", secondi)
}

/**
 * Una voce scritta qui e non ancora sul server. [id] e' il client_id: e' lui a far riconoscere al
 * server un invio ripetuto, quindi nasce con la bozza e non cambia piu'.
 */
data class DaInviare(
    val id: String, val stato: Stato, val testo: String, val titolo: String, val allegati: List<AllegatoLocale>,
    /** Quando la si e' salvata, in millisecondi: e' la data che avra' la voce. */
    val scritta: Long, val motivo: String = "",
    /** Da 1 a 5; 0 = non indicato. */
    val umore: Int = 0,
    /** Un nome, delle coordinate, o «nome (lat, lon)», come nella direttiva !luogo. */
    val luogo: String = "",
) {
    /** Come sul sito: anche il solo umore, o il solo luogo, e' una voce. */
    val vuota get() = testo.isBlank() && allegati.isEmpty() && umore == 0 && luogo.isBlank()

    fun json(): JSONObject = JSONObject().put("testo", testo).put("titolo", titolo).put("motivo", motivo).put("umore", umore).put("luogo", luogo)
        .put("allegati", JSONArray().also { a -> allegati.forEach { a.put(it.json()) } })

    companion object {
        fun da(id: String, stato: Stato, scritta: Long, j: JSONObject) = DaInviare(id, stato, j.str("testo"), j.str("titolo"),
            j.optJSONArray("allegati").oggetti().map { AllegatoLocale(it.str("file"), it.str("nome"), it.str("mime"), it.optBoolean("vocale"), it.optLong("byte"), it.optInt("secondi")) },
            scritta, j.str("motivo"), j.optInt("umore"), j.str("luogo"))
    }
}

/** Quello che arriva da un'altra app va in fondo a cio' che c'e' gia'. */
fun accoda(prima: String, dopo: String): String = listOf(prima.trimEnd(), dopo.trim()).filter { it.isNotEmpty() }.joinToString("\n\n")

/** Un luogo gia' usato e i punti in cui lo e' stato. */
class Luogo(val nome: String, val punti: List<Pair<Double, Double>>)

fun luoghi(j: JSONObject): List<Luogo> = j.optJSONArray("places").oggetti().map { o ->
    val p = o.optJSONArray("at") ?: JSONArray()
    Luogo(o.str("name"), (0 until p.length()).mapNotNull { p.optJSONArray(it) }.map { it.optDouble(0) to it.optDouble(1) })
}

/** Metri fra due punti, con la stessa formula del sito. */
fun metri(a: Double, b: Double, c: Double, d: Double): Double =
    6371000 * Math.hypot(Math.toRadians(d - b) * Math.cos(Math.toRadians((a + c) / 2)), Math.toRadians(c - a))

/** Il luogo gia' usato piu' vicino, entro [entro] metri. */
fun vicino(l: List<Luogo>, lat: Double, lon: Double, entro: Double = 200.0): Luogo? =
    l.flatMap { x -> x.punti.map { x to metri(lat, lon, it.first, it.second) } }.filter { it.second <= entro }.minByOrNull { it.second }?.first

/** Come si scrive nella direttiva !luogo: «Casa (45.4642, 9.1900)». Quattro decimali, una decina di metri. */
fun luogoScritto(nome: String, lat: Double, lon: Double): String {
    val c = String.format(java.util.Locale.ROOT, "%.4f, %.4f", lat, lon)
    return if (nome.isBlank()) c else "${nome.trim()} ($c)"
}

private val COORDINATE = Regex("^(.*?)\\s*\\(?\\s*(-?\\d{1,2}\\.\\d+\\s*,\\s*-?\\d{1,3}\\.\\d+)\\s*\\)?$")
/** «Casa (45.4642, 9.1900)» -> «Casa» e le coordinate, che possono mancare. */
fun luogoDiviso(s: String): Pair<String, String> = COORDINATE.find(s.trim())?.let { it.groupValues[1].trim() to it.groupValues[2] } ?: (s.trim() to "")

/** Che cosa fare di un invio non riuscito. */
enum class Esito { RIPROVA, RIFIUTATA, SCOLLEGATO }

/**
 * Rifiutata: un altro tentativo darebbe lo stesso esito, decide chi l'ha scritta. Tutto il resto si
 * riprova da solo: rete assente, server fermo, pagina d'accesso di un Wi-Fi pubblico al suo posto.
 */
fun esito(codice: String, http: Int): Esito = when {
    codice == "auth" -> Esito.SCOLLEGATO
    codice in setOf("refused", "too_big", "empty", "bad", "file") -> Esito.RIFIUTATA
    http == 413 -> Esito.RIFIUTATA
    else -> Esito.RIPROVA
}
