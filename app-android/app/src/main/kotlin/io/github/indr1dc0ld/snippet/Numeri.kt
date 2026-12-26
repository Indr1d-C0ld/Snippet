package io.github.indr1dc0ld.snippet

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.text.drawText
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import org.json.JSONObject
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth

/* Le statistiche del sito, nello stesso ordine. Un solo colore, dal chiaro allo scuro. */

/** Le scritte dei grafici crescono con i caratteri del telefono: crescono anche i loro spazi. */
@Composable private fun Int.conCaratteri(): Dp = dp * maxOf(1f, LocalDensity.current.fontScale)
private val SETTIMANA = listOf("lun", "mar", "mer", "gio", "ven", "sab", "dom")
private fun JSONObject.interi(): Map<String, Int> = keys().asSequence().associateWith { optInt(it) }
private fun JSONObject.nomi(k: String) = optJSONArray(k).oggetti().map { it.str("name") to it.optInt("n") }

@Composable
fun SchermataStatistiche(vm: Modello) {
    val p = vm.stato(Schermata.Statistiche) { Pagina(vm, "stats", copia = "numeri") }
    LaunchedEffect(vm.versione) { p.aggiorna() }
    val l = p.lettura; val d = l.dati
    Column {
        Testata("Statistiche", indietro = { vm.esci() })
        Fascia(l, d != null) { p.leggi() }
        if (d == null) { if (l.errore == null) Attesa() else Vuoto("Non si carica", l.errore, "Riprova") { p.leggi() }; return@Column }
        Tirabile(l.carica, { p.leggi() }) { Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).navigationBarsPadding()) { Numeri(vm, d); Spacer(Modifier.height(24.dp)) } }
    }
}

