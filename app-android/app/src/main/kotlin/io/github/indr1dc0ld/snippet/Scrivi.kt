package io.github.indr1dc0ld.snippet

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.delay

@Composable
fun SchermataScrivi(vm: Modello) {
    val t = LocalTema.current
    val b = vm.bozza
    var scarta by remember { mutableStateOf(false) }
    var facce by rememberSaveable { mutableStateOf(false) }
    var dove by remember { mutableStateOf(false) }
    // il cursore e' della schermata, il testo del modello: cosi' una battuta non aspetta il disco
    val pronto = !b.vuota && vm.aggiungendo == 0 && vm.registra == null
    Column(Modifier.fillMaxSize().imePadding()) {
        Testata("Scrivi", azioni = {
            if (!b.vuota || b.titolo.isNotBlank()) Tocco("cestino", "Scarta la bozza") { scarta = true }
            Tasto("Salva", icona = "invia", pieno = true, attivo = pronto) { vm.salva() }
        })
        Column(Modifier.weight(1f).fillMaxWidth().verticalScroll(rememberScrollState())) {
            CampoGrande(b.titolo, { vm.scrivi(titolo = it.replace("\n", " ").take(200)) }, "Titolo, se vuoi", MaterialTheme.typography.titleLarge, true)
            CampoGrande(b.testo, { vm.scrivi(testo = it) }, "Che cosa ti passa per la testa?", StileVoce, false)
        }
        if (b.allegati.isNotEmpty() || vm.aggiungendo > 0) Row(Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 8.dp), Arrangement.spacedBy(8.dp), Alignment.CenterVertically) {
            b.allegati.forEach { a -> key(a.file) { Pezzetto(vm, a) } }
            if (vm.aggiungendo > 0) CircularProgressIndicator(Modifier.size(24.dp).semantics { contentDescription = "Aggiungo" }, t.rosso, 2.dp)
        }
        HorizontalDivider(color = t.riga)
        val r = vm.registra
        if (facce && r == null) Strumenti(Modifier.padding(vertical = 4.dp)) {
            MOODI.forEachIndexed { i, n -> Strumento("umore${i + 1}", n, b.umore == i + 1) { vm.umore(i + 1); facce = false } }
        }
        if (r != null) Registrazione(r) { vm.ferma(it) }
        else Strumenti {
            Strumento(if (b.umore > 0) "umore${b.umore}" else "umore4", if (b.umore > 0) MOODI[b.umore - 1] else "Umore", b.umore > 0) { facce = !facce }
            Strumento("luogo", luogoDiviso(b.luogo).let { (n, c) -> n.ifEmpty { if (c.isEmpty()) "Luogo" else "Qui" } }, b.luogo.isNotEmpty()) { dove = true }
            Strumento("vocale", "Vocale") { vm.richieste.trySend(Modello.Richiesta.MICROFONO) }
            Strumento("scatta", "Scatta") { vm.richieste.trySend(Modello.Richiesta.SCATTO) }
            Strumento("immagine", "Foto") { vm.richieste.trySend(Modello.Richiesta.FOTO) }
            Strumento("allegato", "File") { vm.richieste.trySend(Modello.Richiesta.FILE) }
        }
    }
    if (dove) SceltaLuogo(vm) { dove = false }
    if (scarta) Conferma("Scartare la bozza?", "Testo e allegati spariscono dal telefono e non si recuperano.", "Scarta", { scarta = false }) { vm.scarta() }
}

@Composable
fun CampoGrande(valore: String, cambia: (String) -> Unit, invito: String, stile: TextStyle, uno: Boolean) {
    val t = LocalTema.current
    BasicTextField(valore, cambia, Modifier.fillMaxWidth().padding(horizontal = 20.dp, vertical = 8.dp).then(if (uno) Modifier else Modifier.heightIn(min = 220.dp)).semantics { contentDescription = if (uno) "Titolo" else "Testo della voce" },
        textStyle = stile.copy(color = t.inchiostro), singleLine = uno, cursorBrush = SolidColor(t.rosso),
        keyboardOptions = KeyboardOptions(KeyboardCapitalization.Sentences, imeAction = if (uno) ImeAction.Next else ImeAction.Default),
        decorationBox = { dentro -> Box { if (valore.isEmpty()) Text(invito, style = stile, color = t.tenue); dentro() } })
}

/** Tutti in vista, larghi uguali; con i caratteri grandi i nomi restano interi e la fila scorre. */
@Composable
private fun Strumenti(modifier: Modifier = Modifier, dentro: @Composable RowScope.() -> Unit) =
    Row(modifier.fillMaxWidth().then(if (caratteriGrandi()) Modifier.horizontalScroll(rememberScrollState()) else Modifier).padding(horizontal = 4.dp), content = dentro)

@Composable private fun caratteriGrandi() = LocalDensity.current.fontScale > 1.3f

@Composable
private fun RowScope.Strumento(icona: String, nome: String, scelto: Boolean = false, onClick: () -> Unit) = TextButton(onClick, (if (caratteriGrandi()) Modifier.widthIn(min = 72.dp) else Modifier.weight(1f)).semantics { selected = scelto }, contentPadding = PaddingValues(horizontal = if (caratteriGrandi()) 10.dp else 2.dp, vertical = 8.dp)) {
    val t = LocalTema.current
    Column(horizontalAlignment = Alignment.CenterHorizontally) {
        Ico(icona, colore = t.inchiostro)
        Text(nome, Modifier.padding(top = 3.dp), maxLines = 1, overflow = TextOverflow.Ellipsis, style = MaterialTheme.typography.labelMedium, color = if (scelto) t.rosso else t.inchiostro)
    }
}

