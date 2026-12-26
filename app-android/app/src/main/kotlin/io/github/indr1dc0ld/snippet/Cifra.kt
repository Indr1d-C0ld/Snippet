package io.github.indr1dc0ld.snippet

import java.io.File
import java.io.IOException
import java.io.InputStream
import java.io.OutputStream
import java.io.RandomAccessFile
import java.nio.ByteBuffer
import java.security.SecureRandom
import javax.crypto.AEADBadTagException
import javax.crypto.Cipher
import javax.crypto.Mac
import javax.crypto.spec.GCMParameterSpec
import javax.crypto.spec.SecretKeySpec

/**
 * Tutto cio' che l'app tiene sul telefono e' cifrato con AES-256-GCM. Qui la parte che non dipende
 * da Android; la chiave la da' [Chiave].
 *
 * Testi: un nonce casuale, poi il testo cifrato.
 * File: «SNP1», 16 byte casuali da cui si ricava la chiave di quel file, poi pezzi da 64 kB. Il
 * nonce e' il numero del pezzo piu' un segno sull'ultimo: un file tronco o rimescolato non si apre,
 * e di un video si legge solo il pezzo che serve.
 */
class Cifra(private val chiave: ByteArray) {
    init { require(chiave.size == 32) }

    fun chiudi(dati: ByteArray): ByteArray {
        val nonce = ByteArray(12).also { caso.nextBytes(it) }
        return nonce + gcm(Cipher.ENCRYPT_MODE, chiave, nonce).doFinal(dati)
    }

    fun apri(dati: ByteArray): ByteArray {
        if (dati.size < 28) throw IOException("dati troppo corti")
        return gcm(Cipher.DECRYPT_MODE, chiave, dati.copyOf(12)).doFinal(dati, 12, dati.size - 12)
    }

    fun chiudi(testo: String) = chiudi(testo.toByteArray(Charsets.UTF_8))
    fun apriTesto(dati: ByteArray) = String(apri(dati), Charsets.UTF_8)

    private fun delFile(sale: ByteArray): ByteArray =
        Mac.getInstance("HmacSHA256").run { init(SecretKeySpec(chiave, "HmacSHA256")); update("file".toByteArray()); doFinal(sale) }

    /** Cifra [da] in [a]. Restituisce i byte letti; oltre [massimo] si ferma con un errore. */
    fun chiudiFile(da: InputStream, a: File, massimo: Long = Long.MAX_VALUE): Long {
        val sale = ByteArray(16).also { caso.nextBytes(it) }
        val k = delFile(sale)
        var tot = 0L
        try {
            a.outputStream().buffered().use { o ->
                o.write(FIRMA); o.write(sale)
                var ora = leggiPezzo(da)
                var n = 0L
                while (true) {
                    tot += ora.size
                    if (tot > massimo) throw TroppoGrande()
                    val dopo = if (ora.size == PEZZO) leggiPezzo(da) else ByteArray(0)
                    val ultimo = dopo.isEmpty()
                    o.write(gcm(Cipher.ENCRYPT_MODE, k, nonce(n, ultimo)).doFinal(ora))
                    if (ultimo) break
                    ora = dopo; n++
                }
            }
        } catch (e: Exception) { a.delete(); throw e }
        return tot
    }

    /** Lettura a caso di un file cifrato, un pezzo in memoria per volta. */
    inner class Lettore(f: File) : AutoCloseable {
        private val r = RandomAccessFile(f, "r")
        private val k: ByteArray
        private val pezzi: Long
        val lungo: Long
        private var quale = -1L
        private var dati = ByteArray(0)

        init {
            val testa = ByteArray(TESTA)
            try { r.readFully(testa) } catch (e: IOException) { r.close(); throw e }
            if (!testa.copyOf(4).contentEquals(FIRMA)) { r.close(); throw IOException("non e' un file di Snippet") }
            k = delFile(testa.copyOfRange(4, TESTA))
            val corpo = r.length() - TESTA
            pezzi = (corpo + PEZZO + CODA - 1) / (PEZZO + CODA)
            if (pezzi < 1 || corpo - (pezzi - 1) * (PEZZO + CODA) < CODA) { r.close(); throw IOException("file tronco") }
            lungo = corpo - pezzi * CODA
        }

        fun leggi(pos: Long, in_: ByteArray, da: Int, quanti: Int): Int {
            if (pos >= lungo) return -1
            if (quanti <= 0) return 0
            val p = pos / PEZZO
            if (p != quale) {
                val inizio = TESTA + p * (PEZZO + CODA)
                val b = ByteArray(minOf((PEZZO + CODA).toLong(), r.length() - inizio).toInt())
                r.seek(inizio); r.readFully(b)
                dati = try { gcm(Cipher.DECRYPT_MODE, k, nonce(p, p == pezzi - 1)).doFinal(b) }
                       catch (e: AEADBadTagException) { throw IOException("file alterato", e) }
                quale = p
            }
            val qui = (pos % PEZZO).toInt()
            val n = minOf(quanti, dati.size - qui)
            System.arraycopy(dati, qui, in_, da, n)
            return n
        }

        fun flusso(): InputStream = object : InputStream() {
            private var pos = 0L
            override fun read(): Int { val b = ByteArray(1); return if (read(b, 0, 1) < 0) -1 else b[0].toInt() and 255 }
            override fun read(b: ByteArray, off: Int, len: Int): Int = leggi(pos, b, off, len).also { if (it > 0) pos += it }
            override fun close() = this@Lettore.close()
        }

        override fun close() = r.close()
    }

    fun flusso(f: File): InputStream = Lettore(f).flusso()

    companion object {
        const val PEZZO = 65536
        const val CODA = 16
        private val FIRMA = "SNP1".toByteArray()
        private const val TESTA = 20
        private val caso = SecureRandom()

        private fun nonce(n: Long, ultimo: Boolean): ByteArray = ByteBuffer.allocate(12).putLong(n).putInt(if (ultimo) 1 else 0).array()
        private fun gcm(modo: Int, k: ByteArray, nonce: ByteArray): Cipher =
            Cipher.getInstance("AES/GCM/NoPadding").apply { init(modo, SecretKeySpec(k, "AES"), GCMParameterSpec(128, nonce)) }

        private fun leggiPezzo(da: InputStream): ByteArray {
            val b = ByteArray(PEZZO); var n = 0
            while (n < PEZZO) { val l = da.read(b, n, PEZZO - n); if (l < 0) break; n += l }
            return if (n == PEZZO) b else b.copyOf(n)
        }
    }
}

class TroppoGrande : IOException("file troppo grande")