@Composable
private fun ColumnScope.Numeri(vm: Modello, d: JSONObject) {
    val t = LocalTema.current
    val oggi = LocalDate.now(Preferenze.fuso)
    val lati = Modifier.padding(horizontal = 16.dp)
    fun giorni(n: Int) = if (n == 1) "1 giorno" else "$n giorni"
    listOf(listOf(numero(d.optLong("entries")) to "voci", numero(d.optLong("words")) to "parole", decimale(d.optDouble("average")) to "parole per voce"),
        listOf(numero(d.optLong("active")) to "giorni con voci", giorni(d.optInt("streak")) to "serie di adesso", giorni(d.optInt("longest")) to "serie più lunga")).forEach { r ->
        Row(lati.padding(vertical = 8.dp), Arrangement.spacedBy(12.dp)) { r.forEach { (n, s) -> Column(Modifier.weight(1f).semantics(true) { }) {
            Text(n, style = MaterialTheme.typography.headlineSmall); Text(s, style = MaterialTheme.typography.bodySmall, color = t.tenue) } } }
    }
    Text("Note ${d.optInt("notes")}, allegati ${d.optInt("attachments")}, tag ${d.optInt("tags")}, collegamenti ${d.optInt("links")}, archiviate ${d.optInt("archived")}." +
        (d.strNull("first")?.let { " La prima voce è di ${giorno(it, oggi)}." } ?: ""), lati.padding(vertical = 4.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue)

    Titoletto("Il tuo anno")
    Text("Un quadrato per giorno, più marcato se hai scritto di più. Tocca un giorno per aprirlo.", lati, style = MaterialTheme.typography.bodySmall, color = t.tenue)
    Anno(d.ogg("days").interi(), oggi) { vm.apri(elencoGiorno(it)) }

    Titoletto("Ultimi 12 mesi")
    Barre(d.ogg("months").interi().toList().map { (m, n) -> val y = YearMonth.parse(m); Barra(mese(y).let { it.take(3) + " " + it.takeLast(4) }, n) { vm.apri(elencoMese(y)) } })

    val umori = (0 until 5).map { d.optJSONArray("moods")?.optInt(it) ?: 0 }
    if (umori.sum() > 0) {
        Titoletto("Umore")
        Text("Segnato in ${if (umori.sum() == 1) "una voce" else "${umori.sum()} voci"}. In media ${decimale(d.optDouble("mood_average"))} su 5.", lati, style = MaterialTheme.typography.bodySmall, color = t.tenue)
        Barre((4 downTo 0).map { i -> Barra(MOODI[i], umori[i]) { vm.apri(Schermata.Cerca(filtro("umore", "${i + 1}-${i + 1}"))) } })
        val sett = d.ogg("mood_weeks").let { x -> x.keys().asSequence().associate { LocalDate.parse(it) to x.optDouble(it) } }
        if (sett.size >= 2) { Sotto("Settimana per settimana"); Andamento(sett, oggi) }
        val wd = d.ogg("mood_weekdays").let { x -> x.keys().asSequence().associate { it.toInt() to x.optDouble(it) } }
        if (umori.sum() >= 7) { Sotto("Giorno per giorno"); wd.toSortedMap().forEach { (g, m) -> Coppia(SETTIMANA[g - 1], decimale(m)) } }
        val con = d.optJSONArray("mood_with").oggetti()
        if (con.isNotEmpty()) {
            Sotto("Quando nella voce c'è…")
            Text("Solo ciò che compare in almeno tre voci con l'umore. Una media dice che due cose vanno insieme, non che una causa l'altra.", lati, style = MaterialTheme.typography.bodySmall, color = t.tenue)
            con.forEach { x -> Coppia("${x.str("name")} (${x.str("kind")}, ${quante(x.optInt("n"))})", decimale(x.optDouble("average"))) { vm.apri(Schermata.Cerca(filtro(x.str("kind"), x.str("name")))) } }
        }
    }

    d.nomi("places").takeIf { it.isNotEmpty() }?.let { l -> Titoletto("Luoghi"); Barre(l.map { (n, c) -> Barra(n, c) { vm.apri(Schermata.Cerca(filtro("luogo", n))) } }) }
    d.nomi("top_tags").takeIf { it.isNotEmpty() }?.let { l -> Titoletto("Tag più usati"); Barre(l.map { (n, c) -> Barra("#$n", c) { vm.apri(elencoTag(n)) } }) }

    Titoletto("Quando scrivi")
    val ore = d.optJSONArray("hours")?.let { a -> (0 until a.length()).map { g -> a.optJSONArray(g).let { r -> (0 until 24).map { h -> r?.optInt(h) ?: 0 } } } } ?: emptyList()
    if (ore.size == 7) Ore(ore)

    fun voci(k: String) = d.optJSONArray(k).oggetti()
    voci("hubs").takeIf { it.isNotEmpty() }?.let { l -> Titoletto("Voci più collegate"); l.forEach { x -> Porta(null, x.str("label"), destra = "${x.optInt("n")}") { vm.scegli(x.str("slug")) } } }
    voci("isolated").takeIf { it.isNotEmpty() }?.let { l ->
        Titoletto("Voci isolate"); val n = d.optInt("isolated_total")
        Text("Senza alcun collegamento: $n." + if (n > l.size) " Ecco le ${l.size} più recenti." else "", lati, style = MaterialTheme.typography.bodySmall, color = t.tenue)
        l.forEach { x -> Porta(null, x.str("label")) { vm.scegli(x.str("slug")) } }
    }
    d.nomi("words_top").takeIf { it.isNotEmpty() }?.let { l -> Titoletto("Parole ricorrenti"); Vicini(l.take(30).map { (n, c) -> Triple(null, "$n $c") { vm.apri(Schermata.Cerca(n)) } }, lati) }
}

@Composable
private fun Sotto(s: String) = Text(s, Modifier.padding(start = 16.dp, end = 16.dp, top = 16.dp, bottom = 4.dp), style = MaterialTheme.typography.titleMedium)

@Composable
private fun Coppia(a: String, b: String, onClick: (() -> Unit)? = null) = Row(Modifier.fillMaxWidth().then(if (onClick != null) Modifier.clickable(onClick = onClick).heightIn(min = 48.dp) else Modifier).padding(horizontal = 16.dp, vertical = 6.dp).semantics(true) { }, verticalAlignment = Alignment.CenterVertically) {
    Text(a, Modifier.weight(1f)); Text(b, fontWeight = FontWeight.Bold)
}

private class Barra(val nome: String, val n: Int, val apri: () -> Unit)

@Composable
private fun Barre(l: List<Barra>) {
    val t = LocalTema.current
    val max = maxOf(1, l.maxOfOrNull { it.n } ?: 1)
    l.forEach { b -> Row(Modifier.fillMaxWidth().then(if (b.n > 0) Modifier.clickable(onClick = b.apri) else Modifier).semantics(true) { }.heightIn(min = 48.dp).padding(horizontal = 16.dp, vertical = 4.dp), verticalAlignment = Alignment.CenterVertically) {
        Text(b.nome, Modifier.width(minOf(110.conCaratteri(), 150.dp)).padding(end = 8.dp), style = MaterialTheme.typography.bodyMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
        Box(Modifier.weight(1f)) { if (b.n > 0) Box(Modifier.fillMaxWidth(maxOf(.02f, b.n.toFloat() / max)).height(14.dp).clip(RoundedCornerShape(topEnd = 4.dp, bottomEnd = 4.dp)).background(t.link)) }
        Text("${b.n}", Modifier.widthIn(min = 36.dp), textAlign = TextAlign.End, style = MaterialTheme.typography.bodyMedium, color = t.tenue)
    } }
}

/** L'ultimo anno: una colonna per settimana, da lunedi' a domenica. */
@Composable
private fun Anno(giorni: Map<String, Int>, oggi: LocalDate, apri: (String) -> Unit) {
    val t = LocalTema.current
    val inizio = remember(oggi) { oggi.minusDays(364).with(DayOfWeek.MONDAY) }
    val settimane = ((oggi.toEpochDay() - inizio.toEpochDay()) / 7 + 1).toInt()
    val max = maxOf(1, giorni.values.maxOrNull() ?: 1)
    val passo = 18.dp; val cima = 20.conCaratteri()
    val stato = rememberScrollState()
    LaunchedEffect(stato.maxValue) { stato.scrollTo(stato.maxValue) }   // si parte da adesso
    val penna = rememberTextMeasurer(); val stile = MaterialTheme.typography.labelSmall.copy(color = t.tenue)
    val scritti = giorni.count { it.value > 0 }
    Box(Modifier.fillMaxWidth().horizontalScroll(stato).padding(horizontal = 16.dp, vertical = 8.dp)) {
        Canvas(Modifier.size(passo * settimane + 12.dp, cima + passo * 7).semantics { contentDescription = "Calendario dell'ultimo anno: hai scritto in $scritti giorni. Per aprirne uno c'è «Calendario e filtri»" }
            .pointerInput(giorni) { detectTapGestures { o ->
                val w = (o.x / passo.toPx()).toInt(); val g = ((o.y - cima.toPx()) / passo.toPx()).toInt()
                if (o.y >= cima.toPx() && g in 0..6) "${inizio.plusDays(w * 7L + g)}".let { if ((giorni[it] ?: 0) > 0) apri(it) }
            } }) {
            val s = passo.toPx(); val lato = s - 2.dp.toPx(); val angolo = CornerRadius(2.dp.toPx())
            var mese = 0
            for (w in 0 until settimane) for (g in 0..6) {
                val d = inizio.plusDays(w * 7L + g); if (d > oggi) break
                val n = giorni["$d"] ?: 0
                val dove = Offset(w * s, cima.toPx() + g * s)
                drawRoundRect(if (n > 0) t.link.copy(alpha = .25f + .75f * n / max) else t.riga.copy(alpha = .35f), dove, Size(lato, lato), angolo)
                if (g == 0 && d.monthValue != mese) { mese = d.monthValue; if (d.dayOfMonth <= 14) drawText(penna, mese(YearMonth.from(d)).take(3), Offset(w * s, 0f), stile, softWrap = false) }
            }
        }
    }
}

/** L'umore medio delle ultime 26 settimane: dove non c'e' niente la linea si interrompe. */
@Composable
private fun Andamento(sett: Map<LocalDate, Double>, oggi: LocalDate) {
    val t = LocalTema.current
    val penna = rememberTextMeasurer(); val stile = MaterialTheme.typography.labelSmall.copy(color = t.tenue)
    val ultimo = oggi.with(DayOfWeek.MONDAY)
    val punti = (0 until 26).map { ultimo.minusWeeks(25L - it) to sett[ultimo.minusWeeks(25L - it)] }
    val letti = punti.filter { it.second != null }
    var scelto by remember { mutableStateOf<Int?>(null) }
    val sinistra = 56.conCaratteri(); val piede = 18.conCaratteri(); val mezza = 8.conCaratteri()
    val dice = letti.lastOrNull()?.let { "L'ultima, del ${giorno("${it.first}", oggi)}: ${decimale(it.second!!)} su 5" } ?: ""
    Canvas(Modifier.fillMaxWidth().height(170.dp + piede).padding(horizontal = 16.dp, vertical = 8.dp).semantics { contentDescription = "Umore medio di ogni settimana negli ultimi sei mesi. $dice"; stateDescription = letti.joinToString("; ") { (d, m) -> "dal ${giorno("$d", oggi)} ${decimale(m!!)}" } }
        .pointerInput(sett) { detectTapGestures { o -> val x = (size.width - sinistra.toPx() - 8.dp.toPx()) / 25
            scelto = punti.indices.filter { punti[it].second != null }.minByOrNull { kotlin.math.abs(sinistra.toPx() + it * x - o.x) } } }) {
        val x0 = sinistra.toPx(); val passo = (size.width - x0 - 8.dp.toPx()) / 25; val basso = size.height - piede.toPx(); val alto = mezza.toPx()
        fun y(m: Double) = (basso - (m - 1) / 4 * (basso - alto)).toFloat()
        MOODI.forEachIndexed { i, n -> drawLine(t.riga, Offset(x0, y(i + 1.0)), Offset(size.width, y(i + 1.0)), 1.dp.toPx()); drawText(penna, n, Offset(0f, y(i + 1.0) - mezza.toPx()), stile, softWrap = false) }
        var m = 0
        punti.forEachIndexed { i, (d, _) -> if (d.monthValue != m) { m = d.monthValue; if (i in 1..23 && d.dayOfMonth <= 7) drawText(penna, mese(YearMonth.from(d)).take(3), Offset(x0 + i * passo, basso + 3.dp.toPx()), stile, softWrap = false) } }
        for (i in 1 until 26) { val a = punti[i - 1].second; val b = punti[i].second; if (a != null && b != null) drawLine(t.link, Offset(x0 + (i - 1) * passo, y(a)), Offset(x0 + i * passo, y(b)), 2.dp.toPx(), StrokeCap.Round) }
        punti.forEachIndexed { i, (_, v) -> if (v != null) { val c = Offset(x0 + i * passo, y(v)); drawCircle(t.carta, (if (i == scelto) 8 else 6).dp.toPx(), c); drawCircle(t.link, (if (i == scelto) 6 else 4).dp.toPx(), c) } }
    }
    Text(scelto?.let { i -> "Settimana dal ${giorno("${punti[i].first}", oggi)}: ${decimale(punti[i].second!!)} su 5" } ?: "Tocca un punto per leggerlo.", Modifier.padding(horizontal = 16.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue)
}

/** Ore del giorno per giorno della settimana. */
@Composable
private fun Ore(o: List<List<Int>>) {
    val t = LocalTema.current
    val max = maxOf(1, o.maxOf { r -> r.max() })
    val punta = o.flatMapIndexed { g, r -> r.mapIndexed { h, n -> Triple(g, h, n) } }.maxBy { it.third }
    val penna = rememberTextMeasurer(); val stile = MaterialTheme.typography.labelSmall.copy(color = t.tenue)
    val sinistra = 32.conCaratteri(); val piede = 18.conCaratteri(); val mezza = 8.conCaratteri()
    if (punta.third > 0) Text("Di più ${SETTIMANA[punta.first]} alle ${punta.second}: ${quante(punta.third)}.", Modifier.padding(horizontal = 16.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue)
    Canvas(Modifier.fillMaxWidth().height(152.dp + piede).padding(horizontal = 16.dp, vertical = 8.dp).clearAndSetSemantics { contentDescription = "Voci per ora e giorno della settimana" }) {
        val x0 = sinistra.toPx(); val l = (size.width - x0) / 24; val h = (size.height - piede.toPx()) / 7; val aria = 1.dp.toPx()
        o.forEachIndexed { g, r ->
            drawText(penna, SETTIMANA[g], Offset(0f, g * h + h / 2 - mezza.toPx()), stile, softWrap = false)
            r.forEachIndexed { i, n -> drawRoundRect(if (n > 0) t.link.copy(alpha = .2f + .8f * n / max) else t.riga.copy(alpha = .3f), Offset(x0 + i * l + aria, g * h + aria), Size(l - 2 * aria, h - 2 * aria), CornerRadius(2.dp.toPx())) }
        }
        for (i in 0..21 step 3) drawText(penna, "$i", Offset(x0 + i * l, 7 * h + 2.dp.toPx()), stile, softWrap = false)
    }
}
