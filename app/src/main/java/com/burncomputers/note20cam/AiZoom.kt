package com.burncomputers.note20cam

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Matrix
import android.net.Uri
import android.util.Log
import androidx.exifinterface.media.ExifInterface
import org.tensorflow.lite.Interpreter
import org.tensorflow.lite.gpu.CompatibilityList
import org.tensorflow.lite.gpu.GpuDelegate
import java.io.Closeable
import java.io.FileInputStream
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.nio.MappedByteBuffer
import java.nio.channels.FileChannel
import kotlin.math.max
import kotlin.math.min
import kotlin.math.roundToInt
import kotlin.math.sqrt

/**
 * AI Zoom: on-device ESRGAN super-resolution (4x) for digitally zoomed photos.
 *
 * Why this helps: when you zoom past a real lens (e.g. 10x on a 5x telephoto), the camera only has
 * a small patch of real pixels and stretches it up — that's the blur/grain you see in other apps.
 * We take that real patch back at its true size and let a neural network rebuild it 4x larger,
 * which recovers far sharper edges and text than plain stretching.
 *
 * Honest limit: AI *predicts* fine detail; it cannot invent what the lens never captured.
 */
class AiZoom(private val context: Context) : Closeable {

    companion object {
        private const val TAG = "AiZoom"
        private const val MODEL = "esrgan.tflite"
        private const val SCALE = 4
        private const val GPU_TILE = 50      // model's native input size (fixed shape on GPU)
        private const val CPU_TILE = 128     // bigger tiles are ~2x faster per pixel on CPU
        /** Cap on real input pixels so processing stays well under a minute on the Exynos 990. */
        const val MAX_INPUT_PIXELS = 750_000
        /** Only enhance when at least this much of the zoom is digital. */
        const val MIN_DIGITAL_ZOOM = 1.3f
        /** Beyond ~4x digital there are too few real pixels; the AI only invents texture. */
        const val MAX_DIGITAL_ZOOM = 4.0f
    }

    private var interpreter: Interpreter? = null
    private var gpu: GpuDelegate? = null
    private var tile = 0
    var engine: String = "not loaded"
        private set

    private fun loadModel(): MappedByteBuffer =
        context.assets.openFd(MODEL).use { fd ->
            FileInputStream(fd.fileDescriptor).use { stream ->
                stream.channel.map(FileChannel.MapMode.READ_ONLY, fd.startOffset, fd.declaredLength)
            }
        }

    private fun ensureLoaded(forceCpu: Boolean) {
        if (interpreter != null) return
        val model = loadModel()
        if (!forceCpu) {
            var delegate: GpuDelegate? = null
            try {
                CompatibilityList().use { compat ->
                    if (compat.isDelegateSupportedOnThisDevice) {
                        val d = GpuDelegate(compat.bestOptionsForThisDevice)
                        delegate = d
                        interpreter = Interpreter(model, Interpreter.Options().addDelegate(d))
                        gpu = d
                        tile = GPU_TILE
                        engine = "GPU"
                        return
                    }
                }
            } catch (t: Throwable) {
                Log.w(TAG, "GPU delegate unavailable, using CPU", t)
                delegate?.close()
                interpreter = null
                gpu = null
            }
        }
        val cpu = Interpreter(model, Interpreter.Options().setNumThreads(4))
        cpu.resizeInput(0, intArrayOf(1, CPU_TILE, CPU_TILE, 3))
        cpu.allocateTensors()
        interpreter = cpu
        tile = CPU_TILE
        engine = "CPU"
    }

    private fun unload() {
        interpreter?.close(); interpreter = null
        gpu?.close(); gpu = null
    }

    override fun close() = unload()

    /** Upscale [src] 4x. Falls back from GPU to CPU automatically if the GPU path fails. */
    fun upscale4x(src: Bitmap, progress: (Float) -> Unit): Bitmap {
        ensureLoaded(forceCpu = false)
        return try {
            runTiles(src, progress)
        } catch (t: Throwable) {
            if (engine != "GPU") throw t
            Log.w(TAG, "GPU run failed, retrying on CPU", t)
            unload()
            ensureLoaded(forceCpu = true)
            runTiles(src, progress)
        }
    }

