package com.burncomputers.note20cam

import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageInstaller
import android.os.Build
import android.util.Base64
import android.util.Log
import android.widget.Toast
import org.json.JSONObject
import java.io.ByteArrayOutputStream
import java.io.File
import java.io.InputStream
import java.math.BigInteger
import java.net.HttpURLConnection
import java.net.URL
import java.security.KeyFactory
import java.security.MessageDigest
import java.security.Signature
import java.security.spec.RSAPublicKeySpec

/**
 * Burn Updates client for Android — same system and rules as the Burn PC apps (Burn-Updater.ps1):
 *  - manifest:  https://www.burncomputers.co.za/updates/manifest.json  (+ manifest.sig)
 *  - signature: RSA-3072 / SHA-256 (PKCS#1 v1.5) with the Burn public key embedded below
 *  - HTTPS only, exact size + SHA-256 check, never downgrade
 *  - Android additionally refuses any APK not signed with this app's own key.
 *
 * Manual only: nothing here runs unless the user taps "Check for updates".
 * This is the ONLY place the app uses the internet.
 */
object BurnUpdates {
    private const val TAG = "BurnUpdates"
    const val APP_ID = "note20cam"
    private const val BASE = "https://www.burncomputers.co.za/updates"

    // pubkey-burn.xml (public half of the Burn Updates signing key)
    private const val MODULUS_B64 =
        "vqwv/+Fj+sIVn1RSfumuBHkGcsMEFL/fgOdWpFSWOdtQwWQCQ/mRXstQBYATPNwf3XGqPt3e0JTz5++Dm11n2BrKcknoJXKl8Wild2tK+PqZeOSTorICYTF0G73UKFG8AaQRIl/EbnJwNB7LHzp6V6ou72c9DRGQMOF/RL7qy0kCdFtVQgMO7cM6f/EJV8NPJqvtMVnj5buZ/tqfbzlOij0KOKjCTvP24BOlBsHzkxcoxiKAxxEl2btmtbAy5A4UbqAgoUC/ylT7y7St4H4s8CRiVQZ4iUBnX4w2IV0OnZ10VomeWKBCOX1omZMG3acUVBSnTqSVwMlgrNgWF9fJEqEkX3YuBV5vMxkQALD09ZAQpOFnOBYIauGt9FEf9etD7r8Q1+ddiyUECX46FGrf9vHOh02FLNQAQYFFE1P13O/FE34yiATGnVTFguo/3kq3BSjOK5Iqi+Px8+4/nC0xa3jic+mVmgiVBDEixPrsy59P+hUs5nk5SxG86o7iSWZN"
    private const val EXPONENT_B64 = "AQAB"

    data class Release(val version: String, val url: String, val sha256: String, val size: Long, val notes: String)

    sealed class Result {
        object UpToDate : Result()
        data class Available(val release: Release) : Result()
        data class Failed(val reason: String) : Result()
    }

    /** Check the signed manifest. Call off the main thread. */
    fun check(currentVersion: String): Result = try {
        val manifest = get("$BASE/manifest.json", 1_048_576)
        val sig = String(get("$BASE/manifest.sig", 16_384), Charsets.US_ASCII).trim()
        if (!verify(manifest, sig)) {
            Result.Failed("update server signature is not valid – update refused")
        } else {
            val app = JSONObject(String(manifest, Charsets.UTF_8)).optJSONObject("apps")?.optJSONObject(APP_ID)
            if (app == null) {
                Result.UpToDate
            } else {
                val r = Release(
                    version = app.getString("version"),
                    url = app.getString("url"),
                    sha256 = app.getString("sha256").lowercase(),
                    size = app.getLong("size"),
                    notes = app.optString("notes", ""),
                )
                when {
                    compareVersions(r.version, currentVersion) <= 0 -> Result.UpToDate   // equal or older: never downgrade
                    !r.url.startsWith("https://") -> Result.Failed("update link is not HTTPS – refused")
                    else -> Result.Available(r)
                }
            }
        }
    } catch (e: java.net.UnknownHostException) {
        Result.Failed("no internet connection")
    } catch (e: java.io.IOException) {
        Result.Failed("could not reach the update server (${e.message})")
    } catch (e: Exception) {
        Log.w(TAG, "check failed", e)
        Result.Failed(e.message ?: e.javaClass.simpleName)
    }

    /** Download the APK, enforcing exact size and SHA-256. Call off the main thread. */
    fun download(context: Context, r: Release, progress: (Float) -> Unit): File {
        val dir = File(context.cacheDir, "update").apply { deleteRecursively(); mkdirs() }
        val out = File(dir, "Note20Cam-${r.version}.apk")
        val conn = open(r.url, 60_000)
        try {
            val digest = MessageDigest.getInstance("SHA-256")
            var total = 0L
            conn.inputStream.use { input ->
                out.outputStream().use { file ->
                    val buf = ByteArray(64 * 1024)
                    while (true) {
                        val n = input.read(buf)
                        if (n < 0) break
                        total += n
                        if (total > r.size) throw IllegalStateException("download is bigger than expected – refused")
                        digest.update(buf, 0, n)
                        file.write(buf, 0, n)
                        progress(total / r.size.toFloat())
                    }
                }
            }
            if (total != r.size) throw IllegalStateException("size mismatch – refused")
            val sha = digest.digest().joinToString("") { "%02x".format(it) }
            if (sha != r.sha256) throw IllegalStateException("SHA-256 mismatch – refused")
            return out
        } catch (e: Exception) {
            out.delete()
            throw e
        } finally {
            conn.disconnect()
        }
    }

