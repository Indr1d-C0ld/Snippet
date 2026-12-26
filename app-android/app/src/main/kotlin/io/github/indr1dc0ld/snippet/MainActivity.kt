package io.github.indr1dc0ld.snippet

import android.Manifest
import android.app.KeyguardManager
import android.content.ActivityNotFoundException
import android.content.ContentResolver
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.view.WindowManager
import androidx.activity.compose.BackHandler
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.activity.viewModels
import androidx.biometric.BiometricManager
import androidx.biometric.BiometricPrompt
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.core.content.ContextCompat
import androidx.core.content.FileProvider
import androidx.core.content.IntentCompat
import androidx.core.view.WindowCompat
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch
import java.io.File

class MainActivity : FragmentActivity() {
    private val vm: Modello by viewModels()
    private var chiedendo = false

    // Registrati qui e non nelle schermate: il blocco le toglie di mezzo mentre si e' nella fotocamera.
    private val foto = registerForActivityResult(ActivityResultContracts.PickMultipleVisualMedia(20)) { vm.aggiungi(it, true) }
    private val file = registerForActivityResult(ActivityResultContracts.OpenMultipleDocuments()) { vm.aggiungi(it, false) }
    private var scatto: String? = null
    private val scatta = registerForActivityResult(ActivityResultContracts.TakePicture()) { bene ->
        val f = scatto?.let(::File) ?: return@registerForActivityResult
        scatto = null
        if (bene) vm.aggiungi(listOf(uri(f)), true) { f.delete() } else f.delete()
    }
    private val microfono = registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
        if (haMicrofono(this)) vm.avviaVocale() else vm.avvisa("Per registrare serve il permesso del microfono: si dà dalle impostazioni di Android.")
    }

    private val luogo = registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
        when {
            it[Manifest.permission.ACCESS_FINE_LOCATION] == true -> vm.trova()
            it[Manifest.permission.ACCESS_COARSE_LOCATION] == true -> vm.cerca = "Serve la posizione precisa: quella approssimativa sbaglia di chilometri. Oppure scrivi il nome."
            else -> vm.cerca = "Senza permesso non posso cercare la posizione: scrivi il nome del luogo."
        }
    }
    private val avvisi = registerForActivityResult(ActivityResultContracts.RequestPermission()) { avvisiPermessi() }
    private fun avvisiPermessi() {
        if (androidx.core.app.NotificationManagerCompat.from(this).areNotificationsEnabled()) vm.conAvvisi?.invoke()
        else vm.avvisa("Le notifiche di Snippet sono spente: si accendono dalle impostazioni di Android.")
        vm.conAvvisi = null
    }

    /** Arrivato da fuori: si guarda a schermata pronta, quando si sa gia' se l'app e' chiusa a chiave. */
    private var daFuori: Intent? = null
    override fun onNewIntent(intent: Intent) { super.onNewIntent(intent); setIntent(intent); daFuori = intent }

    private fun arrivo(i: Intent) {
        Apertura.entries.find { it.azione == i.action }?.let { vm.arrivo(it, i.getStringExtra(Apertura.DOMANDA)?.take(200)); return }
        if (i.action != Intent.ACTION_SEND && i.action != Intent.ACTION_SEND_MULTIPLE) return
        val uri = if (i.action == Intent.ACTION_SEND) listOfNotNull(IntentCompat.getParcelableExtra(i, Intent.EXTRA_STREAM, Uri::class.java))
                  else IntentCompat.getParcelableArrayListExtra(i, Intent.EXTRA_STREAM, Uri::class.java).orEmpty()
        // solo file offerti da un'altra app: un percorso «file:» o un nostro indirizzo farebbero leggere i file di Snippet
        val buoni = uri.filter { it.scheme == ContentResolver.SCHEME_CONTENT && it.authority?.substringAfterLast('@')?.startsWith(packageName) == false }
        val testo = i.getCharSequenceExtra(Intent.EXTRA_TEXT)?.toString()?.take(200_000) ?: ""
        if (testo.isBlank() && buoni.isEmpty()) { vm.avvisa("Non c'era niente che si potesse aggiungere al diario."); return }
        vm.ricevi(testo, i.getStringExtra(Intent.EXTRA_SUBJECT) ?: "", buoni)
    }

    private fun uri(f: File): Uri = FileProvider.getUriForFile(this, "$packageName.file", f)

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        scatto = savedInstanceState?.getString("scatto")
        // un'attivita' ricreata, o riaperta dalle recenti, si riporta dietro l'intento gia' usato
        if (savedInstanceState == null && intent.flags and Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY == 0) daFuori = intent
        enableEdgeToEdge()
        // fra le app recenti si vede un foglio vuoto
        if (Build.VERSION.SDK_INT >= 33) setRecentsScreenshotEnabled(false) else window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
        lifecycleScope.launch { for (r in vm.richieste) esegui(r) }
        setContent {
            val t = temaAttivo()
            LaunchedEffect(t) { WindowCompat.getInsetsController(window, window.decorView).apply { isAppearanceLightStatusBars = !t.scuro; isAppearanceLightNavigationBars = !t.scuro } }
            SnippetTema(t) {
                Surface(Modifier.fillMaxSize(), color = t.carta) {
                    when {
                        vm.bloccata -> SchermataBlocco(vm)
                        !vm.collegato -> SchermataAccesso(vm)
                        !vm.avviato -> SchermataInizio(vm)
                        else -> Impalcatura(vm)
                    }
                }
            }
        }
    }

    override fun onSaveInstanceState(outState: Bundle) { super.onSaveInstanceState(outState); outState.putString("scatto", scatto) }
    override fun onStart() { super.onStart(); SnippetApp.visibile = true; Avvisi.visti(this); vm.mostrata() }
    override fun onResume() { super.onResume(); daFuori?.let { daFuori = null; arrivo(it) }; if (vm.bloccata) sblocca() }
    override fun onStop() { SnippetApp.visibile = false; vm.fissa(); if (!isChangingConfigurations) vm.nascosta(); super.onStop() }

    private fun esegui(r: Modello.Richiesta) {
        try {
            when (r) {
                Modello.Richiesta.FOTO -> foto.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly))
                Modello.Richiesta.FILE -> file.launch(arrayOf("*/*"))
                Modello.Richiesta.SCATTO -> {
                    val f = File(File(cacheDir, "scatti").apply { mkdirs() }, "foto-${System.currentTimeMillis()}.jpg")
                    scatto = f.path; scatta.launch(uri(f))
                }
                Modello.Richiesta.MICROFONO -> permessiVocale(this).let { if (it.isEmpty()) vm.avviaVocale() else microfono.launch(it) }
                Modello.Richiesta.POSIZIONE ->
                    if (ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED) vm.trova()
                    else luogo.launch(arrayOf(Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION))
                Modello.Richiesta.AVVISI -> if (Avvisi.permessi(this)) avvisiPermessi() else avvisi.launch(Manifest.permission.POST_NOTIFICATIONS)
                Modello.Richiesta.SBLOCCA -> sblocca()
                Modello.Richiesta.ATTIVA_BLOCCO ->
                    if (!sicuro()) vm.avvisa("Prima imposta un PIN, una sequenza o un'impronta nelle impostazioni di Android.")
                    else chiedi("Attiva il blocco") { Preferenze.blocco(true) }
            }
        } catch (_: ActivityNotFoundException) { vm.avvisa("Su questo telefono non c'è un'app per farlo.") }
    }

    private fun sicuro() = getSystemService(KeyguardManager::class.java).isDeviceSecure

    private fun sblocca() { if (sicuro()) chiedi("Apri il diario") { vm.sbloccata() } }

    private fun chiedi(titolo: String, bene: () -> Unit) {
        if (chiedendo) return
        chiedendo = true
        BiometricPrompt(this, ContextCompat.getMainExecutor(this), object : BiometricPrompt.AuthenticationCallback() {
            override fun onAuthenticationSucceeded(result: BiometricPrompt.AuthenticationResult) { chiedendo = false; bene() }
            override fun onAuthenticationError(errorCode: Int, errString: CharSequence) { chiedendo = false }
        }).authenticate(BiometricPrompt.PromptInfo.Builder().setTitle(titolo)
            .setAllowedAuthenticators(BiometricManager.Authenticators.BIOMETRIC_WEAK or BiometricManager.Authenticators.DEVICE_CREDENTIAL).build())
    }
}

