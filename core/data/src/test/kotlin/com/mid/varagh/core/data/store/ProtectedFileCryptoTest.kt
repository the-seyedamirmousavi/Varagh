package com.mid.varagh.core.data.store

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.ByteArrayOutputStream
import java.io.File
import java.io.IOException
import java.security.GeneralSecurityException
import java.security.SecureRandom
import javax.crypto.Cipher
import javax.crypto.spec.GCMParameterSpec
import javax.crypto.spec.SecretKeySpec

class ProtectedFileCryptoTest {

    @get:Rule
    val tmp = TemporaryFolder()

    /** Stands in for the Android Keystore: an AES-GCM key held in memory. */
    private class InMemoryWrapper(keyBytes: ByteArray = ByteArray(32).also(SecureRandom()::nextBytes)) : KeyWrapper {
        private val key = SecretKeySpec(keyBytes, "AES")
        override fun wrap(dataKey: ByteArray): ByteArray {
            val iv = ByteArray(12).also(SecureRandom()::nextBytes)
            val c = Cipher.getInstance("AES/GCM/NoPadding").apply { init(Cipher.ENCRYPT_MODE, key, GCMParameterSpec(128, iv)) }
            return iv + c.doFinal(dataKey)
        }

        override fun unwrap(wrapped: ByteArray): ByteArray {
            val c = Cipher.getInstance("AES/GCM/NoPadding").apply {
                init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, wrapped.copyOfRange(0, 12)))
            }
            return c.doFinal(wrapped.copyOfRange(12, wrapped.size)) // throws GeneralSecurityException for a foreign key
        }
    }

    private fun pdf(size: Int): File = tmp.newFile().apply {
        writeBytes("%PDF-1.7\n".toByteArray() + ByteArray(size) { (it % 251).toByte() })
    }

    private fun decrypted(crypto: ProtectedFileCrypto, file: File): ByteArray =
        ByteArrayOutputStream().also { crypto.decrypt(file, it) }.toByteArray()

    @Test
    fun `a file survives the round trip, including sizes that are not block aligned`() {
        val crypto = ProtectedFileCrypto(InMemoryWrapper())
        for (size in listOf(0, 1, 15, 16, 17, 4096, 1_000_003)) {
            val plain = pdf(size)
            val protected = File(tmp.root, "p$size.vpdf")
            crypto.encrypt(plain, protected)
            assertArrayEquals("size $size", plain.readBytes(), decrypted(crypto, protected))
            assertEquals(plain.length(), crypto.plainLength(protected))
        }
    }

    @Test
    fun `the protected file reveals nothing and differs on every encryption`() {
        val crypto = ProtectedFileCrypto(InMemoryWrapper())
        val plain = pdf(50_000)
        val a = File(tmp.root, "a.vpdf").also { crypto.encrypt(plain, it) }
        val b = File(tmp.root, "b.vpdf").also { crypto.encrypt(plain, it) }
        assertFalse(String(a.readBytes(), Charsets.ISO_8859_1).contains("%PDF-"))
        assertFalse("a PDF header never appears in the ciphertext", a.readBytes().toList().windowed(5).any { it.toByteArray().contentEquals("%PDF-".toByteArray()) })
        assertNotEquals("fresh key and nonce per file", a.readBytes().toList(), b.readBytes().toList())
        assertEquals("only the temporary name is used while writing", listOf("a.vpdf", "b.vpdf").sorted(), tmp.root.list()!!.filter { it.endsWith(".vpdf") }.sorted())
        assertNull(tmp.root.list()!!.firstOrNull { it.endsWith(".enc") })
    }

    @Test
    fun `a different key cannot read the file`() {
        val plain = pdf(2_000)
        val protected = File(tmp.root, "x.vpdf")
        ProtectedFileCrypto(InMemoryWrapper()).encrypt(plain, protected)
        val other = ProtectedFileCrypto(InMemoryWrapper())
        val error = runCatching { decrypted(other, protected) }.exceptionOrNull()
        assertTrue("expected an IOException, got $error", error is IOException)
        assertTrue(error!!.cause is GeneralSecurityException)
    }

    @Test
    fun `foreign, truncated and damaged files are rejected`() {
        val crypto = ProtectedFileCrypto(InMemoryWrapper())
        val notProtected = pdf(500)
        assertTrue(runCatching { decrypted(crypto, notProtected) }.exceptionOrNull() is IOException)

        val protected = File(tmp.root, "t.vpdf").also { crypto.encrypt(pdf(10_000), it) }
        val truncated = File(tmp.root, "short.vpdf").apply { writeBytes(protected.readBytes().copyOf(protected.length().toInt() - 100)) }
        assertTrue(runCatching { decrypted(crypto, truncated) }.exceptionOrNull() is IOException)

        val header = File(tmp.root, "bad-header.vpdf").apply { writeBytes(protected.readBytes().also { it[10] = (it[10] + 1).toByte() }) }
        assertTrue("a damaged wrapped key is detected", runCatching { decrypted(crypto, header) }.exceptionOrNull() is IOException)
    }
}
