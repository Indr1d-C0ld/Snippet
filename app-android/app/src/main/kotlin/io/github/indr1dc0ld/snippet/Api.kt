package io.github.indr1dc0ld.snippet

import android.content.Context
import android.os.Build
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.FormBody
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.MediaType
import okhttp3.MediaType.Companion.toMediaTypeOrNull
import okhttp3.MultipartBody
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okio.BufferedSink
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit

/** Un errore dell'API: [codice] e' quello del server («auth», «refused»…) o «rete», «vecchia», «indirizzo», «http», «file». */
class ApiErrore(val codice: String, val http: Int, messaggio: String, val dati: JSONObject? = null) : Exception(messaggio) {
    /** Il server non si e' fatto sentire: vale la copia sul telefono. */
    val assente get() = codice == "rete" || http >= 500
}

const val SERVER_VECCHIO = "Per questo serve una versione più recente di Snippet sul server."

/** Il client di webapp/app.php. */
class Api private constructor(private val ctx: Context) {
    val collegato get() = Preferenze.server.isNotEmpty() && Preferenze.gettone != null

    /** Chiamata quando il server rifiuta il gettone. */
    @Volatile var alloScollegamento: (() -> Unit)? = null

    private fun url(a: String, param: Map<String, String> = emptyMap(), base: String = Preferenze.server): String {
        val b = "$base/app.php".toHttpUrlOrNull()?.newBuilder() ?: throw ApiErrore("indirizzo", 0, "Indirizzo non valido.")
        b.addQueryParameter("a", a)
        param.forEach { (k, v) -> b.addQueryParameter(k, v) }
        return b.build().toString()
    }

    private fun richiesta(url: String, corpo: RequestBody?, gettone: String?): Request = Request.Builder().url(url)
        .header("User-Agent", "Snippet-Android/${BuildConfig.VERSION_NAME}")
        .apply {
            if (corpo != null) { post(corpo); header("X-Snippet-App", "1") }
            if (gettone != null) header("Authorization", "Bearer $gettone")
        }.build()

    private fun esegui(r: Request, c: OkHttpClient = client): JSONObject {
        val rs = try { c.newCall(r).execute() } catch (_: IOException) { throw ApiErrore("rete", 0, "Il server non risponde: controlla la rete.") }
        rs.use {
            val testo = try { rs.body.string() } catch (_: IOException) { throw ApiErrore("rete", 0, "Collegamento interrotto.") }
            val j = try { JSONObject(testo) } catch (_: Exception) {
                throw when {
                    rs.code == 404 -> ApiErrore("vecchia", 404, "A questo indirizzo non c'è l'ingresso per l'app: controlla la cartella, o aggiorna Snippet sul server.")
                    rs.isRedirect -> ApiErrore("indirizzo", rs.code, "Il server rimanda altrove: scrivi l'indirizzo definitivo.")
                    rs.code == 413 -> ApiErrore("too_big", 413, "Il server rifiuta un invio così grande.")
                    else -> ApiErrore("http", rs.code, "Risposta inattesa dal server (HTTP ${rs.code}).")
                }
            }
            if (!j.optBoolean("ok")) throw ApiErrore(j.str("code", "http"), rs.code, if (j.str("code") == "unknown") SERVER_VECCHIO else j.str("error", "Errore ${rs.code}."), j)
            return j
        }
    }

    private fun conGettone(url: String, corpo: RequestBody?, c: OkHttpClient = client): JSONObject {
        val g = Preferenze.gettone ?: throw ApiErrore("auth", 401, "Il telefono non è collegato.")
        try { return esegui(richiesta(url, corpo, g), c) } catch (e: ApiErrore) {
            // solo se nel frattempo non ci si e' ricollegati con un gettone nuovo
            if (e.codice == "auth" && Preferenze.gettone == g) scollegato()
            throw e
        }
    }

    /** Scollegato dal sito: via il gettone e la copia del diario. Le voci non inviate restano. */
    private fun scollegato() {
        Preferenze.gettone = null
        Magazzino.di(ctx).svuotaCopia()
        alloScollegamento?.invoke()
    }

    suspend fun leggi(a: String, param: Map<String, String> = emptyMap()): JSONObject = withContext(Dispatchers.IO) { conGettone(url(a, param), null) }

    /** Come [leggi], ma i parametri viaggiano nel corpo: parole cercate e nomi non finiscono nei registri del server. */
    suspend fun chiedi(a: String, campi: Map<String, String> = emptyMap(), lenta: Boolean = false): JSONObject = withContext(Dispatchers.IO) {
        conGettone(url(a), modulo(*campi.toList().toTypedArray()), if (lenta) lento else client)
    }

    private fun modulo(vararg campi: Pair<String, String>): RequestBody = FormBody.Builder().apply { campi.forEach { add(it.first, it.second) } }.build()

    /** Prima si controlla che all'indirizzo ci sia Snippet, poi si mandano codice o password. */
    suspend fun collega(server: String, vararg campi: Pair<String, String>) = withContext(Dispatchers.IO) {
        val info = esegui(richiesta(url("info", base = server), null, null))
        if (info.str("app") != "snippet") throw ApiErrore("vecchia", 200, "A questo indirizzo non risponde Snippet.")
        val a = if (campi.any { it.first == "code" }) "pair" else "login"
        val j = esegui(richiesta(url(a, base = server), modulo(*campi, "device" to dispositivo), null))
        Magazzino.di(ctx).svuotaCopia()
        if (server != Preferenze.server) Magazzino.di(ctx).togliModifiche()   // erano di un altro diario
        Preferenze.server = server
        ricorda(j)
        Preferenze.gettone = j.str("token")
    }