    private fun runTiles(src: Bitmap, progress: (Float) -> Unit): Bitmap {
        val ip = interpreter ?: error("model not loaded")
        val t = tile
        val overlap = if (t >= 100) 8 else 4          // overlap hides seams between tiles
        val step = t - 2 * overlap
        val w = src.width
        val h = src.height
        val pixels = IntArray(w * h).also { src.getPixels(it, 0, w, 0, 0, w, h) }
        val out = Bitmap.createBitmap(w * SCALE, h * SCALE, Bitmap.Config.ARGB_8888)

        val inBuf = ByteBuffer.allocateDirect(t * t * 3 * 4).order(ByteOrder.nativeOrder())
        val inF = inBuf.asFloatBuffer()
        val outT = t * SCALE
        val outBuf = ByteBuffer.allocateDirect(outT * outT * 3 * 4).order(ByteOrder.nativeOrder())
        val outF = outBuf.asFloatBuffer()
        val block = IntArray(step * SCALE * step * SCALE)

        val tilesX = (w + step - 1) / step
        val tilesY = (h + step - 1) / step
        val total = tilesX * tilesY
        var done = 0

        var y0 = 0
        while (y0 < h) {
            var x0 = 0
            while (x0 < w) {
                inF.clear()
                for (ty in 0 until t) {
                    val sy = (y0 - overlap + ty).coerceIn(0, h - 1) * w
                    for (tx in 0 until t) {
                        val c = pixels[sy + (x0 - overlap + tx).coerceIn(0, w - 1)]
                        inF.put(((c shr 16) and 0xFF).toFloat())
                        inF.put(((c shr 8) and 0xFF).toFloat())
                        inF.put((c and 0xFF).toFloat())
                    }
                }
                inBuf.rewind()
                outBuf.rewind()
                ip.run(inBuf, outBuf)

                val vw = min(step, w - x0) * SCALE
                val vh = min(step, h - y0) * SCALE
                val off = overlap * SCALE
                for (yy in 0 until vh) {
                    val rowBase = ((off + yy) * outT + off) * 3
                    val dst = yy * vw
                    for (xx in 0 until vw) {
                        val i = rowBase + xx * 3
                        val r = outF.get(i).roundToInt().coerceIn(0, 255)
                        val g = outF.get(i + 1).roundToInt().coerceIn(0, 255)
                        val b = outF.get(i + 2).roundToInt().coerceIn(0, 255)
                        block[dst + xx] = (0xFF shl 24) or (r shl 16) or (g shl 8) or b
                    }
                }
                out.setPixels(block, 0, vw, x0 * SCALE, y0 * SCALE, vw, vh)
                progress(++done / total.toFloat())
                x0 += step
            }
            y0 += step
        }
        return out
    }

    /**
     * Full pipeline for a saved photo that was taken with [digitalZoom] of digital zoom.
     * Saves a new "_AI" JPEG to [destination] and returns its Uri.
     */
    fun enhanceSavedPhoto(
        source: Uri,
        digitalZoom: Float,
        destination: Storage.Destination,
        fileName: String,
        progress: (Float) -> Unit,
    ): Uri? {
        val resolver = context.contentResolver
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        resolver.openInputStream(source)?.use { BitmapFactory.decodeStream(it, null, bounds) }
        val fullW = bounds.outWidth
        val fullH = bounds.outHeight
        if (fullW <= 0 || fullH <= 0) return null

        // 1) Undo the camera's digital stretch: get back to the real pixels the lens captured.
        var inW = fullW / digitalZoom
        var inH = fullH / digitalZoom
        val cap = sqrt(MAX_INPUT_PIXELS / (inW * inH))
        if (cap < 1f) { inW *= cap; inH *= cap }
        val targetW = max(16, inW.roundToInt())
        val targetH = max(16, inH.roundToInt())

        var sample = 1
        while (fullW / (sample * 2) >= targetW && fullH / (sample * 2) >= targetH) sample *= 2
        val decoded = resolver.openInputStream(source)?.use {
            BitmapFactory.decodeStream(it, null, BitmapFactory.Options().apply { inSampleSize = sample })
        } ?: return null
        val small = Bitmap.createScaledBitmap(decoded, targetW, targetH, true)
        if (small !== decoded) decoded.recycle()

        // 2) AI 4x super-resolution.
        var big = upscale4x(small, progress)
        small.recycle()

        // 3) Never output more pixels than the original photo had.
        if (big.width > fullW) {
            val scaled = Bitmap.createScaledBitmap(big, fullW, (big.height * fullW / big.width.toFloat()).roundToInt(), true)
            if (scaled !== big) big.recycle()
            big = scaled
        }

        // 4) Keep the same orientation as the original photo.
        val rotation = resolver.openInputStream(source)?.use { ExifInterface(it).rotationDegrees } ?: 0
        if (rotation != 0) {
            val rotated = Bitmap.createBitmap(big, 0, 0, big.width, big.height, Matrix().apply { postRotate(rotation.toFloat()) }, true)
            if (rotated !== big) big.recycle()
            big = rotated
        }

        // 5) Save into the folder the user picked (Samsung camera folder by default).
        val uri = Storage.saveJpeg(context, destination, fileName, big)
        big.recycle()
        return uri
    }
}
