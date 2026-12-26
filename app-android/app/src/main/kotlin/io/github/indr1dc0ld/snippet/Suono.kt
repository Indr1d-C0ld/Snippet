package io.github.indr1dc0ld.snippet

import android.content.Context
import android.media.MediaDataSource
import android.media.MediaPlayer
import android.media.MediaRecorder
import android.os.Build
import android.os.SystemClock
import java.io.File

/**
 * Registra un vocale. OGG/Opus da Android 10, come i vocali di Telegram: se l'app si chiude a meta',
 * quello che c'e' si ascolta lo stesso. Prima, AAC. In chiaro solo mentre si registra.
 */
class Registratore(ctx: Context, cartella: File) {
    private val opus = Build.VERSION.SDK_INT >= 29
    val file = File(cartella, "${System.currentTimeMillis()}.${if (opus) "ogg" else "m4a"}")
    private val inizio: Long
    private var fine = 0L
    @Suppress("DEPRECATION")
    private val r = if (Build.VERSION.SDK_INT >= 31) MediaRecorder(ctx) else MediaRecorder()

    init {
        try {
            r.setAudioSource(MediaRecorder.AudioSource.MIC)
            if (opus) { r.setOutputFormat(MediaRecorder.OutputFormat.OGG); r.setAudioEncoder(MediaRecorder.AudioEncoder.OPUS); r.setAudioSamplingRate(48000); r.setAudioEncodingBitRate(32000) }
            else { r.setOutputFormat(MediaRecorder.OutputFormat.MPEG_4); r.setAudioEncoder(MediaRecorder.AudioEncoder.AAC); r.setAudioSamplingRate(44100); r.setAudioEncodingBitRate(64000) }
            r.setAudioChannels(1)
            r.setOutputFile(file)
            r.prepare(); r.start()
        } catch (e: Exception) { r.release(); file.delete(); throw e }
        inizio = SystemClock.elapsedRealtime()
    }

    val secondi: Int get() = (((if (fine > 0) fine else SystemClock.elapsedRealtime()) - inizio) / 1000).toInt()
    /** Da 0 a 1. */
    fun volume(): Float = try { (kotlin.math.sqrt(r.maxAmplitude / 32767f)).coerceIn(0f, 1f) } catch (_: Exception) { 0f }

    fun ferma(): Boolean {
        fine = SystemClock.elapsedRealtime()
        val bene = try { r.stop(); true } catch (_: RuntimeException) { false }
        r.release()
        return bene && fine - inizio > 700
    }
}

/** Un file cifrato letto dal lettore multimediale senza mai scriverlo in chiaro. */
class Sorgente(cifra: Cifra, f: File) : MediaDataSource() {
    private val l = cifra.Lettore(f)
    @Synchronized override fun readAt(position: Long, buffer: ByteArray, offset: Int, size: Int) = l.leggi(position, buffer, offset, size)
    override fun getSize() = l.lungo
    @Synchronized override fun close() = l.close()
}

fun lettore(cifra: Cifra, f: File): MediaPlayer = MediaPlayer().apply { try { setDataSource(Sorgente(cifra, f)) } catch (e: Exception) { release(); throw e } }
