package com.burncomputers.note20cam

import android.graphics.Bitmap
import kotlin.math.abs
import kotlin.math.max
import kotlin.math.min
import kotlin.math.roundToInt

/**
 * Multi-frame zoom: merge a short handheld burst into one cleaner, more detailed image.
 *
 * 1. "Lucky imaging": measure the sharpness of every frame, use the sharpest as the reference
 *    and drop frames blurred by hand shake.
 * 2. Align every frame to the reference (coarse-to-fine search + sub-pixel refinement).
 *    Tiny hand movements put each frame at a slightly different sub-pixel position, which is
 *    exactly what lets the merge recover detail a single frame doesn't have.
 * 3. Robust average: pixels that disagree with the reference (moving people, leaves) get less
 *    weight, so there is no ghosting. Noise drops roughly with sqrt(frames).
 * 4. Gentle sharpening.
 *
 * Everything runs on the phone's CPU, offline.
 */
object MultiFrame {

    private class Frame(val px: IntArray, val luma: IntArray)

    /** All bitmaps must be the same size. Returns a new merged bitmap. */
    fun merge(frames: List<Bitmap>, progress: (Float) -> Unit): Bitmap {
        require(frames.isNotEmpty())
        val w = frames[0].width
        val h = frames[0].height
        if (frames.size == 1) { lastUsedFrames = 1; return frames[0].copy(Bitmap.Config.ARGB_8888, true) }

        val data = frames.map { bmp ->
            val px = IntArray(w * h).also { bmp.getPixels(it, 0, w, 0, 0, w, h) }
            Frame(px, lumaOf(px))
        }
        progress(0.1f)

        // 1) sharpness -> reference + drop blurry frames
        val sharp = data.map { sharpness(it.luma, w, h) }
        val best = sharp.withIndex().maxBy { it.value }.index
        val ref = data[best]
        val keep = data.indices.filter { it == best || sharp[it] >= sharp[best] * 0.55 }
        lastUsedFrames = keep.size

        // 2) align: brute-force search at half resolution, refine at full resolution.
        //    (A deeper pyramid aliases on fine repeating detail like fan grilles or fabric.)
        val refPyr = pyramid(ref.luma, w, h)
        val radius = max(8, w / 80)                       // half-res search radius (±2*radius px)
        val shifts = HashMap<Int, Triple<Float, Float, Double>>()
        keep.forEachIndexed { n, i ->
            if (i != best) shifts[i] = align(refPyr, pyramid(data[i].luma, w, h), radius)
            progress(0.1f + 0.4f * (n + 1) / keep.size)
        }
        // frames that still don't match well (big motion, wrong lock) are left out
        val sads = shifts.values.map { it.third }.sorted()
        val medianSad = if (sads.isEmpty()) 0.0 else sads[sads.size / 2]
        val aligned = keep.filter { it == best || (shifts[it]?.third ?: Double.MAX_VALUE) <= medianSad * 1.3 }
        lastUsedFrames = aligned.size
        // blend tolerance follows the noise level: noisy (low light) frames are averaged harder
        val tol = max(12f, 2.5f * noiseSigma(ref.luma, w, h))

        // 3) robust merge
        val accR = FloatArray(w * h)
        val accG = FloatArray(w * h)
        val accB = FloatArray(w * h)
        val accW = FloatArray(w * h)
        for (p in 0 until w * h) {
            val c = ref.px[p]
            accR[p] = ((c shr 16) and 0xFF).toFloat()
            accG[p] = ((c shr 8) and 0xFF).toFloat()
            accB[p] = (c and 0xFF).toFloat()
            accW[p] = 1f
        }
        val others = aligned.filter { it != best }
        others.forEachIndexed { n, i ->
            val (sx, sy, _) = shifts[i]!!
            val f = data[i].px
            for (y in 0 until h) {
                val fy = y + sy
                if (fy < 0f || fy > h - 1.001f) continue
                val y0 = fy.toInt()
                val ty = fy - y0
                val row0 = y0 * w
                val row1 = min(y0 + 1, h - 1) * w
                for (x in 0 until w) {
                    val fx = x + sx
                    if (fx < 0f || fx > w - 1.001f) continue
                    val x0 = fx.toInt()
                    val tx = fx - x0
                    val x1 = min(x0 + 1, w - 1)
                    val c00 = f[row0 + x0]; val c10 = f[row0 + x1]
                    val c01 = f[row1 + x0]; val c11 = f[row1 + x1]
                    val r = bil(c00 shr 16 and 0xFF, c10 shr 16 and 0xFF, c01 shr 16 and 0xFF, c11 shr 16 and 0xFF, tx, ty)
                    val g = bil(c00 shr 8 and 0xFF, c10 shr 8 and 0xFF, c01 shr 8 and 0xFF, c11 shr 8 and 0xFF, tx, ty)
                    val b = bil(c00 and 0xFF, c10 and 0xFF, c01 and 0xFF, c11 and 0xFF, tx, ty)
                    val p = y * w + x
                    val diff = abs((r * 77 + g * 150 + b * 29) / 256f - ref.luma[p])
                    val d = diff / tol
                    val wt = 1f / (1f + d * d)          // disagreeing pixels (motion) count less
                    accR[p] += r * wt; accG[p] += g * wt; accB[p] += b * wt; accW[p] += wt
                }
            }
            progress(0.5f + 0.4f * (n + 1) / max(1, others.size))
        }
        val merged = IntArray(w * h)
        for (p in 0 until w * h) {
            val inv = 1f / accW[p]
            merged[p] = (0xFF shl 24) or
                (clamp(accR[p] * inv) shl 16) or (clamp(accG[p] * inv) shl 8) or clamp(accB[p] * inv)
        }

        // 4) gentle unsharp mask (merged images are clean enough to take it)
        val out = unsharp(merged, w, h, 0.55f)
        progress(1f)
        return Bitmap.createBitmap(out, w, h, Bitmap.Config.ARGB_8888)
    }

