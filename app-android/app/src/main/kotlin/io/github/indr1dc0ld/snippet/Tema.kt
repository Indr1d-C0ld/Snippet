package io.github.indr1dc0ld.snippet

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.role
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

/*
 * «Quaderno», la veste del sito (webapp/assets/style.css): carta, inchiostro blu, il rosso del
 * margine. Il testo delle voci ha le grazie; comandi e dati no.
 */
class Tavolozza(val scuro: Boolean, val carta: Color, val foglio: Color, val inchiostro: Color, val tenue: Color,
                val riga: Color, val comando: Color, val link: Color, val rosso: Color, val suRosso: Color, val margine: Color, val evidenza: Color)

private fun c(v: Long) = Color(0xFF000000 or v)
val CHIARO = Tavolozza(false, c(0xfbfcfd), c(0xffffff), c(0x1a2350), c(0x56648a), c(0xc6d3ea), c(0x7d8db6), c(0x2a45b0), c(0xc4213d), c(0xffffff), c(0xeb9aa6), c(0xffe9a3))
val SCURO = Tavolozza(true, c(0x12162a), c(0x191f38), c(0xdfe5f8), c(0x9ba7cd), c(0x303a60), c(0x6573a3), c(0xa3b6ff), c(0xff8595), c(0x12162a), c(0x83394b), c(0x5d4c12))

val LocalTema = staticCompositionLocalOf { CHIARO }

/** Il carattere delle voci: su Android quello con le grazie e' Noto Serif, lo stesso scelto dal sito. */
val StileVoce = TextStyle(fontFamily = FontFamily.Serif, fontSize = 17.sp, lineHeight = 27.sp)

@Composable
fun temaAttivo(): Tavolozza = when (Preferenze.tema) { "chiaro" -> CHIARO; "scuro" -> SCURO; else -> if (isSystemInDarkTheme()) SCURO else CHIARO }

@Composable
fun SnippetTema(t: Tavolozza, contenuto: @Composable () -> Unit) {
    val schema = (if (t.scuro) darkColorScheme() else lightColorScheme()).copy(
        primary = t.rosso, onPrimary = t.suRosso, primaryContainer = t.foglio, onPrimaryContainer = t.rosso,
        secondary = t.link, onSecondary = t.foglio, secondaryContainer = t.riga, onSecondaryContainer = t.inchiostro,
        tertiary = t.link, onTertiary = t.foglio, background = t.carta, onBackground = t.inchiostro, surface = t.carta, onSurface = t.inchiostro,
        surfaceVariant = t.foglio, onSurfaceVariant = t.tenue, surfaceTint = t.carta,
        surfaceContainerLowest = t.foglio, surfaceContainerLow = t.foglio, surfaceContainer = t.foglio, surfaceContainerHigh = t.foglio, surfaceContainerHighest = t.foglio,
        outline = t.comando, outlineVariant = t.riga, error = t.rosso, onError = t.suRosso,
        inverseSurface = t.inchiostro, inverseOnSurface = t.carta, inversePrimary = t.margine)
    fun s(sp: Int, riga: Int, peso: FontWeight = FontWeight.Normal, f: FontFamily = FontFamily.SansSerif) = TextStyle(fontFamily = f, fontSize = sp.sp, lineHeight = riga.sp, fontWeight = peso)
    val b = FontWeight.Bold; val g = FontFamily.Serif
    val tipi = Typography(
        displayLarge = s(36, 44, b, g), displayMedium = s(32, 40, b, g), displaySmall = s(29, 36, b, g),
        headlineLarge = s(29, 36, b, g), headlineMedium = s(24, 31, b, g), headlineSmall = s(21, 28, b, g),
        titleLarge = s(20, 27, b, g), titleMedium = s(16, 22, FontWeight.SemiBold), titleSmall = s(14, 20, FontWeight.SemiBold),
        bodyLarge = s(16, 24), bodyMedium = s(14, 21), bodySmall = s(13, 18), labelLarge = s(15, 20, FontWeight.SemiBold), labelMedium = s(13, 17), labelSmall = s(12, 16))
    val r = RoundedCornerShape(3.dp)
    MaterialTheme(schema, shapes = Shapes(r, r, r, r, RoundedCornerShape(6.dp)), typography = tipi) {
        CompositionLocalProvider(LocalTema provides t, LocalContentColor provides t.inchiostro, content = contenuto)
    }
}

/** Un'icona del sito, 16 x 16. Ogni pixel occupa un numero intero di punti dello schermo. */
@Composable
fun Ico(nome: String, descr: String? = null, lato: Dp = 24.dp, colore: Color = LocalContentColor.current, rosso: Color = LocalTema.current.rosso) {
    val d = ICONE.getValue(nome)
    Canvas(Modifier.size(lato).then(if (descr != null) Modifier.semantics { contentDescription = descr; role = Role.Image } else Modifier)) {
        val p = maxOf(1, (size.minDimension / 16f + .02f).toInt()).toFloat()
        val x0 = ((size.width - 16 * p) / 2).toInt().toFloat(); val y0 = ((size.height - 16 * p) / 2).toInt().toFloat()
        var i = 0
        while (i < 256) {
            val s = d[i]
            var n = 1
            while ((i + n) % 16 != 0 && d[i + n] == s) n++   // un tratto solo, senza fessure
            if (s != '.') drawRect(when (s) { '+' -> rosso; 'o' -> colore.copy(alpha = colore.alpha * .45f); else -> colore },
                Offset(x0 + i % 16 * p, y0 + i / 16 * p), Size(n * p, p))
            i += n
        }
    }
}
