package io.github.indr1dc0ld.snippet

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.semantics.*
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.json.JSONObject
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.time.YearMonth

/* --------------------------------------------------------- pezzi comuni */

fun elencoTag(n: String) = Schermata.Elenco("#$n", mapOf("tag" to n, "archived" to "all"))
fun elencoPersona(id: Long, n: String) = Schermata.Elenco(n, mapOf("person" to "$id", "archived" to "all"))
fun elencoTema(id: Long, n: String) = Schermata.Elenco(n, mapOf("theme" to "$id", "archived" to "all"))
fun elencoGiorno(d: String) = Schermata.Elenco("", mapOf("from" to d, "to" to d))
fun elencoMese(m: YearMonth) = Schermata.Elenco("", mapOf("from" to "${m.atDay(1)}", "to" to "${m.atEndOfMonth()}"))

private fun maiuscola(s: String) = s.replaceFirstChar { it.uppercase() }
private fun JSONObject.voci(k: String) = optJSONArray(k).oggetti()

/** Una riga che porta altrove. */
@Composable
fun Porta(icona: String?, nome: String, sotto: String? = null, destra: String? = null, onClick: () -> Unit) {
    val t = LocalTema.current
    Row(Modifier.fillMaxWidth().clickable(onClick = onClick).heightIn(min = 52.dp).padding(horizontal = 16.dp, vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) {
        if (icona != null) { Ico(icona); Spacer(Modifier.width(16.dp)) }
        Column(Modifier.weight(1f)) { Text(nome); if (!sotto.isNullOrEmpty()) Text(sotto, style = MaterialTheme.typography.bodySmall, color = t.tenue) }
        if (destra != null) Text(destra, Modifier.padding(start = 12.dp), style = MaterialTheme.typography.bodyMedium, color = t.tenue)
    }
}

/** Una scelta che si accende e si spegne. */
@Composable
fun Pillola(nome: String, scelta: Boolean = false, icona: String? = null, onClick: () -> Unit) {
    val t = LocalTema.current
    Row(Modifier.heightIn(min = 48.dp).clip(MaterialTheme.shapes.small).background(if (scelta) t.riga else t.foglio).border(1.dp, if (scelta) t.comando else t.riga, MaterialTheme.shapes.small)
        .clickable(onClick = onClick).semantics { selected = scelta; role = Role.Button }.padding(horizontal = 12.dp, vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) {
        if (icona != null) { Ico(icona, lato = 16.dp); Spacer(Modifier.width(8.dp)) }
        Text(nome, style = MaterialTheme.typography.bodyMedium)
    }
}

/** Persone, temi, tag vicini: nomi da toccare, che vanno a capo. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun Vicini(l: List<Triple<String?, String, () -> Unit>>, modifier: Modifier = Modifier) =
    FlowRow(modifier, Arrangement.spacedBy(8.dp), Arrangement.spacedBy(8.dp)) { l.forEach { (i, n, f) -> Pillola(n, icona = i, onClick = f) } }

/** Il guscio delle pagine che si leggono in una volta: attesa, errore, copia, tirare per aggiornare. */
@Composable
private fun Letta(p: Pagina, titolo: String, vm: Modello, azioni: @Composable RowScope.() -> Unit = {}, sotto: String? = null, dentro: LazyListScope.(JSONObject) -> Unit) {
    LaunchedEffect(vm.versione) { p.aggiorna() }
    val l = p.lettura; val d = l.dati
    Column {
        Testata(titolo, sotto, { if (titolo == "Cronologia") vm.indietro() else vm.esci() }, azioni)
        Fascia(l, d != null) { p.leggi() }
        if (d == null) { if (l.errore == null) Attesa() else Vuoto("Non si carica", l.errore, "Riprova") { p.leggi() } }
        else Tirabile(l.carica, { p.leggi() }) { LazyColumn(Modifier.fillMaxSize(), contentPadding = WindowInsets.navigationBars.asPaddingValues()) { dentro(d); item { Spacer(Modifier.height(24.dp)) } } }
    }
}

/** I comandi dietro i quattro quadratini. */
@Composable
private fun Menu(attivo: Boolean, voci: List<Pair<String, () -> Unit>>) {
    var aperto by remember { mutableStateOf(false) }
    Box {
        Tocco("altro", "Altre azioni", attivo = attivo) { aperto = true }
        DropdownMenu(aperto, { aperto = false }) { voci.forEach { (n, f) -> DropdownMenuItem({ Text(n) }, { aperto = false; f() }) } }
    }
}

/** Una finestra che chiede una riga o due di testo. */
@Composable
private fun Chiedi(titolo: String, si: String, campi: List<Pair<String, String>>, spiega: String? = null, chiudi: () -> Unit, fai: (List<String>) -> Unit) {
    val t = LocalTema.current
    val v = remember { campi.map { it.second }.toMutableStateList() }
    AlertDialog(chiudi, { TextButton({ chiudi(); fai(v.map { it.trim() }) }, enabled = v[0].isNotBlank()) { Text(si, color = if (v[0].isBlank()) t.tenue else t.rosso) } },
        dismissButton = { TextButton(chiudi) { Text("Annulla", color = t.link) } }, title = { Text(titolo, style = MaterialTheme.typography.headlineSmall) },
        text = { Column(Modifier.verticalScroll(rememberScrollState()), Arrangement.spacedBy(8.dp)) {
            if (spiega != null) Text(spiega)
            campi.forEachIndexed { i, (n, _) -> Campo(v[i], { v[i] = it }, n) }
        } })
}

/* -------------------------------------------------------------- ricerca */

@OptIn(ExperimentalLayoutApi::class)
@Composable
fun SchermataCerca(vm: Modello, s: Schermata.Cerca) {
    val t = LocalTema.current
    val r = vm.stato(s) { Ricerca(vm, s.testo) }
    val tastiera = LocalFocusManager.current
    val fuoco = remember { FocusRequester() }
    var opzioni by rememberSaveable { mutableStateOf(false) }
    var salva by remember { mutableStateOf(false) }
    var togli by remember { mutableStateOf<JSONObject?>(null) }
    val stato = rememberLazyListState()
    val l = r.lettura
    LaunchedEffect(vm.versione) { r.aggiorna() }
    LaunchedEffect(Unit) { if (r.testo.isEmpty()) try { fuoco.requestFocus() } catch (_: IllegalStateException) { } }
    val fondo by remember { derivedStateOf { (stato.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0) >= stato.layoutInfo.totalItemsCount - 5 } }
    LaunchedEffect(fondo, r.trovate.size) { if (fondo && r.altre && l.errore == null) r.cerca(true) }
    LaunchedEffect(r.inCima) { if (r.inCima) { stato.scrollToItem(0); r.inCima = false } }
    fun vai() { tastiera.clearFocus(); r.cerca() }
    val salvate = r.salvate.lettura.dati?.voci("saved") ?: emptyList()
    Column(Modifier.imePadding()) {
        Row(Modifier.fillMaxWidth().statusBarsPadding().padding(start = 4.dp, end = 8.dp, top = 8.dp), verticalAlignment = Alignment.CenterVertically) {
            Tocco("prima", "Indietro") { vm.esci() }
            Campo(r.testo, { r.testo = it }, "Cerca nel diario", Modifier.weight(1f).focusRequester(fuoco), tastiera = KeyboardOptions(imeAction = ImeAction.Search), azioni = KeyboardActions(onSearch = { vai() }))
            if (r.testo.isNotEmpty()) Tocco("chiudi", "Cancella", lato = 16.dp) { r.pulisci(); fuoco.requestFocus() }
            Tocco("cerca", "Cerca", attivo = r.testo.isNotBlank()) { vai() }
        }
        Row(Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 8.dp), Arrangement.spacedBy(8.dp)) {
            Pillola(r.modo.nome, opzioni) { opzioni = !opzioni }
            Pillola("Per data", r.perData) { r.perData(!r.perData) }
            Pillola("Anche archiviate", r.archiviate) { r.archiviate(!r.archiviate) }
        }
        if (opzioni) Modo.entries.forEach { m -> Scelta(m.nome, null, r.modo == m) { opzioni = false; r.modo(m) } }
        Fascia(l, r.trovate.isNotEmpty()) { r.cerca() }
        LazyColumn(Modifier.fillMaxSize(), stato, WindowInsets.navigationBars.asPaddingValues()) {
            if (r.cercata == null) {
                if (salvate.isNotEmpty()) {
                    item { Titoletto("Ricerche salvate") }
                    items(salvate, key = { it.optLong("id") }) { x -> Row(verticalAlignment = Alignment.CenterVertically) {
                        Box(Modifier.weight(1f)) { Porta("cerca", x.str("name"), x.str("q").takeIf { it != x.str("name") }) { tastiera.clearFocus(); r.cerca(x.str("q")) } }
                        Tocco("chiudi", "Togli «${x.str("name")}»", lato = 16.dp) { togli = x }
                    } }
                }
                item { Aiuto { r.testo = accodaFiltro(r.testo, it); fuoco.requestFocus() } }
            } else {
                if (!l.carica && l.errore == null) item(key = "quanti") {
                    Row(Modifier.padding(start = 16.dp, end = 8.dp), verticalAlignment = Alignment.CenterVertically) {
                        Column(Modifier.weight(1f).padding(vertical = 8.dp)) {
                            Text(if (r.totale == 1) "1 risultato" else "${numero(r.totale.toLong())} risultati", Modifier.semantics { heading() }, style = MaterialTheme.typography.titleMedium)
                            if (r.nota.isNotEmpty()) Text(r.nota, style = MaterialTheme.typography.bodySmall, color = t.tenue)
                        }
                        if (l.copia == null) TextButton({ salva = true }) { Text("Salva ricerca", color = t.link) }
                    }
                }
                items(r.trovate, key = { it.voce.id }) { Risultato(vm, it) }
                item { when {
                    l.carica -> Attesa()
                    l.errore != null -> Vuoto("La ricerca non riesce", l.errore, "Riprova") { r.cerca() }
                    r.trovate.isEmpty() -> Vuoto("Nessuna voce", "Prova con meno parole" + if (r.archiviate) "." else ", o cerca anche fra le archiviate.")
                } }
            }
        }
    }
    if (salva) Chiedi("Salva la ricerca", "Salva", listOf("Nome" to (r.cercata ?: "").take(80)), chiudi = { salva = false }) { r.salva(it[0]) }
    togli?.let { x -> Conferma("Togliere la ricerca?", "«${x.str("name")}» sparisce anche dal sito. Le voci restano.", "Togli", { togli = null }) { r.togli(x.optLong("id")) } }
}

private fun accodaFiltro(s: String, f: String) = if (s.isBlank()) f else "${s.trimEnd()} $f"

/** Che cosa si puo' scrivere nella casella. */
@Composable
private fun Aiuto(metti: (String) -> Unit) {
    val t = LocalTema.current
    Titoletto("Filtri da scrivere con le parole")
    listOf("tag:" to "lavoro", "persona:" to "Anna", "da:" to "01/09/2026", "a:" to "09/2026", "umore:" to "bene, oppure 1-2", "luogo:" to "casa", "fonte:" to "app, telegram, web").forEach { (k, es) ->
        Row(Modifier.fillMaxWidth().clickable(onClickLabel = "Aggiungi") { metti(k) }.heightIn(min = 48.dp).padding(horizontal = 16.dp, vertical = 10.dp)) {
            Text(k, Modifier.width(with(androidx.compose.ui.platform.LocalDensity.current) { 16.sp.toDp() } * 5.7f), color = t.link); Text(es, color = t.tenue)
        }
    }
    Text("I nomi di più parole vanno fra virgolette: persona:\"Mario Scarpati\". Fra virgolette anche una frase esatta; berl* trova tutto ciò che comincia così.",
        Modifier.padding(16.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue)
}

@Composable
private fun Risultato(vm: Modello, r: Trovata) {
    val t = LocalTema.current; val v = r.voce
    Column(Modifier.fillMaxWidth().voceScelta(vm, v).padding(horizontal = 16.dp, vertical = 12.dp)) {
        Text(giorno(v.giorno, LocalDate.now(Preferenze.fuso)) + (if (v.archiviata) " · archiviata" else "") + (r.affinita?.let { " · affinità $it%" } ?: ""), style = MaterialTheme.typography.labelMedium, color = t.tenue)
        if (v.titolo.isNotEmpty()) Text(v.titolo, Modifier.padding(top = 2.dp), style = MaterialTheme.typography.titleLarge)
        if (r.pezzo.isNotEmpty()) Text(buildAnnotatedString { tratti(r.pezzo).forEach { (s, trovato) -> if (trovato) withStyle(SpanStyle(background = t.evidenza)) { append(s) } else append(s) } }, Modifier.padding(top = 4.dp), style = StileVoce)
        else Corpo(remember(v.testo) { estratto(v.testo, 200).first }, Modifier.padding(top = 4.dp))
    }
    HorizontalDivider(Modifier.padding(horizontal = 16.dp), color = t.riga)
}

/* ----------------------------------------------------------- calendario */

@OptIn(ExperimentalLayoutApi::class)
@Composable
fun SchermataCalendario(vm: Modello) {
    val t = LocalTema.current
    val oggi = LocalDate.now(Preferenze.fuso)
    var iso by rememberSaveable { mutableStateOf("${YearMonth.from(oggi)}") }
    val m = YearMonth.parse(iso)
    val c = vm.stato(Schermata.Calendario) { Mesi(vm) }
    var giro by remember { mutableIntStateOf(0) }
    LaunchedEffect(iso, vm.versione, giro) { c.leggi(m) }
    val conti = c.mese(m)
    Column {
        Testata("Calendario", indietro = { vm.esci() })
        Fascia(c.lettura, true) { giro++ }
        Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).navigationBarsPadding()) {
            Row(Modifier.fillMaxWidth().padding(horizontal = 4.dp), verticalAlignment = Alignment.CenterVertically) {
                Tocco("prima", "Mese precedente") { iso = "${m.minusMonths(1)}" }
                Text(maiuscola(mese(m)), Modifier.weight(1f).semantics { heading(); liveRegion = LiveRegionMode.Polite }, textAlign = androidx.compose.ui.text.style.TextAlign.Center, style = MaterialTheme.typography.headlineSmall)
                Tocco("dopo", "Mese successivo", attivo = m < YearMonth.from(oggi)) { iso = "${m.plusMonths(1)}" }
            }
            Row(Modifier.padding(horizontal = 12.dp)) { listOf("L", "M", "M", "G", "V", "S", "D").forEach { Text(it, Modifier.weight(1f).clearAndSetSemantics { }, textAlign = androidx.compose.ui.text.style.TextAlign.Center, style = MaterialTheme.typography.labelMedium, color = t.tenue) } }
            val max = conti.values.maxOrNull() ?: 1
            val inizio = m.atDay(1).with(DayOfWeek.MONDAY)
            for (w in 0 until 6) {
                val lun = inizio.plusWeeks(w.toLong()); if (lun > m.atEndOfMonth()) break
                Row(Modifier.padding(horizontal = 12.dp)) { for (g in 0L..6L) {
                    val d = lun.plusDays(g); val n = conti["$d"] ?: 0
                    if (YearMonth.from(d) != m) Spacer(Modifier.weight(1f))
                    else Box(Modifier.weight(1f).height(48.dp).padding(2.dp).clip(MaterialTheme.shapes.small)
                        .background(if (n > 0) t.link.copy(alpha = .12f + .28f * n / max) else t.carta)
                        .then(if (d == oggi) Modifier.border(1.5.dp, t.rosso, MaterialTheme.shapes.small) else Modifier)
                        .then(if (n > 0) Modifier.clickable { vm.apri(elencoGiorno("$d")) }.clearAndSetSemantics { contentDescription = "${giorno("$d", oggi)}, ${quante(n)}"; role = Role.Button } else Modifier), Alignment.Center) {
                        Text("${d.dayOfMonth}", color = if (n > 0) t.inchiostro else t.tenue, fontWeight = if (n > 0) FontWeight.Bold else null)
                    }
                } }
            }
            val tot = conti.values.sum()
            if (tot > 0) TextButton({ vm.apri(elencoMese(m)) }, Modifier.padding(horizontal = 4.dp)) { Text("Leggi tutto il mese, ${quante(tot)}", color = t.link) }
            else Text(if (c.noto(m)) "Nessuna voce in questo mese." else " ", Modifier.padding(16.dp), style = MaterialTheme.typography.bodyMedium, color = t.tenue)
            val primo = c.primo
            if (primo != null && primo.year < oggi.year) Row(Modifier.horizontalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 4.dp), Arrangement.spacedBy(8.dp)) {
                for (a in oggi.year downTo primo.year) Pillola("$a", m.year == a) { iso = "${minOf(YearMonth.of(a, m.monthValue), YearMonth.from(oggi))}" }
            }
            Titoletto("Mostra solo")
            Vicini(listOf(Triple("spillo", "Fissate", "pinned"), Triple("foto", "Con foto", "photo"), Triple("voce", "Con audio", "audio"), Triple("archivio", "Archiviate", "archived"))
                .map { (i, n, k) -> Triple(i, n) { vm.apri(Schermata.Elenco(n, mapOf(k to "1"))) } }, Modifier.padding(horizontal = 16.dp))
            Spacer(Modifier.height(24.dp))
        }
    }
}