    /** How many frames were sharp enough to be used (for the status text). */
    var lastUsedFrames = 0
        private set

    // ---------------------------------------------------------------- helpers

    private fun bil(a: Int, b: Int, c: Int, d: Int, tx: Float, ty: Float): Float {
        val top = a + (b - a) * tx
        val bot = c + (d - c) * tx
        return top + (bot - top) * ty
    }

    private fun clamp(v: Float) = v.roundToInt().coerceIn(0, 255)

    private fun lumaOf(px: IntArray) = IntArray(px.size) { i ->
        val c = px[i]
        (((c shr 16) and 0xFF) * 77 + ((c shr 8) and 0xFF) * 150 + (c and 0xFF) * 29) shr 8
    }

    private fun sharpness(l: IntArray, w: Int, h: Int): Double {
        var s = 0.0
        val step = max(1, min(w, h) / 300)
        var y = 1
        while (y < h - 1) {
            var x = 1
            while (x < w - 1) {
                val i = y * w + x
                val lap = 4 * l[i] - l[i - 1] - l[i + 1] - l[i - w] - l[i + w]
                s += lap * lap
                x += step
            }
            y += step
        }
        return s
    }

    private class Level(val l: IntArray, val w: Int, val h: Int)

    private fun pyramid(l: IntArray, w: Int, h: Int): List<Level> {
        val out = mutableListOf(Level(l, w, h))
        while (out.size < 2 && out.last().w > 64 && out.last().h > 64) {
            val p = out.last()
            val nw = p.w / 2
            val nh = p.h / 2
            val n = IntArray(nw * nh)
            for (y in 0 until nh) for (x in 0 until nw) {
                val i = (2 * y) * p.w + 2 * x
                n[y * nw + x] = (p.l[i] + p.l[i + 1] + p.l[i + p.w] + p.l[i + p.w + 1]) shr 2
            }
            out.add(Level(n, nw, nh))
        }
        return out
    }

