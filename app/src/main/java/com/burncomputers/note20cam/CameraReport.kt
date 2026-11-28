package com.burncomputers.note20cam

import android.content.Context
import android.graphics.ImageFormat
import android.hardware.camera2.CameraCharacteristics
import android.hardware.camera2.CameraManager
import android.hardware.camera2.params.StreamConfigurationMap
import android.media.MediaRecorder
import android.os.Build
import android.util.Size
import kotlin.math.hypot
import kotlin.math.roundToInt

/**
 * Builds a plain-text report of every camera the phone exposes to apps (including hidden
 * physical cameras behind a logical one). This is the "real" spec sheet of YOUR phone as
 * Android sees it — use the Share button to send it for analysis.
 */
object CameraReport {

    private val CAPS = mapOf(
        0 to "BACKWARD_COMPATIBLE", 1 to "MANUAL_SENSOR", 2 to "MANUAL_POST_PROCESSING", 3 to "RAW",
        4 to "PRIVATE_REPROCESSING", 5 to "READ_SENSOR_SETTINGS", 6 to "BURST_CAPTURE", 7 to "YUV_REPROCESSING",
        8 to "DEPTH_OUTPUT", 9 to "HIGH_SPEED_VIDEO", 10 to "MOTION_TRACKING", 11 to "LOGICAL_MULTI_CAMERA",
        12 to "MONOCHROME", 13 to "SECURE_IMAGE_DATA", 14 to "SYSTEM_CAMERA", 15 to "OFFLINE_PROCESSING",
        16 to "ULTRA_HIGH_RESOLUTION_SENSOR", 17 to "REMOSAIC_REPROCESSING", 18 to "10_BIT_HDR",
        19 to "STREAM_USE_CASE", 20 to "COLOR_SPACE_PROFILES",
    )

    private fun level(l: Int?) = when (l) {
        0 -> "LIMITED"; 1 -> "FULL"; 2 -> "LEGACY"; 3 -> "LEVEL_3 (best)"; 4 -> "EXTERNAL"; else -> "unknown"
    }

    private fun mp(s: Size) = "%.1f MP".format(s.width * s.height / 1_000_000f)
    private fun sizes(list: Array<Size>?, max: Int = 6): String {
        if (list.isNullOrEmpty()) return "none"
        val sorted = list.sortedByDescending { it.width.toLong() * it.height }
        return sorted.take(max).joinToString { "${it.width}x${it.height} (${mp(it)})" } +
            if (sorted.size > max) " … +${sorted.size - max} more" else ""
    }

    fun build(context: Context): String {
        val cm = context.getSystemService(Context.CAMERA_SERVICE) as CameraManager
        val sb = StringBuilder()
        sb.appendLine("Note20 Cam — camera report")
        sb.appendLine("Device: ${Build.MANUFACTURER} ${Build.MODEL} (${Build.DEVICE}), board ${Build.BOARD}, SoC ${if (Build.VERSION.SDK_INT >= 31) Build.SOC_MODEL else Build.HARDWARE}")
        sb.appendLine("Android ${Build.VERSION.RELEASE} (API ${Build.VERSION.SDK_INT}), build ${Build.DISPLAY}")
        val ids = cm.cameraIdList.toMutableList()
        sb.appendLine("Camera IDs visible to apps: ${ids.joinToString()}")

        // Also probe ids Samsung may hide from the list but still allow opening.
        val hidden = (0..9).map { it.toString() }.filter { it !in ids }.filter {
            try { cm.getCameraCharacteristics(it); true } catch (ignored: Throwable) { false }
        }
        if (hidden.isNotEmpty()) sb.appendLine("Hidden-but-queryable IDs: ${hidden.joinToString()}")
        sb.appendLine()

        val all = LinkedHashSet<String>().apply { addAll(ids); addAll(hidden) }
        // add physical ids of logical cameras
        ids.forEach { id ->
            try { all.addAll(cm.getCameraCharacteristics(id).physicalCameraIds) } catch (ignored: Throwable) {}
        }
        all.forEach { id -> appendCamera(sb, cm, id, physicalOnly = id !in ids && id !in hidden) }
        return sb.toString()
    }

