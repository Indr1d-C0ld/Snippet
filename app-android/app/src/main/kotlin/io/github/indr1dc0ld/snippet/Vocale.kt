package io.github.indr1dc0ld.snippet

import android.Manifest
import android.annotation.SuppressLint
import android.app.PendingIntent
import android.app.Service
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.content.pm.ServiceInfo
import android.graphics.drawable.Icon
import android.os.Build
import android.os.Bundle
import android.os.IBinder
import android.service.quicksettings.Tile
import android.service.quicksettings.TileService
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.dp
import androidx.core.app.NotificationCompat
import androidx.core.app.ServiceCompat
import androidx.core.content.ContextCompat
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import java.io.File
import java.util.UUID

/** Dove va una registrazione: nella bozza che si sta scrivendo, o al diario cosi' com'e'. */
enum class Meta(val cartella: String) { BOZZA("registrazioni"), VOLO("al-volo") }

/**
 * La registrazione in corso, una sola per tutta l'app. La tiene viva [Incisione], un servizio con la
 * sua notifica: va avanti a schermo spento e con un'altra app davanti.
 *
 * Il file si chiama «inizio.ogg» mentre si registra e «inizio-secondi.ogg» quando e' finito: se
 * l'app si chiude a meta', alla prossima apertura si riconosce e non va perso.
 */
object Vocale {
    var corrente by mutableStateOf<Registratore?>(null); private set
    var meta = Meta.BOZZA; private set
    /** Cresce quando una registrazione e' pronta per la bozza. */
    val pronte = MutableStateFlow(0)
    private val fuori = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val unaAllaVolta = Mutex()
    private val acceso = System.currentTimeMillis()

    /** Da un'attivita' visibile: ad app chiusa Android non da' il microfono. */
    fun avvia(ctx: Context, m: Meta): Boolean {
        if (corrente != null) return false
        val r = try { Registratore(ctx, Magazzino.di(ctx).cartella(m.cartella)) } catch (_: Exception) { return false }
        meta = m; corrente = r
        try { ContextCompat.startForegroundService(ctx, Intent(ctx, Incisione::class.java)) }
        catch (_: Exception) { corrente = null; r.ferma(); r.file.delete(); return false }
        Tendina.aggiorna(ctx)
        return true
    }

    fun ferma(ctx: Context, tieni: Boolean = true) {
        val r = corrente ?: return
        val buona = r.ferma()
        corrente = null
        Incisione.viva?.chiudi()
        Tendina.aggiorna(ctx)
        if (!tieni) { r.file.delete(); return }
        if (!buona) { r.file.delete(); detto(ctx, "Registrazione troppo breve."); return }
        val f = File(r.file.parentFile, "${r.file.nameWithoutExtension}-${r.secondi}.${r.file.extension}")
        if (!r.file.renameTo(f)) return   // resta li': si ritrova al prossimo avvio
        if (meta == Meta.BOZZA) pronte.value++
        else { detto(ctx, "Vocale salvato: parte per il diario"); raccogli(ctx) }
    }

    private fun detto(ctx: Context, s: String) = Toast.makeText(ctx.applicationContext, s, Toast.LENGTH_SHORT).show()

    /** Le registrazioni finite; quelle a meta' solo se le ha lasciate un avvio precedente. */
    fun finite(ctx: Context, m: Meta): List<File> = Magazzino.di(ctx).cartella(m.cartella).listFiles().orEmpty().filter { f ->
        val finita = f.nameWithoutExtension.contains('-')
        if (!finita && inizio(f) >= acceso) return@filter false
        if (!finita && f.length() < 2000) { f.delete(); false } else true
    }.sortedBy { it.name }

    fun inizio(f: File): Long = f.nameWithoutExtension.substringBefore('-').toLongOrNull() ?: f.lastModified()
    fun secondi(f: File): Int = f.nameWithoutExtension.substringAfter('-', "").toIntOrNull() ?: 0