    /** Mean absolute difference over the central area for an integer shift. */
    private fun sad(a: Level, b: Level, dx: Int, dy: Int, step: Int = max(1, min(a.w, a.h) / 160)): Double {
        val mx = (a.w * 0.2).toInt() + abs(dx)
        val my = (a.h * 0.2).toInt() + abs(dy)
        var s = 0L
        var n = 0
        var y = my
        while (y < a.h - my) {
            var x = mx
            while (x < a.w - mx) {
                s += abs(a.l[y * a.w + x] - b.l[(y + dy) * b.w + (x + dx)])
                n++
                x += step
            }
            y += step
        }
        return if (n == 0) Double.MAX_VALUE else s.toDouble() / n
    }

    /**
     * Shift (sx, sy) such that frame(x + sx, y + sy) lines up with reference(x, y), plus the
     * remaining mean difference (lower = better match).
     */
    private fun align(ref: List<Level>, frm: List<Level>, radius: Int): Triple<Float, Float, Double> {
        var dx = 0
        var dy = 0
        if (ref.size > 1 && frm.size > 1) {
            var bestS = Double.MAX_VALUE
            for (yy in -radius..radius) for (xx in -radius..radius) {
                val s = sad(ref[1], frm[1], xx, yy)
                if (s < bestS) { bestS = s; dx = xx; dy = yy }
            }
            dx *= 2; dy *= 2
        }
        val a = ref[0]
        val b = frm[0]
        val fine = max(1, min(a.w, a.h) / 400)
        var bestS = Double.MAX_VALUE
        var bx = dx
        var by = dy
        for (yy in dy - 3..dy + 3) for (xx in dx - 3..dx + 3) {
            val s = sad(a, b, xx, yy, fine)
            if (s < bestS) { bestS = s; bx = xx; by = yy }
        }
        dx = bx; dy = by
        fun sub(m: Double, c: Double, p: Double): Float {
            val den = m - 2 * c + p
            return if (den <= 1e-9) 0f else ((m - p) / (2 * den)).toFloat().coerceIn(-0.5f, 0.5f)
        }
        val c = sad(a, b, dx, dy, fine)
        val fx = sub(sad(a, b, dx - 1, dy, fine), c, sad(a, b, dx + 1, dy, fine))
        val fy = sub(sad(a, b, dx, dy - 1, fine), c, sad(a, b, dx, dy + 1, fine))
        return Triple(dx + fx, dy + fy, c)
    }

    /** Rough sensor-noise estimate from the median absolute Laplacian of the reference. */
    private fun noiseSigma(l: IntArray, w: Int, h: Int): Float {
        val hist = IntArray(2048)
        var n = 0
        val step = max(1, min(w, h) / 300)
        var y = 1
        while (y < h - 1) {
            var x = 1
            while (x < w - 1) {
                val i = y * w + x
                val lap = abs(4 * l[i] - l[i - 1] - l[i + 1] - l[i - w] - l[i + w])
                hist[min(lap, 2047)]++
                n++
                x += step
            }
            y += step
        }
        var acc = 0
        for (v in hist.indices) {
            acc += hist[v]
            if (acc * 2 >= n) return v * 0.4915f
        }
        return 0f
    }

    private fun unsharp(px: IntArray, w: Int, h: Int, amount: Float): IntArray {
        val out = IntArray(px.size)
        for (y in 0 until h) {
            val ym = max(0, y - 1) * w; val y0 = y * w; val yp = min(h - 1, y + 1) * w
            for (x in 0 until w) {
                val xm = max(0, x - 1); val xp = min(w - 1, x + 1)
                var r = 0; var g = 0; var b = 0
                for (k in 0 until 9) {
                    val row = when (k / 3) { 0 -> ym; 1 -> y0; else -> yp }
                    val col = when (k % 3) { 0 -> xm; 1 -> x; else -> xp }
                    val q = px[row + col]
                    r += (q shr 16) and 0xFF; g += (q shr 8) and 0xFF; b += q and 0xFF
                }
                val c = px[y0 + x]
                val cr = (c shr 16) and 0xFF; val cg = (c shr 8) and 0xFF; val cb = c and 0xFF
                out[y0 + x] = (0xFF shl 24) or
                    (clamp(cr + amount * (cr - r / 9f)) shl 16) or
                    (clamp(cg + amount * (cg - g / 9f)) shl 8) or
                    clamp(cb + amount * (cb - b / 9f))
            }
        }
        return out
    }
}
