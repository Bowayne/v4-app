package com.burncomputers.note20cam

import android.Manifest
import android.annotation.SuppressLint
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Intent
import android.content.pm.PackageManager
import android.content.res.ColorStateList
import android.graphics.Color
import android.graphics.Typeface
import android.hardware.camera2.CameraCaptureSession
import android.hardware.camera2.CaptureRequest
import android.hardware.camera2.CaptureResult
import android.hardware.camera2.TotalCaptureResult
import android.net.Uri
import android.os.ParcelFileDescriptor
import android.provider.DocumentsContract
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.provider.MediaStore
import android.provider.Settings
import android.util.Log
import android.util.Size
import android.util.TypedValue
import android.view.GestureDetector
import android.view.KeyEvent
import android.view.MotionEvent
import android.view.OrientationEventListener
import android.view.ScaleGestureDetector
import android.view.Surface
import android.view.View
import android.view.WindowManager
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import android.widget.Toast
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.camera.camera2.interop.Camera2Interop
import androidx.camera.camera2.interop.ExperimentalCamera2Interop
import androidx.camera.core.Camera
import androidx.camera.core.CameraInfo
import androidx.camera.core.CameraState
import androidx.camera.core.CameraSelector
import androidx.camera.core.DynamicRange
import androidx.camera.core.FocusMeteringAction
import androidx.camera.core.ImageCapture
import androidx.camera.core.ImageCaptureException
import androidx.camera.core.ImageProxy
import androidx.camera.core.Preview
import androidx.camera.core.ZoomState
import androidx.camera.core.resolutionselector.AspectRatioStrategy
import androidx.camera.core.resolutionselector.ResolutionSelector
import androidx.camera.core.resolutionselector.ResolutionStrategy
import androidx.camera.lifecycle.ProcessCameraProvider
import androidx.camera.video.FallbackStrategy
import androidx.camera.video.FileDescriptorOutputOptions
import androidx.camera.video.MediaStoreOutputOptions
import androidx.camera.video.PendingRecording
import androidx.camera.video.Quality
import androidx.camera.video.QualitySelector
import androidx.camera.video.Recorder
import androidx.camera.video.Recording
import androidx.camera.video.VideoCapture
import androidx.camera.video.VideoRecordEvent
import androidx.core.content.ContextCompat
import androidx.lifecycle.LiveData
import com.burncomputers.note20cam.databinding.ActivityMainBinding
import com.google.android.material.button.MaterialButton
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import java.io.OutputStream
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import kotlin.math.abs
import kotlin.math.roundToInt

@OptIn(ExperimentalCamera2Interop::class)
class MainActivity : AppCompatActivity() {

    companion object {
        private const val TAG = "Note20Cam"
    }

    private lateinit var b: ActivityMainBinding
    private val prefs by lazy { getSharedPreferences("note20cam", MODE_PRIVATE) }
    private val aiExecutor = Executors.newSingleThreadExecutor()
    private val ioExecutor = Executors.newSingleThreadExecutor()
    private val updateExecutor = Executors.newSingleThreadExecutor()
    private val ai by lazy { AiZoom(applicationContext) }
    private val zoomEnhancer by lazy { ZoomEnhancer(applicationContext, ai) }

    // Camera objects
    private var provider: ProcessCameraProvider? = null
    private var camera: Camera? = null
    private var zoomLive: LiveData<ZoomState>? = null
    private var stateLive: LiveData<CameraState>? = null

    // ---- always-on: never close, reconnect the camera by itself
    private val keepAlive = Handler(Looper.getMainLooper())
    private var isResumed = false
    private var lastBindAt = 0L
    private var notStreamingSince = 0L
    private var reconnectAttempts = 0
    private var imageCapture: ImageCapture? = null
    private var videoCapture: VideoCapture<Recorder>? = null
    private var recording: Recording? = null

    // User choices (remembered between launches)
    private var mode = Mode.PHOTO
    private var photoLevel = Level.HIGH
    private var videoLevel = Level.HIGH
    private var flashMode = ImageCapture.FLASH_MODE_OFF
    private var aiZoom = true
    private var useBack = true
    private var torchOn = false
    private lateinit var dest: Storage.Destination

    // Zoom / lens state
    private var backSetup = LensSetup(emptyList(), emptyMap())
    private var currentLens: Lens? = null
    private var totalZoom = 1f
    private var lastDigitalZoom = 1f
    @Volatile private var activePhysicalId: String? = null

    private var currentRotation = Surface.ROTATION_0
    private var orientationListener: OrientationEventListener? = null
    private var lastMediaUri: Uri? = null
    private var aiJobs = 0
    private var suppressQualityEvents = false