/** I mesi gia' visti del calendario: quante voci in ogni giorno. */
class Mesi(private val vm: Modello) {
    private val visti = mutableStateMapOf<YearMonth, Map<String, Int>>()
    var primo by mutableStateOf<YearMonth?>(null); private set
    var lettura by mutableStateOf(Lettura<Unit>()); private set
    private var ultimo: YearMonth? = null
    fun mese(m: YearMonth) = visti[m] ?: emptyMap()
    fun noto(m: YearMonth) = m in visti

    suspend fun leggi(m: YearMonth) {
        ultimo = m
        lettura = Lettura(null, null, null, true)
        val esito: Lettura<Unit> = try {
            val j = vm.api.chiedi("calendar", mapOf("month" to "$m"))
            visti[m] = j.ogg("days").let { d -> d.keys().asSequence().associateWith { d.optInt(it) } }
            j.strNull("first")?.let { primo = YearMonth.parse(it) }
            Lettura()
        } catch (e: ApiErrore) {
            if (e.assente && Preferenze.copia != Copia.NO) {
                val z = Preferenze.fuso
                visti[m] = withContext(Dispatchers.IO) { vm.magazzino.istanti(m.atDay(1).atStartOfDay(z).toEpochSecond(), m.plusMonths(1).atDay(1).atStartOfDay(z).toEpochSecond()) }
                    .groupingBy { "${Instant.ofEpochSecond(it).atZone(z).toLocalDate()}" }.eachCount()
                Lettura(null, null, Preferenze.ultimaCopia.takeIf { it > 0 } ?: 1)
            } else Lettura(null, e.message)
        }
        if (ultimo == m) lettura = esito
    }

}

