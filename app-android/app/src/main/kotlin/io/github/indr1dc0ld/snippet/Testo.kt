package io.github.indr1dc0ld.snippet

/*
 * Il Markdown leggero delle voci, con le stesse regole del sito (entry_render_body e md_inline in
 * webapp/lib_nlp.php). Non dipende da Android: lo provano i test.
 */

enum class Segno { GRASSETTO, CORSIVO, CODICE, TAG }

/** Un pezzo di riga: [via] e' l'indirizzo di un link, [voce] il riferimento di un [[123]]. */
data class Pezzo(val testo: String, val segni: Set<Segno> = emptySet(), val via: String? = null, val voce: String? = null)

sealed interface Blocco {
    data class Paragrafo(val righe: List<List<Pezzo>>) : Blocco
    data class Elenco(val numerato: Boolean, val punti: List<List<Pezzo>>) : Blocco
    data class Citazione(val righe: List<List<Pezzo>>) : Blocco
    data class Titolo(val testo: List<Pezzo>) : Blocco
}

const val SENZA_TESTO = "(allegato senza testo)"

private val PUNTO = Regex("""^\s*[-*•]\s+(.+)$""")
private val NUMERO = Regex("""^\s*\d{1,3}[.)]\s+(.+)$""")
private val CITA = Regex("""^\s*>\s?(.*)$""")
private val TITOLO = Regex("""^#{1,6}\s+(.+)$""")
private val CASELLA = Regex("""^\[([ xX])\]\s+""")

fun blocchi(corpo: String): List<Blocco> {
    if (corpo.trim() == SENZA_TESTO) return emptyList()   // parlano gli allegati
    val out = mutableListOf<Blocco>()
    val par = mutableListOf<List<Pezzo>>()
    fun chiudi() { if (par.isNotEmpty()) { out += Blocco.Paragrafo(par.toList()); par.clear() } }
    var staccato = true   // una riga vuota separa anche elenchi e citazioni
    for (riga in corpo.lines()) {
        val t = riga.trimEnd()
        if (t.isBlank()) { chiudi(); staccato = true; continue }
        val punto = PUNTO.find(t); val numero = if (punto == null) NUMERO.find(t) else null
        val m = punto ?: numero
        if (m != null) {
            chiudi()
            var s = m.groupValues[1]
            if (punto != null) s = s.replace(CASELLA) { if (it.groupValues[1] == " ") "☐ " else "☑ " }
            val prima = out.lastOrNull() as? Blocco.Elenco
            if (!staccato && prima != null && prima.numerato == (numero != null)) out[out.lastIndex] = prima.copy(punti = prima.punti + listOf(pezzi(s)))
            else out += Blocco.Elenco(numero != null, listOf(pezzi(s)))
            staccato = false; continue
        }
        val c = CITA.find(t)
        if (c != null) {
            chiudi()
            val prima = out.lastOrNull() as? Blocco.Citazione
            if (!staccato && prima != null) out[out.lastIndex] = Blocco.Citazione(prima.righe + listOf(pezzi(c.groupValues[1])))
            else out += Blocco.Citazione(listOf(pezzi(c.groupValues[1])))
            staccato = false; continue
        }
        val h = TITOLO.find(t)
        if (h != null) { chiudi(); out += Blocco.Titolo(pezzi(h.groupValues[1])); staccato = false; continue }
        par += pezzi(t); staccato = false
    }
    chiudi()
    return out
}

// cio' che si riconosce prima dell'enfasi, nell'ordine del sito: codice, [testo](via), indirizzo, [[voce]], #tag
private val FISSI = Regex("""`([^`\n]+)`""" +
    """|\[([^\[\]\n]+)]\((https?://[^\s<>"()]+(?:\([^\s<>"()]*\)[^\s<>"()]*)*)\)""" +
    """|(https?://[^\s<>"]+)""" +
    """|\[\[\s*(\d{1,9}|\d{4}-\d{2}-\d{2}-\d+|\d{1,2}/\d{1,2}/\d{4}-\d+)\s*]]""" +
    """|(?<![\p{L}\p{N}_&#/])#([\p{L}\p{N}][\p{L}\p{N}_\-]{1,39})""")
