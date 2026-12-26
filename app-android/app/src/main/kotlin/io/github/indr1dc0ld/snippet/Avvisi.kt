package io.github.indr1dc0ld.snippet

import android.Manifest
import android.annotation.SuppressLint
import android.app.AlarmManager
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.BroadcastReceiver
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.util.SizeF
import android.view.View
import android.widget.RemoteViews
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import java.time.LocalDate
import java.time.LocalTime
import java.time.ZonedDateTime

/** Come si entra nell'app da fuori: notifiche, widget e scorciatoie. */
enum class Apertura {
    OGGI, SCRIVI, SCATTA;

    val azione = "io.github.indr1dc0ld.snippet.$name"
    fun intento(ctx: Context, domanda: String? = null): Intent = Intent(ctx, MainActivity::class.java).setAction(azione).putExtra(DOMANDA, domanda).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)

    companion object { const val DOMANDA = "domanda" }
}

/** Le notifiche. Mai il testo di una voce: si leggono anche a telefono chiuso. */
object Avvisi {
    const val REGISTRO = 1
    private const val PROMEMORIA = 2
    private const val RICORDO = 3
    private const val INVIO = 4

    enum class Canale(val nome: String, val peso: Int) {
        REGISTRAZIONE("Registrazione in corso", NotificationManager.IMPORTANCE_LOW),
        PROMEMORIA("Promemoria per scrivere", NotificationManager.IMPORTANCE_DEFAULT),
        RICORDI("Ricordi", NotificationManager.IMPORTANCE_DEFAULT),
        INVIO("Voci non arrivate", NotificationManager.IMPORTANCE_DEFAULT),
    }

    fun canale(ctx: Context, c: Canale): String {
        ctx.getSystemService(NotificationManager::class.java).createNotificationChannel(NotificationChannel(c.name, c.nome, c.peso))
        return c.name
    }

    fun permessi(ctx: Context) = Build.VERSION.SDK_INT < 33 || ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED

    @SuppressLint("MissingPermission")
    private fun mostra(ctx: Context, id: Int, c: Canale, titolo: String, testo: String, apre: Intent) {
        if (!permessi(ctx)) return
        NotificationManagerCompat.from(ctx).notify(id, NotificationCompat.Builder(ctx, canale(ctx, c)).setSmallIcon(R.drawable.n_diario).setColor(ctx.getColor(R.color.rosso))
            .setContentTitle(titolo).setContentText(testo).setStyle(NotificationCompat.BigTextStyle().bigText(testo)).setAutoCancel(true)
            .setContentIntent(PendingIntent.getActivity(ctx, id, apre, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)).build())
    }

    /** Aperta l'app, quello che dicevano si vede li'. */
    fun visti(ctx: Context) = listOf(PROMEMORIA, RICORDO, INVIO).forEach { NotificationManagerCompat.from(ctx).cancel(it) }

    fun rifiutata(ctx: Context, n: Int) = mostra(ctx, INVIO, Canale.INVIO, if (n == 1) "Una voce non è stata accettata" else "$n voci non sono state accettate",
        "Restano sul telefono: apri Snippet per vedere il motivo.", Apertura.OGGI.intento(ctx))

    fun scollegato(ctx: Context, n: Int) = mostra(ctx, INVIO, Canale.INVIO, "Snippet è scollegato", (if (n == 1) "Una voce aspetta" else "$n voci aspettano") + " sul telefono: ricollegalo per farle partire.", Apertura.OGGI.intento(ctx))

    /** Solo se oggi non si e' ancora scritto niente, da nessuna parte. */
    suspend fun promemoria(ctx: Context) {
        if (SnippetApp.visibile || Preferenze.gettone == null) return
        val oggi = LocalDate.now(Preferenze.fuso)
        val m = Magazzino.di(ctx)
        if (m.coda(Stato.ATTESA).any { java.time.Instant.ofEpochMilli(it.scritta).atZone(Preferenze.fuso).toLocalDate() == oggi }) return
        val o = try { Oggi(Api.di(ctx).leggi("today")) } catch (e: ApiErrore) { if (e.codice == "auth") return else null }
        if (o != null && o.scritte.isNotEmpty()) return
        val domanda = o?.domanda?.takeIf { !o.risposto }
        mostra(ctx, PROMEMORIA, Canale.PROMEMORIA, domanda ?: "Com'è andata oggi?", if (domanda != null) "La domanda del giorno: tocca per rispondere." else "Due righe, o un vocale.", Apertura.SCRIVI.intento(ctx, domanda))
    }

