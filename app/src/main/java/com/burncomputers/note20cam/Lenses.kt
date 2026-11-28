package com.burncomputers.note20cam

import android.hardware.camera2.CameraCharacteristics
import android.util.Log
import androidx.camera.camera2.interop.Camera2CameraInfo
import androidx.camera.camera2.interop.ExperimentalCamera2Interop
import androidx.camera.core.CameraInfo
import androidx.camera.core.CameraSelector
import androidx.camera.lifecycle.ProcessCameraProvider
import kotlin.math.abs
import kotlin.math.hypot
import kotlin.math.roundToInt

/**
 * One real, physical lens the app can use.
 *
 * [factor] is the optical zoom relative to the main camera (main = 1.0), worked out from the
 * real focal length and sensor size the phone reports, not from marketing numbers.
 */
data class Lens(
    val cameraId: String,
    val selector: CameraSelector,
    val factor: Float,
    val equivMm: Float,
    val minZoom: Float,
    val maxZoom: Float,
) {
    val kind: String
        get() = when {
            factor < 0.8f -> "ULTRA-WIDE"
            factor < 1.6f -> "MAIN"
            else -> "TELEPHOTO"
        }
}

data class LensSetup(
    val lenses: List<Lens>,
    /** Physical lenses hidden inside a "logical" camera: physical id -> optical factor. */
    val physicalFactors: Map<String, Float>,
) {
    val main: Lens? get() = lenses.minByOrNull { abs(it.factor - 1f) }
    val minTotalZoom: Float get() = lenses.minOfOrNull { it.factor * it.minZoom } ?: 1f
    val maxTotalZoom: Float get() = lenses.maxOfOrNull { it.factor * it.maxZoom } ?: 8f

    /** The lens that should be used for a given total zoom: the longest lens that doesn't need zooming out. */
    fun lensFor(totalZoom: Float): Lens? {
        if (lenses.isEmpty()) return null
        return lenses.filter { it.factor <= totalZoom * 1.02f }.maxByOrNull { it.factor }
            ?: lenses.minByOrNull { it.factor }
    }

    fun opticalStops(): List<Float> =
        (lenses.map { it.factor } + physicalFactors.values).map { roundStop(it) }.distinct().sorted()

    companion object {
        fun roundStop(f: Float): Float = if (f >= 2f) (f * 2).roundToInt() / 2f else (f * 10).roundToInt() / 10f
    }
}

@OptIn(ExperimentalCamera2Interop::class)
object LensCatalog {
    private const val TAG = "LensCatalog"
    private const val FULL_FRAME_DIAGONAL_MM = 43.27f

    private class Raw(val info: CameraInfo, val id: String, val equiv: Float, val pixels: Long)

    fun discover(provider: ProcessCameraProvider, facing: Int = CameraSelector.LENS_FACING_BACK): LensSetup {
        val raws = provider.availableCameraInfos.mapNotNull { info ->
            try {
                val c2 = Camera2CameraInfo.from(info)
                if (c2.getCameraCharacteristic(CameraCharacteristics.LENS_FACING) != toC2Facing(facing)) return@mapNotNull null
                val equiv = equivalentFocal(c2) ?: return@mapNotNull null
                val px = c2.getCameraCharacteristic(CameraCharacteristics.SENSOR_INFO_PIXEL_ARRAY_SIZE)
                Raw(info, c2.cameraId, equiv, px?.let { it.width.toLong() * it.height } ?: 0L)
            } catch (t: Throwable) {
                Log.w(TAG, "Skipping camera", t); null
            }
        }
        if (raws.isEmpty()) return LensSetup(emptyList(), emptyMap())

        // The main camera is the one Android opens by default (lowest id), e.g. id "0" on Samsung.
        val main = raws.minWith(compareBy<Raw> { it.id.toIntOrNull() ?: Int.MAX_VALUE }.thenBy { it.id })
        val lenses = raws.map { r ->
            val zoom = r.info.zoomState.value
            Lens(
                cameraId = r.id,
                selector = r.info.cameraSelector,
                factor = r.equiv / main.equiv,
                equivMm = r.equiv,
                minZoom = zoom?.minZoomRatio ?: 1f,
                maxZoom = zoom?.maxZoomRatio ?: 8f,
            )
        }
            // If two cameras have the same optics (e.g. a logical and a physical copy of the main), keep one.
            .sortedBy { it.cameraId.toIntOrNull() ?: Int.MAX_VALUE }
            .fold(mutableListOf<Lens>()) { acc, l -> if (acc.none { abs(it.factor - l.factor) / l.factor < 0.08f }) acc.add(l); acc }
            .sortedBy { it.factor }

        // Lenses hidden behind a logical multi-camera (Samsung sometimes does this).
        val physical = mutableMapOf<String, Float>()
        raws.forEach { r ->
            try {
                r.info.physicalCameraInfos.forEach { p ->
                    val c2 = Camera2CameraInfo.from(p)
                    equivalentFocal(c2)?.let { physical[c2.cameraId] = it / main.equiv }
                }
            } catch (t: Throwable) {
                Log.w(TAG, "No physical camera info", t)
            }
        }
        Log.i(TAG, "Lenses: " + lenses.joinToString { "${it.cameraId}=${"%.2f".format(it.factor)}x/${it.equivMm.roundToInt()}mm" } + " physical=$physical")
        return LensSetup(lenses, physical)
    }

    private fun toC2Facing(facing: Int) =
        if (facing == CameraSelector.LENS_FACING_FRONT) CameraCharacteristics.LENS_FACING_FRONT else CameraCharacteristics.LENS_FACING_BACK

    /** 35 mm-equivalent focal length from the real focal length and sensor size. */
    fun equivalentFocal(c2: Camera2CameraInfo): Float? {
        val focal = c2.getCameraCharacteristic(CameraCharacteristics.LENS_INFO_AVAILABLE_FOCAL_LENGTHS)?.firstOrNull() ?: return null
        val size = c2.getCameraCharacteristic(CameraCharacteristics.SENSOR_INFO_PHYSICAL_SIZE) ?: return null
        val diag = hypot(size.width, size.height)
        if (diag <= 0f) return null
        return focal * FULL_FRAME_DIAGONAL_MM / diag
    }
}