private val FORTE = Regex("""\*\*(\S(?:.*?\S)?)\*\*""")
private val STORTO = Regex("""(?<![\p{L}\p{N}_*])\*(\S(?:[^*\n]*?\S)?)\*(?![\p{L}\p{N}_*])""")
private val SOTTO = Regex("""(?<![\p{L}\p{N}_])_(\S(?:[^_\n]*?\S)?)_(?![\p{L}\p{N}_])""")
private const val SEGNAPOSTO = '\uE000'
private const val POSTI = 6000
private val PRIVATI = Regex("[\uE000-\uF8FF]")

fun pezzi(riga: String): List<Pezzo> {
    val tenuti = mutableListOf<Pezzo>()
    val s = FISSI.replace(riga.replace(PRIVATI, "")) { m ->
        if (tenuti.size >= POSTI) return@replace m.value
        val g = m.groups
        var coda = ""
        tenuti += when {
            g[1] != null -> Pezzo(g[1]!!.value, setOf(Segno.CODICE))
            g[2] != null -> Pezzo(g[2]!!.value, via = g[3]!!.value)
            g[4] != null -> {
                val u = g[4]!!.value.trimEnd('.', ',', ';', ':', '!', '?', ')', '»')
                coda = g[4]!!.value.substring(u.length)
                val mostra = u.replace(Regex("^https?://(www\\.)?"), "")
                Pezzo(if (mostra.length > 60) mostra.take(57) + "…" else mostra, via = u)
            }
            g[5] != null -> Pezzo("[[${g[5]!!.value}]]", voce = g[5]!!.value)
            else -> Pezzo("#" + g[6]!!.value, setOf(Segno.TAG))
        }
        (SEGNAPOSTO + (tenuti.size - 1)).toString() + coda
    }
    val out = mutableListOf<Pezzo>()
    enfasi(s, emptySet(), tenuti, out)
    return out
}

private fun enfasi(s: String, segni: Set<Segno>, tenuti: List<Pezzo>, out: MutableList<Pezzo>) {
    val trovato = listOf(FORTE to Segno.GRASSETTO, STORTO to Segno.CORSIVO, SOTTO to Segno.CORSIVO)
        .filter { it.second !in segni }
        .mapNotNull { (r, g) -> r.find(s)?.let { it to g } }
        .minByOrNull { it.first.range.first }
    if (trovato == null) { sciogli(s, segni, tenuti, out); return }
    val (m, g) = trovato
    sciogli(s.substring(0, m.range.first), segni, tenuti, out)
    enfasi(m.groupValues[1], segni + g, tenuti, out)
    enfasi(s.substring(m.range.last + 1), segni, tenuti, out)
}

private fun sciogli(s: String, segni: Set<Segno>, tenuti: List<Pezzo>, out: MutableList<Pezzo>) {
    var da = 0
    for (i in s.indices) {
        val p = s[i] - SEGNAPOSTO
        if (p < 0 || p >= tenuti.size) continue
        if (i > da) out += Pezzo(s.substring(da, i), segni)
        out += tenuti[p].copy(segni = tenuti[p].segni + segni)
        da = i + 1
    }
    if (da < s.length) out += Pezzo(s.substring(da), segni)
}

/** I primi [max] caratteri, tagliati a fine riga o a fine parola, come body_excerpt nel sito. */
fun estratto(testo: String, max: Int): Pair<String, Boolean> {
    if (testo.length <= max * 5 / 4) return testo to false
    val s = testo.take(max)
    var t = s.lastIndexOf('\n')
    if (t < s.length * 6 / 10) t = s.lastIndexOf(' ').takeIf { it > 0 } ?: s.length
    return s.take(t).trimEnd() + " …" to true
}
