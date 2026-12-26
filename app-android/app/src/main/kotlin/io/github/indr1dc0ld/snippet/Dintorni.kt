package io.github.indr1dc0ld.snippet

import android.annotation.SuppressLint
import android.content.Context
import android.location.Location
import android.location.LocationManager
import android.os.Build
import android.os.CancellationSignal
import androidx.core.content.ContextCompat
import androidx.core.location.LocationManagerCompat
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withTimeoutOrNull
import kotlin.coroutines.resume

/** Oltre, in metri, il punto direbbe un posto dove non si e' stati. */
const val PRECISA = 250f

/** La posizione, chiesta ad Android e una volta sola: la prima precisa, o la migliore arrivata in meno di un minuto. */
@SuppressLint("MissingPermission")   // il permesso lo chiede chi chiama
suspend fun posizione(ctx: Context): Location? {
    val m = ctx.getSystemService(LocationManager::class.java)
    val vie = buildList {
        if (Build.VERSION.SDK_INT >= 31) add(LocationManager.FUSED_PROVIDER)
        add(LocationManager.NETWORK_PROVIDER); add(LocationManager.GPS_PROVIDER)
    }.filter { try { it in m.allProviders && m.isProviderEnabled(it) } catch (_: Exception) { false } }
    var migliore: Location? = null
    withTimeoutOrNull(55_000) { for (v in vie) {
        val l = try { suspendCancellableCoroutine<Location?> { c ->
            val basta = CancellationSignal()
            c.invokeOnCancellation { basta.cancel() }
            LocationManagerCompat.getCurrentLocation(m, v, basta, ContextCompat.getMainExecutor(ctx)) { x: Location? -> if (c.isActive) c.resume(x) }
        } } catch (_: SecurityException) { null }
        if (l != null && l.accuracy < (migliore?.accuracy ?: Float.MAX_VALUE)) migliore = l
        if (l != null && l.accuracy <= PRECISA) break
    } }
    return migliore
}
