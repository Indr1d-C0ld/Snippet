package io.github.indr1dc0ld.snippet

import android.app.Application
import android.content.Context
import androidx.work.*
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.coroutines.Dispatchers
import java.io.File
import java.util.concurrent.TimeUnit

class SnippetApp : Application() {
    override fun onCreate() {
        super.onCreate()
        Preferenze.avvia(this)
        // aperti in chiaro per un'altra app, o rimasti a meta': non devono sopravvivere all'app
        for (c in listOf("aperti", "scatti", "allegati")) File(cacheDir, c).deleteRecursively()
    }
}

/** Le voci in attesa partono da qui: subito con l'app aperta, altrimenti quando Android trova la rete. */
object Coda {
    private val una = Mutex()
    /** Quante voci sono arrivate da quando l'app e' accesa. */
    val arrivi = MutableStateFlow(0)

    class Giro(val inviate: List<Voce>, val rifiutate: Int, val errore: ApiErrore?)

    suspend fun invia(ctx: Context): Giro = una.withLock {
        withContext(Dispatchers.IO) {
            val m = Magazzino.di(ctx); val api = Api.di(ctx)
            val fatte = mutableListOf<Voce>(); var no = 0
            while (true) {
                val d = m.coda(Stato.ATTESA).firstOrNull() ?: break
                try {
                    val j = api.invia(d)
                    val v = Voce(j.ogg("entry"))
                    // se l'app si chiude proprio qui, al prossimo giro il server riconosce lo stesso invio
                    if (Preferenze.copia != Copia.NO) m.metti(v)
                    m.togli(d)
                    if (j.optBoolean("to_transcribe")) Postino.trascrivi(ctx, v.slug)
                    fatte += v; arrivi.value++
                } catch (e: ApiErrore) {
                    if (esito(e.codice, e.http) != Esito.RIFIUTATA) return@withContext Giro(fatte, no, e)
                    m.salva(d.copy(stato = Stato.RIFIUTATA, motivo = e.message ?: "")); no++
                }
            }
            Giro(fatte, no, null)
        }
    }
}

class Postino(ctx: Context, p: WorkerParameters) : CoroutineWorker(ctx, p) {
    override suspend fun doWork(): Result {
        val slug = inputData.getString("trascrivi")
        if (slug != null) {
            // il server continua anche se il telefono smette di aspettare
            return try { Api.di(applicationContext).trascrivi(slug); Result.success() }
                   catch (e: ApiErrore) { if (e.codice != "auth" && e.codice != "missing" && runAttemptCount < 4) Result.retry() else Result.failure() }
        }
        val e = Coda.invia(applicationContext).errore
        if (e != null) return if (e.codice == "auth") Result.success() else Result.retry()
        return Result.success()
    }

    companion object {
        private val rete = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()

        fun invia(ctx: Context) = WorkManager.getInstance(ctx).enqueueUniqueWork("coda", ExistingWorkPolicy.APPEND_OR_REPLACE,
            OneTimeWorkRequestBuilder<Postino>().setConstraints(rete).setBackoffCriteria(BackoffPolicy.LINEAR, 30, TimeUnit.SECONDS).build())

        fun trascrivi(ctx: Context, slug: String) = WorkManager.getInstance(ctx).enqueueUniqueWork("trascrivi-$slug", ExistingWorkPolicy.KEEP,
            OneTimeWorkRequestBuilder<Postino>().setConstraints(rete).setInputData(workDataOf("trascrivi" to slug))
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES).build())
    }
}

/** La copia del diario per leggere senza rete. */
object Specchio {
    private const val GIORNO = 86_400L
    private val una = Mutex()

    suspend fun aggiorna(ctx: Context, forza: Boolean = false) = una.withLock {
        val quanto = Preferenze.copia
        val ora = System.currentTimeMillis() / 1000
        if (quanto == Copia.NO || (!forza && ora - Preferenze.ultimaCopia < 900)) return@withLock
        val m = Magazzino.di(ctx); val arrivi = Coda.arrivi.value
        // tutto il diario si rilegge una volta al giorno; in mezzo bastano gli ultimi 90 giorni
        val intera = quanto == Copia.TUTTO && ora - Preferenze.ultimaCompleta > GIORNO
        val primo = java.time.LocalDate.now(Preferenze.fuso).minusDays(90)
        val voci = mutableListOf<Voce>()
        var dopo: String? = null
        do {
            val j = Api.di(ctx).leggi("list", buildMap { put("limit", "100"); if (!intera) put("from", "$primo"); dopo?.let { put("after", it) } })
            voci += j.optJSONArray("entries").oggetti().map(::Voce)
            dopo = j.strNull("next")
        } while (dopo != null)
        // cambiata, o scollegato, o arrivata una voce mentre si leggeva: si rifa' la prossima volta
        if (Preferenze.copia != quanto || Coda.arrivi.value != arrivi) return@withLock
        withContext(Dispatchers.IO) {
            val dal = if (intera) 0 else primo.atStartOfDay(Preferenze.fuso).toEpochSecond()
            m.riallinea(voci, dal)
            if (quanto == Copia.RECENTI) m.sfoltisci(dal)
        }
        Preferenze.ultimaCopia = ora
        if (intera) Preferenze.ultimaCompleta = ora
    }
}