    fun chiudi(ctx: Context, f: File): AllegatoLocale {
        val o = Magazzino.di(ctx).nuovoFile()
        val n = Chiave.cifra(ctx).chiudiFile(f.inputStream(), o, Preferenze.maxFile)
        return AllegatoLocale(o.name, "vocale." + f.extension, if (f.extension == "ogg") "audio/ogg" else "audio/mp4", true, n, secondi(f))
    }

    /** I vocali al volo diventano voci da inviare, con la data di quando si e' cominciato a parlare. */
    fun raccogli(ctx: Context) {
        val c = ctx.applicationContext
        fuori.launch { unaAllaVolta.withLock {
            val f = finite(c, Meta.VOLO)
            for (x in f) try {
                Magazzino.di(c).salva(DaInviare(UUID.randomUUID().toString(), Stato.ATTESA, "", "", listOf(chiudi(c, x)), inizio(x)))
                x.delete()   // solo ora: la copia cifrata e' in coda
            } catch (_: Exception) { }   // memoria piena: il file resta, si riprova al prossimo avvio
            if (f.isNotEmpty()) Postino.invia(c)
        } }
    }
}

/** Il servizio in primo piano che accompagna una registrazione. */
class Incisione : Service() {
    private val qui = MainScope()
    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) { FATTO -> { Vocale.ferma(this); return START_NOT_STICKY }; BUTTA -> { Vocale.ferma(this, false); return START_NOT_STICKY } }
        // Android la pretende sempre, anche se nel frattempo la registrazione e' gia' finita
        ServiceCompat.startForeground(this, Avvisi.REGISTRO, notifica(), if (Build.VERSION.SDK_INT >= 30) ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE else 0)
        viva = this
        val r = Vocale.corrente
        if (r == null) { chiudi(); return START_NOT_STICKY }
        qui.launch {   // il server rifiuterebbe un file piu' grande: ci si ferma prima, tenendo tutto
            while (Vocale.corrente === r) { if (r.file.length() > Preferenze.maxFile - 200_000) { Vocale.ferma(this@Incisione); break }; delay(1000) }
        }
        return START_NOT_STICKY
    }

    private fun notifica() = NotificationCompat.Builder(this, Avvisi.canale(this, Avvisi.Canale.REGISTRAZIONE)).apply {
        val volo = Vocale.meta == Meta.VOLO
        fun tasto(a: String) = PendingIntent.getService(this@Incisione, a.hashCode(), Intent(this@Incisione, Incisione::class.java).setAction(a), PendingIntent.FLAG_IMMUTABLE)
        setSmallIcon(R.drawable.n_vocale); color = getColor(R.color.rosso)
        setContentTitle("Registro un vocale")
        setContentText(if (volo) "«Fatto» lo manda al diario" else "«Fatto» lo mette nella bozza")
        setUsesChronometer(true); setShowWhen(true); setWhen(System.currentTimeMillis() - (Vocale.corrente?.secondi ?: 0) * 1000L)
        setOngoing(true); setSilent(true); setVisibility(NotificationCompat.VISIBILITY_PUBLIC); setCategory(NotificationCompat.CATEGORY_SERVICE)
        setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
        setContentIntent(PendingIntent.getActivity(this@Incisione, 1, if (volo) Intent(this@Incisione, Pannello::class.java) else Apertura.SCRIVI.intento(this@Incisione), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT))
        addAction(0, "Fatto", tasto(FATTO)); addAction(0, "Butta", tasto(BUTTA))
    }.build()

    fun chiudi() { viva = null; ServiceCompat.stopForeground(this, ServiceCompat.STOP_FOREGROUND_REMOVE); stopSelf() }
    override fun onDestroy() { viva = null; qui.cancel(); super.onDestroy() }

    companion object {
        private const val FATTO = "fatto"
        private const val BUTTA = "butta"
        /** Solo dopo startForeground: prima, fermarlo farebbe chiudere l'app da Android. */
        @SuppressLint("StaticFieldLeak") var viva: Incisione? = null; private set
    }
}

