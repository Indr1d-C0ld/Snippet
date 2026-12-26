package io.github.indr1dc0ld.snippet

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.material3.*
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.semantics.*
import androidx.compose.ui.text.*
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.em
import androidx.compose.ui.unit.sp
import java.time.LocalDate

@Composable
fun Testata(titolo: String, sotto: String? = null, indietro: (() -> Unit)? = null, azioni: @Composable RowScope.() -> Unit = {}) {
    Row(Modifier.fillMaxWidth().statusBarsPadding().padding(start = if (indietro != null) 4.dp else 16.dp, end = 8.dp, top = 8.dp, bottom = 4.dp), verticalAlignment = Alignment.CenterVertically) {
        if (indietro != null) Tocco("prima", "Indietro", onClick = indietro)
        Column(Modifier.weight(1f).padding(vertical = 4.dp)) {
            if (titolo.isNotEmpty()) Text(titolo, Modifier.semantics { heading() }, style = MaterialTheme.typography.headlineLarge)
            if (!sotto.isNullOrEmpty()) Text(sotto, style = MaterialTheme.typography.bodyMedium, color = LocalTema.current.tenue)
        }
        azioni()
    }
}

/** Un'icona da toccare, con l'area giusta per un dito. */
@Composable
fun Tocco(icona: String, descr: String, modifier: Modifier = Modifier, attivo: Boolean = true, lato: Dp = 24.dp, onClick: () -> Unit) =
    IconButton(onClick, modifier, attivo) { Ico(icona, descr, lato, LocalTema.current.inchiostro.copy(alpha = if (attivo) 1f else .4f)) }