    suspend fun ricordo(ctx: Context) {
        if (SnippetApp.visibile || Preferenze.gettone == null) return
        val r = Oggi(Api.di(ctx).leggi("today")).ricordi.ifEmpty { return }
        val altri = r.size - 1
        mostra(ctx, RICORDO, Canale.RICORDI, "Un ricordo di ${r[0].etichetta}", when (altri) { 0 -> "Tocca per rileggerlo."; 1 -> "E un altro: tocca per rileggerli."; else -> "E altri $altri: tocca per rileggerli." }, Apertura.OGGI.intento(ctx))
    }
}

/** La prossima volta che l'orologio segna [minuti] dopo mezzanotte. */
fun prossima(minuti: Int, ora: ZonedDateTime): ZonedDateTime {
    fun il(d: LocalDate) = d.atTime(LocalTime.of(minuti / 60, minuti % 60)).atZone(ora.zone)   // col cambio dell'ora Java sceglie un'ora che esiste
    return il(ora.toLocalDate()).takeIf { it.isAfter(ora) } ?: il(ora.toLocalDate().plusDays(1))
}

/**
 * Promemoria e ricordi, ogni giorno all'ora scelta. Con dieci minuti di margine non serve il permesso
 * delle sveglie esatte; a telefono fermo da ore, Android li da' quando lo si riprende in mano.
 */
class Sveglia : BroadcastReceiver() {
    override fun onReceive(ctx: Context, i: Intent) {
        punta(ctx)
        when (i.action) {
            PROMEMORIA -> {
                val fine = goAsync()
                CoroutineScope(Dispatchers.IO).launch { try { Avvisi.promemoria(ctx.applicationContext) } catch (_: Exception) { } finally { fine.finish() } }
            }
            RICORDI -> Postino.ricordi(ctx)   // servono dal server: se manca la rete aspettano, ma non oltre oggi
        }
    }

    companion object {
        private const val PROMEMORIA = "promemoria"
        private const val RICORDI = "ricordi"

        /** Dopo ogni scelta, dopo ogni avviso, e quando Android dimentica le sveglie: riaccensione, aggiornamento, cambio d'ora. */
        fun punta(ctx: Context) {
            val a = ctx.getSystemService(AlarmManager::class.java)
            for ((nome, minuti) in listOf(PROMEMORIA to Preferenze.promemoria, RICORDI to Preferenze.ricordi)) {
                val p = PendingIntent.getBroadcast(ctx, nome.hashCode(), Intent(ctx, Sveglia::class.java).setAction(nome), PendingIntent.FLAG_IMMUTABLE)
                if (minuti < 0) a.cancel(p) else a.setWindow(AlarmManager.RTC_WAKEUP, prossima(minuti, ZonedDateTime.now()).toInstant().toEpochMilli(), 600_000, p)
            }
        }
    }
}

/** Il widget: scrivere, registrare, scattare. Del diario non mostra niente, perche' sta sulla schermata iniziale. */
class Riquadro : AppWidgetProvider() {
    override fun onUpdate(ctx: Context, m: AppWidgetManager, ids: IntArray) = ids.forEach { metti(ctx, m, it) }
    override fun onAppWidgetOptionsChanged(ctx: Context, m: AppWidgetManager, id: Int, o: Bundle) = metti(ctx, m, id)

    private fun metti(ctx: Context, m: AppWidgetManager, id: Int) = m.updateAppWidget(id,
        if (Build.VERSION.SDK_INT >= 31) RemoteViews(mapOf(SizeF(40f, 40f) to viste(ctx, 0), SizeF(150f, 40f) to viste(ctx, 1), SizeF(240f, 40f) to viste(ctx, 2)))
        else viste(ctx, m.getAppWidgetOptions(id).getInt(AppWidgetManager.OPTION_APPWIDGET_MIN_WIDTH, 250).let { if (it >= 240) 2 else if (it >= 150) 1 else 0 }))

    /** 0 = solo il vocale, 1 = tre icone, 2 = anche l'invito a scrivere. */
    private fun viste(ctx: Context, quanto: Int) = RemoteViews(ctx.packageName, R.layout.riquadro).apply {
        fun va(id: Int, n: Int, i: Intent) = setOnClickPendingIntent(id, PendingIntent.getActivity(ctx, 10 + n, i, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT))
        setViewVisibility(R.id.invito, if (quanto == 2) View.VISIBLE else View.GONE)
        setViewVisibility(R.id.scrivi, if (quanto == 1) View.VISIBLE else View.GONE)
        setViewVisibility(R.id.scatta, if (quanto >= 1) View.VISIBLE else View.GONE)
        va(R.id.invito, 0, Apertura.SCRIVI.intento(ctx)); va(R.id.scrivi, 0, Apertura.SCRIVI.intento(ctx)); va(R.id.scatta, 1, Apertura.SCATTA.intento(ctx))
        va(R.id.vocale, 2, Intent(ctx, Pannello::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
    }

    companion object { fun nome(ctx: Context) = ComponentName(ctx, Riquadro::class.java) }
}
