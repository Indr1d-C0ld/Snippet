package io.github.indr1dc0ld.snippet

import android.content.ActivityNotFoundException
import android.content.Intent
import android.media.MediaPlayer
import android.view.SurfaceHolder
import android.view.SurfaceView
import androidx.compose.foundation.*
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.gestures.detectTransformGestures
import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.core.content.FileProvider
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/** Un'immagine che arriva quando arriva; se non si legge, lo dice. */
@Composable
fun Figura(chiave: Any, descr: String, modifier: Modifier, scala: ContentScale, leggi: suspend () -> ImageBitmap) {
    val t = LocalTema.current
    var giro by remember { mutableIntStateOf(0) }
    val f by produceState<Result<ImageBitmap>?>(null, chiave, giro) { value = try { Result.success(leggi()) } catch (e: CancellationException) { throw e } catch (e: Throwable) { Result.failure(e) } }
    val b = f?.getOrNull()
    if (b != null) Image(b, descr, modifier, contentScale = scala)
    else Box(modifier.background(t.foglio).border(1.dp, t.riga).then(if (f != null) Modifier.clickable(onClickLabel = "Riprova") { giro++ } else Modifier).semantics { contentDescription = descr }, Alignment.Center) {
        if (f != null) Text((f?.exceptionOrNull() as? ApiErrore)?.message ?: "Foto non leggibile", Modifier.padding(8.dp), style = MaterialTheme.typography.labelSmall, color = t.tenue)
    }
}

@Composable
fun FotoInFila(vm: Modello, foto: List<Allegato>, modifier: Modifier = Modifier, alta: Dp = 150.dp) {
    if (foto.size == 1) {
        Figura(foto[0].id, "Foto", modifier.fillMaxWidth().height(alta * 1.4f).clip(MaterialTheme.shapes.small).clickable { vm.apri(Schermata.Foto(foto[0])) }, ContentScale.Crop) { vm.figura(foto[0], 1080) }
        return
    }
    Row(modifier.fillMaxWidth().horizontalScroll(rememberScrollState()), Arrangement.spacedBy(8.dp)) {
        foto.forEachIndexed { i, f -> Figura(f.id, "Foto ${i + 1} di ${foto.size}", Modifier.size(alta).clip(MaterialTheme.shapes.small).clickable { vm.apri(Schermata.Foto(f)) }, ContentScale.Crop) { vm.figura(f, 640) } }
    }
}

/** Una foto a tutto schermo, da ingrandire con due dita o con un doppio tocco. */
@Composable
fun SchermataFoto(vm: Modello, a: Allegato) {
    var scala by remember { mutableFloatStateOf(1f) }
    var spost by remember { mutableStateOf(Offset.Zero) }
    Box(Modifier.fillMaxSize().background(Color.Black).clipToBounds()) {
        Figura(a.id, "Foto ${a.nome}", Modifier.fillMaxSize()
            .pointerInput(Unit) { detectTapGestures(onDoubleTap = { if (scala > 1f) { scala = 1f; spost = Offset.Zero } else scala = 2.5f }) }
            .pointerInput(Unit) { detectTransformGestures { _, p, z, _ ->
                scala = (scala * z).coerceIn(1f, 6f)
                val m = Offset(size.width * (scala - 1) / 2, size.height * (scala - 1) / 2)
                spost = Offset((spost.x + p.x).coerceIn(-m.x, m.x), (spost.y + p.y).coerceIn(-m.y, m.y))
            } }
            .graphicsLayer { scaleX = scala; scaleY = scala; translationX = spost.x; translationY = spost.y }, ContentScale.Fit) { vm.figura(a, 2560) }
        Box(Modifier.statusBarsPadding().padding(8.dp).background(Color.Black.copy(alpha = .5f), MaterialTheme.shapes.small)) { IconButton({ vm.indietro() }) { Ico("chiudi", "Chiudi la foto", colore = Color.White) } }
    }
}