/* --------------------------------------------------------------- elenco */

@Composable
fun SchermataElenco(vm: Modello, s: Schermata.Elenco) {
    val t = LocalTema.current
    val r = vm.stato(s) { Raccolta(vm, s.filtri) }
    LaunchedEffect(s, vm.versione) { r.aggiorna() }
    val l = r.lettura; val oggi = LocalDate.now(Preferenze.fuso)
    val stato = rememberLazyListState()
    val fondo by remember { derivedStateOf { (stato.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0) >= stato.layoutInfo.totalItemsCount - 6 } }
    LaunchedEffect(fondo, r.voci.size) { if (fondo && r.altre && l.errore == null) r.leggi(true) }
    val da = s.filtri["from"]; val unGiorno = da != null && da == s.filtri["to"]
    val titolo = when { unGiorno -> maiuscola(giorno(da!!, oggi)); da != null -> maiuscola(mese(YearMonth.parse(da.take(7)))); else -> s.titolo }
    val d = r.dettagli?.lettura?.dati
    val prima = remember(s) { periodoVicino(s.filtri, -1) }; val dopo = remember(s) { periodoVicino(s.filtri, 1) }
    Column {
        Testata(titolo, r.totale?.let { quante(it) }, { vm.esci() }) {
            if (prima != null) Tocco("prima", if (unGiorno) "Giorno prima" else "Mese prima") { vm.sostituisci(s.copy(filtri = prima)) }
            if (dopo != null) Tocco("dopo", if (unGiorno) "Giorno dopo" else "Mese dopo", attivo = dopo["from"]!! <= "$oggi") { vm.sostituisci(s.copy(filtri = dopo)) }
            if (d != null && "tag" in s.filtri) MenuTag(vm, s, d)
            if (d != null && "person" in s.filtri) MenuPersona(vm, d)
        }
        Fascia(l, r.voci.isNotEmpty()) { r.leggi() }
        Tirabile(l.carica, { r.dettagli?.leggi(); r.leggi() }) {
            LazyColumn(Modifier.fillMaxSize(), stato, WindowInsets.navigationBars.asPaddingValues()) {
                if (d != null) item {
                    Column(Modifier.padding(horizontal = 16.dp, vertical = 8.dp), Arrangement.spacedBy(8.dp)) {
                        if (d.str("aliases").isNotEmpty()) Text("Anche: ${d.str("aliases")}", color = t.tenue)
                        if (d.str("note").isNotEmpty()) Text(d.str("note"), style = StileVoce)
                        val con = d.voci("with"); val tag = d.voci("tags")
                        if (con.isNotEmpty()) { Text("Compare con", style = MaterialTheme.typography.labelMedium, color = t.tenue)
                            Vicini(con.map { x -> val n = x.str("name"); if (x.has("id")) Triple("persone", "$n ${x.optInt("n")}") { vm.apri(elencoPersona(x.optLong("id"), n)) } else Triple(null, "#$n ${x.optInt("n")}") { vm.apri(elencoTag(n)) } }) }
                        if (tag.isNotEmpty()) { Text("Argomenti", style = MaterialTheme.typography.labelMedium, color = t.tenue); Vicini(tag.map { x -> Triple(null, "#${x.str("name")} ${x.optInt("n")}") { vm.apri(elencoTag(x.str("name"))) } }) }
                    }
                }
                r.voci.groupBy { it.giorno }.forEach { (g, v) ->
                    if (!unGiorno) item(key = g) { Titoletto(maiuscola(giorno(g, oggi))) }
                    items(v, key = { it.id }) { VoceInElenco(vm, it) }
                }
                item { when {
                    l.carica -> if (r.voci.isEmpty() || r.altre) Attesa()
                    l.errore != null -> Vuoto("Le voci non arrivano", l.errore, "Riprova") { r.leggi(r.voci.isNotEmpty() && r.altre) }
                    r.voci.isEmpty() -> Vuoto("Nessuna voce", if (unGiorno) "In questo giorno non hai scritto." else "Qui non c'è niente.")
                    else -> Spacer(Modifier.height(24.dp))
                } }
            }
        }
    }
}

