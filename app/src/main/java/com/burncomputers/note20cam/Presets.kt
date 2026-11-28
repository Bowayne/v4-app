package com.burncomputers.note20cam

import android.util.Size
import androidx.camera.core.ImageCapture
import androidx.camera.video.Quality

enum class Mode { PHOTO, VIDEO }

/** The four simple choices shown on screen. */
enum class Level { LOW, MEDIUM, HIGH, MAX }

data class PhotoPreset(
    /** Target size in sensor orientation (landscape). null = biggest the phone will give us. */
    val targetSize: Size?,
    val jpegQuality: Int,
    val captureMode: Int,
    val summary: String,
)

data class VideoPreset(
    val quality: Quality,
    val bitRate: Int,
    val stabilization: Boolean,
    val summary: String,
)

/**
 * Tuned for the Galaxy Note 20 Ultra:
 *  - Main camera: 108 MP ISOCELL HM1, normally delivers 12 MP (4000x3000) binned output.
 *  - "MAX" asks for the largest size Samsung exposes to apps (108 MP if allowed, else 12 MP).
 */
object Presets {
    fun photo(level: Level): PhotoPreset = when (level) {
        Level.LOW -> PhotoPreset(Size(1600, 1200), 75, ImageCapture.CAPTURE_MODE_MINIMIZE_LATENCY, "≈2 MP · small files · fastest")
        Level.MEDIUM -> PhotoPreset(Size(2560, 1920), 88, ImageCapture.CAPTURE_MODE_MINIMIZE_LATENCY, "≈5 MP · everyday shots")
        Level.HIGH -> PhotoPreset(Size(4000, 3000), 95, ImageCapture.CAPTURE_MODE_MAXIMIZE_QUALITY, "12 MP · full sensor quality")
        Level.MAX -> PhotoPreset(null, 100, ImageCapture.CAPTURE_MODE_MAXIMIZE_QUALITY, "Largest the phone allows · best JPEG")
    }

    fun video(level: Level): VideoPreset = when (level) {
        Level.LOW -> VideoPreset(Quality.HD, 6_000_000, false, "720p · 6 Mbps · small files")
        Level.MEDIUM -> VideoPreset(Quality.FHD, 17_000_000, true, "1080p · 17 Mbps · stabilised")
        Level.HIGH -> VideoPreset(Quality.UHD, 48_000_000, true, "4K · 48 Mbps · stabilised")
        Level.MAX -> VideoPreset(Quality.HIGHEST, 80_000_000, true, "Highest available · 80 Mbps")
    }

    fun label(q: Quality): String = when (q) {
        Quality.UHD -> "4K"
        Quality.FHD -> "1080p"
        Quality.HD -> "720p"
        Quality.SD -> "480p"
        else -> "Best"
    }
}
