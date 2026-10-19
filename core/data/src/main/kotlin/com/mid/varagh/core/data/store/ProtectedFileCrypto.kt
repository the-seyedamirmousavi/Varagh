package com.mid.varagh.core.data.store

import java.io.DataInputStream
import java.io.DataOutputStream
import java.io.File
import java.io.IOException
import java.io.InputStream
import java.io.OutputStream
import java.security.GeneralSecurityException
import java.security.SecureRandom
import javax.crypto.Cipher
import javax.crypto.CipherInputStream
import javax.crypto.CipherOutputStream
import javax.crypto.spec.IvParameterSpec
import javax.crypto.spec.SecretKeySpec

/** Wraps the per-file data key with a key that never leaves secure hardware (Android Keystore in the app). */
interface KeyWrapper {
    fun wrap(dataKey: ByteArray): ByteArray
    fun unwrap(wrapped: ByteArray): ByteArray
}

/**
 * Encryption at rest for books downloaded from the store.
 *
 * Every file gets its own random AES-256 data key and CTR nonce. The data key is wrapped by the
 * [KeyWrapper] and stored in the file header, so the file is useless without the Keystore key of
 * this app on this device: copying it off the phone, a backup or `adb pull` yields only ciphertext.
 * Integrity is not this layer's job: the SHA-256 the server announces is verified on the plaintext
 * before it is encrypted, and again whenever the file is imported.
 *
 * Layout: "VRGP" | version(1) | wrappedLength(2) | wrappedKey | ctrIv(16) | plainLength(8) | ciphertext
 */
class ProtectedFileCrypto(
    private val wrapper: KeyWrapper,
    private val random: SecureRandom = SecureRandom(),
) {

    /** Encrypts [plain] into [target] (written to a temporary file first, then moved into place). */
    fun encrypt(plain: File, target: File) {
        val dataKey = ByteArray(KEY_BYTES).also(random::nextBytes)
        val iv = ByteArray(IV_BYTES).also(random::nextBytes)
        val wrapped = wrapper.wrap(dataKey)
        val partial = File(target.parentFile, target.name + ".enc")
        try {
            partial.outputStream().buffered().use { raw ->
                DataOutputStream(raw).apply {
                    write(MAGIC)
                    writeByte(VERSION)
                    writeShort(wrapped.size)
                    write(wrapped)
                    write(iv)
                    writeLong(plain.length())
                    flush()
                }
                val cipher = Cipher.getInstance(TRANSFORMATION).apply {
                    init(Cipher.ENCRYPT_MODE, SecretKeySpec(dataKey, "AES"), IvParameterSpec(iv))
                }
                CipherOutputStream(raw, cipher).use { out -> plain.inputStream().use { it.copyTo(out, BUFFER) } }
            }
            if (!partial.renameTo(target)) throw IOException("Could not finalise the protected file")
        } finally {
            partial.delete()
            dataKey.fill(0)
        }
    }

    /** Streams the decrypted content of [source] into [out]. Throws [IOException] for damaged or foreign files. */
    fun decrypt(source: File, out: OutputStream) {
        source.inputStream().buffered().use { raw ->
            val header = readHeader(raw)
            val dataKey = try {
                wrapper.unwrap(header.wrappedKey)
            } catch (e: GeneralSecurityException) {
                throw IOException("This file was protected with a different key", e)
            }
            try {
                val cipher = Cipher.getInstance(TRANSFORMATION).apply {
                    init(Cipher.DECRYPT_MODE, SecretKeySpec(dataKey, "AES"), IvParameterSpec(header.iv))
                }
                val copied = CipherInputStream(raw, cipher).use { it.copyTo(out, BUFFER) }
                if (copied != header.plainLength) throw IOException("Protected file is truncated or damaged")
            } finally {
                dataKey.fill(0)
            }
        }
    }

    /** The size of the original PDF, read from the header only. */
    fun plainLength(source: File): Long = source.inputStream().buffered().use { readHeader(it).plainLength }

    private class Header(val wrappedKey: ByteArray, val iv: ByteArray, val plainLength: Long)

    private fun readHeader(input: InputStream): Header {
        val data = DataInputStream(input)
        val magic = ByteArray(MAGIC.size)
        data.readFully(magic)
        if (!magic.contentEquals(MAGIC)) throw IOException("Not a protected Varagh file")
        if (data.readUnsignedByte() != VERSION) throw IOException("Unsupported protected file version")
        val wrapped = ByteArray(data.readUnsignedShort()).also(data::readFully)
        val iv = ByteArray(IV_BYTES).also(data::readFully)
        return Header(wrapped, iv, data.readLong())
    }

    companion object {
        private val MAGIC = byteArrayOf('V'.code.toByte(), 'R'.code.toByte(), 'G'.code.toByte(), 'P'.code.toByte())
        private const val VERSION = 1
        private const val KEY_BYTES = 32
        private const val IV_BYTES = 16
        private const val BUFFER = 64 * 1024
        private const val TRANSFORMATION = "AES/CTR/NoPadding"
    }
}