/** Schede, avvisi e contenuto. Oltre gli 840 dp le schede vanno di lato, e la voce si apre accanto all'elenco. */
@Composable
private fun Impalcatura(vm: Modello) {
    val t = LocalTema.current
    val avvisi = remember { SnackbarHostState() }
    LaunchedEffect(Unit) { for (a in vm.avvisi) { avvisi.currentSnackbarData?.dismiss(); launch { avvisi.showSnackbar(a, duration = SnackbarDuration.Long) } } }
    BackHandler(vm.pila.isNotEmpty() || vm.scheda != Scheda.OGGI) { vm.indietro() }
    val stati = rememberSaveableStateHolder()
    BoxWithConstraints(Modifier.fillMaxSize().background(t.carta)) {
        val largo = maxWidth >= 840.dp
        // con i caratteri molto grandi, su un telefono in orizzontale, due colonne sarebbero troppo strette
        val dueColonne = largo && maxWidth / maxOf(1f, androidx.compose.ui.platform.LocalDensity.current.fontScale) >= 600.dp
        val sinistra = (maxWidth * .38f).coerceIn(330.dp, 460.dp)
        val cima = vm.pila.lastOrNull()
        val elenco = vm.elenco
        val dettaglio = cima?.takeIf { it.dettaglio }
        val foto = cima as? Schermata.Foto
        // una foto prende tutto lo schermo: sotto non resta niente, ma lo scorrimento si ritrova
        if (foto != null) stati.SaveableStateProvider("foto") { SchermataFoto(vm, foto.allegato) }
        else Row(Modifier.fillMaxSize().windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Horizontal))) {
            if (largo) NavigationRail(containerColor = t.carta) {
                // un telefono in orizzontale e' basso: con i caratteri grandi le schede scorrono
                Column(Modifier.verticalScroll(rememberScrollState()).padding(vertical = 12.dp), Arrangement.spacedBy(4.dp)) { Scheda.entries.forEach { s -> NavigationRailItem(vm.scheda == s && elenco == null, { vm.vai(s) }, { Ico(s.icona) }, label = { Text(s.nome) },
                    colors = NavigationRailItemDefaults.colors(selectedTextColor = t.rosso, selectedIconColor = t.inchiostro, indicatorColor = t.riga.copy(alpha = .55f), unselectedIconColor = t.inchiostro, unselectedTextColor = t.inchiostro)) } }
            }
            Column(Modifier.weight(1f)) {
                Box(Modifier.weight(1f).fillMaxWidth(), Alignment.TopCenter) {
                    val aFianco = dueColonne && (dettaglio != null || elenco is Schermata.Elenco || elenco is Schermata.Cerca || (elenco == null && (vm.scheda == Scheda.OGGI || vm.scheda == Scheda.DIARIO)))
                    @Composable fun pagina(s: Schermata?) = stati.SaveableStateProvider(s?.chiave ?: "scheda-${vm.scheda}") { Box(if (largo && s == null) Modifier.navigationBarsPadding() else Modifier) { Pagina(vm, s) } }
                    if (aFianco) Row(Modifier.fillMaxSize()) {
                        Box(Modifier.width(sinistra).fillMaxHeight()) { pagina(elenco) }
                        VerticalDivider(color = t.riga)
                        Box(Modifier.weight(1f).fillMaxHeight(), Alignment.TopCenter) {
                            if (dettaglio != null) Box(Modifier.widthIn(max = 780.dp).fillMaxSize()) { pagina(dettaglio) }
                            else Box(Modifier.fillMaxSize(), Alignment.Center) { Vuoto("Scegli una voce", "Si apre qui, accanto all'elenco.") }
                        }
                    } else Box(Modifier.widthIn(max = 780.dp).fillMaxSize()) { pagina(cima) }
                    SnackbarHost(avvisi, Modifier.align(Alignment.BottomCenter).widthIn(max = 600.dp).then(if (cima != null || largo) Modifier.navigationBarsPadding() else Modifier).imePadding())
                }
                if (cima == null && !largo && !WindowInsets.isImeVisibile()) {
                    HorizontalDivider(color = t.riga)
                    NavigationBar(containerColor = t.carta, tonalElevation = 0.dp) {
                        Scheda.entries.forEach { s -> NavigationBarItem(vm.scheda == s, { vm.vai(s) }, { Ico(s.icona) }, label = { Text(s.nome) },
                            colors = NavigationBarItemDefaults.colors(selectedTextColor = t.rosso, selectedIconColor = t.inchiostro, indicatorColor = t.riga.copy(alpha = .55f), unselectedIconColor = t.inchiostro, unselectedTextColor = t.inchiostro)) }
                    }
                }
            }
        }
    }
}

@Composable
private fun Pagina(vm: Modello, s: Schermata?) = when (s) {
    is Schermata.Leggi -> SchermataVoce(vm)
    is Schermata.Foto -> SchermataFoto(vm, s.allegato)
    is Schermata.Cerca -> SchermataCerca(vm, s)
    is Schermata.Calendario -> SchermataCalendario(vm)
    is Schermata.Etichette -> SchermataTag(vm)
    is Schermata.Persone -> SchermataPersone(vm)
    is Schermata.Temi -> SchermataTemi(vm)
    is Schermata.Statistiche -> SchermataStatistiche(vm)
    is Schermata.Cestino -> SchermataCestino(vm)
    is Schermata.Elenco -> SchermataElenco(vm, s)
    is Schermata.Modifica -> SchermataModifica(vm, s)
    is Schermata.Cronologia -> SchermataCronologia(vm, s)
    null -> when (vm.scheda) {
        Scheda.OGGI -> SchermataOggi(vm)
        Scheda.DIARIO -> SchermataDiario(vm)
        Scheda.SCRIVI -> SchermataScrivi(vm)
        Scheda.ALTRO -> SchermataAltro(vm)
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun WindowInsets.Companion.isImeVisibile() = WindowInsets.isImeVisible