    private val permissionLauncher =
        registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
            if (has(Manifest.permission.CAMERA)) startCamera()
            else b.modeBadge.text = getString(R.string.need_camera)
        }

    private val folderLauncher =
        registerForActivityResult(ActivityResultContracts.OpenDocumentTree()) { uri ->
            if (uri != null) {
                try {
                    dest = Storage.fromPickedTree(this, uri)
                    Storage.save(prefs, dest)
                    toast("Saving to ${dest.label}")
                } catch (e: Exception) {
                    toast("Can't use that folder: ${e.message}")
                }
                updateModeUi()
            }
        }

    private val audioLauncher =
        registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
            if (!granted) toast("Videos will be recorded without sound")
        }

    // ------------------------------------------------------------------ lifecycle

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        b = ActivityMainBinding.inflate(layoutInflater)
        setContentView(b.root)
        // Screen stays on while the app is open (photo or video, recording or not),
        // so the phone never locks and closes the camera.
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        installCrashLogger()
        loadPrefs()
        setupUi()
        updateModeUi()

        if (has(Manifest.permission.CAMERA) && has(Manifest.permission.RECORD_AUDIO)) startCamera()
        else permissionLauncher.launch(arrayOf(Manifest.permission.CAMERA, Manifest.permission.RECORD_AUDIO))

        orientationListener = object : OrientationEventListener(this) {
            override fun onOrientationChanged(o: Int) {
                if (o == ORIENTATION_UNKNOWN) return
                val r = when (o) {
                    in 45 until 135 -> Surface.ROTATION_270
                    in 135 until 225 -> Surface.ROTATION_180
                    in 225 until 315 -> Surface.ROTATION_90
                    else -> Surface.ROTATION_0
                }
                if (r != currentRotation) {
                    currentRotation = r
                    imageCapture?.targetRotation = r
                    if (recording == null) videoCapture?.targetRotation = r
                }
            }
        }
    }

    override fun onStart() {
        super.onStart()
        orientationListener?.enable()
    }

    override fun onResume() {
        super.onResume()
        isResumed = true
        notStreamingSince = 0L
        // Coming back to the app: make sure the camera is running again.
        val closed = camera?.cameraInfo?.cameraState?.value?.type == CameraState.Type.CLOSED
        if (provider != null && (camera == null || closed)) bindCamera()
        keepAlive.removeCallbacks(watchdog)
        keepAlive.postDelayed(watchdog, 4000)
        showCrashNoticeIfAny()
    }

    override fun onPause() {
        super.onPause()
        isResumed = false
        keepAlive.removeCallbacksAndMessages(null)
    }

    /** Every 4 s: if the picture hasn't been live for a while, restart the camera. */
    private val watchdog = object : Runnable {
        override fun run() {
            if (!isResumed) return
            val now = SystemClock.elapsedRealtime()
            val streaming = b.preview.previewStreamState.value == androidx.camera.view.PreviewView.StreamState.STREAMING
            if (streaming) {
                notStreamingSince = 0L
            } else if (provider != null && has(Manifest.permission.CAMERA)) {
                if (notStreamingSince == 0L) notStreamingSince = now
                if (now - notStreamingSince > 8000 && now - lastBindAt > 8000) {
                    Log.w(TAG, "watchdog: preview not live, restarting camera")
                    showCameraStatus("Camera paused – reconnecting…")
                    if (recording != null) stopRecording()
                    bindCamera()
                    notStreamingSince = now
                }
            }
            keepAlive.postDelayed(this, 4000)
        }
    }

    /** Camera closed by the system (overheating, another app, error): say so and reconnect. */
    private fun onCameraState(state: CameraState) {
        val err = state.error
        if (state.type == CameraState.Type.OPEN && err == null) {
            reconnectAttempts = 0
            b.cameraStatus.visibility = View.GONE
            return
        }
        if (err == null) return
        val why = when (err.code) {
            CameraState.ERROR_CAMERA_IN_USE, CameraState.ERROR_MAX_CAMERAS_IN_USE -> "another app is using the camera"
            CameraState.ERROR_CAMERA_DISABLED -> "camera blocked by the phone (too hot or restricted)"
            CameraState.ERROR_DO_NOT_DISTURB_MODE_ENABLED -> "Do Not Disturb is blocking the camera"
            CameraState.ERROR_STREAM_CONFIG -> "camera settings problem"
            CameraState.ERROR_CAMERA_FATAL_ERROR -> "camera stopped unexpectedly"
            else -> "camera interrupted"
        }
        showCameraStatus("Camera paused: $why – reconnecting…")
        // CameraX retries "in use" by itself; for the rest we rebind with a growing delay.
        val delay = when {
            err.code == CameraState.ERROR_OTHER_RECOVERABLE_ERROR -> 0L
            else -> minOf(15000L, 2000L * (1 + reconnectAttempts))
        }
        if (delay > 0) {
            reconnectAttempts++
            keepAlive.removeCallbacks(rebind)     // never stack several reconnects
            keepAlive.postDelayed(rebind, delay)
        }
    }

    private val rebind = Runnable { if (isResumed) bindCamera() }

    private fun showCameraStatus(text: String) {
        b.cameraStatus.text = text
        b.cameraStatus.visibility = View.VISIBLE
    }

    // ---- crash log: if the app ever crashes, keep the details and offer them next time
    private fun installCrashLogger() {
        val previous = Thread.getDefaultUncaughtExceptionHandler()
        Thread.setDefaultUncaughtExceptionHandler { thread, e ->
            try {
                val text = "Note20 Cam ${BuildConfig.VERSION_NAME} crashed " +
                    java.text.SimpleDateFormat("yyyy-MM-dd HH:mm:ss", java.util.Locale.US).format(java.util.Date()) +
                    " on thread ${thread.name}\n" + Log.getStackTraceString(e)
                java.io.File(filesDir, "last-crash.txt").writeText(text)
            } catch (ignored: Throwable) {
            }
            previous?.uncaughtException(thread, e)
        }
    }

    private fun showCrashNoticeIfAny() {
        val f = java.io.File(filesDir, "last-crash.txt")
        if (!f.exists()) return
        val text = try { f.readText() } catch (e: Exception) { "" }
        f.delete()
        MaterialAlertDialogBuilder(this)
            .setIcon(R.mipmap.ic_launcher)
            .setTitle("Note20 Cam closed unexpectedly last time")
            .setMessage("Sorry about that. You can share the error details so it can be fixed.")
            .setPositiveButton("Share details") { _, _ ->
                startActivity(Intent.createChooser(
                    Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text),
                    "Share error details"
                ))
            }
            .setNegativeButton("OK", null)
            .show()
    }

    override fun onStop() {
        super.onStop()
        orientationListener?.disable()
        if (recording != null) stopRecording()
        // The camera closes when the app leaves the screen, so the light goes off too.
        torchOn = false
        updateModeUi()
    }

    override fun onDestroy() {
        super.onDestroy()
        aiExecutor.execute { ai.close() }
        aiExecutor.shutdown()
        ioExecutor.shutdown()
        updateExecutor.shutdown()
    }

    /** Volume buttons work as a shutter, like the Samsung camera. */
    override fun onKeyDown(keyCode: Int, event: KeyEvent): Boolean {
        if (keyCode == KeyEvent.KEYCODE_VOLUME_DOWN || keyCode == KeyEvent.KEYCODE_VOLUME_UP) {
            if (event.repeatCount == 0) onShutter()
            return true
        }
        return super.onKeyDown(keyCode, event)
    }

    // ------------------------------------------------------------------ setup

    private fun has(p: String) = ContextCompat.checkSelfPermission(this, p) == PackageManager.PERMISSION_GRANTED

    private fun loadPrefs() {
        mode = Mode.valueOf(prefs.getString("mode", Mode.PHOTO.name)!!)
        photoLevel = Level.valueOf(prefs.getString("photoLevel", Level.HIGH.name)!!)
        videoLevel = Level.valueOf(prefs.getString("videoLevel", Level.HIGH.name)!!)
        flashMode = prefs.getInt("flash", ImageCapture.FLASH_MODE_OFF)
        aiZoom = prefs.getBoolean("aiZoom3", true)
        dest = Storage.load(prefs, this)
    }

    private fun savePrefs() {
        prefs.edit()
            .putString("mode", mode.name)
            .putString("photoLevel", photoLevel.name)
            .putString("videoLevel", videoLevel.name)
            .putInt("flash", flashMode)
            .putBoolean("aiZoom3", aiZoom)
            .apply()
    }

    @SuppressLint("ClickableViewAccessibility")
    private fun setupUi() {
        b.thumbnail.clipToOutline = true
        b.shutter.setOnClickListener { onShutter() }
        b.modePhoto.setOnClickListener { setMode(Mode.PHOTO) }
        b.modeVideo.setOnClickListener { setMode(Mode.VIDEO) }
        b.btnFlip.setOnClickListener { flipCamera() }
        b.btnFlash.setOnClickListener { onFlashButton() }
        b.btnTorch.setOnClickListener { toggleTorch() }
        b.btnInfo.setOnClickListener { showMenu() }
        b.btnFolder.setOnClickListener { showFolderPicker() }
        b.btnAi.setOnClickListener {
            aiZoom = !aiZoom
            savePrefs()
            updateModeUi()
            updateZoomInfo()
            toast(
                if (aiZoom) "Multi-shot AI zoom ON: zoomed photos take ${ZoomEnhancer.BURST} shots, merge them and AI-sharpen (_AI copy)"
                else "AI OFF: zoomed photos still use multi-shot zoom (_MF copy)"
            )
        }
        b.thumbnail.setOnClickListener { openLastMedia() }

        b.qualityGroup.addOnButtonCheckedListener { _, id, checked ->
            if (!checked || suppressQualityEvents) return@addOnButtonCheckedListener
            val lvl = when (id) {
                R.id.qLow -> Level.LOW
                R.id.qMed -> Level.MEDIUM
                R.id.qHigh -> Level.HIGH
                else -> Level.MAX
            }
            if (mode == Mode.PHOTO) photoLevel = lvl else videoLevel = lvl
            savePrefs()
            bindCamera()
            toast(if (mode == Mode.PHOTO) Presets.photo(lvl).summary else Presets.video(lvl).summary)
        }

        // Pinch = zoom, tap = focus.
        val scale = ScaleGestureDetector(this, object : ScaleGestureDetector.SimpleOnScaleGestureListener() {
            override fun onScale(d: ScaleGestureDetector): Boolean {
                applyZoom(totalZoom * d.scaleFactor, allowLensSwitch = false)
                return true
            }

            override fun onScaleEnd(d: ScaleGestureDetector) {
                // When the pinch ends, jump to the sharpest real lens for this zoom level.
                applyZoom(totalZoom, allowLensSwitch = true)
            }
        })
        val tap = GestureDetector(this, object : GestureDetector.SimpleOnGestureListener() {
            override fun onSingleTapUp(e: MotionEvent): Boolean {
                focusAt(e.x, e.y); return true
            }
        })
        b.preview.setOnTouchListener { _, e ->
            scale.onTouchEvent(e)
            if (!scale.isInProgress) tap.onTouchEvent(e)
            true
        }
    }

    private fun startCamera() {
        val future = ProcessCameraProvider.getInstance(this)
        future.addListener({
            val p = future.get()
            provider = p
            backSetup = LensCatalog.discover(p)
            currentLens = backSetup.main
            totalZoom = 1f
            bindCamera()
        }, ContextCompat.getMainExecutor(this))
    }

    // ------------------------------------------------------------------ camera binding

    private fun bindCamera(retryOnFailure: Boolean = true) {
        val p = provider ?: return
        lastBindAt = SystemClock.elapsedRealtime()
        val selector = if (useBack) currentLens?.selector ?: CameraSelector.DEFAULT_BACK_CAMERA
        else CameraSelector.DEFAULT_FRONT_CAMERA
        val info: CameraInfo? = try { selector.filter(p.availableCameraInfos).firstOrNull() } catch (e: Exception) { null }

        p.unbindAll()
        activePhysicalId = null

        val aspect = if (mode == Mode.PHOTO) AspectRatioStrategy.RATIO_4_3_FALLBACK_AUTO_STRATEGY
        else AspectRatioStrategy.RATIO_16_9_FALLBACK_AUTO_STRATEGY
        val previewBuilder = Preview.Builder()
            .setResolutionSelector(ResolutionSelector.Builder().setAspectRatioStrategy(aspect).build())
        // Ask the camera which physical lens it is really using (for "optical vs digital" display).
        Camera2Interop.Extender(previewBuilder).setSessionCaptureCallback(object : CameraCaptureSession.CaptureCallback() {
            override fun onCaptureCompleted(session: CameraCaptureSession, request: CaptureRequest, result: TotalCaptureResult) {
                val id = result.get(CaptureResult.LOGICAL_MULTI_CAMERA_ACTIVE_PHYSICAL_ID)
                if (id != activePhysicalId) {
                    activePhysicalId = id
                    runOnUiThread { updateZoomInfo() }
                }
            }
        })
        val preview = previewBuilder.build().also { it.setSurfaceProvider(b.preview.surfaceProvider) }

        try {
            camera = if (mode == Mode.PHOTO) {
                val ic = buildImageCapture()
                imageCapture = ic
                videoCapture = null
                p.bindToLifecycle(this, selector, preview, ic)
            } else {
                val vc = buildVideoCapture(info)
                videoCapture = vc
                imageCapture = null
                p.bindToLifecycle(this, selector, preview, vc)
            }
        } catch (e: Exception) {
            Log.e(TAG, "Camera bind failed", e)
            val level = if (mode == Mode.PHOTO) photoLevel else videoLevel
            if (retryOnFailure && level == Level.MAX) {
                toast("MAX isn't available on this lens, using HIGH")
                if (mode == Mode.PHOTO) photoLevel = Level.HIGH else videoLevel = Level.HIGH
                bindCamera(retryOnFailure = false)
            } else {
                toast("Camera error: ${e.message}")
            }
            return
        }

        stateLive?.removeObservers(this)
        stateLive = camera?.cameraInfo?.cameraState?.also { live -> live.observe(this) { onCameraState(it) } }
        zoomLive?.removeObservers(this)
        zoomLive = camera?.cameraInfo?.zoomState?.also { live -> live.observe(this) { onZoomState(it) } }
        // Keep the flashlight on across mode changes and lens switches (if this camera has a light).
        if (torchOn) {
            if (camera?.cameraInfo?.hasFlashUnit() == true) camera?.cameraControl?.enableTorch(true)
            else torchOn = false
        }

        applyZoom(totalZoom, allowLensSwitch = false)
        updateModeUi()
        rebuildZoomStops()
        // Resolution info is only final once the camera stream is running.
        b.root.postDelayed({ updateBadge() }, 800)
    }

    private fun buildImageCapture(): ImageCapture {
        val preset = Presets.photo(photoLevel)
        val rs = ResolutionSelector.Builder()
            .setAspectRatioStrategy(AspectRatioStrategy.RATIO_4_3_FALLBACK_AUTO_STRATEGY)
        if (preset.targetSize == null) {
            // MAX: biggest size, including the slow "high resolution" sizes (where 108 MP lives if Samsung exposes it).
            rs.setResolutionStrategy(ResolutionStrategy.HIGHEST_AVAILABLE_STRATEGY)
                .setAllowedResolutionMode(ResolutionSelector.PREFER_HIGHER_RESOLUTION_OVER_CAPTURE_RATE)
        } else {
            rs.setResolutionStrategy(
                ResolutionStrategy(preset.targetSize, ResolutionStrategy.FALLBACK_RULE_CLOSEST_LOWER_THEN_HIGHER)
            )
        }
        return ImageCapture.Builder()
            .setCaptureMode(preset.captureMode)
            .setJpegQuality(preset.jpegQuality)
            .setFlashMode(flashMode)
            .setResolutionSelector(rs.build())
            .setTargetRotation(currentRotation)
            .build()
    }

    private fun buildVideoCapture(info: CameraInfo?): VideoCapture<Recorder> {
        val preset = Presets.video(videoLevel)
        val qualitySelector = if (preset.quality == Quality.HIGHEST) QualitySelector.from(Quality.HIGHEST)
        else QualitySelector.from(preset.quality, FallbackStrategy.lowerQualityOrHigherThan(preset.quality))
        val recorder = Recorder.Builder()
            .setQualitySelector(qualitySelector)
            .setTargetVideoEncodingBitRate(preset.bitRate)
            .build()
        val builder = VideoCapture.Builder(recorder).setTargetRotation(currentRotation)
        val canStabilise = info != null &&
            try { Recorder.getVideoCapabilities(info).isStabilizationSupported } catch (e: Exception) { false }
        if (preset.stabilization && canStabilise) builder.setVideoStabilizationEnabled(true)
        return builder.build()
    }

    // ------------------------------------------------------------------ zoom

    private fun zoomRange(): Pair<Float, Float> {
        if (useBack && backSetup.lenses.isNotEmpty()) return backSetup.minTotalZoom to backSetup.maxTotalZoom
        val zs = camera?.cameraInfo?.zoomState?.value
        return (zs?.minZoomRatio ?: 1f) to (zs?.maxZoomRatio ?: 8f)
    }

    /** Keep the lens table in sync with the real zoom range the camera reports once it's open. */
    private fun onZoomState(zs: ZoomState) {
        val lens = currentLens
        if (useBack && lens != null && (lens.minZoom != zs.minZoomRatio || lens.maxZoom != zs.maxZoomRatio)) {
            val updated = lens.copy(minZoom = zs.minZoomRatio, maxZoom = zs.maxZoomRatio)
            backSetup = backSetup.copy(lenses = backSetup.lenses.map { if (it.cameraId == lens.cameraId) updated else it })
            currentLens = updated
            rebuildZoomStops()
        }
        updateZoomInfo()
    }

    private fun applyZoom(target: Float, allowLensSwitch: Boolean) {
        val (minZ, maxZ) = zoomRange()
        totalZoom = target.coerceIn(minZ, maxZ)

        if (useBack && backSetup.lenses.size > 1 && allowLensSwitch && recording == null) {
            val want = backSetup.lensFor(totalZoom)
            if (want != null && want.cameraId != currentLens?.cameraId) {
                currentLens = want
                bindCamera()          // re-applies totalZoom on the new lens
                return
            }
        }
        val factor = if (useBack) currentLens?.factor ?: 1f else 1f
        val zs = camera?.cameraInfo?.zoomState?.value
        var ratio = totalZoom / factor
        if (zs != null) ratio = ratio.coerceIn(zs.minZoomRatio, zs.maxZoomRatio)
        camera?.cameraControl?.setZoomRatio(ratio)
        updateZoomInfo()
    }

    private fun fmtZoom(z: Float): String =
        if (abs(z - z.roundToInt()) < 0.05f) "${z.roundToInt()}x" else "%.1fx".format(z)

    private fun kindOf(factor: Float) = when {
        factor < 0.8f -> "ULTRA-WIDE"
        factor < 1.6f -> "MAIN"
        else -> "TELEPHOTO"
    }

    private fun updateZoomInfo() {
        val zs = camera?.cameraInfo?.zoomState?.value ?: return
        val ratio = zs.zoomRatio
        val lensFactor = if (useBack) currentLens?.factor ?: 1f else 1f
        val total = ratio * lensFactor
        val phys = activePhysicalId?.let { backSetup.physicalFactors[it] }

        val optical: Float
        val lensName: String
        when {
            !useBack -> { optical = 1f; lensName = "FRONT" }
            phys != null -> { optical = phys; lensName = kindOf(phys) }      // camera told us the real lens
            ratio < 1f -> { optical = total; lensName = "ULTRA-WIDE" }      // logical camera zoomed out
            backSetup.physicalFactors.isNotEmpty() -> {
                // Logical camera that didn't say which lens it uses: assume it switched to the longest
                // real lens that fits, so we never treat true optical zoom as "digital".
                val best = backSetup.physicalFactors.values.filter { it <= total * 1.02f }.maxOrNull() ?: lensFactor
                optical = maxOf(best, lensFactor); lensName = kindOf(optical)
            }
            else -> { optical = lensFactor; lensName = kindOf(lensFactor) }
        }
        val digital = (total / optical).coerceAtLeast(1f)
        lastDigitalZoom = digital

        val aiActive = aiZoom && mode == Mode.PHOTO && digital >= AiZoom.MIN_DIGITAL_ZOOM 
        val text = StringBuilder("${fmtZoom(total)} · $lensName")
        when {
            digital < 1.05f -> text.append(" · optical")
            aiActive -> text.append(" · digital ×%.1f · multi-shot AI zoom".format(digital))
            else -> text.append((if (mode == Mode.PHOTO) " · digital ×%.1f · multi-shot zoom" else " · digital ×%.1f").format(digital))
        }
        b.zoomInfo.text = text
        b.zoomInfo.setBackgroundResource(if (aiActive) R.drawable.bg_ai_chip else R.drawable.bg_pill)
        b.zoomInfo.setTextColor(
            if (digital >= 1.05f && !aiActive) getColor(R.color.photo_accent) else Color.WHITE
        )

        // highlight the matching zoom stop
        for (i in 0 until b.zoomRow.childCount) {
            val v = b.zoomRow.getChildAt(i) as TextView
            val stop = v.tag as Float
            val selected = abs(stop - total) / stop < 0.04f
            v.setBackgroundResource(if (selected) R.drawable.bg_pill_selected else R.drawable.bg_pill)
            v.setTextColor(if (selected) Color.BLACK else Color.WHITE)
        }
    }

    private fun rebuildZoomStops() {
        val (minZ, maxZ) = zoomRange()
        val stops = sortedSetOf<Float>()
        if (useBack) stops.addAll(backSetup.opticalStops())
        stops.add(1f)
        if (minZ < 0.95f) stops.add(LensSetup.roundStop(minZ))
        listOf(2f, 3f, 4f, 6f, 8f, 10f, 15f, 20f, 30f, 50f, 100f).forEach { stops.add(it) }
        val usable = stops.filter { it >= minZ - 0.01f && it <= maxZ + 0.01f }

        b.zoomRow.removeAllViews()
        val pad = dp(10)
        usable.forEach { stop ->
            val tv = TextView(this).apply {
                text = fmtZoom(stop)
                tag = stop
                setTextColor(Color.WHITE)
                setTypeface(typeface, Typeface.BOLD)
                setTextSize(TypedValue.COMPLEX_UNIT_SP, 12f)
                setPadding(pad, dp(5), pad, dp(5))
                setBackgroundResource(R.drawable.bg_pill)
                setOnClickListener { applyZoom(stop, allowLensSwitch = true) }
            }
            b.zoomRow.addView(tv, LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.WRAP_CONTENT, LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply { marginStart = dp(3); marginEnd = dp(3) })
        }
        updateZoomInfo()
    }

    private fun focusAt(x: Float, y: Float) {
        val cam = camera ?: return
        val point = b.preview.meteringPointFactory.createPoint(x, y)
        val action = FocusMeteringAction.Builder(point, FocusMeteringAction.FLAG_AF or FocusMeteringAction.FLAG_AE)
            .setAutoCancelDuration(5, TimeUnit.SECONDS)
            .build()
        cam.cameraControl.startFocusAndMetering(action)

        val ring = b.focusRing
        ring.x = x - ring.width / 2f
        ring.y = y - ring.height / 2f
        ring.visibility = View.VISIBLE
        ring.alpha = 1f
        ring.scaleX = 1.4f
        ring.scaleY = 1.4f
        ring.animate().scaleX(1f).scaleY(1f).setDuration(200).withEndAction {
            ring.animate().alpha(0f).setStartDelay(900).setDuration(300).start()
        }.start()
    }

    // ------------------------------------------------------------------ controls

    private fun setMode(m: Mode) {
        if (m == mode || recording != null) return
        mode = m
        savePrefs()
        if (m == Mode.VIDEO && !has(Manifest.permission.RECORD_AUDIO)) audioLauncher.launch(Manifest.permission.RECORD_AUDIO)
        bindCamera()
    }

    private fun flipCamera() {
        if (recording != null) return
        useBack = !useBack
        totalZoom = 1f
        currentLens = if (useBack) backSetup.main else null
        bindCamera()
    }

    private fun onFlashButton() {
        if (mode == Mode.PHOTO) {
            flashMode = when (flashMode) {
                ImageCapture.FLASH_MODE_OFF -> ImageCapture.FLASH_MODE_AUTO
                ImageCapture.FLASH_MODE_AUTO -> ImageCapture.FLASH_MODE_ON
                else -> ImageCapture.FLASH_MODE_OFF
            }
            imageCapture?.flashMode = flashMode
            savePrefs()
            toast(when (flashMode) {
                ImageCapture.FLASH_MODE_AUTO -> "Flash: AUTO"
                ImageCapture.FLASH_MODE_ON -> "Flash: ON"
                else -> "Flash: OFF"
            })
        }
        updateModeUi()
    }

    /** Flashlight: stays on until switched off. Works in PHOTO and VIDEO, even while recording. */
    private fun toggleTorch() {
        val cam = camera ?: return
        if (!cam.cameraInfo.hasFlashUnit()) {
            toast("This camera has no flashlight (switch to the back camera)")
            return
        }
        torchOn = !torchOn
        cam.cameraControl.enableTorch(torchOn)
        updateModeUi()
    }

    private fun onShutter() {
        if (mode == Mode.PHOTO) takePhoto() else toggleRecording()
    }

    private fun takePhoto() {
        val ic = imageCapture ?: return
        val name = Storage.newName()
        val d = dest
        var docUri: Uri? = null
        var stream: OutputStream? = null

        // A folder the user picked (SD card, OneDrive...) – written through Android's document system.
        if (d.kind == Storage.Kind.FOLDER && d.treeUri != null) {
            docUri = Storage.createInFolder(this, d.treeUri, "image/jpeg", "$name.jpg")
            stream = docUri?.let { try { contentResolver.openOutputStream(it) } catch (e: Exception) { null } }
            if (stream == null) {
                docUri?.let { deleteDoc(it) }
                docUri = null
                toast("Folder not available – saving to DCIM/Camera")
            }
        }
        val opts = if (stream != null) {
            ImageCapture.OutputFileOptions.Builder(stream).build()
        } else {
            val dir = if (d.kind == Storage.Kind.GALLERY) d.photoDir else Storage.SAMSUNG_CAMERA.photoDir
            ImageCapture.OutputFileOptions.Builder(
                contentResolver, MediaStore.Images.Media.EXTERNAL_CONTENT_URI,
                Storage.galleryValues("$name.jpg", "image/jpeg", dir)
            ).build()
        }
        val digital = lastDigitalZoom
        // Zoomed shot: grab a short burst for multi-frame zoom (+ AI), processed in the background.
        // If too much work is already queued, just save the normal photo so shooting never waits.
        val boost = digital >= AiZoom.MIN_DIGITAL_ZOOM && aiJobs < 3
        val job = if (boost) ZoomJob(name, digital, aiZoom, d, ZoomEnhancer.BURST - 1) else null

        b.captureFlash.alpha = 0.8f
        b.captureFlash.animate().alpha(0f).setDuration(250).start()
        // The shutter is never locked: every press is queued by the camera and saved in the background.

        ic.takePicture(opts, ContextCompat.getMainExecutor(this), object : ImageCapture.OnImageSavedCallback {
            override fun onImageSaved(output: ImageCapture.OutputFileResults) {
                try { stream?.close() } catch (ignored: Exception) {}
                val uri = output.savedUri ?: docUri
                if (uri == null) { job?.cancelled = true; return }
                setLastMedia(uri)
                job?.let { it.original = uri; maybeStartZoomJob(it) }
            }

            override fun onError(e: ImageCaptureException) {
                try { stream?.close() } catch (ignored: Exception) {}
                docUri?.let { deleteDoc(it) }
                job?.cancelled = true
                Log.e(TAG, "Photo failed", e)
                toast("Photo failed: ${e.message}")
            }
        })

        // Extra frames for the merge, captured straight after the original (kept in memory only).
        if (job != null) {
            showAiStatus("Hold still… taking ${ZoomEnhancer.BURST} shots")
            repeat(job.remaining) {
                ic.takePicture(ContextCompat.getMainExecutor(this), object : ImageCapture.OnImageCapturedCallback() {
                    override fun onCaptureSuccess(image: ImageProxy) {
                        try {
                            val buf = image.planes[0].buffer
                            val bytes = ByteArray(buf.remaining())
                            buf.get(bytes)
                            job.frames.add(bytes)
                        } catch (e: Exception) {
                            Log.w(TAG, "burst frame failed", e)
                        } finally {
                            image.close()
                        }
                        job.remaining--
                        maybeStartZoomJob(job)
                    }

                    override fun onError(exception: ImageCaptureException) {
                        job.remaining--
                        maybeStartZoomJob(job)
                    }
                })
            }
        }
    }

    /** One zoomed shot waiting for its burst frames. Only touched on the main thread. */
    private class ZoomJob(
        val name: String,
        val digital: Float,
        val useAi: Boolean,
        val dest: Storage.Destination,
        var remaining: Int,
    ) {
        val frames = mutableListOf<ByteArray>()
        var original: Uri? = null
        var cancelled = false
        var started = false
    }

    private fun deleteDoc(uri: Uri) {
        try { DocumentsContract.deleteDocument(contentResolver, uri) } catch (ignored: Exception) {}
    }

    /** Starts background processing once the original is saved and all burst frames are in. */
    private fun maybeStartZoomJob(job: ZoomJob) {
        if (job.started || job.cancelled || job.remaining > 0) return
        val original = job.original ?: return
        job.started = true
        aiJobs++
        showAiStatus(if (aiJobs > 1) "Multi-shot AI zoom… ($aiJobs in queue)" else "Multi-shot AI zoom…")
        aiExecutor.execute {
            val start = SystemClock.elapsedRealtime()
            var last = ""
            val result = try {
                zoomEnhancer.process(original, job.frames, job.digital, job.useAi, job.dest, job.name) { msg ->
                    if (msg != last) {
                        last = msg
                        runOnUiThread { showAiStatus(if (aiJobs > 1) "$msg ($aiJobs in queue)" else msg) }
                    }
                }
            } catch (t: Throwable) {
                Log.e(TAG, "zoom enhance failed", t)
                null
            }
            job.frames.clear()
            val secs = (SystemClock.elapsedRealtime() - start) / 1000
            runOnUiThread {
                aiJobs--
                if (result?.uri != null) {
                    setLastMedia(result.uri)
                    val what = if (result.usedAi) "multi-shot AI zoom" else "multi-shot zoom"
                    toast("Saved $what: ${result.framesUsed} of ${ZoomEnhancer.BURST} shots used, ${secs}s")
                } else {
                    toast("Zoom enhance failed – the normal photo is saved")
                }
                if (aiJobs == 0) b.aiStatus.visibility = View.GONE
            }
        }
    }

    private fun showAiStatus(text: String) {
        b.aiStatus.text = text
        b.aiStatus.visibility = View.VISIBLE
    }

    @SuppressLint("MissingPermission")
    private fun toggleRecording() {
        if (recording != null) { stopRecording(); return }
        val vc = videoCapture ?: return
        val name = Storage.newName()
        val d = dest
        var doc: Uri? = null
        var pfd: ParcelFileDescriptor? = null
        if (d.kind == Storage.Kind.FOLDER && d.treeUri != null) {
            doc = Storage.createInFolder(this, d.treeUri, "video/mp4", "$name.mp4")
            pfd = doc?.let { try { contentResolver.openFileDescriptor(it, "rw") } catch (e: Exception) { null } }
            if (pfd == null) {
                doc?.let { deleteDoc(it) }
                doc = null
                toast("Folder not available – saving to DCIM/Camera")
            }
        }
        // Each recording keeps its own file handles, so a late "finished" event can't close the next one.
        val recDoc: Uri? = doc
        val recPfd: ParcelFileDescriptor? = pfd

        var pending: PendingRecording = if (recPfd != null) {
            vc.output.prepareRecording(this, FileDescriptorOutputOptions.Builder(recPfd).build())
        } else {
            val dir = if (d.kind == Storage.Kind.GALLERY) d.videoDir else Storage.SAMSUNG_CAMERA.videoDir
            val opts = MediaStoreOutputOptions.Builder(contentResolver, MediaStore.Video.Media.EXTERNAL_CONTENT_URI)
                .setContentValues(Storage.galleryValues("$name.mp4", "video/mp4", dir))
                .build()
            vc.output.prepareRecording(this, opts)
        }
        if (has(Manifest.permission.RECORD_AUDIO)) pending = pending.withAudioEnabled()

        recording = pending.start(ContextCompat.getMainExecutor(this)) { event ->
            when (event) {
                is VideoRecordEvent.Status -> {
                    val s = TimeUnit.NANOSECONDS.toSeconds(event.recordingStats.recordedDurationNanos)
                    b.recTimer.text = "● REC %02d:%02d".format(s / 60, s % 60)
                }
                is VideoRecordEvent.Finalize -> {
                    try { recPfd?.close() } catch (ignored: Exception) {}
                    val uri = event.outputResults.outputUri.takeIf { it != Uri.EMPTY } ?: recDoc ?: Uri.EMPTY
                    if (uri != Uri.EMPTY) setLastMedia(uri)
                    if (event.hasError()) {
                        Log.w(TAG, "Recording finished with error ${event.error}", event.cause)
                        if (uri == Uri.EMPTY) toast("Recording failed (code ${event.error})")
                    } else {
                        toast("Video saved")
                    }
                }
                else -> Unit
            }
        }
        b.recTimer.text = "● REC 00:00"
        updateModeUi()
    }

    private fun stopRecording() {
        recording?.stop()
        recording = null
        updateModeUi()
    }

    // ------------------------------------------------------------------ UI state

    private fun updateModeUi() {
        val photo = mode == Mode.PHOTO
        val rec = recording != null
        val photoColor = getColor(R.color.photo)
        val videoColor = getColor(R.color.video)
        val muted = getColor(R.color.muted)

        // Mode switch: the active half is filled; photo = white, video = red.
        b.modePhoto.setBackgroundResource(if (photo) R.drawable.bg_mode_photo else 0)
        b.modeVideo.setBackgroundResource(if (!photo) R.drawable.bg_mode_video else 0)
        b.modePhotoIcon.imageTintList = ColorStateList.valueOf(if (photo) Color.BLACK else muted)
        b.modePhotoText.setTextColor(if (photo) Color.BLACK else muted)
        b.modeVideoIcon.imageTintList = ColorStateList.valueOf(if (!photo) Color.WHITE else muted)
        b.modeVideoText.setTextColor(if (!photo) Color.WHITE else muted)

        // Shutter: white disc (photo) / red dot (video) / red square (recording).
        b.shutter.setBackgroundResource(
            when {
                photo -> R.drawable.shutter_photo
                rec -> R.drawable.shutter_stop
                else -> R.drawable.shutter_video
            }
        )
        b.shutter.contentDescription = when {
            photo -> "Take photo"
            rec -> "Stop recording"
            else -> "Start recording"
        }
        b.videoFrame.visibility = if (photo) View.GONE else View.VISIBLE
        b.recTimer.visibility = if (rec) View.VISIBLE else View.GONE

        // Lock things that would interrupt a recording.
        val enabled = !rec
        listOf(b.modePhoto, b.modeVideo, b.btnFlip, b.qLow, b.qMed, b.qHigh, b.qMax).forEach {
            it.isEnabled = enabled
            it.alpha = if (enabled) 1f else 0.35f
        }

        // Quality buttons coloured to match the mode.
        val level = if (photo) photoLevel else videoLevel
        val accent = if (photo) getColor(R.color.photo_accent) else videoColor
        val states = arrayOf(intArrayOf(android.R.attr.state_checked), intArrayOf())
        listOf(b.qLow, b.qMed, b.qHigh, b.qMax).forEach { btn: MaterialButton ->
            btn.backgroundTintList = ColorStateList(states, intArrayOf(accent, 0x66000000))
            btn.setTextColor(ColorStateList(states, intArrayOf(if (photo) Color.BLACK else Color.WHITE, Color.WHITE)))
            btn.strokeColor = ColorStateList.valueOf(accent)
        }
        suppressQualityEvents = true
        b.qualityGroup.check(
            when (level) {
                Level.LOW -> R.id.qLow
                Level.MEDIUM -> R.id.qMed
                Level.HIGH -> R.id.qHigh
                Level.MAX -> R.id.qMax
            }
        )
        suppressQualityEvents = false
        updateDescription()

        // Flash / torch
        if (photo) {
            b.btnFlash.setImageResource(
                when (flashMode) {
                    ImageCapture.FLASH_MODE_AUTO -> R.drawable.ic_flash_auto
                    ImageCapture.FLASH_MODE_ON -> R.drawable.ic_flash_on
                    else -> R.drawable.ic_flash_off
                }
            )
            b.btnFlash.imageTintList = ColorStateList.valueOf(
                if (flashMode == ImageCapture.FLASH_MODE_OFF) Color.WHITE else getColor(R.color.photo_accent)
            )
        }
        // Photo flash only fires when a photo is taken, so it's hidden in VIDEO mode.
        b.btnFlash.visibility = if (photo) View.VISIBLE else View.GONE

        // Flashlight button: yellow and filled when ON, so it's obvious at a glance.
        b.btnTorch.setBackgroundResource(if (torchOn) R.drawable.bg_round_button_on else R.drawable.bg_round_button)
        b.btnTorch.imageTintList = ColorStateList.valueOf(if (torchOn) Color.BLACK else Color.WHITE)
        b.btnTorch.contentDescription = if (torchOn) "Flashlight on – tap to turn off" else "Flashlight off – tap to turn on"

        // AI toggle (photo only)
        b.btnAi.visibility = if (photo) View.VISIBLE else View.GONE
        b.btnAi.setBackgroundResource(if (aiZoom) R.drawable.bg_ai_chip else R.drawable.bg_pill)
        b.btnAi.alpha = if (aiZoom) 1f else 0.7f

        updateBadge()
        b.btnInfo.imageTintList = ColorStateList.valueOf(photoColor)
    }

    /** Big coloured badge at the top: PHOTO (white) or VIDEO (red) + the real output resolution. */
    private fun updateBadge() {
        val photo = mode == Mode.PHOTO
        val res: Size? = if (photo) imageCapture?.resolutionInfo?.resolution else videoResolution()
        val resText = res?.let {
            val mp = it.width * it.height / 1_000_000f
            if (photo) " · %.1f MP".format(mp) else " · ${videoLabel(it)}"
        } ?: ""
        val title = if (photo) "PHOTO" else if (recording != null) "● RECORDING" else "VIDEO"
        b.modeBadge.text = title + resText
        b.modeBadge.setBackgroundResource(if (photo) R.drawable.bg_mode_photo else R.drawable.bg_mode_video)
        b.modeBadge.setTextColor(if (photo) Color.BLACK else Color.WHITE)
        val icon = ContextCompat.getDrawable(this, if (photo) R.drawable.ic_photo else R.drawable.ic_video)?.mutate()
        icon?.setTint(if (photo) Color.BLACK else Color.WHITE)
        icon?.setBounds(0, 0, dp(13), dp(13))
        b.modeBadge.setCompoundDrawablesRelative(icon, null, null, null)
        updateDescription()
    }

    /** Line under LOW/MED/HIGH/MAX: what the preset means, the real output size, and where files go. */
    private fun updateDescription() {
        val photo = mode == Mode.PHOTO
        val summary = if (photo) Presets.photo(photoLevel).summary else Presets.video(videoLevel).summary
        val res: Size? = if (photo) imageCapture?.resolutionInfo?.resolution else videoResolution()
        val real = res?.let { " (${it.width}×${it.height})" } ?: ""
        b.qualityDesc.text = "$summary$real\nSaving to: ${dest.label}"
    }

    /**
     * Video resolution actually used: the preset's quality, or the next lower one the camera
     * supports (same rule as the recorder's fallback). VideoCapture doesn't report it directly.
     */
    private fun videoResolution(): Size? {
        if (videoCapture == null) return null
        val info = camera?.cameraInfo ?: return null
        val wanted = Presets.video(videoLevel).quality
        return try {
            val supported = Recorder.getVideoCapabilities(info).getSupportedQualities(DynamicRange.SDR)
            val order = listOf(Quality.UHD, Quality.FHD, Quality.HD, Quality.SD)
            val q = if (wanted == Quality.HIGHEST) order.firstOrNull { it in supported }
            else order.dropWhile { it != wanted }.firstOrNull { it in supported } ?: order.lastOrNull { it in supported }
            q?.let { QualitySelector.getResolution(info, it) }
        } catch (e: Exception) {
            null
        }
    }

    private fun videoLabel(s: Size): String {
        val h = minOf(s.width, s.height)
        return when {
            h >= 4000 -> "8K"
            h >= 2000 -> "4K"
            h >= 1000 -> "1080p"
            h >= 700 -> "720p"
            else -> "${h}p"
        }
    }

    // ------------------------------------------------------------------ media / info

    private fun setLastMedia(uri: Uri) {
        lastMediaUri = uri
        ioExecutor.execute {
            val bmp = Storage.thumbnail(this, uri)
            runOnUiThread { if (bmp != null) b.thumbnail.setImageBitmap(bmp) }
        }
    }

    private fun openLastMedia() {
        val uri = lastMediaUri ?: return
        try {
            startActivity(
                Intent(Intent.ACTION_VIEW).setDataAndType(uri, contentResolver.getType(uri))
                    .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
            )
        } catch (e: Exception) {
            toast("No gallery app found")
        }
    }

    private fun appView(): String {
        val sb = StringBuilder("--- What this app sees (CameraX) ---\n")
        backSetup.lenses.forEach {
            sb.appendLine("Lens id ${it.cameraId}: ${it.kind}, %.2fx optical, %d mm eq, zoom %.2f–%.1fx".format(
                it.factor, it.equivMm.roundToInt(), it.minZoom, it.maxZoom))
        }
        if (backSetup.physicalFactors.isNotEmpty()) sb.appendLine("Hidden physical lenses: " +
            backSetup.physicalFactors.entries.joinToString { "${it.key}=%.2fx".format(it.value) })
        provider?.availableCameraInfos?.forEach { info ->
            try {
                val q = Recorder.getVideoCapabilities(info).getSupportedQualities(DynamicRange.SDR)
                val id = androidx.camera.camera2.interop.Camera2CameraInfo.from(info).cameraId
                sb.appendLine("Camera $id video qualities: ${q.joinToString { Presets.label(it) }}")
            } catch (ignored: Throwable) {
            }
        }
        sb.appendLine("Current photo output: ${imageCapture?.resolutionInfo?.resolution ?: "-"}")
        sb.appendLine("Current video output: ${videoResolution() ?: "-"}")
        sb.appendLine("AI engine: ${ai.engine} (on-device, offline)")
        sb.appendLine("Saving to: ${dest.label}")
        return sb.toString()
    }

    private fun showInfo() {
        val report = try { CameraReport.build(this) } catch (t: Throwable) { "Report failed: ${t.message}\n" }
        val text = report + "\n" + appView()
        val tv = TextView(this).apply {
            setText(text)
            typeface = Typeface.MONOSPACE
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 11f)
            setTextIsSelectable(true)
            setPadding(dp(16), dp(8), dp(16), dp(8))
        }
        MaterialAlertDialogBuilder(this)
            .setIcon(R.mipmap.ic_launcher)
            .setTitle("Camera info – this phone")
            .setView(ScrollView(this).apply { addView(tv) })
            .setPositiveButton("Share") { _, _ ->
                startActivity(Intent.createChooser(
                    Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text),
                    "Share camera report"
                ))
            }
            .setNeutralButton("Copy") { _, _ ->
                (getSystemService(CLIPBOARD_SERVICE) as ClipboardManager)
                    .setPrimaryClip(ClipData.newPlainText("camera report", text))
                toast("Copied")
            }
            .setNegativeButton("Close", null)
            .show()
    }

    private fun showFolderPicker() {
        val presets = Storage.PRESETS
        val custom = dest.takeIf { it.kind == Storage.Kind.FOLDER }
        val items = presets.map { it.label }.toMutableList()
        if (custom != null) items.add(custom.label)
        items.add("Choose another folder… (SD card, OneDrive, any folder)")
        val checked = if (custom != null) presets.size else presets.indexOfFirst { it.photoDir == dest.photoDir }.coerceAtLeast(0)

        MaterialAlertDialogBuilder(this)
            .setTitle("Save photos & videos to")
            .setSingleChoiceItems(items.toTypedArray(), checked) { dialog, which ->
                when {
                    which < presets.size -> {
                        dest = presets[which]
                        Storage.save(prefs, dest)
                        updateModeUi()
                        dialog.dismiss()
                    }
                    custom != null && which == presets.size -> dialog.dismiss()
                    else -> {
                        dialog.dismiss()
                        folderLauncher.launch(null)
                    }
                }
            }
            .setNegativeButton("Close", null)
            .show()
    }

    // ------------------------------------------------------------------ menu / Burn Updates

    private fun showMenu() {
        val items = arrayOf(
            "Check for updates   (installed: v${BuildConfig.VERSION_NAME})",
            "Save location: ${dest.label}",
            "Camera info report",
        )
        MaterialAlertDialogBuilder(this)
            .setIcon(R.mipmap.ic_launcher)
            .setTitle("Note20 Cam v${BuildConfig.VERSION_NAME}")
            .setItems(items) { _, which ->
                when (which) {
                    0 -> checkForUpdates()
                    1 -> showFolderPicker()
                    else -> showInfo()
                }
            }
            .setNegativeButton("Close", null)
            .show()
    }

    /** A small dialog with the Burn logo and a status line we can update. */
    private fun busyDialog(text: String): Pair<androidx.appcompat.app.AlertDialog, TextView> {
        val tv = TextView(this).apply {
            setText(text)
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 16f)
            setPadding(dp(24), dp(16), dp(24), dp(8))
        }
        val dlg = MaterialAlertDialogBuilder(this)
            .setIcon(R.mipmap.ic_launcher)
            .setTitle("Burn Updates")
            .setView(tv)
            .setCancelable(false)
            .show()
        return dlg to tv
    }

    private fun message(title: String, text: String) {
        MaterialAlertDialogBuilder(this).setIcon(R.mipmap.ic_launcher).setTitle(title).setMessage(text)
            .setPositiveButton("OK", null).show()
    }

    /** Manual update check (never automatic). Same signed Burn Updates manifest as the PC apps. */
    private fun checkForUpdates() {
        if (recording != null) { toast("Stop recording first"); return }
        val (dlg, _) = busyDialog("Checking for updates…")
        updateExecutor.execute {
            val result = BurnUpdates.check(BuildConfig.VERSION_NAME)
            runOnUiThread {
                dlg.dismiss()
                when (result) {
                    is BurnUpdates.Result.UpToDate ->
                        message("Up to date", "You have the latest version (v${BuildConfig.VERSION_NAME}).")
                    is BurnUpdates.Result.Failed ->
                        message("Couldn't check for updates", result.reason.replaceFirstChar { it.uppercase() } + ".")
                    is BurnUpdates.Result.Available -> {
                        val r = result.release
                        val mb = r.size / 1_048_576f
                        MaterialAlertDialogBuilder(this)
                            .setIcon(R.mipmap.ic_launcher)
                            .setTitle("Update available: v${r.version}")
                            .setMessage(
                                "Installed: v${BuildConfig.VERSION_NAME}\nNew: v${r.version} (%.1f MB)\n\n".format(mb) +
                                    r.notes.ifBlank { "Bug fixes and improvements." } +
                                    "\n\nYour photos, videos and settings are kept."
                            )
                            .setPositiveButton("Update now") { _, _ -> startUpdate(r) }
                            .setNegativeButton("Later", null)
                            .show()
                    }
                }
            }
        }
    }

    private fun startUpdate(r: BurnUpdates.Release) {
        // Android requires a one-time "Install unknown apps" switch for this app.
        if (!packageManager.canRequestPackageInstalls()) {
            MaterialAlertDialogBuilder(this)
                .setIcon(R.mipmap.ic_launcher)
                .setTitle("One-time permission")
                .setMessage("To install updates, allow Note20 Cam to install apps.\n\nOn the next screen turn on \"Allow from this source\", then come back and tap Update again.")
                .setPositiveButton("Open settings") { _, _ ->
                    try {
                        startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:$packageName")))
                    } catch (e: Exception) {
                        toast("Open Settings › Apps › Note20 Cam › Install unknown apps")
                    }
                }
                .setNegativeButton("Cancel", null)
                .show()
            return
        }
        val (dlg, status) = busyDialog("Downloading v${r.version}…")
        updateExecutor.execute {
            var last = -1
            try {
                val apk = BurnUpdates.download(this, r) { p ->
                    val pct = (p * 100).toInt()
                    if (pct != last) { last = pct; runOnUiThread { status.text = "Downloading v${r.version}… $pct%" } }
                }
                runOnUiThread { status.text = "Verified ✓  Starting install…" }
                BurnUpdates.install(this, apk)
                runOnUiThread { dlg.dismiss() }
            } catch (e: Exception) {
                Log.e(TAG, "update failed", e)
                runOnUiThread {
                    dlg.dismiss()
                    message("Update failed", (e.message ?: "unknown error") + "\n\nThe current version is still installed.")
                }
            }
        }
    }

    private fun dp(v: Int) = (v * resources.displayMetrics.density).roundToInt()
    private fun toast(msg: String) = Toast.makeText(this, msg, Toast.LENGTH_SHORT).show()
}
