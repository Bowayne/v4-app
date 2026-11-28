package com.burncomputers.note20cam

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Matrix
import android.net.Uri
import androidx.exifinterface.media.ExifInterface
import kotlin.math.max
import kotlin.math.min
import kotlin.math.roundToInt
import kotlin.math.sqrt

/**
 * Background pipeline for a zoomed photo:
 *   original (already saved) + extra burst frames
 *   -> multi-frame merge (real detail, less noise)
 *   -> optional AI 4x super-resolution on the clean merge
 *   -> saved as a second photo (_MF or _AI) next to the original.
 */
class ZoomEnhancer(private val context: Context, private val ai: AiZoom) {

    companion object {
        /** Frames per zoomed shot (the saved original + extras). */
        const val BURST = 6
        /** Working size cap for the merge (keeps it to a few seconds on the Exynos 990). */
        private const val MAX_WORK_PIXELS = 3_000_000
    }

    data class Result(val uri: Uri?, val framesUsed: Int, val usedAi: Boolean)

    fun process(
        original: Uri,
        extraJpegs: List<ByteArray>,
        digitalZoom: Float,
        useAi: Boolean,
        destination: Storage.Destination,
        baseName: String,
        status: (String) -> Unit,
    ): Result {
        val resolver = context.contentResolver
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        resolver.openInputStream(original)?.use { BitmapFactory.decodeStream(it, null, bounds) }
        val fullW = bounds.outWidth
        val fullH = bounds.outHeight
        if (fullW <= 0 || fullH <= 0) return Result(null, 0, false)

        // Work at ~2x the real (un-stretched) pixel size so sub-pixel shifts can add detail.
        var ww = min(fullW.toFloat(), fullW / digitalZoom * 2f)
        var wh = ww * fullH / fullW
        val cap = sqrt(MAX_WORK_PIXELS / (ww * wh))
        if (cap < 1f) { ww *= cap; wh *= cap }
        val workW = max(64, ww.roundToInt())
        val workH = max(64, wh.roundToInt())

        fun decodeScaled(open: () -> java.io.InputStream?): Bitmap? {
            var sample = 1
            while (fullW / (sample * 2) >= workW && fullH / (sample * 2) >= workH) sample *= 2
            val bmp = open()?.use {
                BitmapFactory.decodeStream(it, null, BitmapFactory.Options().apply { inSampleSize = sample })
            } ?: return null
            if (bmp.width == workW && bmp.height == workH) return bmp
            // frames must all be exactly the same size for alignment
            val scaled = Bitmap.createScaledBitmap(bmp, workW, workH, true)
            if (scaled !== bmp) bmp.recycle()
            return scaled
        }

        status("Merging frames…")
        val frames = mutableListOf<Bitmap>()
        decodeScaled { resolver.openInputStream(original) }?.let { frames.add(it) }
        for (jpeg in extraJpegs) {
            val bmp = decodeScaled { jpeg.inputStream() } ?: continue
            // A frame from a different orientation/size can't be merged; skip it.
            if (bmp.width == workW && bmp.height == workH) frames.add(bmp) else bmp.recycle()
        }
        if (frames.isEmpty()) return Result(null, 0, false)

        var image = MultiFrame.merge(frames) { p -> status("Merging ${frames.size} frames… ${(p * 100).toInt()}%") }
        val used = MultiFrame.lastUsedFrames
        frames.forEach { it.recycle() }

        var aiDone = false
        if (useAi) {
            // AI works on the clean merge, sized so processing stays reasonable.
            val pixels = image.width.toFloat() * image.height
            val s = min(1f, sqrt(AiZoom.MAX_INPUT_PIXELS / pixels))
            val input = if (s < 1f) Bitmap.createScaledBitmap(image, (image.width * s).roundToInt(), (image.height * s).roundToInt(), true) else image
            val up = ai.upscale4x(input) { p -> status("AI sharpening… ${(p * 100).toInt()}%") }
            if (input !== image) input.recycle()
            image.recycle()
            image = up
            aiDone = true
        }

        // Output at the original photo's size (never larger).
        if (image.width != fullW) {
            val scaled = Bitmap.createScaledBitmap(image, fullW, fullH, true)
            if (scaled !== image) image.recycle()
            image = scaled
        }
        val rotation = resolver.openInputStream(original)?.use { ExifInterface(it).rotationDegrees } ?: 0
        if (rotation != 0) {
            val rotated = Bitmap.createBitmap(image, 0, 0, image.width, image.height, Matrix().apply { postRotate(rotation.toFloat()) }, true)
            if (rotated !== image) image.recycle()
            image = rotated
        }
        status("Saving…")
        val suffix = if (aiDone) "_AI" else "_MF"
        val uri = Storage.saveJpeg(context, destination, "$baseName$suffix.jpg", image)
        image.recycle()
        return Result(uri, used, aiDone)
    }
}
