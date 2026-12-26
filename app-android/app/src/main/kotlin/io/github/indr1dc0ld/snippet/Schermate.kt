package io.github.indr1dc0ld.snippet

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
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
import androidx.compose.ui.autofill.ContentType
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.semantics.contentType
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.*
import androidx.compose.ui.unit.dp
import java.time.LocalDate

/* ------------------------------------------------------- blocco e accesso */

@Composable
fun SchermataBlocco(vm: Modello) = Column(Modifier.fillMaxSize().safeDrawingPadding().padding(32.dp), Arrangement.Center, Alignment.CenterHorizontally) {
    Ico("blocco", lato = 64.dp)
    Text("Snippet è chiuso", Modifier.padding(top = 20.dp, bottom = 20.dp).semantics { heading() }, style = MaterialTheme.typography.headlineMedium)
    Tasto("Apri", icona = "chiave", pieno = true) { vm.richieste.trySend(Modello.Richiesta.SBLOCCA) }
    Text("Con impronta, volto o PIN del telefono.", Modifier.padding(top = 16.dp), color = LocalTema.current.tenue, style = MaterialTheme.typography.bodySmall)
}

@Composable
fun SchermataAccesso(vm: Modello) {
    val t = LocalTema.current
    var server by rememberSaveable { mutableStateOf(Preferenze.server) }
    var conPassword by rememberSaveable { mutableStateOf(false) }
    var codice by remember { mutableStateOf("") }
    var utente by rememberSaveable { mutableStateOf(Preferenze.utente) }
    var password by remember { mutableStateOf("") }
    var recupero by remember { mutableStateOf("") }
    val corre = vm.accesso == ""
    val pronto = !corre && server.isNotBlank() && if (conPassword) utente.isNotBlank() && password.isNotEmpty() else codice.count { it.isLetterOrDigit() } == 8
    val entra = { if (pronto) { if (conPassword) vm.collega(server, "username" to utente.trim(), "password" to password, "recovery" to recupero) else vm.collega(server, "code" to codice) } }
    val semplice = KeyboardOptions(KeyboardCapitalization.None, false, KeyboardType.Text, ImeAction.Next)
    Column(Modifier.fillMaxSize().safeDrawingPadding().verticalScroll(rememberScrollState()).padding(24.dp), Arrangement.spacedBy(12.dp), Alignment.CenterHorizontally) {
        Column(Modifier.widthIn(max = 460.dp), Arrangement.spacedBy(12.dp)) {
            Spacer(Modifier.height(16.dp))
            Ico("diario", lato = 48.dp)
            Text("Collega Snippet", Modifier.semantics { heading() }, style = MaterialTheme.typography.displaySmall)
            Text(if (conPassword) "Entra con l'utente e la password del sito." else "Sul sito apri «Accesso e sicurezza», poi «Collega un telefono»: trovi l'indirizzo e un codice.", color = t.tenue)
            if (vm.attesa.isNotEmpty()) Foglio { Text(if (vm.attesa.size == 1) "Una voce aspetta di partire: resta sul telefono." else "${vm.attesa.size} voci aspettano di partire: restano sul telefono.") }
            Campo(server, { server = it }, "Indirizzo", aiuto = "Per esempio https://esempio.org/snippet", tastiera = semplice.copy(keyboardType = KeyboardType.Uri))
            if (!conPassword) Campo(codice, { codice = it }, "Codice", tastiera = semplice.copy(imeAction = ImeAction.Go), azioni = KeyboardActions(onGo = { entra() }))
            else {
                Campo(utente, { utente = it }, "Utente", Modifier.semantics { contentType = ContentType.Username }, tastiera = semplice)
                Campo(password, { password = it }, "Password", Modifier.semantics { contentType = ContentType.Password }, tastiera = semplice.copy(keyboardType = KeyboardType.Password, imeAction = ImeAction.Go),
                    azioni = KeyboardActions(onGo = { entra() }), trasforma = PasswordVisualTransformation())
                if (vm.serveRecupero) Campo(recupero, { recupero = it }, "Codice di recupero", tastiera = semplice.copy(imeAction = ImeAction.Go), azioni = KeyboardActions(onGo = { entra() }))
            }
            vm.accesso?.takeIf { it.isNotEmpty() }?.let { Text(it, color = t.rosso) }
            Tasto(if (corre) "Un momento…" else "Collega", Modifier.fillMaxWidth(), pieno = true, attivo = pronto) { entra() }
            TextButton({ conPassword = !conPassword }) { Text(if (conPassword) "Usa un codice di collegamento" else "Entra con la password", color = t.link) }
            Text("La password non resta sul telefono. Il collegamento si può togliere dal sito in ogni momento.", style = MaterialTheme.typography.bodySmall, color = t.tenue)
        }
    }
}