@Composable
private fun MenuTag(vm: Modello, s: Schermata.Elenco, d: JSONObject) {
    var nome by remember { mutableStateOf(false) }; var via by remember { mutableStateOf(false) }
    val n = d.str("name"); val id = "${d.optLong("id")}"
    Menu(!vm.occupato, listOf("Rinomina" to { nome = true }, "Elimina il tag" to { via = true }))
    if (nome) Chiedi("Rinomina #$n", "Rinomina", listOf("Nuovo nome" to n), "Cambia anche nel testo delle voci. Se il nome esiste già, i due tag si uniscono.", { nome = false }) {
        vm.cambia("tag_rename", mapOf("id" to id, "name" to it[0]), "Tag rinominato") { j -> if (vm.elenco == s) vm.sostituisci(elencoTag(j.str("name"))) }
    }
    if (via) Conferma("Eliminare #$n?", "Si toglie da tutte le voci, anche dal loro testo. Le voci restano, e il testo di prima è nella cronologia.", "Elimina", { via = false }) {
        vm.cambia("tag_delete", mapOf("id" to id), "Tag eliminato") { if (vm.elenco == s) vm.esci() }
    }
}

@Composable
private fun MenuPersona(vm: Modello, d: JSONObject) {
    var cambia by remember { mutableStateOf(false) }; var via by remember { mutableStateOf(false) }
    val id = d.optLong("id")
    Menu(!vm.occupato, listOf("Modifica" to { cambia = true }, "Rimuovi la persona" to { via = true }))
    if (cambia) Chiedi("Modifica", "Salva", listOf("Nome" to d.str("name"), "Altri nomi, separati da virgola" to d.str("aliases"), "Nota" to d.str("note")), chiudi = { cambia = false }) {
        vm.cambia("person_update", mapOf("id" to "$id", "name" to it[0], "aliases" to it[1], "note" to it[2]), "Persona aggiornata") { _ -> if ((vm.elenco as? Schermata.Elenco)?.filtri?.get("person") == "$id") vm.sostituisci(elencoPersona(id, it[0])) }
    }
    if (via) Conferma("Rimuovere ${d.str("name")}?", "Non viene più riconosciuta nelle voci né riproposta. Le voci restano come sono.", "Rimuovi", { via = false }) {
        vm.cambia("person_delete", mapOf("id" to "$id"), "Persona rimossa") { if ((vm.elenco as? Schermata.Elenco)?.filtri?.get("person") == "$id") vm.esci() }
    }
}

