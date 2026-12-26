package io.github.indr1dc0ld.snippet

import android.Manifest
import android.app.KeyguardManager
import android.content.ActivityNotFoundException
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
    private val microfono = registerForActivityResult(ActivityResultContracts.RequestPermission()) {
        if (it) vm.avviaVocale() else vm.avvisa("Per registrare serve il permesso del microfono: si dà dalle impostazioni di Android.")
    }

    private fun uri(f: File): Uri = FileProvider.getUriForFile(this, "$packageName.file", f)

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        scatto = savedInstanceState?.getString("scatto")
        enableEdgeToEdge()
        // fra le app recenti si vede un foglio vuoto
        if (Build.VERSION.SDK_INT >= 33) setRecentsScreenshotEnabled(false) else window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
        lifecycleScope.launch { for (r in vm.richieste) esegui(r) }
        setContent {
            val t = temaAttivo()
            LaunchedEffect(t) { WindowCompat.getInsetsController(window, window.decorView).apply { isAppearanceLightStatusBars = !t.scuro; isAppearanceLightNavigationBars = !t.scuro } }
            val sveglio = vm.registra != null
            LaunchedEffect(sveglio) { if (sveglio) window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON) else window.clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON) }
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
    override fun onStart() { super.onStart(); vm.mostrata() }
    override fun onResume() { super.onResume(); if (vm.bloccata) sblocca() }
    override fun onStop() { vm.fissa(); if (!isChangingConfigurations) vm.nascosta(); super.onStop() }

    private fun esegui(r: Modello.Richiesta) {
        try {
            when (r) {
                Modello.Richiesta.FOTO -> foto.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly))
                Modello.Richiesta.FILE -> file.launch(arrayOf("*/*"))
                Modello.Richiesta.SCATTO -> {
                    val f = File(File(cacheDir, "scatti").apply { mkdirs() }, "foto-${System.currentTimeMillis()}.jpg")
                    scatto = f.path; scatta.launch(uri(f))
                }
                Modello.Richiesta.MICROFONO ->
                    if (ContextCompat.checkSelfPermission(this, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED) vm.avviaVocale()
                    else microfono.launch(Manifest.permission.RECORD_AUDIO)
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

/** Schede, avvisi e contenuto. Oltre gli 840 dp le schede vanno di lato, come sul sito. */
@Composable
private fun Impalcatura(vm: Modello) {
    val t = LocalTema.current
    val avvisi = remember { SnackbarHostState() }
    LaunchedEffect(Unit) { for (a in vm.avvisi) { avvisi.currentSnackbarData?.dismiss(); launch { avvisi.showSnackbar(a, duration = SnackbarDuration.Long) } } }
    BackHandler(vm.pila.isNotEmpty() || vm.scheda != Scheda.OGGI) { vm.indietro() }
    val stati = rememberSaveableStateHolder()
    BoxWithConstraints(Modifier.fillMaxSize().background(t.carta)) {
        val largo = maxWidth >= 840.dp
        val cima = vm.pila.lastOrNull()
        Row(Modifier.fillMaxSize()) {
            if (largo) NavigationRail(containerColor = t.carta) {
                Spacer(Modifier.height(24.dp))
                Scheda.entries.forEach { s -> NavigationRailItem(vm.scheda == s && cima == null, { vm.vai(s) }, { Ico(s.icona) }, label = { Text(s.nome) },
                    colors = NavigationRailItemDefaults.colors(selectedTextColor = t.rosso, selectedIconColor = t.inchiostro, indicatorColor = t.carta, unselectedIconColor = t.inchiostro, unselectedTextColor = t.inchiostro)) }
            }
            Column(Modifier.weight(1f)) {
                Box(Modifier.weight(1f).fillMaxWidth(), Alignment.TopCenter) {
                    val chiave = cima?.toString()?.takeIf { cima is Schermata.Leggi } ?: if (cima != null) "foto" else "scheda-${vm.scheda}"
                    Box(Modifier.widthIn(max = 780.dp).fillMaxSize()) { stati.SaveableStateProvider(chiave) {
                        when (cima) {
                            is Schermata.Leggi -> SchermataVoce(vm)
                            is Schermata.Foto -> SchermataFoto(vm, cima.allegato)
                            null -> when (vm.scheda) {
                                Scheda.OGGI -> SchermataOggi(vm)
                                Scheda.DIARIO -> SchermataDiario(vm)
                                Scheda.SCRIVI -> SchermataScrivi(vm)
                                Scheda.ALTRO -> SchermataAltro(vm)
                            }
                        }
                    } }
                    SnackbarHost(avvisi, Modifier.align(Alignment.BottomCenter).then(if (cima != null || largo) Modifier.navigationBarsPadding() else Modifier).imePadding())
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

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun WindowInsets.Companion.isImeVisibile() = WindowInsets.isImeVisible