/** Le due scelte che contano, prima di cominciare. */
@Composable
fun SchermataInizio(vm: Modello) = Column(Modifier.fillMaxSize().safeDrawingPadding().verticalScroll(rememberScrollState()), horizontalAlignment = Alignment.CenterHorizontally) {
    Column(Modifier.widthIn(max = 560.dp)) {
        Column(Modifier.padding(start = 16.dp, end = 16.dp, top = 32.dp)) {
            Text("Telefono collegato", Modifier.semantics { heading() }, style = MaterialTheme.typography.displaySmall)
            Text("Due scelte, che puoi cambiare quando vuoi da «Altro».", Modifier.padding(top = 6.dp), color = LocalTema.current.tenue)
        }
        SceltaBlocco(vm)
        SceltaCopia(vm)
        Tasto("Comincia", Modifier.padding(16.dp).fillMaxWidth(), pieno = true) { vm.comincia() }
    }
    // qui non c'e' l'impalcatura: gli avvisi si leggono sul posto
    var avviso by remember { mutableStateOf("") }
    LaunchedEffect(Unit) { for (a in vm.avvisi) avviso = a }
    if (avviso.isNotEmpty()) Text(avviso, Modifier.padding(horizontal = 16.dp), color = LocalTema.current.rosso)
}

@Composable
private fun SceltaBlocco(vm: Modello) {
    Titoletto("Blocco", "blocco")
    Interruttore("Chiudi con impronta, volto o PIN", "L'app si blocca quando la lasci", Preferenze.blocco) { if (it) vm.richieste.trySend(Modello.Richiesta.ATTIVA_BLOCCO) else Preferenze.blocco(false) }
}

@Composable
private fun SceltaCopia(vm: Modello) {
    Titoletto("Leggere senza rete", "telefono")
    Copia.entries.forEach { c -> Scelta(c.nome, c.descr, Preferenze.copia == c) { vm.copia(c) } }
    Text("La copia è cifrata, resta fuori dai backup di Android e si cancella scollegando il telefono.", Modifier.padding(horizontal = 16.dp, vertical = 6.dp), style = MaterialTheme.typography.bodySmall, color = LocalTema.current.tenue)
}

/* ------------------------------------------------------------------ oggi */

@Composable
fun SchermataOggi(vm: Modello) {
    val l = vm.oggi; val o = l.dati
    val oggi = LocalDate.now(Preferenze.fuso)
    val stato = rememberLazyListState()
    InCima(vm, stato)
    LaunchedEffect(Unit) { if (o == null && !l.carica) vm.leggiOggi() }
    Column {
        Testata(giorno("$oggi", oggi.plusDays(9)).replaceFirstChar { it.uppercase() }.substringBeforeLast(" ${oggi.year}"))
        Fascia(l, o != null) { vm.leggiOggi() }
        Tirabile(l.carica, { vm.leggiOggi(); vm.spedisci() }) {
            LazyColumn(Modifier.fillMaxSize(), stato, PaddingValues(bottom = 24.dp)) {
                item { Riga(vm) }
                items(vm.attesa, key = { it.id }) { InAttesa(vm, it) }
                if (o == null) item {
                    if (l.carica) Attesa() else if (l.errore != null) Vuoto("Oggi non si carica", l.errore, "Riprova") { vm.leggiOggi() }
                } else {
                    if (o.domanda != null && !o.risposto) item {
                        Foglio(Modifier.padding(start = 16.dp, end = 16.dp, top = 16.dp)) {
                            Row(verticalAlignment = Alignment.CenterVertically) { Ico("domanda", lato = 20.dp); Spacer(Modifier.width(8.dp)); Text("Domanda del giorno", style = MaterialTheme.typography.titleSmall, color = LocalTema.current.tenue) }
                            Text(o.domanda, Modifier.padding(vertical = 8.dp), style = MaterialTheme.typography.titleLarge)
                            Tasto("Rispondi", icona = "scrivi") { vm.rispondi(o.domanda) }
                        }
                    }
                    // un quaderno rimasto aperto da ieri: «oggi» e' quello del server
                    if (o.scritte.isNotEmpty()) { item { Titoletto(if (o.giorno == "$oggi") "Scritto oggi" else "Scritto ${giorno(o.giorno, oggi)}") }; items(o.scritte, key = { "s${it.id}" }) { VoceInElenco(vm, it) } }
                    o.ricordi.forEach { r ->
                        item { Titoletto(r.etichetta.replaceFirstChar { it.uppercase() }, "ricordo") }
                        items(r.voci, key = { "r${it.id}" }) { VoceInElenco(vm, it, max = 300) }
                    }
                    if (o.fissate.isNotEmpty()) { item { Titoletto("Fissate", "spillo") }; items(o.fissate, key = { "f${it.id}" }) { VoceInElenco(vm, it, true, 300) } }
                }
            }
        }
    }
}

