package io.github.indr1dc0ld.snippet

import org.junit.Assert.*
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.IOException
import java.time.LocalDate
import kotlin.random.Random

class BaseTest {
    @get:Rule val cartella = TemporaryFolder()
    private val c = Cifra(ByteArray(32) { it.toByte() })

    @Test fun testiCifrati() {
        val a = c.chiudi("caffè 🙂"); val b = c.chiudi("caffè 🙂")
        assertEquals("caffè 🙂", c.apriTesto(a))
        assertFalse(a.contentEquals(b))
        a[a.size - 1] = (a.last() + 1).toByte()
        assertThrows(Exception::class.java) { c.apri(a) }
        assertThrows(Exception::class.java) { Cifra(ByteArray(32)).apri(b) }
    }

    @Test fun fileCifrati() {
        for (n in listOf(0, 1, 65535, 65536, 65537, 131072, 300000)) {
            val dati = Random(n).nextBytes(n)
            val f = cartella.newFile()
            assertEquals(n.toLong(), c.chiudiFile(dati.inputStream(), f))
            c.Lettore(f).use { assertEquals(n.toLong(), it.lungo) }
            assertArrayEquals(dati, c.flusso(f).use { it.readBytes() })
            if (n > 70000) c.Lettore(f).use { l ->   // un salto, come fa un video
                val b = ByteArray(100); assertEquals(100, l.leggi(65600, b, 0, 100)); assertArrayEquals(dati.copyOfRange(65600, 65700), b)
                assertEquals(-1, l.leggi(n.toLong(), b, 0, 10))
            }
        }
    }

    @Test fun fileTroncoORimescolato() {
        val f = cartella.newFile()
        c.chiudiFile(ByteArray(200000).inputStream(), f)
        val b = f.readBytes(); val pezzo = 65536 + 16
        f.writeBytes(b.copyOf(20 + 2 * pezzo))            // manca la fine, a un confine esatto
        assertThrows(IOException::class.java) { c.flusso(f).use { it.readBytes() } }
        f.writeBytes(b.copyOf(20) + b.copyOfRange(20 + pezzo, 20 + 2 * pezzo) + b.copyOfRange(20, 20 + pezzo) + b.copyOfRange(20 + 2 * pezzo, b.size))
        assertThrows(IOException::class.java) { c.flusso(f).use { it.readBytes() } }
        assertThrows(TroppoGrande::class.java) { c.chiudiFile(ByteArray(200000).inputStream(), f, 199999) }
        assertFalse(f.exists())
    }

    @Test fun indirizzi() {
        assertEquals("https://esempio.org/snippet", indirizzo(" esempio.org/snippet/ "))
        assertEquals("https://esempio.org/snippet", indirizzo("https://Esempio.org/snippet/login.php?x=1"))
        assertEquals("https://esempio.org:8443", indirizzo("https://esempio.org:8443/"))
        assertEquals("http://10.0.2.2:8793/snippet", indirizzo("http://10.0.2.2:8793/snippet"))
        for (no in listOf("", "http://esempio.org", "ftp://esempio.org", "https://a:b@esempio.org", "non un indirizzo")) assertNull(no, indirizzo(no))
    }

    @Test fun esiti() {
        assertEquals(Esito.RIFIUTATA, esito("refused", 422))
        assertEquals(Esito.RIFIUTATA, esito("http", 413))
        assertEquals(Esito.SCOLLEGATO, esito("auth", 401))
        for ((k, h) in listOf("rete" to 0, "server" to 500, "http" to 200, "locked" to 429, "vecchia" to 404, "indirizzo" to 302)) assertEquals(k, Esito.RIPROVA, esito(k, h))
    }

    @Test fun giorni() {
        val oggi = LocalDate.of(2026, 12, 26)
        assertEquals("oggi", giorno("2026-12-26", oggi)); assertEquals("ieri", giorno("2026-12-25", oggi))
        assertEquals("martedì 3 marzo", giorno("2026-03-03", oggi)); assertEquals("domenica 28 dicembre 2025", giorno("2025-12-28", oggi))
    }

    private fun piatto(s: String) = pezzi(s).joinToString("|") { p ->
        p.testo + p.segni.joinToString("") { "<" + it.name.first() + ">" } + (p.via?.let { "→$it" } ?: "") + (p.voce?.let { "⇒$it" } ?: "") }