/** Il pannello del vocale al volo, da tendina, widget e scorciatoia. Non mostra niente del diario, quindi non chiede lo sblocco. */
class Pannello : ComponentActivity() {
    private val permessi = registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
        if (it[Manifest.permission.RECORD_AUDIO] == true || haMicrofono(this)) comincia()
        else { Toast.makeText(this, "Per registrare serve il permesso del microfono.", Toast.LENGTH_LONG).show(); finish() }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        if (!Preferenze.avviato) { startActivity(Intent(this, MainActivity::class.java)); finish(); return }
        if (Vocale.corrente == null) {
            if (savedInstanceState != null) { finish(); return }   // ricreato dopo la fine
            val p = permessiVocale(this)
            if (p.isEmpty()) comincia() else permessi.launch(p)
        } else if (Vocale.meta == Meta.BOZZA) { startActivity(Apertura.SCRIVI.intento(this)); finish(); return }
        setContent {
            val t = temaAttivo()
            val r = Vocale.corrente
            var vista by remember { mutableStateOf(false) }
            LaunchedEffect(r) { if (r != null) vista = true else if (vista) finish() }
            SnippetTema(t) {
                Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = .35f)).clickable(remember { MutableInteractionSource() }, null, onClickLabel = "Chiudi il pannello") { finish() }, Alignment.BottomCenter) {
                    if (r != null) Surface(Modifier.widthIn(max = 560.dp).fillMaxWidth().clickable(remember { MutableInteractionSource() }, null) {}, color = t.foglio, contentColor = t.inchiostro) {
                        Column(Modifier.navigationBarsPadding().padding(vertical = 12.dp)) {
                            Text("Vocale per il diario", Modifier.padding(horizontal = 20.dp, vertical = 4.dp), style = MaterialTheme.typography.headlineSmall)
                            Text("Va avanti anche a schermo spento, o se chiudi questo pannello.", Modifier.padding(horizontal = 20.dp), style = MaterialTheme.typography.bodySmall, color = t.tenue)
                            Registrazione(r) { Vocale.ferma(this@Pannello, it) }
                        }
                    }
                }
            }
        }
    }

    private fun comincia() { if (!Vocale.avvia(this, Meta.VOLO)) { Toast.makeText(this, "Il microfono non risponde.", Toast.LENGTH_LONG).show(); finish() } }
}

fun haMicrofono(ctx: Context) = ContextCompat.checkSelfPermission(ctx, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

/** Che cosa chiedere prima di registrare. Le notifiche si chiedono una volta: senza, si registra lo stesso. */
fun permessiVocale(ctx: Context): Array<String> = buildList {
    if (!haMicrofono(ctx)) add(Manifest.permission.RECORD_AUDIO)
    if (!Avvisi.permessi(ctx) && !Preferenze.chiestiAvvisi) { add(Manifest.permission.POST_NOTIFICATIONS); Preferenze.chiestiAvvisi = true }
}.toTypedArray()

/** Il riquadro «Vocale» nella tendina: un tocco comincia, un altro finisce. */
class Tendina : TileService() {
    override fun onStartListening() = mostra()

    override fun onClick() {
        if (Vocale.corrente != null) { Vocale.ferma(this); mostra(); return }
        val i = Intent(this, Pannello::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        if (Build.VERSION.SDK_INT >= 34) startActivityAndCollapse(PendingIntent.getActivity(this, 2, i, PendingIntent.FLAG_IMMUTABLE))
        else @Suppress("DEPRECATION") @SuppressLint("StartActivityAndCollapseDeprecated") startActivityAndCollapse(i)
    }

    private fun mostra() {
        val t = qsTile ?: return
        val r = Vocale.corrente != null
        t.state = if (r) Tile.STATE_ACTIVE else Tile.STATE_INACTIVE
        t.label = if (r) "Fatto" else "Vocale"
        t.icon = Icon.createWithResource(this, R.drawable.n_vocale)
        if (Build.VERSION.SDK_INT >= 29) t.subtitle = if (r) "Registro…" else "Snippet"
        t.updateTile()
    }

    companion object {
        fun nome(ctx: Context) = ComponentName(ctx, Tendina::class.java)
        fun aggiorna(ctx: Context) { try { requestListeningState(ctx.applicationContext, nome(ctx)) } catch (_: Exception) { } }
    }
}