/** Audio e video: si scarica al primo tocco, si ascolta dal file cifrato. */
@Composable
fun Riproduttore(vm: Modello, a: Allegato) {
    val t = LocalTema.current
    val ctx = LocalContext.current
    val giro = rememberCoroutineScope()
    var p by remember(a.id) { mutableStateOf<MediaPlayer?>(null) }
    var suona by remember(a.id) { mutableStateOf(false) }
    var carica by remember(a.id) { mutableStateOf(false) }
    var pos by remember(a.id) { mutableIntStateOf(0) }
    var tot by remember(a.id) { mutableIntStateOf(0) }
    var errore by remember(a.id) { mutableStateOf<String?>(null) }
    var forma by remember(a.id) { mutableFloatStateOf(16f / 9) }
    var tela by remember { mutableStateOf<SurfaceHolder?>(null) }
    DisposableEffect(a.id) { onDispose { p?.release(); p = null } }
    LaunchedEffect(tela, p) { p?.let { try { it.setDisplay(tela) } catch (_: IllegalStateException) { } } }
    LaunchedEffect(suona) { while (suona) { p?.let { try { pos = it.currentPosition } catch (_: IllegalStateException) { } }; delay(200) } }
    androidx.lifecycle.compose.LifecycleStartEffect(a.id) { onStopOrDispose { if (suona) { try { p?.pause() } catch (_: IllegalStateException) { }; suona = false } } }

    fun tocca() {
        val q = p
        if (q != null) { if (suona) q.pause() else q.start(); suona = !suona; return }
        if (carica) return
        carica = true; errore = null
        giro.launch {
            try {
                val f = vm.api.allegato(a)
                val n = lettore(Chiave.cifra(ctx), f)
                n.setOnPreparedListener { tot = it.duration.coerceAtLeast(0); if (it.videoHeight > 0) forma = it.videoWidth.toFloat() / it.videoHeight; p = it; carica = false; it.start(); suona = true }
                n.setOnCompletionListener { suona = false; pos = 0; it.seekTo(0) }
                n.setOnErrorListener { x, _, _ -> x.release(); p = null; suona = false; carica = false; errore = "Questo formato non si riproduce qui"; true }
                n.prepareAsync()
            } catch (e: CancellationException) { throw e } catch (e: Exception) { carica = false; errore = (e as? ApiErrore)?.message ?: "Non si riproduce" }
        }
    }

    Foglio {
        if (a.video && p != null) AndroidView({ c -> SurfaceView(c).apply { holder.addCallback(object : SurfaceHolder.Callback {
            override fun surfaceCreated(h: SurfaceHolder) { tela = h }
            override fun surfaceChanged(h: SurfaceHolder, f: Int, w: Int, a: Int) {}
            override fun surfaceDestroyed(h: SurfaceHolder) { tela = null }
        }) } }, Modifier.fillMaxWidth().padding(bottom = 8.dp).aspectRatio(forma.coerceIn(.6f, 2.4f)))
        Row(verticalAlignment = Alignment.CenterVertically) {
            if (carica) Box(Modifier.size(48.dp), Alignment.Center) { CircularProgressIndicator(Modifier.size(22.dp), t.rosso, 2.dp) }
            else Tocco(if (suona) "pausa" else "ascolta", if (suona) "Pausa" else if (a.video) "Guarda il video" else "Ascolta") { tocca() }
            if (p != null && tot > 0) {
                Slider(pos.toFloat().coerceAtMost(tot.toFloat()), { pos = it.toInt(); p?.seekTo(pos) }, Modifier.weight(1f).height(32.dp).semantics { contentDescription = "Posizione" }, valueRange = 0f..tot.toFloat(),
                    colors = SliderDefaults.colors(t.rosso, t.rosso, inactiveTrackColor = t.riga))
                Text("${durata(pos / 1000)} / ${durata(tot / 1000)}", Modifier.padding(start = 10.dp), style = MaterialTheme.typography.labelMedium, color = t.tenue)
            } else Text(errore ?: (if (a.tipo == "voice") "Vocale" else a.nome) + " · " + peso(a.byte), Modifier.weight(1f), style = MaterialTheme.typography.bodyMedium, color = if (errore != null) t.rosso else t.tenue)
        }
    }
}

/** Un documento: si apre con un'altra app. */
@Composable
fun Documento(vm: Modello, a: Allegato) {
    val ctx = LocalContext.current
    val giro = rememberCoroutineScope()
    var carica by remember { mutableStateOf(false) }
    Tasto(if (carica) "Un momento…" else "${a.nome} · ${peso(a.byte)}", Modifier.fillMaxWidth(), "allegato", attivo = !carica) {
        carica = true
        giro.launch {
            try {
                val u = FileProvider.getUriForFile(ctx, "${ctx.packageName}.file", vm.perAltri(a))
                ctx.startActivity(Intent.createChooser(Intent(Intent.ACTION_VIEW).setDataAndType(u, a.mime).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION), a.nome))
            } catch (_: ActivityNotFoundException) { vm.avvisa("Nessuna app sa aprire questo file.") } catch (e: ApiErrore) { vm.avvisa(e.message ?: "") } finally { carica = false }
        }
    }
}