    @Test fun inLinea() {
        assertEquals("un |forte<G>| e un |piano<C>|.", piatto("un **forte** e un *piano*."))
        assertEquals("a |b <G>|c<G><C>| d<G>", piatto("a **b *c* d**"))
        assertEquals("nome_di_file e 2 * 3 * 4", piatto("nome_di_file e 2 * 3 * 4"))
        assertEquals("**no**<C>| |#tag<T>", piatto("`**no**` #tag"))
        assertEquals("qui→https://a.it/x_(y)|, |b.it/z→http://www.b.it/z|).", piatto("[qui](https://a.it/x_(y)), http://www.b.it/z)."))
        assertEquals("vedi |[[12]]⇒12| e [[boh]]", piatto("vedi [[12]] e [[boh]]"))
        assertEquals("a&#b C#x", piatto("a&#b C#x"))
    }

    @Test fun aBlocchi() {
        val b = blocchi("# Testa\nriga uno\nriga due\n\n- [ ] latte\n- [x] pane\n1. primo\n> cita\n> ancora\n\n> altra")
        assertEquals(listOf("Titolo", "Paragrafo", "Elenco", "Elenco", "Citazione", "Citazione"), b.map { it::class.simpleName })
        assertEquals(2, (b[1] as Blocco.Paragrafo).righe.size)
        assertEquals(listOf("☐ latte", "☑ pane"), (b[2] as Blocco.Elenco).punti.map { it.first().testo })
        assertTrue((b[3] as Blocco.Elenco).numerato)
        assertEquals(2, (b[4] as Blocco.Citazione).righe.size)
        assertTrue(blocchi(SENZA_TESTO).isEmpty())
    }

    @Test fun estratti() {
        assertEquals("corto" to false, estratto("corto", 10))
        val (s, t) = estratto("parola ".repeat(50), 100)
        assertTrue(t && s.endsWith(" …") && s.length <= 102)
    }

    @Test fun luoghiScrittiERiconosciuti() {
        assertEquals("Casa (45.4642, 9.1900)", luogoScritto(" Casa ", 45.46421, 9.19))
        assertEquals("-33.8600, 151.2100", luogoScritto("", -33.86, 151.21))
        assertEquals("Casa" to "45.4642, 9.1900", luogoDiviso("Casa (45.4642, 9.1900)"))
        assertEquals("" to "45.4642, 9.1900", luogoDiviso("45.4642, 9.1900"))
        assertEquals("Via Roma 12, 3" to "", luogoDiviso("Via Roma 12, 3"))
        val l = listOf(Luogo("Casa", listOf(45.4642 to 9.19)), Luogo("Bar", listOf(45.0 to 9.0, 45.4652 to 9.19)))
        assertEquals("Casa", vicino(l, 45.4643, 9.19)?.nome)
        assertEquals("Bar", vicino(l, 45.4651, 9.19)?.nome)
        assertNull(vicino(l, 45.4700, 9.19))
        assertEquals(111.2, metri(45.0, 9.0, 45.001, 9.0), .2)
    }

    @Test fun daAltreApp() {
        assertEquals("a\n\nb", accoda("a \n", " b"))
        assertEquals("b", accoda("", "b"))
        assertEquals("a", accoda("a", "  "))
    }

    @Test fun prossimoAvviso() {
        val z = java.time.ZoneId.of("Europe/Rome")
        fun q(s: String) = java.time.LocalDateTime.parse(s).atZone(z)
        assertEquals(q("2026-12-26T21:00"), prossima(21 * 60, q("2026-12-26T20:59")))
        assertEquals(q("2026-12-27T21:00"), prossima(21 * 60, q("2026-12-26T21:00")))
        assertEquals(q("2027-01-01T00:05"), prossima(5, q("2026-12-31T23:59")))
        assertEquals(q("2026-03-29T03:30"), prossima(150, q("2026-03-29T01:00")))   // le 2:30 quel giorno non esistono
    }

    @Test fun ancheIlSoloUmoreEUnaVoce() {
        val d = DaInviare("x", Stato.BOZZA, " ", "", emptyList(), 0)
        assertTrue(d.vuota); assertFalse(d.copy(umore = 3).vuota); assertFalse(d.copy(luogo = "Casa").vuota)
        val v = d.copy(umore = 2, luogo = "Casa (45.4642, 9.1900)")
        assertEquals("Umore: giù", senzaTesto(v)); assertEquals("Luogo: Casa", senzaTesto(v.copy(umore = 0)))
    }