@Composable
fun Tasto(testo: String, modifier: Modifier = Modifier, icona: String? = null, pieno: Boolean = false, attivo: Boolean = true, onClick: () -> Unit) {
    val t = LocalTema.current
    val spazi = PaddingValues(horizontal = 16.dp, vertical = 10.dp)
    val dentro: @Composable RowScope.() -> Unit = {
        if (icona != null) { Ico(icona, lato = 20.dp, rosso = if (pieno) LocalContentColor.current else t.rosso); Spacer(Modifier.width(8.dp)) }
        Text(testo, maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
    if (pieno) Button(onClick, modifier, attivo, MaterialTheme.shapes.small, ButtonDefaults.buttonColors(t.rosso, t.suRosso), contentPadding = spazi, content = dentro)
    else OutlinedButton(onClick, modifier, attivo, MaterialTheme.shapes.small, ButtonDefaults.outlinedButtonColors(t.foglio, t.inchiostro), border = BorderStroke(1.dp, if (attivo) t.comando else t.riga), contentPadding = spazi, content = dentro)
}

@Composable
fun Campo(valore: String, cambia: (String) -> Unit, nome: String, modifier: Modifier = Modifier, aiuto: String? = null,
          tastiera: KeyboardOptions = KeyboardOptions.Default, azioni: KeyboardActions = KeyboardActions.Default, trasforma: VisualTransformation = VisualTransformation.None) {
    val t = LocalTema.current
    OutlinedTextField(valore, cambia, modifier.fillMaxWidth(), label = { Text(nome) }, singleLine = true, supportingText = aiuto?.let { { Text(it) } },
        keyboardOptions = tastiera, keyboardActions = azioni, visualTransformation = trasforma, shape = MaterialTheme.shapes.small,
        colors = OutlinedTextFieldDefaults.colors(focusedContainerColor = t.foglio, unfocusedContainerColor = t.foglio, unfocusedBorderColor = t.comando, focusedBorderColor = t.link, focusedLabelColor = t.link, cursorColor = t.rosso))
}

@Composable
fun Interruttore(titolo: String, sotto: String, acceso: Boolean, cambia: (Boolean) -> Unit) {
    val t = LocalTema.current
    Row(Modifier.fillMaxWidth().clickable(role = Role.Switch) { cambia(!acceso) }.semantics { stateDescription = if (acceso) "acceso" else "spento" }.padding(horizontal = 16.dp, vertical = 10.dp), verticalAlignment = Alignment.CenterVertically) {
        Column(Modifier.weight(1f).padding(end = 12.dp)) { Text(titolo); Text(sotto, style = MaterialTheme.typography.bodySmall, color = t.tenue) }
        Switch(acceso, null, colors = SwitchDefaults.colors(checkedTrackColor = t.rosso, checkedThumbColor = t.suRosso, uncheckedTrackColor = t.foglio, uncheckedThumbColor = t.comando, uncheckedBorderColor = t.comando))
    }
}

@Composable
fun Scelta(titolo: String, sotto: String?, scelta: Boolean, onClick: () -> Unit) {
    val t = LocalTema.current
    Row(Modifier.fillMaxWidth().clickable(role = Role.RadioButton, onClick = onClick).heightIn(min = 48.dp).semantics { selected = scelta }.padding(horizontal = 16.dp, vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) {
        RadioButton(scelta, null, colors = RadioButtonDefaults.colors(selectedColor = t.rosso, unselectedColor = t.comando))
        Column(Modifier.padding(start = 12.dp)) { Text(titolo); if (sotto != null) Text(sotto, style = MaterialTheme.typography.bodySmall, color = t.tenue) }
    }
}

@Composable
fun Titoletto(testo: String, icona: String? = null, modifier: Modifier = Modifier) =
    Row(modifier.padding(start = 16.dp, end = 16.dp, top = 24.dp, bottom = 6.dp), verticalAlignment = Alignment.CenterVertically) {
        if (icona != null) { Ico(icona, lato = 20.dp); Spacer(Modifier.width(8.dp)) }
        Text(testo, Modifier.semantics { heading() }, style = MaterialTheme.typography.headlineSmall)
    }

@Composable
fun Vuoto(titolo: String, testo: String, azione: String? = null, onClick: () -> Unit = {}) =
    Column(Modifier.fillMaxWidth().padding(horizontal = 32.dp, vertical = 48.dp), horizontalAlignment = Alignment.CenterHorizontally) {
        Text(titolo, style = MaterialTheme.typography.headlineSmall, textAlign = TextAlign.Center)
        Text(testo, Modifier.padding(top = 8.dp), color = LocalTema.current.tenue, textAlign = TextAlign.Center)
        if (azione != null) { Spacer(Modifier.height(16.dp)); Tasto(azione, onClick = onClick) }
    }

@Composable
fun Attesa() = Box(Modifier.fillMaxWidth().padding(48.dp), Alignment.Center) { CircularProgressIndicator(Modifier.size(28.dp).semantics { contentDescription = "Caricamento" }, LocalTema.current.rosso, 3.dp) }

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun Tirabile(carica: Boolean, aggiorna: () -> Unit, contenuto: @Composable BoxScope.() -> Unit) {
    // solo se lo si e' chiesto tirando: gli aggiornamenti in sordina non si annunciano
    var chiesto by remember { mutableStateOf(false) }
    LaunchedEffect(carica) { if (!carica) chiesto = false }
    PullToRefreshBox(chiesto && carica, { chiesto = true; aggiorna() }, Modifier.fillMaxSize(), content = contenuto)
}

/** La fascia che dice che si sta leggendo dal telefono, o che cosa non va. */
@Composable
fun Fascia(l: Lettura<*>, haDati: Boolean, riprova: () -> Unit) {
    val t = LocalTema.current
    val testo = when {
        l.copia != null && !l.carica -> "Senza rete: dalla copia sul telefono" + if (l.copia > 1) ", ${dataCorta(l.copia, Preferenze.fuso)} alle ${ora(l.copia, Preferenze.fuso)}" else ""
        l.errore != null && haDati -> l.errore
        else -> return
    }
    Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).background(t.riga.copy(alpha = .4f)).clickable(onClickLabel = "Riprova", onClick = riprova).semantics { liveRegion = LiveRegionMode.Polite }.padding(horizontal = 16.dp, vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) {
        Ico("senzarete", lato = 16.dp); Spacer(Modifier.width(10.dp)); Text(testo, style = MaterialTheme.typography.bodySmall)
    }
}

/* --------------------------------------------------------- testo di una voce */

@Composable
private fun riga(p: List<Pezzo>, apri: ((String) -> Unit)?): AnnotatedString {
    val t = LocalTema.current
    val uri = LocalUriHandler.current
    val link = TextLinkStyles(SpanStyle(color = t.link, textDecoration = TextDecoration.Underline))
    return buildAnnotatedString {
        for (x in p) {
            val s = SpanStyle(
                fontWeight = if (Segno.GRASSETTO in x.segni) FontWeight.Bold else null, fontStyle = if (Segno.CORSIVO in x.segni) FontStyle.Italic else null,
                fontFamily = if (Segno.CODICE in x.segni) FontFamily.Monospace else null, fontSize = if (Segno.CODICE in x.segni) .88.em else androidx.compose.ui.unit.TextUnit.Unspecified,
                color = if (Segno.TAG in x.segni) t.link else androidx.compose.ui.graphics.Color.Unspecified)
            when {
                x.via != null && apri != null -> withLink(LinkAnnotation.Url(x.via, link) { try { uri.openUri(x.via) } catch (_: Exception) { } }) { withStyle(s) { append(x.testo) } }
                x.voce != null && apri != null -> withLink(LinkAnnotation.Clickable("voce", link) { apri(x.voce) }) { withStyle(s) { append(x.testo) } }
                else -> withStyle(s) { append(x.testo) }
            }
        }
    }
}

/** Il corpo di una voce. Senza [apri] i link non si toccano: si tocca la voce intera. */
@Composable
fun Corpo(testo: String, modifier: Modifier = Modifier, apri: ((String) -> Unit)? = null) {
    val t = LocalTema.current
    val b = remember(testo) { blocchi(testo) }
    val dentro: @Composable () -> Unit = {
        Column(modifier, Arrangement.spacedBy(10.dp)) {
            for (x in b) when (x) {
                is Blocco.Paragrafo -> {
                    val righe = x.righe.map { riga(it, apri) }
                    Text(buildAnnotatedString { righe.forEachIndexed { i, r -> if (i > 0) append('\n'); append(r) } }, style = StileVoce)
                }
                is Blocco.Titolo -> Text(riga(x.testo, apri), Modifier.semantics { heading() }, style = MaterialTheme.typography.headlineSmall)
                is Blocco.Citazione -> Column(Modifier.drawBehind { drawRect(t.margine, Offset.Zero, Size(3.dp.toPx(), size.height)) }.padding(start = 14.dp)) {
                    x.righe.forEach { Text(riga(it, apri), style = StileVoce, color = t.tenue) }
                }
                is Blocco.Elenco -> Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    x.punti.forEachIndexed { i, p ->
                        // le caselle fanno gia' da punto
                        val casella = !x.numerato && p.firstOrNull()?.testo?.let { it.startsWith("☐") || it.startsWith("☑") } == true
                        Row {
                            if (!casella) Text(if (x.numerato) "${i + 1}." else "•", Modifier.widthIn(min = 22.dp), style = StileVoce, color = t.tenue)
                            Text(riga(p, apri), style = StileVoce)
                        }
                    }
                }
            }
        }
    }
    if (apri != null) SelectionContainer { dentro() } else dentro()
}

/** Si tocca e si apre; accanto all'elenco, quella aperta resta segnata. */
@Composable
fun Modifier.voceScelta(vm: Modello, v: Voce): Modifier {
    val aperta = vm.scelta == v.slug
    return (if (aperta) background(LocalTema.current.riga.copy(alpha = .45f)) else this).clickable(onClickLabel = "Apri la voce") { vm.scegli(v.slug) }.semantics { selected = aperta }
}

/** Largo quanto serve all'ora, che cresce con i caratteri del telefono. */
private val margineOra: Dp @Composable get() = with(LocalDensity.current) { 13.sp.toDp() } * 3.85f + 8.dp

/** Una voce in un elenco: nel margine l'ora, come sul quaderno. */
@Composable
fun VoceInElenco(vm: Modello, v: Voce, conGiorno: Boolean = false, max: Int = 600) {
    val t = LocalTema.current
    Row(Modifier.fillMaxWidth().voceScelta(vm, v).height(IntrinsicSize.Min)) {
        Column(Modifier.width(margineOra).padding(top = 17.dp, end = 8.dp), horizontalAlignment = Alignment.End) {
            Text(ora(v.creata, Preferenze.fuso), softWrap = false, style = MaterialTheme.typography.labelMedium, color = t.tenue)
            if (v.fissata) { Spacer(Modifier.height(6.dp)); Ico("spillo", "Fissata", 16.dp) }
        }
        Box(Modifier.width(1.dp).fillMaxHeight().background(t.margine))
        Column(Modifier.weight(1f).padding(start = 14.dp, end = 16.dp, top = 12.dp, bottom = 14.dp)) {
            if (conGiorno) Text(giorno(v.giorno, LocalDate.now(Preferenze.fuso)), style = MaterialTheme.typography.labelMedium, color = t.tenue)
            if (v.titolo.isNotEmpty()) Text(v.titolo, Modifier.padding(bottom = 4.dp), style = MaterialTheme.typography.titleLarge)
            val (e, _) = remember(v.testo) { estratto(v.testo, max) }
            Corpo(e)
            val foto = v.allegati.filter { it.foto }
            if (foto.isNotEmpty()) FotoInFila(vm, foto, Modifier.padding(top = 10.dp))
            Sotto(v)
        }
    }
}

/** Umore, luogo, allegati e tag, sotto la voce. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun Sotto(v: Voce, tutto: Boolean = false, apri: ((String) -> Unit)? = null) {
    val t = LocalTema.current
    val audio = v.allegati.count { it.audio }; val altri = v.allegati.count { !it.audio && !it.foto }
    val dati = buildList {
        if (v.umore in 1..5) add(null to MOODI[v.umore - 1])
        if (v.luogo.isNotEmpty()) add("luogo" to v.luogo)
        if (!tutto && audio > 0) add("vocale" to if (audio == 1) "1 audio" else "$audio audio")
        if (!tutto && altri > 0) add("allegato" to "$altri file")
    }
    val tag = v.tag.filter { tutto || !it.second }.ifEmpty { v.tag.take(4) }
    if (dati.isEmpty() && tag.isEmpty()) return
    FlowRow(Modifier.padding(top = 10.dp), Arrangement.spacedBy(12.dp), Arrangement.spacedBy(4.dp)) {
        dati.forEach { (i, s) -> Row(Modifier.align(Alignment.CenterVertically), verticalAlignment = Alignment.CenterVertically) {
            if (i != null) { Ico(i, lato = 16.dp, colore = t.tenue); Spacer(Modifier.width(5.dp)) }
            Text(s, style = MaterialTheme.typography.labelMedium, color = t.tenue)
        } }
        tag.forEach { (n, auto) -> Text("#$n", if (apri != null) Modifier.align(Alignment.CenterVertically).clickable(onClickLabel = "Voci con questo tag") { apri(n) }.heightIn(min = 48.dp).wrapContentHeight() else Modifier, style = MaterialTheme.typography.labelMedium, color = if (auto) t.tenue else t.link) }
    }
}
val MOODI = listOf("pessimo", "giù", "così così", "bene", "ottimo")

@Composable
fun Foglio(modifier: Modifier = Modifier, contenuto: @Composable ColumnScope.() -> Unit) {
    val t = LocalTema.current
    Column(modifier.fillMaxWidth().clip(MaterialTheme.shapes.small).background(t.foglio).border(1.dp, t.riga, MaterialTheme.shapes.small).padding(14.dp), content = contenuto)
}
