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

class Nota(val testo: String, val creata: Long)
class Legame(val slug: String, val etichetta: String, val giorno: String, val citata: Boolean)

class VocePiena(j: JSONObject) {
    val voce = Voce(j.ogg("entry"))
    val note = j.optJSONArray("notes").oggetti().map { Nota(it.str("text"), it.optLong("created")) }
    val legami = j.optJSONArray("related").oggetti().map { Legame(it.str("slug"), it.str("label"), it.str("day"), it.optBoolean("cited")) }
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
) {
    val vuota get() = testo.isBlank() && allegati.isEmpty()

    fun json(): JSONObject = JSONObject().put("testo", testo).put("titolo", titolo).put("motivo", motivo)
        .put("allegati", JSONArray().also { a -> allegati.forEach { a.put(it.json()) } })

    companion object {
        fun da(id: String, stato: Stato, scritta: Long, j: JSONObject) = DaInviare(id, stato, j.str("testo"), j.str("titolo"),
            j.optJSONArray("allegati").oggetti().map { AllegatoLocale(it.str("file"), it.str("nome"), it.str("mime"), it.optBoolean("vocale"), it.optLong("byte"), it.optInt("secondi")) },
            scritta, j.str("motivo"))
    }
}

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