/* ----------------------------------------------------- tag, persone, temi */

@Composable
fun SchermataTag(vm: Modello) {
    val p = vm.stato(Schermata.Etichette) { Pagina(vm, "tags", copia = "tag") }
    var cerca by rememberSaveable { mutableStateOf("") }
    val tutti = remember(p.lettura.dati) { p.lettura.dati?.voci("tags") ?: emptyList() }
    val t = LocalTema.current
    Letta(p, "Tag", vm, sotto = if (tutti.isEmpty()) null else "${tutti.count { !it.optBoolean("auto") }} tuoi, ${tutti.count { it.optBoolean("auto") }} automatici") { d ->
        if (tutti.isEmpty()) { item { Vuoto("Ancora nessun tag", "Scrivi #parola in una voce, o aggiungine uno dal suo menu.") }; return@Letta }
        item { Campo(cerca, { cerca = it }, "Trova un tag", Modifier.padding(horizontal = 16.dp)) }
        val simili = if (cerca.isBlank()) d.voci("similar") else emptyList()
        if (simili.isNotEmpty()) {
            item { Titoletto("Possibili doppioni") }
            items(simili, key = { "s${it.optLong("from_id")}-${it.optLong("into_id")}" }) { x ->
                Column(Modifier.padding(horizontal = 16.dp, vertical = 6.dp)) {
                    Text("#${x.str("from")} e #${x.str("into")}"); Text(x.str("reason"), style = MaterialTheme.typography.bodySmall, color = t.tenue)
                    Row(Modifier.padding(top = 6.dp), Arrangement.spacedBy(8.dp)) {
                        Tasto("Unisci in #${x.str("into")}", attivo = !vm.occupato) { vm.cambia("tag_merge", mapOf("from" to "${x.optLong("from_id")}", "into" to "${x.optLong("into_id")}"), "Tag uniti") }
                        TextButton({ vm.cambia("tag_differ", mapOf("from" to x.str("from"), "into" to x.str("into")), null, false) { p.leggi() } }, enabled = !vm.occupato) { Text("Sono diversi", color = t.link) }
                    }
                }
            }
        }
        val c = piega(cerca.trim().trimStart('#'))
        tutti.filter { c in piega(it.str("name")) }.groupBy { it.optBoolean("auto") }.toSortedMap().forEach { (auto, l) ->
            item(key = "t$auto") { Titoletto(if (auto) "Automatici" else "Tuoi") }
            items(l, key = { it.optLong("id") }) { x -> Porta(null, "#${x.str("name")}", destra = "${x.optInt("n")}") { vm.apri(elencoTag(x.str("name"))) } }
        }
    }
}

