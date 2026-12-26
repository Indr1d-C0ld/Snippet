package io.github.indr1dc0ld.snippet

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import org.json.JSONArray
import org.json.JSONObject
import java.net.URI
import java.security.KeyStore
import java.security.SecureRandom
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/* ---------------------------------------------------------------- JSON */

fun JSONObject.str(k: String, d: String = ""): String = if (isNull(k)) d else optString(k, d)
fun JSONObject.strNull(k: String): String? = if (isNull(k)) null else optString(k)
fun JSONObject.ogg(k: String): JSONObject = optJSONObject(k) ?: JSONObject()
fun JSONArray?.oggetti(): List<JSONObject> = if (this == null) emptyList() else (0 until length()).mapNotNull { optJSONObject(it) }

/* -------------------------------------------------------------- chiave */

/**
 * La chiave dei dati: 32 byte casuali, conservati solo avvolti da una chiave del Keystore di Android
 * che non esce dal telefono. Non chiede l'impronta a ogni uso, perche' le voci in attesa partono
 * anche ad app chiusa: l'impronta chiude l'app, la cifratura protegge i file.
 */
object Chiave {
    private const val ALIAS = "snippet-dati"
    @Volatile private var pronta: Cifra? = null

    fun cifra(ctx: Context): Cifra = pronta ?: synchronized(this) { pronta ?: carica(ctx.applicationContext).also { pronta = it } }

    private fun carica(ctx: Context): Cifra {
        val p = ctx.getSharedPreferences("chiave", Context.MODE_PRIVATE)
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        val avvolta = p.getString("dati", null)
        if (avvolta != null && ks.containsAlias(ALIAS)) {
            var guasto: Exception? = null
            // il Keystore di alcuni telefoni sbaglia il primo colpo dopo l'accensione
            repeat(3) {
                try { return Cifra(svolgi(ks.getKey(ALIAS, null) as SecretKey, avvolta)) } catch (e: Exception) { guasto = e; Thread.sleep(150) }
            }
            throw IllegalStateException("La chiave del telefono non risponde.", guasto)
        }
        // prima volta, oppure Android ha perso la chiave: quello che c'era non e' piu' leggibile
        val g = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        g.init(KeyGenParameterSpec.Builder(ALIAS, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM).setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).setKeySize(256).build())
        val dati = ByteArray(32).also { SecureRandom().nextBytes(it) }
        val c = Cipher.getInstance("AES/GCM/NoPadding").apply { init(Cipher.ENCRYPT_MODE, g.generateKey()) }
        val s = Base64.encodeToString(c.iv, Base64.NO_WRAP) + ":" + Base64.encodeToString(c.doFinal(dati), Base64.NO_WRAP)
        check(p.edit().putString("dati", s).commit()) { "memoria del telefono piena" }
        return Cifra(dati)
    }

    private fun svolgi(k: SecretKey, s: String): ByteArray {
        val (iv, dati) = s.split(":", limit = 2).map { Base64.decode(it, Base64.NO_WRAP) }
        return Cipher.getInstance("AES/GCM/NoPadding").run { init(Cipher.DECRYPT_MODE, k, GCMParameterSpec(128, iv)); doFinal(dati) }
    }
}

/* ---------------------------------------------------------- preferenze */

/** Quanto diario tenere sul telefono per leggere senza rete. */
enum class Copia(val nome: String, val descr: String) {
    NO("Spenta", "Sul telefono restano solo le voci non ancora inviate"),
    RECENTI("Ultimi 90 giorni", "Più le voci che apri"),
    TUTTO("Tutto il diario", "Occupa più spazio"),
}

object Preferenze {
    private lateinit var ctx: Context
    private val p by lazy { ctx.getSharedPreferences("snippet", Context.MODE_PRIVATE) }

    fun avvia(c: Context) {
        ctx = c.applicationContext
        tema = p.getString("tema", "auto")!!
        blocco = p.getBoolean("blocco", false)
        copia = Copia.entries.firstOrNull { it.name == p.getString("copia", "") } ?: Copia.NO
    }

    private fun testo(k: String, v: String?) = p.edit().putString(k, v).apply()

    var tema by mutableStateOf("auto"); private set
    fun tema(v: String) { tema = v; testo("tema", v) }
    var blocco by mutableStateOf(false); private set
    fun blocco(v: Boolean) { blocco = v; p.edit().putBoolean("blocco", v).apply() }
    var copia by mutableStateOf(Copia.NO); private set
    fun copia(v: Copia) { copia = v; testo("copia", v.name) }