    @Test fun cercareSulTelefono() {
        assertEquals(listOf("caffe", "l", "alba") to false, paroleCercate("caffè l'alba"))
        assertEquals(listOf("mare") to true, paroleCercate("tag:lavoro mare persona:\"Mario Rossi\" da:2026"))
        assertEquals(listOf("alle", "ore", "da") to false, paroleCercate("alle ore: da"))
        val v = "Perché\nUn CAFFÈ al porto\n\nmare"
        assertTrue(contiene(v, listOf("caffe", "perche", "mare")))
        assertFalse(contiene(v, listOf("caffe", "lago")))
        assertFalse(contiene(v, emptyList()))
    }

    @Test fun trattiTrovati() {
        assertEquals(listOf("il " to false, "mare" to true, " calmo" to false), tratti("il \u0002mare\u0003 calmo"))
        assertEquals(listOf("mare" to true), tratti("\u0002mare"))
        assertEquals("persona:\"Mario Rossi\"", filtro("persona", "Mario Rossi"))
        assertEquals("luogo:casa", filtro("luogo", "casa"))
    }

    @Test fun filtriSulTelefono() {
        val v = { f: Map<String, String> -> passa(f, "2026-12-24", listOf("mare")) }
        assertTrue(v(mapOf("from" to "2026-12-24", "to" to "2026-12-24")))
        assertFalse(v(mapOf("to" to "2026-12-23")))
        assertTrue(v(mapOf("tag" to "mare", "archived" to "all")))
        assertFalse(v(mapOf("photo" to "1")))
        assertFalse(passa(emptyMap(), "2026-12-24", emptyList(), archiviata = true))
        assertFalse(filtriLocali(mapOf("person" to "3")))
    }

    @Test fun periodiVicini() {
        assertEquals(mapOf("from" to "2027-01-01", "to" to "2027-01-01"), periodoVicino(mapOf("from" to "2026-12-31", "to" to "2026-12-31"), 1))
        assertEquals(mapOf("from" to "2028-02-01", "to" to "2028-02-29"), periodoVicino(mapOf("from" to "2028-03-01", "to" to "2028-03-31"), -1))
        assertNull(periodoVicino(mapOf("from" to "2026-12-01", "to" to "2026-12-30"), 1))
        assertNull(periodoVicino(mapOf("tag" to "mare"), 1))
    }

    @Test fun elencoAccantoAllaVoce() {
        val giorno = Schermata.Elenco("x", mapOf("from" to "2026-12-24")); val a = Schermata.Leggi("a"); val b = Schermata.Leggi("b")
        assertEquals(emptyList<Schermata>(), senzaDettagli(listOf(a, Schermata.Modifica("a", "", ""))))
        assertEquals(listOf(giorno), senzaDettagli(listOf(giorno, a, b, Schermata.Cronologia("b"))))
        assertEquals(listOf(a, giorno), senzaDettagli(listOf(a, giorno)))   // da un tag della voce si torna alla voce
    }

    /** Le soglie WCAG AA: 4,5 per il testo, 3 per i bordi dei comandi. */
    @Test fun contrasto() {
        fun lum(c: androidx.compose.ui.graphics.Color): Double {
            fun f(x: Float) = x.toDouble().let { if (it <= .04045) it / 12.92 else Math.pow((it + .055) / 1.055, 2.4) }
            return .2126 * f(c.red) + .7152 * f(c.green) + .0722 * f(c.blue)
        }
        fun fra(a: androidx.compose.ui.graphics.Color, b: androidx.compose.ui.graphics.Color): Double { val x = lum(a); val y = lum(b); return (maxOf(x, y) + .05) / (minOf(x, y) + .05) }
        for (t in listOf(CHIARO, SCURO)) {
            for (sfondo in listOf(t.carta, t.foglio)) {
                for ((n, c) in listOf("inchiostro" to t.inchiostro, "tenue" to t.tenue, "link" to t.link, "rosso" to t.rosso)) assertTrue("$n, scuro=${t.scuro}: ${fra(c, sfondo)}", fra(c, sfondo) >= 4.5)
                assertTrue("comando, scuro=${t.scuro}: ${fra(t.comando, sfondo)}", fra(t.comando, sfondo) >= 3)
            }
            assertTrue("pulsante, scuro=${t.scuro}", fra(t.suRosso, t.rosso) >= 4.5)
            assertTrue("evidenza, scuro=${t.scuro}", fra(t.inchiostro, t.evidenza) >= 4.5)
        }
    }
}
