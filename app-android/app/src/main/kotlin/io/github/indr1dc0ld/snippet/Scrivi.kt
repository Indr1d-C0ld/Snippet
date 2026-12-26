package io.github.indr1dc0ld.snippet

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.delay

@Composable
fun SchermataScrivi(vm: Modello) {
    val t = LocalTema.current
    val b = vm.bozza
    var scarta by remember { mutableStateOf(false) }
    // il cursore e' della schermata, il testo del modello: cosi' una battuta non aspetta il disco
    val pronto = !b.vuota && vm.aggiungendo == 0 && vm.registra == null
    Column(Modifier.fillMaxSize().imePadding()) {
        Testata("Scrivi", azioni = {
            if (!b.vuota || b.titolo.isNotBlank()) Tocco("cestino", "Scarta la bozza") { scarta = true }
            Tasto("Salva", icona = "invia", pieno = true, attivo = pronto) { vm.salva() }
        })
        Column(Modifier.weight(1f).fillMaxWidth().verticalScroll(rememberScrollState())) {
            Pagina(b.titolo, { vm.scrivi(titolo = it.replace("\n", " ").take(200)) }, "Titolo, se vuoi", MaterialTheme.typography.titleLarge, true)
            Pagina(b.testo, { vm.scrivi(testo = it) }, "Che cosa ti passa per la testa?", StileVoce, false)
        }
        if (b.allegati.isNotEmpty() || vm.aggiungendo > 0) Row(Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).padding(horizontal = 16.dp, vertical = 8.dp), Arrangement.spacedBy(8.dp), Alignment.CenterVertically) {
            b.allegati.forEach { a -> key(a.file) { Pezzetto(vm, a) } }
            if (vm.aggiungendo > 0) CircularProgressIndicator(Modifier.size(24.dp).semantics { contentDescription = "Aggiungo" }, t.rosso, 2.dp)
        }
        HorizontalDivider(color = t.riga)
        val r = vm.registra
        if (r != null) Registrazione(vm, r)
        else Row(Modifier.fillMaxWidth().padding(horizontal = 4.dp), Arrangement.SpaceEvenly) {
            Strumento("vocale", "Vocale") { vm.richieste.trySend(Modello.Richiesta.MICROFONO) }
            Strumento("scatta", "Scatta") { vm.richieste.trySend(Modello.Richiesta.SCATTO) }
            Strumento("immagine", "Foto") { vm.richieste.trySend(Modello.Richiesta.FOTO) }
            Strumento("allegato", "File") { vm.richieste.trySend(Modello.Richiesta.FILE) }
        }
    }
    if (scarta) Conferma("Scartare la bozza?", "Testo e allegati spariscono dal telefono e non si recuperano.", "Scarta", { scarta = false }) { vm.scarta() }
}

@Composable
private fun Pagina(valore: String, cambia: (String) -> Unit, invito: String, stile: TextStyle, uno: Boolean) {
    val t = LocalTema.current
    BasicTextField(valore, cambia, Modifier.fillMaxWidth().padding(horizontal = 20.dp, vertical = 8.dp).then(if (uno) Modifier else Modifier.heightIn(min = 220.dp)).semantics { contentDescription = if (uno) "Titolo" else "Testo della voce" },
        textStyle = stile.copy(color = t.inchiostro), singleLine = uno, cursorBrush = SolidColor(t.rosso),
        keyboardOptions = KeyboardOptions(KeyboardCapitalization.Sentences, imeAction = if (uno) ImeAction.Next else ImeAction.Default),
        decorationBox = { dentro -> Box { if (valore.isEmpty()) Text(invito, style = stile, color = t.tenue); dentro() } })
}

@Composable
private fun Strumento(icona: String, nome: String, onClick: () -> Unit) = TextButton(onClick, contentPadding = PaddingValues(horizontal = 14.dp, vertical = 8.dp)) {
    Column(horizontalAlignment = Alignment.CenterHorizontally) { Ico(icona, colore = LocalTema.current.inchiostro); Text(nome, Modifier.padding(top = 3.dp), style = MaterialTheme.typography.labelMedium, color = LocalTema.current.inchiostro) }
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
private fun Registrazione(vm: Modello, r: Registratore) {
    val t = LocalTema.current
    var sec by remember(r) { mutableIntStateOf(0) }
    var vol by remember(r) { mutableFloatStateOf(0f) }
    LaunchedEffect(r) { while (true) { sec = r.secondi; vol = maxOf(r.volume(), vol * .6f); delay(90) } }
    Row(Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 10.dp), verticalAlignment = Alignment.CenterVertically) {
        Tocco("cestino", "Butta la registrazione") { vm.fermaVocale(false) }
        Box(Modifier.size(28.dp), Alignment.Center) { Box(Modifier.size((10 + 16 * vol).dp).background(t.rosso, CircleShape)) }
        Text("Registro  ${durata(sec)}", Modifier.weight(1f).padding(start = 8.dp), style = MaterialTheme.typography.titleMedium)
        Tasto("Fatto", icona = "ferma", pieno = true) { vm.fermaVocale() }
    }
}