    private fun ricorda(j: JSONObject) {
        Preferenze.utente = j.str("user"); Preferenze.dispositivo = j.str("device")
        Preferenze.server_ = JSONObject().put("timezone", j.str("timezone")).put("limits", j.ogg("limits")).put("site", j.str("site")).put("transcribe", j.optBoolean("transcribe"))
    }

    suspend fun chiSono() = ricorda(leggi("me"))

    /** Se il server non risponde il telefono si scollega lo stesso: il gettone sparisce da qui. */
    suspend fun scollega() = withContext(Dispatchers.IO) {
        try { Preferenze.gettone?.let { esegui(richiesta(url("logout"), modulo(), it)) } } catch (_: ApiErrore) { }
        Preferenze.gettone = null
    }

    suspend fun invia(d: DaInviare): JSONObject = withContext(Dispatchers.IO) {
        val m = Magazzino.di(ctx); val cifra = Chiave.cifra(ctx)
        val corpo = MultipartBody.Builder().setType(MultipartBody.FORM)
            .addFormDataPart("client_id", d.id).addFormDataPart("body", d.testo).addFormDataPart("title", d.titolo)
            .addFormDataPart("written_at", "${d.scritta}")
            .addFormDataPart("mood", if (d.umore in 1..5) "${d.umore}" else "").addFormDataPart("place", d.luogo)
        for (a in d.allegati) {
            val f = m.file(a)
            try { cifra.Lettore(f).use { check(it.lungo == a.byte) } } catch (_: Exception) { throw ApiErrore("file", 0, "«${a.nome}» non si legge più dal telefono.") }
            corpo.addFormDataPart(if (a.vocale) "voice[]" else "files[]", a.nome, object : RequestBody() {
                override fun contentType(): MediaType? = a.mime.toMediaTypeOrNull()
                override fun contentLength() = a.byte
                override fun writeTo(sink: BufferedSink) {
                    cifra.flusso(f).use { i -> val b = ByteArray(Cifra.PEZZO); while (true) { val n = i.read(b, 0, b.size); if (n < 0) break; sink.write(b, 0, n) } }
                }
            })
        }
        conGettone(url("save"), corpo.build(), lento)
    }

    suspend fun trascrivi(slug: String): JSONObject = withContext(Dispatchers.IO) { conGettone(url("transcribe"), modulo("e" to slug), lento) }

    /** L'allegato, cifrato sul telefono: con la copia accesa resta, altrimenti va nella cartella temporanea. */
    suspend fun allegato(a: Allegato): File = withContext(Dispatchers.IO) {
        val f = File(cartellaAllegati(ctx), "${a.id}")
        if (f.exists()) { f.setLastModified(System.currentTimeMillis()); return@withContext f }
        val g = Preferenze.gettone ?: throw ApiErrore("auth", 401, "Il telefono non è collegato.")
        val tmp = File(f.path + "." + System.nanoTime())
        try {
            lento.newCall(richiesta(url("file", mapOf("id" to "${a.id}")), null, g)).execute().use { rs ->
                if (!rs.isSuccessful) throw ApiErrore(if (rs.code == 401) "auth" else "http", rs.code, "Allegato non disponibile (HTTP ${rs.code}).")
                val n = Chiave.cifra(ctx).chiudiFile(rs.body.byteStream(), tmp)
                if (rs.body.contentLength() >= 0 && rs.body.contentLength() != n) throw IOException("a meta'")
            }
            if (!tmp.renameTo(f)) throw IOException("rename")
        } catch (_: IOException) { throw ApiErrore("rete", 0, "Serve la rete per vedere questo allegato.") } finally { tmp.delete() }
        sfoltisci()
        f
    }

    private fun sfoltisci() {
        val f = cartellaAllegati(ctx).listFiles()?.sortedBy { it.lastModified() } ?: return
        var tot = f.sumOf { it.length() }
        for (x in f.dropLast(1)) { if (tot <= TETTO) break; tot -= x.length(); x.delete() }
    }

    companion object {
        private const val TETTO = 400L shl 20
        private val client: OkHttpClient by lazy {
            OkHttpClient.Builder().connectTimeout(10, TimeUnit.SECONDS).readTimeout(30, TimeUnit.SECONDS).writeTimeout(30, TimeUnit.SECONDS)
                // il gettone va solo al server scelto: un rimando non se lo porta dietro altrove
                .followRedirects(false).followSslRedirects(false).build()
        }
        private val lento: OkHttpClient by lazy { client.newBuilder().readTimeout(5, TimeUnit.MINUTES).writeTimeout(2, TimeUnit.MINUTES).build() }

        val dispositivo: String get() {
            val m = Build.MANUFACTURER.replaceFirstChar { it.uppercase() }
            return if (Build.MODEL.startsWith(m, ignoreCase = true)) Build.MODEL else "$m ${Build.MODEL}"
        }

        fun cartellaAllegati(ctx: Context): File =
            if (Preferenze.copia != Copia.NO) Magazzino.di(ctx).cartella("allegati") else File(ctx.cacheDir, "allegati").apply { mkdirs() }

        @Volatile private var uno: Api? = null
        fun di(ctx: Context): Api = uno ?: synchronized(this) { uno ?: Api(ctx.applicationContext).also { uno = it } }
    }
}