@Composable
fun SchermataPersone(vm: Modello) {
    val p = vm.stato(Schermata.Persone) { Pagina(vm, "people", copia = "persone") }
    var nuova by remember { mutableStateOf(false) }
    var altri by rememberSaveable { mutableStateOf(false) }
    val z = Preferenze.fuso; val t = LocalTema.current
    Letta(p, "Persone", vm, { Tasto("Aggiungi", attivo = !vm.occupato) { nuova = true } }) { d ->
        val l = d.voci("people"); val forse = d.voci("likely"); val nomi = d.voci("other")
        if (l.isEmpty()) item { Text("Nessuna ancora. Conferma i nomi trovati nel diario, o aggiungine una: poi viene riconosciuta in tutte le voci.", Modifier.padding(16.dp), color = t.tenue) }
        items(l, key = { it.optLong("id") }) { x -> Porta("persone", x.str("name"), if (x.isNull("last")) null else "L'ultima volta il ${dataCorta(x.optLong("last"), z)}", quante(x.optInt("n"))) { vm.apri(elencoPersona(x.optLong("id"), x.str("name"))) } }
        if (forse.isNotEmpty()) { item { Titoletto("Sono persone?") }; items(forse, key = { "f${it.str("name")}" }) { Candidata(vm, p, it) } }
        if (nomi.isNotEmpty()) {
            item { Titoletto("Altri nomi propri"); if (!altri) TextButton({ altri = true }, Modifier.padding(start = 4.dp)) { Text(if (nomi.size == 1) "Mostra 1 nome" else "Mostra ${nomi.size} nomi", color = t.link) } }
            if (altri) items(nomi, key = { "n${it.str("name")}" }) { Candidata(vm, p, it) }
        }
    }
    if (nuova) Chiedi("Aggiungi una persona", "Aggiungi", listOf("Nome" to "", "Altri nomi, separati da virgola" to ""), chiudi = { nuova = false }) {
        vm.cambia("person_add", mapOf("name" to it[0], "aliases" to it[1]), "«${it[0]}» aggiunta alle persone")
    }
}

@Composable
private fun Candidata(vm: Modello, p: Pagina, x: JSONObject) = Row(Modifier.fillMaxWidth().padding(start = 16.dp, end = 8.dp), verticalAlignment = Alignment.CenterVertically) {
    val t = LocalTema.current; val n = x.str("name")
    Column(Modifier.weight(1f)) { Text(n); Text(quante(x.optInt("n")), style = MaterialTheme.typography.bodySmall, color = t.tenue) }
    TextButton({ vm.cambia("person_add", mapOf("name" to n), "«$n» aggiunta alle persone") }, Modifier.semantics { contentDescription = "Sì, $n è una persona" }, !vm.occupato) { Text("Sì", color = t.rosso) }
    TextButton({ vm.cambia("person_ignore", mapOf("name" to n), null, false) { p.leggi() } }, Modifier.semantics { contentDescription = "No, $n non è una persona" }, !vm.occupato) { Text("No", color = t.link) }
}

