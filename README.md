# Note20 Cam

<img src="branding/burn-camera-logo-512.png" width="128" alt="Burn Camera logo">

A simple camera app built specifically for the **Samsung Galaxy Note 20 Ultra**
(SM-N985F / SM-N986B Exynos 990, also runs on Snapdragon units).

## Features

| | |
|---|---|
| **PHOTO / VIDEO switch** | Big two-part switch with camera and video-camera icons. PHOTO = white, VIDEO = red. The shutter changes too (white disc → red dot → red square while recording), VIDEO mode puts a red border around the viewfinder, and a coloured badge at the top always says which mode you're in. |
| **LOW / MED / HIGH / MAX** | One tap. Photo: 2 MP / 5 MP / 12 MP / largest the phone allows (108 MP if Samsung exposes it). Video: 720p / 1080p / 4K / highest available, with matching bitrates (6 / 17 / 48 / 80 Mbps) and stabilisation where supported. |
| **Sharpest-lens zoom** | Reads the real focal lengths of every lens and always uses the longest real lens for the zoom you pick, so 5x uses the telephoto optics instead of blowing up the main camera. The zoom bar shows which lens is in use and whether the zoom is **optical** or **digital**. |
| **AI ZOOM** | When a photo is zoomed past a real lens (e.g. 10x, 20x, 30x), the app also saves an `_AI` copy. It recovers the real pixels and rebuilds them 4x with an on-device ESRGAN neural network (GPU, with CPU fallback). Fully offline. |
| **Camera Info** | (ⓘ button) A full report of every camera Android exposes: sensor size, pixel pitch, focal length, aperture, OIS, ISO/shutter ranges, JPEG/RAW/108 MP sizes, slow-motion modes, hardware level. Share/copy it. |
| **Choose where files go** | Folder button (top bar). Default is **DCIM/Camera**, the same folder the Samsung camera uses, so Samsung Gallery and OneDrive camera upload pick photos up automatically. You can switch to DCIM/Note20Cam or Pictures/Note20Cam, or pick **any folder** (SD card, a OneDrive folder, etc.) with Android's folder picker. If a chosen folder isn't reachable, the shot is saved to DCIM/Camera instead and never lost. |
| **Works offline** | Camera, AI ZOOM and saving never use the internet (AI runs on the phone's own GPU/CPU, works in flight mode). The only online feature is the manual update check below. |
| **Burn Updates (manual)** | ⓘ → **Check for updates**. Uses the same signed Burn Updates manifest as the Burn PC apps (`/updates/manifest.json`, RSA-3072 signature, HTTPS, size + SHA-256 check, never downgrades). Never checks automatically. |
| **Flashlight** | Dedicated on/off button (yellow when on), works in photo and video, even while recording. |
| Extras | Tap to focus, pinch to zoom, flash (photo) / torch (video), volume keys = shutter, front camera, last-shot thumbnail. |

File names follow the Samsung style: `20261128_221530.jpg`, `20261128_221530.mp4`, AI copies `20261128_221530_AI.jpg`.

## Signing: install, keep and reinstall the APK

Release APKs are signed with a permanent key (`note20cam-release.jks` + `keystore.properties`,
kept **out of git**). Because the key never changes:
- you can store the APK anywhere (phone, OneDrive, USB) and reinstall it later on the same phone;
- newer versions install over the old one without losing settings.

Keep the key file and its password safe. Without them a future build can't update an installed copy
(you would have to uninstall first). To build signed in GitHub Actions, add repository secrets
`NOTE20CAM_KEYSTORE_BASE64` (base64 of the .jks) and `NOTE20CAM_STORE_PASSWORD`.

## Publishing an update (Burn Updates)

1. Bump `versionCode` and `versionName` (x.y.z) in `app/build.gradle.kts`, build and sign the APK.
2. On the PC: `burn-updates\publish.ps1 -App note20cam -File Note20Cam-x.y.z.apk -Version x.y.z -Notes "what changed"`
   (publish.ps1 must allow the `.apk` extension).
3. On the phone: ⓘ → Check for updates → Update now.

## Building the APK

**Option A – GitHub Actions (no install needed):** push this folder to a GitHub repository.
The included workflow (`.github/workflows/build-apk.yml`) builds the APK on every push.
Download it from the run's **Artifacts** section (`Note20Cam-apk`) → `Note20Cam-0.2.0-release.apk`.

**Option B – Android Studio (Windows PC):** put `keystore.properties` and `note20cam-release.jks` in this folder,
then File → Open → this folder → wait for Gradle sync → Build → Generate APKs (or `gradlew.bat assembleRelease`).
Output: `app\build\outputs\apk\release\Note20Cam-0.2.0-release.apk`.

**Install on the phone:** copy the APK to the phone and tap it (allow "Install unknown apps" for
My Files / your file manager), or `adb install -r Note20Cam-0.2.0-release.apk`.

## Known limits (Samsung restrictions, not bugs)

- Samsung's own camera app has private access that other apps don't get. Depending on firmware,
  **108 MP, 8K video, 960 fps slow-motion and direct access to the ultra-wide/telephoto lenses may be blocked**
  for third-party apps. The Camera Info report shows exactly what your phone allows.
- AI ZOOM *predicts* fine detail. It makes edges and text much cleaner than plain digital zoom,
  but it can't recover detail the lens never captured. The original photo is always kept as well.
- AI processing takes roughly 10–60 s per photo depending on GPU/CPU. It runs in the background.

## Project layout

```
app/src/main/java/com/burncomputers/note20cam/
  MainActivity.kt   UI, CameraX binding, zoom, capture, recording
  Presets.kt        LOW / MED / HIGH / MAX definitions
  Lenses.kt         discovers the real lenses and their optical zoom factors
  AiZoom.kt         ESRGAN super-resolution (TensorFlow Lite) pipeline
  CameraReport.kt   Camera Info report
  Storage.kt        save location (DCIM/Camera default, any folder via picker), fallback
app/src/main/assets/esrgan.tflite   ESRGAN 4x model (TensorFlow examples, Apache 2.0)
branding/                           Burn Camera logo (SVG + 512 px PNG); launcher icon is a vector version
```

Tech: Kotlin, CameraX 1.4.2, TensorFlow Lite 2.16.1, Material 3. minSdk 29, targetSdk 34.