/** Riporta l'elenco in cima quando il modello lo chiede, non quando si torna alla scheda. */
@Composable
private fun InCima(vm: Modello, stato: androidx.compose.foundation.lazy.LazyListState) {
    var visto by rememberSaveable { mutableIntStateOf(vm.inCima) }
    LaunchedEffect(vm.inCima) { if (visto != vm.inCima) { visto = vm.inCima; stato.scrollToItem(0) } }
}

/** La riga in cima a Oggi: si tocca e si scrive. */
@Composable
private fun Riga(vm: Modello) {
    val t = LocalTema.current
    Foglio(Modifier.padding(horizontal = 16.dp, vertical = 8.dp).clickable(onClickLabel = "Scrivi") { vm.vai(Scheda.SCRIVI) }) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Ico("scrivi"); Spacer(Modifier.width(12.dp))
            if (vm.bozza.vuota) Text("Che cosa ti passa per la testa?", style = StileVoce, color = t.tenue)
            else Column { Text("Bozza da finire", style = MaterialTheme.typography.labelMedium, color = t.rosso); Text(vm.bozza.testo.trim().ifEmpty { "${vm.bozza.allegati.size} allegati" }, maxLines = 2, overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis, style = StileVoce) }
        }
    }
}

@Composable
private fun InAttesa(vm: Modello, d: DaInviare) {
    val t = LocalTema.current
    val no = d.stato == Stato.RIFIUTATA
    var chiede by remember { mutableStateOf(false) }
    Foglio(Modifier.padding(horizontal = 16.dp, vertical = 6.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Ico(if (no) "chiudi" else "attesa", lato = 16.dp, colore = if (no) t.rosso else t.inchiostro); Spacer(Modifier.width(8.dp))
            Text(if (no) "Non accettata dal server" else if (vm.spedendo) "Sta partendo…" else "Sul telefono, in attesa di partire", style = MaterialTheme.typography.labelMedium, color = if (no) t.rosso else t.tenue)
        }
        Text(d.titolo.ifBlank { d.testo.trim() }.ifBlank { if (d.allegati.size == 1) "1 allegato" else "${d.allegati.size} allegati" }, Modifier.padding(top = 6.dp), maxLines = 3, overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis, style = StileVoce)
        if (no) {
            Text(d.motivo, Modifier.padding(vertical = 6.dp), style = MaterialTheme.typography.bodyMedium)
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) { Tasto("Correggi") { vm.correggi(d) }; Tasto("Riprova") { vm.riprova(d) }; TextButton({ chiede = true }) { Text("Elimina", color = t.rosso) } }
        }
    }
    if (chiede) Conferma("Eliminare questa voce?", "Non è mai arrivata al diario: dopo non si recupera.", "Elimina", { chiede = false }) { vm.elimina(d) }
}

@Composable
fun Conferma(titolo: String, testo: String, si: String, chiudi: () -> Unit, fai: () -> Unit) = AlertDialog(chiudi,
    { TextButton({ chiudi(); fai() }) { Text(si, color = LocalTema.current.rosso) } }, dismissButton = { TextButton(chiudi) { Text("Annulla", color = LocalTema.current.link) } },
    title = { Text(titolo, style = MaterialTheme.typography.headlineSmall) }, text = { Text(testo) })

/* ---------------------------------------------------------------- diario */