    private fun appendCamera(sb: StringBuilder, cm: CameraManager, id: String, physicalOnly: Boolean) {
        val c = try { cm.getCameraCharacteristics(id) } catch (t: Throwable) {
            sb.appendLine("=== Camera $id: cannot read (${t.message})\n"); return
        }
        val facing = when (c.get(CameraCharacteristics.LENS_FACING)) {
            CameraCharacteristics.LENS_FACING_BACK -> "BACK"; CameraCharacteristics.LENS_FACING_FRONT -> "FRONT"; else -> "EXTERNAL"
        }
        sb.appendLine("=== Camera $id · $facing${if (physicalOnly) " · physical (inside a logical camera)" else ""}")
        sb.appendLine("Hardware level: ${level(c.get(CameraCharacteristics.INFO_SUPPORTED_HARDWARE_LEVEL))}")
        sb.appendLine("Capabilities: ${c.get(CameraCharacteristics.REQUEST_AVAILABLE_CAPABILITIES)?.joinToString { CAPS[it] ?: it.toString() }}")
        if (c.physicalCameraIds.isNotEmpty()) sb.appendLine("Physical cameras inside: ${c.physicalCameraIds.joinToString()}")

        val focal = c.get(CameraCharacteristics.LENS_INFO_AVAILABLE_FOCAL_LENGTHS)
        val phys = c.get(CameraCharacteristics.SENSOR_INFO_PHYSICAL_SIZE)
        val pa = c.get(CameraCharacteristics.SENSOR_INFO_PIXEL_ARRAY_SIZE)
        sb.appendLine("Focal length: ${focal?.joinToString { "%.2f mm".format(it) }}")
        if (focal != null && phys != null) {
            val diag = hypot(phys.width, phys.height)
            sb.appendLine("35mm equivalent: ${(focal[0] * 43.27f / diag).roundToInt()} mm")
            sb.appendLine("Sensor: %.2f x %.2f mm (diag %.2f mm ≈ 1/%.2f\")".format(phys.width, phys.height, diag, 16f / diag))
        }
        if (pa != null) {
            sb.appendLine("Pixel array: ${pa.width}x${pa.height} (${mp(pa)})")
            if (phys != null) sb.appendLine("Pixel pitch: %.2f µm".format(phys.width / pa.width * 1000))
        }
        sb.appendLine("Aperture: ${c.get(CameraCharacteristics.LENS_INFO_AVAILABLE_APERTURES)?.joinToString { "f/$it" }}")
        sb.appendLine("Optical stabilisation (OIS): ${if (c.get(CameraCharacteristics.LENS_INFO_AVAILABLE_OPTICAL_STABILIZATION)?.contains(1) == true) "YES" else "no"}")
        sb.appendLine("Video stabilisation modes: ${c.get(CameraCharacteristics.CONTROL_AVAILABLE_VIDEO_STABILIZATION_MODES)?.joinToString()}")
        val minFocus = c.get(CameraCharacteristics.LENS_INFO_MINIMUM_FOCUS_DISTANCE)
        sb.appendLine("Autofocus: ${if (minFocus == null || minFocus == 0f) "fixed focus" else "yes, closest ≈ %.1f cm".format(100f / minFocus)}")
        c.get(CameraCharacteristics.SENSOR_INFO_SENSITIVITY_RANGE)?.let { sb.appendLine("ISO range: ${it.lower}–${it.upper}") }
        c.get(CameraCharacteristics.SENSOR_INFO_EXPOSURE_TIME_RANGE)?.let {
            sb.appendLine("Shutter range: 1/${(1e9 / it.lower).roundToInt()} s – %.2f s".format(it.upper / 1e9))
        }
        sb.appendLine("Flash: ${if (c.get(CameraCharacteristics.FLASH_INFO_AVAILABLE) == true) "yes" else "no"}")
        sb.appendLine("Max digital zoom: ${c.get(CameraCharacteristics.SCALER_AVAILABLE_MAX_DIGITAL_ZOOM)}x")
        if (Build.VERSION.SDK_INT >= 30) c.get(CameraCharacteristics.CONTROL_ZOOM_RATIO_RANGE)?.let {
            sb.appendLine("Zoom ratio range: ${it.lower}x – ${it.upper}x")
        }
        sb.appendLine("AE fps ranges: ${c.get(CameraCharacteristics.CONTROL_AE_AVAILABLE_TARGET_FPS_RANGES)?.joinToString { "${it.lower}-${it.upper}" }}")

        val map: StreamConfigurationMap? = c.get(CameraCharacteristics.SCALER_STREAM_CONFIGURATION_MAP)
        if (map != null) {
            sb.appendLine("JPEG sizes: ${sizes(map.getOutputSizes(ImageFormat.JPEG))}")
            sb.appendLine("JPEG high-res (slow) sizes: ${sizes(map.getHighResolutionOutputSizes(ImageFormat.JPEG))}")
            sb.appendLine("RAW sizes: ${sizes(map.getOutputSizes(ImageFormat.RAW_SENSOR))}")
            sb.appendLine("Video sizes: ${sizes(map.getOutputSizes(MediaRecorder::class.java), 8)}")
            val hs = map.highSpeedVideoSizes
            if (hs.isNotEmpty()) sb.appendLine("Slow-motion: " + hs.joinToString { s ->
                "${s.width}x${s.height}@${map.getHighSpeedVideoFpsRangesFor(s).maxOf { it.upper }}fps"
            })
        }
        if (Build.VERSION.SDK_INT >= 31) {
            c.get(CameraCharacteristics.SCALER_STREAM_CONFIGURATION_MAP_MAXIMUM_RESOLUTION)?.let {
                sb.appendLine("Ultra-high-res JPEG sizes: ${sizes(it.getOutputSizes(ImageFormat.JPEG))}")
                sb.appendLine("Ultra-high-res RAW sizes: ${sizes(it.getOutputSizes(ImageFormat.RAW_SENSOR))}")
            }
        }
        sb.appendLine()
    }
}