    /** Hand the verified APK to Android's installer. Android shows its "Update this app?" screen. */
    fun install(context: Context, apk: File) {
        val installer = context.packageManager.packageInstaller
        val params = PackageInstaller.SessionParams(PackageInstaller.SessionParams.MODE_FULL_INSTALL)
        params.setAppPackageName(context.packageName)
        val sessionId = installer.createSession(params)
        installer.openSession(sessionId).use { session ->
            session.openWrite("base.apk", 0, apk.length()).use { out ->
                apk.inputStream().use { it.copyTo(out) }
                session.fsync(out)
            }
            val flags = PendingIntent.FLAG_UPDATE_CURRENT or
                (if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0)
            val pending = PendingIntent.getBroadcast(
                context, sessionId, Intent(context, InstallResultReceiver::class.java), flags
            )
            session.commit(pending.intentSender)
        }
    }

    /** "1.3.44" style comparison, like PowerShell [version]. */
    fun compareVersions(a: String, b: String): Int {
        val pa = a.trim().split('.').map { it.toIntOrNull() ?: 0 }
        val pb = b.trim().split('.').map { it.toIntOrNull() ?: 0 }
        for (i in 0 until maxOf(pa.size, pb.size)) {
            val c = (pa.getOrElse(i) { 0 }).compareTo(pb.getOrElse(i) { 0 })
            if (c != 0) return c
        }
        return 0
    }

    private fun verify(data: ByteArray, sigB64: String): Boolean = try {
        val spec = RSAPublicKeySpec(
            BigInteger(1, Base64.decode(MODULUS_B64, Base64.DEFAULT)),
            BigInteger(1, Base64.decode(EXPONENT_B64, Base64.DEFAULT)),
        )
        val key = KeyFactory.getInstance("RSA").generatePublic(spec)
        Signature.getInstance("SHA256withRSA").run {
            initVerify(key)
            update(data)
            verify(Base64.decode(sigB64, Base64.DEFAULT))
        }
    } catch (e: Exception) {
        Log.w(TAG, "signature check failed", e)
        false
    }

    private fun open(url: String, readTimeout: Int): HttpURLConnection {
        require(url.startsWith("https://")) { "HTTPS only" }
        val conn = URL(url).openConnection() as HttpURLConnection
        conn.connectTimeout = 15_000
        conn.readTimeout = readTimeout
        conn.useCaches = false
        conn.setRequestProperty("Cache-Control", "no-cache")
        conn.setRequestProperty("User-Agent", "Note20Cam/${BuildConfig.VERSION_NAME}")
        val code = conn.responseCode
        if (code != 200) {
            conn.disconnect()
            throw java.io.IOException("HTTP $code")
        }
        if (!conn.url.toString().startsWith("https://")) {
            conn.disconnect()
            throw java.io.IOException("redirected away from HTTPS")
        }
        return conn
    }

    private fun get(url: String, maxBytes: Int): ByteArray {
        val conn = open(url, 20_000)
        try {
            return conn.inputStream.use { readLimited(it, maxBytes) }
        } finally {
            conn.disconnect()
        }
    }

    private fun readLimited(input: InputStream, max: Int): ByteArray {
        val out = ByteArrayOutputStream()
        val buf = ByteArray(16 * 1024)
        while (true) {
            val n = input.read(buf)
            if (n < 0) break
            if (out.size() + n > max) throw java.io.IOException("response too large")
            out.write(buf, 0, n)
        }
        return out.toByteArray()
    }
}

/** Receives the installer's answer and shows Android's confirmation screen. */
class InstallResultReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        when (intent.getIntExtra(PackageInstaller.EXTRA_STATUS, PackageInstaller.STATUS_FAILURE)) {
            PackageInstaller.STATUS_PENDING_USER_ACTION -> {
                val confirm: Intent? = if (Build.VERSION.SDK_INT >= 33) {
                    intent.getParcelableExtra(Intent.EXTRA_INTENT, Intent::class.java)
                } else {
                    @Suppress("DEPRECATION")
                    intent.getParcelableExtra(Intent.EXTRA_INTENT)
                }
                confirm?.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                if (confirm != null) context.startActivity(confirm)
            }
            PackageInstaller.STATUS_SUCCESS -> Unit   // Android replaces and restarts the app
            PackageInstaller.STATUS_FAILURE_ABORTED -> Toast.makeText(context, "Update cancelled", Toast.LENGTH_SHORT).show()
            else -> {
                val msg = intent.getStringExtra(PackageInstaller.EXTRA_STATUS_MESSAGE) ?: "unknown error"
                Toast.makeText(context, "Update failed: $msg", Toast.LENGTH_LONG).show()
            }
        }
    }
}
