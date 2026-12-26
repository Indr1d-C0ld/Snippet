package io.github.indr1dc0ld.snippet

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import kotlinx.coroutines.flow.MutableStateFlow
import org.json.JSONObject
import java.io.File
import java.util.UUID

/**
 * Cio' che sta sul telefono. In chiaro solo numeri e date; testi, titoli e nomi dei file sono
 * cifrati. Gli allegati stanno in file cifrati, a parte.
 *   voci   la copia del diario, se la si e' voluta
 *   copie  altre risposte del server (Oggi, le voci aperte)
 *   coda   la bozza e le voci non ancora inviate
 */
class Magazzino private constructor(private val ctx: Context) : SQLiteOpenHelper(ctx, "snippet.db", null, 1) {
    private val cifra get() = Chiave.cifra(ctx)

    /** Cambia a ogni modifica della coda: le schermate la rileggono. */
    val cambi = MutableStateFlow(0)

    override fun onConfigure(db: SQLiteDatabase) { db.enableWriteAheadLogging() }
    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL("CREATE TABLE voci(id INTEGER PRIMARY KEY, slug TEXT NOT NULL, creata INTEGER NOT NULL, aperta INTEGER NOT NULL DEFAULT 0, dati BLOB NOT NULL)")
        db.execSQL("CREATE INDEX voci_creata ON voci(creata DESC, id DESC)")
        db.execSQL("CREATE TABLE copie(chiave TEXT PRIMARY KEY, quando INTEGER NOT NULL, dati BLOB NOT NULL)")
        db.execSQL("CREATE TABLE coda(id TEXT PRIMARY KEY, stato INTEGER NOT NULL, scritta INTEGER NOT NULL, dati BLOB NOT NULL)")
    }
    override fun onUpgrade(db: SQLiteDatabase, da: Int, a: Int) {}

    private inline fun <T> tx(f: (SQLiteDatabase) -> T): T {
        val db = writableDatabase
        db.beginTransaction()
        try { return f(db).also { db.setTransactionSuccessful() } } finally { db.endTransaction() }
    }

    /* ------------------------------------------------------------ copia */

    private fun metti(db: SQLiteDatabase, v: Voce, aperta: Boolean) {
        val era = db.rawQuery("SELECT aperta FROM voci WHERE id = ?", arrayOf("${v.id}")).use { it.moveToFirst() && it.getInt(0) == 1 }
        db.insertWithOnConflict("voci", null, ContentValues().apply {
            put("id", v.id); put("slug", v.slug); put("creata", v.creata); put("aperta", if (aperta || era) 1 else 0); put("dati", cifra.chiudi(v.json.toString()))
        }, SQLiteDatabase.CONFLICT_REPLACE)
    }

    fun metti(v: Voce, aperta: Boolean = false) = tx { metti(it, v, aperta) }

    /** Una lettura completa da [dal] (secondi) in poi: cio' che il server non ha piu' si toglie anche qui. */
    fun riallinea(voci: List<Voce>, dal: Long) = tx { db ->
        val vive = voci.mapTo(HashSet()) { it.id }
        val morte = db.rawQuery("SELECT id FROM voci WHERE creata >= ?", arrayOf("$dal")).use { c ->
            buildList { while (c.moveToNext()) c.getLong(0).let { if (it !in vive) add(it) } } }
        morte.forEach { db.delete("voci", "id = ?", arrayOf("$it")) }
        voci.forEach { metti(db, it, false) }
    }

    /** Con la copia dei soli 90 giorni, le voci piu' vecchie restano solo se le si e' aperte. */
    fun sfoltisci(primaDi: Long) { writableDatabase.delete("voci", "creata < ? AND aperta = 0", arrayOf("$primaDi")) }

    fun togliVoce(slug: String) = tx { db -> db.delete("voci", "slug = ?", arrayOf(slug)); db.delete("copie", "chiave = ?", arrayOf("voce-$slug")); Unit }

    fun voci(dopo: Voce?, quante: Int): List<Voce> {
        val w = if (dopo == null) "" else "WHERE creata < ${dopo.creata} OR (creata = ${dopo.creata} AND id < ${dopo.id})"
        return readableDatabase.rawQuery("SELECT dati FROM voci $w ORDER BY creata DESC, id DESC LIMIT $quante", null).use { c ->
            buildList { while (c.moveToNext()) leggi(c.getBlob(0))?.let { add(Voce(it)) } } }
    }

    fun voce(slug: String): Voce? = readableDatabase.rawQuery("SELECT dati FROM voci WHERE slug = ? OR id = ?", arrayOf(slug, slug)).use { c ->
        if (c.moveToFirst()) leggi(c.getBlob(0))?.let(::Voce) else null }

    fun quante(): Int = readableDatabase.rawQuery("SELECT COUNT(*) FROM voci", null).use { it.moveToFirst(); it.getInt(0) }

    fun copia(chiave: String, j: JSONObject) {
        writableDatabase.insertWithOnConflict("copie", null, ContentValues().apply {
            put("chiave", chiave); put("quando", System.currentTimeMillis() / 1000); put("dati", cifra.chiudi(j.toString()))
        }, SQLiteDatabase.CONFLICT_REPLACE)
    }

    fun copia(chiave: String): Pair<JSONObject, Long>? = readableDatabase.rawQuery("SELECT dati, quando FROM copie WHERE chiave = ?", arrayOf(chiave)).use { c ->
        if (c.moveToFirst()) leggi(c.getBlob(0))?.let { it to c.getLong(1) } else null }

    fun togliCopia(chiave: String) { writableDatabase.delete("copie", "chiave = ?", arrayOf(chiave)) }
    fun togliModifiche() { writableDatabase.delete("copie", "chiave LIKE 'modifica-%'", null) }
    fun modificheSospese(): Int = readableDatabase.rawQuery("SELECT COUNT(*) FROM copie WHERE chiave LIKE 'modifica-%'", null).use { it.moveToFirst(); it.getInt(0) }

    /** Le voci sul telefono che piacciono a [f], dalla piu' recente. Vanno decifrate una a una. */
    fun quali(max: Int, f: (Voce) -> Boolean): List<Voce> = readableDatabase.rawQuery("SELECT dati FROM voci ORDER BY creata DESC, id DESC", null).use { c ->
        buildList { while (size < max && c.moveToNext()) leggi(c.getBlob(0))?.let(::Voce)?.let { if (f(it)) add(it) } } }

    /** Quando sono state scritte le voci fra due istanti, in secondi. */
    fun istanti(da: Long, a: Long): List<Long> = readableDatabase.rawQuery("SELECT creata FROM voci WHERE creata >= ? AND creata < ?", arrayOf("$da", "$a")).use { c ->
        buildList { while (c.moveToNext()) add(c.getLong(0)) } }

    private fun leggi(b: ByteArray): JSONObject? = try { JSONObject(cifra.apriTesto(b)) } catch (_: Exception) { null }

    fun svuotaCopia() {
        tx { db -> db.delete("voci", null, null); db.delete("copie", "chiave NOT LIKE 'modifica-%'", null) }   // le modifiche non salvate restano
        writableDatabase.execSQL("VACUUM")
        cartella("allegati").listFiles()?.forEach { it.delete() }
        Preferenze.ultimaCopia = 0; Preferenze.ultimaCompleta = 0
    }

    /** Spazio occupato dalla copia: archivio e allegati. */
    fun pesoCopia(): Long = ctx.getDatabasePath("snippet.db").length() + (cartella("allegati").listFiles()?.sumOf { it.length() } ?: 0)

    /* ------------------------------------------------------------- coda */

    private fun salva(d: DaInviare, db: SQLiteDatabase) {
        db.insertWithOnConflict("coda", null, ContentValues().apply {
            put("id", d.id); put("stato", d.stato.ordinal); put("scritta", d.scritta); put("dati", cifra.chiudi(d.json().toString()))
        }, SQLiteDatabase.CONFLICT_REPLACE)
    }

    fun salva(d: DaInviare) { tx { salva(d, it) }; cambi.value++ }

    fun coda(vararg stati: Stato): List<DaInviare> = readableDatabase.rawQuery(
        "SELECT id, stato, scritta, dati FROM coda WHERE stato IN (${stati.joinToString(",") { "${it.ordinal}" }}) ORDER BY scritta, id", null).use { c ->
        buildList { while (c.moveToNext()) leggi(c.getBlob(3))?.let { add(DaInviare.da(c.getString(0), Stato.entries[c.getInt(1)], c.getLong(2), it)) } } }

    /** La bozza, o una nuova. Ce n'e' una sola. */
    fun bozza(): DaInviare = coda(Stato.BOZZA).firstOrNull() ?: DaInviare(UUID.randomUUID().toString(), Stato.BOZZA, "", "", emptyList(), System.currentTimeMillis())

    fun togli(d: DaInviare) {
        writableDatabase.delete("coda", "id = ?", arrayOf(d.id))
        d.allegati.forEach { file(it).delete() }
        cambi.value++
    }

    fun file(a: AllegatoLocale) = File(cartella("coda"), a.file)
    fun nuovoFile(): File = File(cartella("coda"), UUID.randomUUID().toString())

    /** File rimasti senza voce, se l'app si e' chiusa mentre ne aggiungeva uno. */
    fun orfani() {
        val vivi = coda(*Stato.entries.toTypedArray()).flatMap { d -> d.allegati.map { it.file } }.toSet()
        val ieri = System.currentTimeMillis() - 86_400_000
        cartella("coda").listFiles()?.forEach { if (it.name !in vivi && it.lastModified() < ieri) it.delete() }
    }

    fun cartella(nome: String) = File(ctx.noBackupFilesDir, nome).apply { mkdirs() }

    fun tutto() {
        coda(*Stato.entries.toTypedArray()).forEach { togli(it) }
        cartella("coda").listFiles()?.forEach { it.delete() }
        writableDatabase.delete("coda", null, null)   // anche righe non piu' leggibili
        togliModifiche()
        svuotaCopia()
        cambi.value++
    }

    companion object {
        @Volatile private var uno: Magazzino? = null
        fun di(ctx: Context): Magazzino = uno ?: synchronized(this) { uno ?: Magazzino(ctx.applicationContext).also { uno = it } }
    }
}