/** Il nome del luogo e, se si vuole, il punto. Il punto resta sul telefono finche' non si salva la voce. */
@Composable
private fun SceltaLuogo(vm: Modello, chiudi: () -> Unit) {
    val t = LocalTema.current
    val prima = remember { luogoDiviso(vm.bozza.luogo) }
    var nome by remember { mutableStateOf(prima.first) }
    var punto by remember { mutableStateOf(prima.second.split(",").mapNotNull { it.trim().toDoubleOrNull() }.takeIf { it.size == 2 }?.let { it[0] to it[1] }) }
    LaunchedEffect(Unit) { vm.leggiPosti() }
    LaunchedEffect(vm.trovata) { vm.trovata?.let { (la, lo) -> punto = la to lo; if (nome.isBlank()) vicino(vm.posti, la, lo)?.let { nome = it.nome } } }
    DisposableEffect(Unit) { onDispose { vm.smettiDiCercare() } }
    AlertDialog(chiudi, { TextButton({ vm.luogo(punto?.let { luogoScritto(nome, it.first, it.second) } ?: nome.trim()); chiudi() }) { Text("Fatto", color = t.rosso) } },
        dismissButton = { if (vm.bozza.luogo.isNotEmpty()) TextButton({ vm.luogo(""); chiudi() }) { Text("Togli", color = t.link) } else TextButton(chiudi) { Text("Annulla", color = t.link) } },
        title = { Text("Luogo", style = MaterialTheme.typography.headlineSmall) }, text = {
            Column(Modifier.verticalScroll(rememberScrollState()), Arrangement.spacedBy(8.dp)) {
                Campo(nome, { nome = it.take(80) }, "Nome", tastiera = KeyboardOptions(KeyboardCapitalization.Sentences, imeAction = ImeAction.Done))
                if (punto == null) Tasto(if (vm.cerca == "") "Cerco…" else "Dove sono", icona = "luogo", attivo = vm.cerca != "") { vm.richieste.trySend(Modello.Richiesta.POSIZIONE) }
                else Row(verticalAlignment = Alignment.CenterVertically) {
                    Ico("luogo", lato = 16.dp); Spacer(Modifier.width(8.dp))
                    Text(luogoScritto("", punto!!.first, punto!!.second), Modifier.weight(1f), style = MaterialTheme.typography.bodyMedium)
                    Tocco("chiudi", "Togli la posizione", lato = 16.dp) { punto = null; vm.trovata = null }
                }
                vm.cerca?.takeIf { it.isNotEmpty() }?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = t.rosso) }
                vm.posti.filter { nome.isBlank() || (it.nome.contains(nome.trim(), true) && it.nome != nome) }.take(6).forEach { p ->
                    Text(p.nome, Modifier.fillMaxWidth().clickable { nome = p.nome }.padding(vertical = 10.dp), color = t.link)
                }
            }
        })
}

@Composable
private fun Pezzetto(vm: Modello, a: AllegatoLocale) {
    val t = LocalTema.current
    Row(Modifier.clip(MaterialTheme.shapes.small).background(t.foglio).border(1.dp, t.riga, MaterialTheme.shapes.small), verticalAlignment = Alignment.CenterVertically) {
        if (a.foto) Figura(a.file, "Foto ${a.nome}", Modifier.size(64.dp), ContentScale.Crop) { vm.figura(a, 256) }
        else Row(Modifier.padding(start = 12.dp), verticalAlignment = Alignment.CenterVertically) {
            Ico(if (a.vocale) "vocale" else "allegato", lato = 20.dp); Spacer(Modifier.width(8.dp))
            Column(Modifier.widthIn(max = 150.dp)) {
                Text(if (a.vocale) "Vocale" else a.nome, maxLines = 1, overflow = TextOverflow.Ellipsis, style = MaterialTheme.typography.bodyMedium)
                Text(if (a.secondi > 0) durata(a.secondi) else peso(a.byte), style = MaterialTheme.typography.labelSmall, color = t.tenue)
            }
        }
        Tocco("chiudi", "Togli ${if (a.vocale) "il vocale" else a.nome}", lato = 16.dp) { vm.togli(a) }
    }
}

@Composable
fun Registrazione(r: Registratore, ferma: (tieni: Boolean) -> Unit) {
    val t = LocalTema.current
    var sec by remember(r) { mutableIntStateOf(0) }
    var vol by remember(r) { mutableFloatStateOf(0f) }
    LaunchedEffect(r) { while (true) { sec = r.secondi; vol = maxOf(r.volume(), vol * .6f); delay(90) } }
    Row(Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 10.dp), verticalAlignment = Alignment.CenterVertically) {
        Tocco("cestino", "Butta la registrazione") { ferma(false) }
        Box(Modifier.size(28.dp), Alignment.Center) { Box(Modifier.size((10 + 16 * vol).dp).background(t.rosso, CircleShape)) }
        Text("Registro  ${durata(sec)}", Modifier.weight(1f).padding(start = 8.dp), style = MaterialTheme.typography.titleMedium)
        Tasto("Fatto", icona = "ferma", pieno = true) { ferma(true) }
    }
}