@Composable
fun SchermataDiario(vm: Modello) {
    val l = vm.diario
    val stato = rememberLazyListState()
    InCima(vm, stato)
    val oggi = LocalDate.now(Preferenze.fuso)
    LaunchedEffect(Unit) { if (vm.voci.isEmpty() && !l.carica) vm.leggiDiario() }
    val fondo by remember { derivedStateOf { (stato.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0) >= stato.layoutInfo.totalItemsCount - 6 } }
    LaunchedEffect(fondo, vm.voci.size) { if (fondo && vm.altre && l.errore == null) vm.leggiDiario(true) }
    Column {
        Testata("Diario")
        Fascia(l, vm.voci.isNotEmpty()) { vm.leggiDiario() }
        Tirabile(l.carica, { vm.leggiDiario() }) {
            LazyColumn(Modifier.fillMaxSize(), stato, PaddingValues(bottom = 24.dp)) {
                val g = vm.voci.groupBy { it.giorno }
                g.forEach { (giorno, v) ->
                    item(key = giorno) { Titoletto(giorno(giorno, oggi).replaceFirstChar { it.uppercase() }) }
                    items(v, key = { it.id }) { VoceInElenco(vm, it) }
                }
                item {   // senza chiave: da solo, a elenco vuoto, si porterebbe dietro lo scorrimento
                    when {
                        l.carica -> if (vm.voci.isEmpty() || vm.altre) Attesa()
                        vm.voci.isEmpty() && l.errore != null -> Vuoto("Il diario non si carica", l.errore, "Riprova") { vm.leggiDiario() }
                        vm.voci.isEmpty() -> Vuoto("Il diario è vuoto", "La prima voce la scrivi tu.", "Scrivi") { vm.vai(Scheda.SCRIVI) }
                        vm.altre && l.errore != null -> Vuoto("Le voci prima non arrivano", l.errore, "Riprova") { vm.leggiDiario(true) }
                    }
                }
            }
        }
    }
}

/* ------------------------------------------------------------------ voce */

@Composable
fun SchermataVoce(vm: Modello) {
    val t = LocalTema.current
    val l = vm.voce; val p = l.dati
    val oggi = LocalDate.now(Preferenze.fuso); val z = Preferenze.fuso
    val uri = LocalUriHandler.current
    Column {
        Testata("", if (p != null) "${giorno(p.voce.giorno, oggi)}, ${ora(p.voce.creata, z)}".replaceFirstChar { it.uppercase() } else null, { vm.indietro() })
        Fascia(l, p != null) { p?.let { vm.leggiVoce(it.voce.slug) } }
        if (p == null) { if (l.carica) Attesa() else Vuoto("La voce non si apre", l.errore ?: "", "Indietro") { vm.indietro() }; return@Column }
        val v = p.voce
        Tirabile(l.carica, { vm.leggiVoce(v.slug) }) {
            Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(horizontal = 20.dp).navigationBarsPadding(), Arrangement.spacedBy(14.dp)) {
                if (v.titolo.isNotEmpty()) Text(v.titolo, Modifier.semantics { heading() }, style = MaterialTheme.typography.displaySmall)
                Corpo(v.testo) { vm.apri(Schermata.Leggi(it)) }
                val foto = v.allegati.filter { it.foto }
                if (foto.isNotEmpty()) FotoInFila(vm, foto, alta = 200.dp)
                v.allegati.filter { it.audio || it.video }.forEach { Riproduttore(vm, it) }
                v.allegati.filter { !it.foto && !it.audio && !it.video }.forEach { Documento(vm, it) }
                if (v.allegati.any { it.trascrizione == "pending" }) Row(verticalAlignment = Alignment.CenterVertically) {
                    Text("Da trascrivere", Modifier.weight(1f), color = t.tenue); Tasto("Trascrivi") { vm.trascrivi(v) }
                }
                Sotto(v, true)
                if (v.fissata || v.archiviata || v.aggiornata > v.creata + 60) Text(listOfNotNull("Fissata".takeIf { v.fissata }, "Archiviata".takeIf { v.archiviata },
                    "Modificata il ${dataCorta(v.aggiornata, z)}".takeIf { v.aggiornata > v.creata + 60 }).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = t.tenue)
                if (p.note.isNotEmpty()) {
                    HorizontalDivider(color = t.riga)
                    Text("Note", Modifier.semantics { heading() }, style = MaterialTheme.typography.headlineSmall)
                    p.note.forEach { n -> Column { Text(dataCorta(n.creata, z), style = MaterialTheme.typography.labelMedium, color = t.tenue); Corpo(n.testo) { vm.apri(Schermata.Leggi(it)) } } }
                }
                if (p.legami.isNotEmpty()) {
                    HorizontalDivider(color = t.riga)
                    Text("Voci vicine", Modifier.semantics { heading() }, style = MaterialTheme.typography.headlineSmall)
                    p.legami.forEach { x -> Column(Modifier.fillMaxWidth().clickable { vm.apri(Schermata.Leggi(x.slug)) }.padding(vertical = 6.dp)) {
                        Text(x.etichetta, style = MaterialTheme.typography.titleMedium, color = t.link)
                        Text(giorno(x.giorno, oggi) + if (x.citata) " · collegata" else "", style = MaterialTheme.typography.bodySmall, color = t.tenue)
                    } }
                }
                TextButton({ try { uri.openUri("${Preferenze.server}/entry.php?e=${android.net.Uri.encode(v.slug)}") } catch (_: Exception) { } }) { Text("Modifica sul sito", color = t.link) }
                Spacer(Modifier.height(24.dp))
            }
        }
    }
}

