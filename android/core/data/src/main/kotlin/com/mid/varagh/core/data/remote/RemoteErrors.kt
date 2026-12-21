package com.mid.varagh.core.data.remote

import com.mid.varagh.core.domain.VaraghException
import com.mid.varagh.core.network.model.ErrorDto
import kotlinx.coroutines.CancellationException
import kotlinx.serialization.json.Json
import retrofit2.HttpException
import java.io.IOException

private val errorJson = Json { ignoreUnknownKeys = true }

/**
 * Runs an API call and translates failures into [VaraghException]s the UI can explain:
 * no connection / timeouts -> Network, 401 -> Unauthorized, 404 -> NotFound,
 * 400/409/422/429 -> Rejected (with the server's message), anything else -> Server.
 */
internal suspend fun <T> apiCall(block: suspend () -> T): T = try {
    block()
} catch (e: CancellationException) {
    throw e
} catch (e: VaraghException) {
    throw e
} catch (e: HttpException) {
    throw e.toVaraghException()
} catch (e: IOException) {
    throw VaraghException.Network(e)
} catch (e: kotlinx.serialization.SerializationException) {
    // The server answered with something we don't understand.
    throw VaraghException.Server(code = 0, cause = e)
}

private fun HttpException.toVaraghException(): VaraghException {
    val code = code()
    // The error body is read once; it carries {message, code}.
    val body = runCatching {
        response()?.errorBody()?.string()?.let { errorJson.decodeFromString(ErrorDto.serializer(), it) }
    }.getOrNull()
    // The server's own reason (a code like EMPTY_FILE, never a token): screens often show only "something went wrong".
    runCatching { android.util.Log.w("VaraghApi", "HTTP $code ${body?.code ?: "-"}: ${body?.message ?: ""}") }
    return when (code) {
        401 -> VaraghException.Unauthorized(this)
        403 -> VaraghException.Forbidden(body?.code, body?.message)
        404 -> VaraghException.NotFound("Resource", body?.code)
        400, 409, 422, 429 -> VaraghException.Rejected(code, body?.message, body?.code)
        else -> VaraghException.Server(code, this)
    }
}
