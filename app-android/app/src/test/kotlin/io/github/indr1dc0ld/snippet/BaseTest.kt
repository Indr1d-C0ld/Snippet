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
}