/* ----------------------------------------------------------------- altro */

@Composable
fun SchermataAltro(vm: Modello) {
    val t = LocalTema.current
    val uri = LocalUriHandler.current
    var scollega by remember { mutableStateOf(false) }
    val peso by produceState(0L, Preferenze.copia, vm.diario) { value = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { vm.magazzino.pesoCopia() } }
    Column {
      Testata("Altro")
      Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState())) {
        Titoletto("Aspetto", "aspetto")
        listOf("auto" to "Come il telefono", "chiaro" to "Chiaro", "scuro" to "Scuro").forEach { (k, n) -> Scelta(n, null, Preferenze.tema == k) { Preferenze.tema(k) } }
        SceltaBlocco(vm)
        if (Preferenze.blocco) {
            var dopo by remember { mutableIntStateOf(Preferenze.attesaBlocco) }
            listOf(0 to "Subito", 60 to "Dopo un minuto", 300 to "Dopo cinque minuti").forEach { (s, n) -> Scelta(n, null, dopo == s) { dopo = s; Preferenze.attesaBlocco = s } }
        }
        SceltaCopia(vm)
        if (Preferenze.copia != Copia.NO) Text("Occupa ${peso(peso)}" + (Preferenze.ultimaCopia.takeIf { it > 0 }?.let { ", aggiornata il ${dataCorta(it, Preferenze.fuso)} alle ${ora(it, Preferenze.fuso)}" } ?: ""),
            Modifier.padding(horizontal = 16.dp), style = MaterialTheme.typography.bodySmall)
        Titoletto("Collegamento", "profilo")
        Column(Modifier.padding(horizontal = 16.dp), Arrangement.spacedBy(8.dp)) {
            Text("${Preferenze.utente} su ${Preferenze.server.substringAfter("://")}")
            Text("Questo telefono: ${Preferenze.dispositivo}", style = MaterialTheme.typography.bodySmall, color = t.tenue)
            Tasto("Apri il sito", Modifier.fillMaxWidth(), "diario") { try { uri.openUri(Preferenze.server + "/") } catch (_: Exception) { } }
            Tasto("Scollega il telefono", Modifier.fillMaxWidth(), "esci") { scollega = true }
            Text("Ricerca, calendario, tag, persone, modifica e cestino per ora sono sul sito.", Modifier.padding(top = 8.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue)
            Text("Snippet per Android ${BuildConfig.VERSION_NAME} · licenza GPL-3.0", Modifier.padding(bottom = 24.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue)
        }
      }
    }
    val n = vm.attesa.size + if (vm.bozza.vuota) 0 else 1
    if (scollega) Conferma("Scollegare il telefono?",
        (when (n) { 0 -> ""; 1 -> "Una voce non è ancora arrivata al diario e verrà eliminata: se ti serve, annulla e aspetta che parta. "; else -> "$n voci non sono ancora arrivate al diario e verranno eliminate: se ti servono, annulla e aspetta che partano. " }) +
            "Dal telefono si cancella tutto. Il diario sul sito non cambia.", if (n > 0) "Elimina e scollega" else "Scollega", { scollega = false }) { vm.scollega() }
}