    var attesaBlocco: Int get() = p.getInt("attesaBlocco", 60); set(v) = p.edit().putInt("attesaBlocco", v).apply()
    var avviato: Boolean get() = p.getBoolean("avviato", false); set(v) = p.edit().putBoolean("avviato", v).apply()
    var server: String get() = p.getString("server", null) ?: BuildConfig.SERVER; set(v) = testo("server", v)
    var utente: String get() = p.getString("utente", "")!!; set(v) = testo("utente", v)
    var dispositivo: String get() = p.getString("dispositivo", "")!!; set(v) = testo("dispositivo", v)
    /** Minuti dopo mezzanotte; -1 = spento. */
    var promemoria: Int get() = p.getInt("promemoria", -1); set(v) = p.edit().putInt("promemoria", v).apply()
    var ricordi: Int get() = p.getInt("ricordi", -1); set(v) = p.edit().putInt("ricordi", v).apply()
    var chiestiAvvisi: Boolean get() = p.getBoolean("chiestiAvvisi", false); set(v) = p.edit().putBoolean("chiestiAvvisi", v).apply()
    var ultimaCopia: Long get() = p.getLong("ultimaCopia", 0); set(v) = p.edit().putLong("ultimaCopia", v).apply()
    var ultimaCompleta: Long get() = p.getLong("ultimaCompleta", 0); set(v) = p.edit().putLong("ultimaCompleta", v).apply()

    /** Quello che il server dice di se' (azione «me»). */
    var server_: JSONObject
        get() = try { JSONObject(p.getString("me", "{}")!!) } catch (_: Exception) { JSONObject() }
        set(v) = testo("me", v.toString())
    val fuso: ZoneId get() = try { ZoneId.of(server_.str("timezone")) } catch (_: Exception) { ZoneId.systemDefault() }
    val maxFile: Long get() = server_.ogg("limits").optLong("file", 20L shl 20)
    val maxInvio: Long get() = server_.ogg("limits").optLong("post", 100L shl 20)
    val maxQuanti: Int get() = server_.ogg("limits").optInt("count", 20)

    var gettone: String?
        get() = p.getString("gettone", null)?.let { try { Chiave.cifra(ctx).apriTesto(Base64.decode(it, Base64.NO_WRAP)) } catch (_: Exception) { null } }
        set(v) { testo("gettone", v?.let { Base64.encodeToString(Chiave.cifra(ctx).chiudi(it), Base64.NO_WRAP) }) }
}

/* ----------------------------------------------------------- indirizzo */

/**
 * L'indirizzo com'e' scritto o incollato -> quello di base, senza barra finale. null se non va bene.
 * In chiaro solo verso il computer stesso e l'host dell'emulatore, per le prove.
 */
fun indirizzo(scritto: String): String? {
    var s = scritto.trim()
    if (s.isEmpty()) return null
    if (!s.contains("://")) s = "https://$s"
    val u = try { URI(s) } catch (_: Exception) { return null }
    val host = u.host ?: return null
    val schema = u.scheme?.lowercase()
    if (u.rawUserInfo != null) return null
    if (schema != "https" && !(schema == "http" && host in setOf("10.0.2.2", "127.0.0.1", "localhost"))) return null
    val via = (u.rawPath ?: "").replace(Regex("/[^/]*\\.php$"), "").trimEnd('/')
    return "$schema://${host.lowercase()}${if (u.port > 0) ":${u.port}" else ""}$via"
}

/* ---------------------------------------------------------------- date */

private val IT: Locale = Locale.ITALIAN
private val ORA = DateTimeFormatter.ofPattern("HH:mm", IT)
private val GIORNO = DateTimeFormatter.ofPattern("EEEE d MMMM", IT)
private val GIORNO_ANNO = DateTimeFormatter.ofPattern("EEEE d MMMM yyyy", IT)
private val CORTA = DateTimeFormatter.ofPattern("d MMM yyyy", IT)

private val MESE = DateTimeFormatter.ofPattern("MMMM yyyy", IT)
fun mese(m: java.time.YearMonth): String = MESE.format(m)
fun numero(n: Long): String = String.format(IT, "%,d", n)
fun decimale(x: Double): String = String.format(IT, "%.1f", x)
fun quante(n: Int): String = if (n == 1) "1 voce" else "${numero(n.toLong())} voci"

fun ora(sec: Long, z: ZoneId): String = ORA.format(Instant.ofEpochSecond(sec).atZone(z))
fun dataCorta(sec: Long, z: ZoneId): String = CORTA.format(Instant.ofEpochSecond(sec).atZone(z))

/** «oggi», «ieri», «lunedì 3 marzo», con l'anno se non e' questo. */
fun giorno(iso: String, oggi: LocalDate): String {
    val d = try { LocalDate.parse(iso) } catch (_: Exception) { return iso }
    return when {
        d == oggi -> "oggi"
        d == oggi.minusDays(1) -> "ieri"
        d.year == oggi.year -> GIORNO.format(d)
        else -> GIORNO_ANNO.format(d)
    }
}

fun peso(b: Long): String = when {
    b < 1024 -> "$b B"
    b < 1024 * 1024 -> "${b / 1024} KB"
    else -> String.format(IT, "%.1f MB", b / 1048576.0)
}

fun durata(sec: Int): String = "%d:%02d".format(sec / 60, sec % 60)