@Composable
fun SchermataTemi(vm: Modello) {
    val p = vm.stato(Schermata.Temi) { Pagina(vm, "themes", copia = "temi") }
    val z = Preferenze.fuso; val t = LocalTema.current
    Letta(p, "Temi", vm) { d ->
        val l = d.voci("themes")
        if (l.isEmpty()) item { Vuoto("Ancora nessun tema", "Nascono da soli, quando almeno due voci parlano della stessa cosa.") }
        else item { Text("Gruppi di voci che parlano della stessa cosa. Si aggiornano da soli; in alto quelli delle ultime due settimane.", Modifier.padding(horizontal = 16.dp, vertical = 8.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue) }
        items(l, key = { it.optLong("id") }) { x ->
            val recenti = x.optInt("recent")
            Porta("temi", x.str("label"), "Dal ${dataCorta(x.optLong("first"), z)} al ${dataCorta(x.optLong("last"), z)}" + (if (recenti > 0) ", $recenti di recente" else "") +
                x.voci("people").joinToString(", ") { it.str("name") }.let { if (it.isEmpty()) "" else "\nCon $it" }, quante(x.optInt("n"))) { vm.apri(elencoTema(x.optLong("id"), x.str("label"))) }
        }
    }
}

/* ------------------------------------------------------- cestino, versioni */

@Composable
fun SchermataCestino(vm: Modello) {
    val p = vm.stato(Schermata.Cestino) { Pagina(vm, "trash") }
    var via by remember { mutableStateOf<JSONObject?>(null) }; var svuota by remember { mutableStateOf(false) }
    val z = Preferenze.fuso; val t = LocalTema.current
    val pieno = p.lettura.dati?.voci("items")?.isNotEmpty() == true
    Letta(p, "Cestino", vm, { if (pieno) TextButton({ svuota = true }, enabled = !vm.occupato) { Text("Svuota", color = t.rosso) } }) { d ->
        val l = d.voci("items")
        if (l.isEmpty()) { item { Vuoto("Il cestino è vuoto", "Le voci eliminate restano qui ${d.optInt("days")} giorni.") }; return@Letta }
        item { Text("Restano qui ${d.optInt("days")} giorni con note, allegati e cronologia, poi spariscono per sempre.", Modifier.padding(horizontal = 16.dp, vertical = 8.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue) }
        items(l, key = { it.optLong("id") }) { x ->
            Column(Modifier.padding(horizontal = 16.dp, vertical = 10.dp)) {
                Text(x.str("label"), style = MaterialTheme.typography.titleMedium)
                val resta = x.optInt("left"); val f = x.optInt("files")
                Text("Eliminata il ${dataCorta(x.optLong("deleted"), z)}, " + (if (resta == 1) "resta 1 giorno" else "restano $resta giorni") + when (f) { 0 -> ""; 1 -> ", 1 allegato"; else -> ", $f allegati" }, style = MaterialTheme.typography.bodySmall, color = t.tenue)
                Row(Modifier.padding(top = 8.dp), Arrangement.spacedBy(8.dp)) {
                    Tasto("Ripristina", attivo = !vm.occupato) { vm.cambia("trash_restore", mapOf("id" to "${x.optLong("id")}"), "Di nuovo nel diario") { vm.rileggiDiario() } }
                    TextButton({ via = x }, enabled = !vm.occupato) { Text("Elimina per sempre", color = t.rosso) }
                }
            }
            HorizontalDivider(Modifier.padding(horizontal = 16.dp), color = t.riga)
        }
    }
    via?.let { x -> Conferma("Eliminare per sempre?", "«${x.str("label")}», con allegati e cronologia. Non si recupera.", "Elimina", { via = null }) { vm.cambia("trash_delete", mapOf("id" to "${x.optLong("id")}"), "Eliminata per sempre", false) { p.leggi() } } }
    if (svuota) Conferma("Svuotare il cestino?", "Tutte le voci del cestino spariscono per sempre, con gli allegati.", "Svuota", { svuota = false }) { vm.cambia("trash_delete", mapOf("all" to "1"), "Cestino svuotato", false) { p.leggi() } }
}

@Composable
fun SchermataCronologia(vm: Modello, s: Schermata.Cronologia) {
    val p = vm.stato(s) { Pagina(vm, "history", mapOf("e" to s.slug)) }
    var via by remember { mutableStateOf<JSONObject?>(null) }; var tutte by remember { mutableStateOf(false) }; var torna by remember { mutableStateOf<JSONObject?>(null) }
    val z = Preferenze.fuso; val t = LocalTema.current
    val piena = p.lettura.dati?.voci("versions")?.isNotEmpty() == true
    fun quando(sec: Long) = "${dataCorta(sec, z)} alle ${ora(sec, z)}"
    Letta(p, "Cronologia", vm, { if (piena) TextButton({ tutte = true }, enabled = !vm.occupato) { Text("Cancella tutta", color = t.rosso) } }) { d ->
        val l = d.voci("versions")
        if (l.isEmpty()) { item { Vuoto("Nessuna versione precedente", "Quando modifichi la voce, il testo di prima resta qui.") }; return@Letta }
        item { Text("Il testo che c'era, con ciò che è stato tolto barrato e ciò che è stato aggiunto sottolineato.", Modifier.padding(horizontal = 16.dp, vertical = 8.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue) }
        items(l, key = { it.optLong("id") }) { x -> Foglio(Modifier.padding(horizontal = 16.dp, vertical = 6.dp)) {
            Text("Del ${quando(x.optLong("saved"))}", style = MaterialTheme.typography.titleMedium)
            Text("${maiuscola(x.str("reason"))}, sostituita il ${quando(x.optLong("replaced"))}", style = MaterialTheme.typography.bodySmall, color = t.tenue)
            val diff = x.optJSONArray("diff")
            Text(buildAnnotatedString { for (i in 0 until (diff?.length() ?: 0)) { val a = diff!!.optJSONArray(i) ?: continue
                when (a.optString(0)) { "-" -> withStyle(SpanStyle(color = t.rosso, textDecoration = TextDecoration.LineThrough)) { append(a.optString(1)) }
                    "+" -> withStyle(SpanStyle(color = t.link, textDecoration = TextDecoration.Underline)) { append(a.optString(1)) }; else -> append(a.optString(1)) } } }, Modifier.padding(vertical = 8.dp), style = StileVoce)
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Tasto("Ripristina", attivo = !vm.occupato) { torna = x }
                TextButton({ via = x }, enabled = !vm.occupato) { Text("Cancella", color = t.rosso) }
            }
        } }
    }
    torna?.let { x -> Conferma("Ripristinare questa versione?", "Il testo di adesso non si perde: passa a sua volta nella cronologia.", "Ripristina", { torna = null }) {
        vm.sullaVoce("version_restore", "Versione ripristinata", "id" to "${x.optLong("id")}"); vm.indietro() } }
    via?.let { x -> Conferma("Cancellare questa versione?", "Sparisce per sempre. Il testo di adesso resta.", "Cancella", { via = null }) { vm.cambia("version_delete", mapOf("e" to s.slug, "id" to "${x.optLong("id")}"), "Versione cancellata", false) { p.leggi() } } }
    if (tutte) Conferma("Cancellare tutta la cronologia?", "Le versioni precedenti di questa voce spariscono per sempre. Il testo di adesso resta.", "Cancella", { tutte = false }) { vm.cambia("version_delete", mapOf("e" to s.slug, "all" to "1"), "Cronologia cancellata", false) { p.leggi() } }
}

/* -------------------------------------------------------------- la voce */

/** Matita e menu, in cima a una voce aperta. Con un server piu' vecchio non ci sono. */
@Composable
fun Comandi(vm: Modello, p: VocePiena) {
    if (p.base.isEmpty()) return
    val v = p.voce
    var via by remember { mutableStateOf(false) }; var tag by remember { mutableStateOf(false) }; var nota by remember { mutableStateOf(false) }; var meta by remember { mutableStateOf(false) }
    Tocco("scrivi", "Modifica") { vm.apri(Schermata.Modifica(v.slug, p.grezzo, p.base)) }
    Menu(!vm.occupato, listOf(
        (if (v.fissata) "Non fissare più" else "Fissa in Oggi") to { vm.sullaVoce("flag", if (v.fissata) "Non è più fissata" else "Fissata", "pinned" to if (v.fissata) "0" else "1") },
        "Aggiungi un tag" to { tag = true }, "Umore e luogo" to { vm.leggiPosti(); meta = true }, "Aggiungi una nota" to { nota = true },
        (if (p.versioni > 0) "Cronologia (${p.versioni})" else "Cronologia") to { vm.apri(Schermata.Cronologia(v.slug)) },
        (if (v.archiviata) "Togli dall'archivio" else "Archivia") to { vm.sullaVoce("flag", if (v.archiviata) "Di nuovo nel diario" else "Archiviata: la ritrovi dal calendario", "archived" to if (v.archiviata) "0" else "1") },
        "Elimina" to { via = true }))
    if (via) Conferma("Eliminare la voce?", "Va nel cestino, e da lì si può ripristinare.", "Elimina", { via = false }) { vm.elimina(v) }
    if (tag) Chiedi("Aggiungi un tag", "Aggiungi", listOf("Nome" to ""), chiudi = { tag = false }) { vm.sullaVoce("tag_add", "Tag aggiunto", "name" to it[0].trimStart('#')) }
    if (nota) ScriviNota("Nota", "", { nota = false }) { vm.sullaVoce("note_add", "Nota aggiunta", "note" to it) }
    if (meta) UmoreELuogo(vm, v) { meta = false }
}

@Composable
private fun ScriviNota(titolo: String, prima: String, chiudi: () -> Unit, fai: (String) -> Unit) {
    val t = LocalTema.current
    var s by rememberSaveable { mutableStateOf(prima) }
    AlertDialog(chiudi, { TextButton({ chiudi(); fai(s.trim()) }, enabled = s.isNotBlank()) { Text("Salva", color = if (s.isBlank()) t.tenue else t.rosso) } }, dismissButton = { TextButton(chiudi) { Text("Annulla", color = t.link) } },
        title = { Text(titolo, style = MaterialTheme.typography.headlineSmall) },
        text = { OutlinedTextField(s, { s = it }, Modifier.fillMaxWidth().semantics { contentDescription = "Testo della nota" }, minLines = 3, maxLines = 8, textStyle = StileVoce, keyboardOptions = KeyboardOptions(KeyboardCapitalization.Sentences)) })
}

@Composable
fun UnaNota(vm: Modello, p: VocePiena, n: Nota) {
    val t = LocalTema.current
    var cambia by remember { mutableStateOf(false) }; var via by remember { mutableStateOf(false) }
    Row {
        Column(Modifier.weight(1f)) { Text(dataCorta(n.creata, Preferenze.fuso), style = MaterialTheme.typography.labelMedium, color = t.tenue); Corpo(n.testo) { vm.apri(Schermata.Leggi(it)) } }
        if (p.base.isNotEmpty()) Menu(!vm.occupato, listOf("Modifica la nota" to { cambia = true }, "Elimina la nota" to { via = true }))
    }
    if (cambia) ScriviNota("Modifica la nota", n.testo, { cambia = false }) { vm.sullaVoce("note_edit", "Nota aggiornata", "id" to "${n.id}", "note" to it) }
    if (via) Conferma("Eliminare la nota?", "Le note non passano dal cestino: non si recupera.", "Elimina", { via = false }) { vm.sullaVoce("note_delete", "Nota eliminata", "id" to "${n.id}") }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun UmoreELuogo(vm: Modello, v: Voce, chiudi: () -> Unit) {
    val t = LocalTema.current
    var umore by remember { mutableIntStateOf(v.umore) }; var luogo by remember { mutableStateOf(v.luogo) }
    AlertDialog(chiudi, { TextButton({ chiudi()
            // si manda solo cio' che cambia: del luogo qui si vede il nome, ma puo' avere anche il punto
            val c = buildList { if (umore != v.umore) add("mood" to if (umore > 0) "$umore" else ""); if (luogo.trim() != v.luogo) add("place" to luogo.trim()) }
            if (c.isNotEmpty()) vm.sullaVoce("meta", "Voce aggiornata", *c.toTypedArray())
        }) { Text("Salva", color = t.rosso) } }, dismissButton = { TextButton(chiudi) { Text("Annulla", color = t.link) } },
        title = { Text("Umore e luogo", style = MaterialTheme.typography.headlineSmall) }, text = {
            Column(Modifier.verticalScroll(rememberScrollState()), Arrangement.spacedBy(8.dp)) {
                FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) { MOODI.forEachIndexed { i, n -> Pillola(n, umore == i + 1, "umore${i + 1}") { umore = if (umore == i + 1) 0 else i + 1 } } }
                Campo(luogo, { luogo = it.take(80) }, "Luogo")
                vm.posti.filter { luogo.isNotBlank() && it.nome.contains(luogo.trim(), true) && it.nome != luogo }.take(4).forEach { p -> Text(p.nome, Modifier.fillMaxWidth().clickable { luogo = p.nome }.padding(vertical = 10.dp), color = t.link) }
            }
        })
}

@Composable
fun SchermataModifica(vm: Modello, s: Schermata.Modifica) {
    val t = LocalTema.current
    val m = vm.stato(s) { Modifica(vm, s.slug, s.grezzo, s.base) }
    var scarta by remember { mutableStateOf(false) }
    Column(Modifier.fillMaxSize().imePadding()) {
        Testata("Modifica", indietro = { vm.indietro() }) {
            if (m.cambiato) Tocco("cestino", "Scarta le modifiche", attivo = !m.salva) { scarta = true }
            Tasto(if (m.salva) "Salvo…" else "Salva", pieno = true, attivo = m.cambiato && !m.salva && m.testo.isNotBlank()) { m.manda() }
        }
        Column(Modifier.weight(1f).fillMaxWidth().verticalScroll(rememberScrollState())) {
            m.errore?.let { Text(it, Modifier.padding(horizontal = 20.dp, vertical = 8.dp).semantics { liveRegion = LiveRegionMode.Polite }, color = t.rosso) }
            m.altrui?.let { a -> Foglio(Modifier.padding(horizontal = 16.dp, vertical = 8.dp)) {
                Text("Mentre scrivevi, la voce è cambiata altrove", style = MaterialTheme.typography.titleMedium, color = t.rosso)
                Text("Se salvi di nuovo vale il testo qui sotto, e quello nel riquadro resta nella cronologia.", Modifier.padding(vertical = 6.dp), style = MaterialTheme.typography.bodySmall)
                Text(a, Modifier.heightIn(max = 220.dp).verticalScroll(rememberScrollState()), style = StileVoce, color = t.tenue)
            } }
            CampoGrande(m.testo, { m.scrivi(it) }, "Testo della voce", StileVoce, false)
            Text("È il testo com'è scritto: il titolo è la riga che comincia con «# », umore e luogo quelle con «!». Il testo di prima resta nella cronologia.", Modifier.padding(20.dp).navigationBarsPadding(), style = MaterialTheme.typography.bodySmall, color = t.tenue)
        }
    }
    if (scarta) Conferma("Scartare le modifiche?", "La voce resta com'è nel diario.", "Scarta", { scarta = false }) { m.scarta(); vm.indietro() }
}
