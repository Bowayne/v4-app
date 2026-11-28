import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

// Permanent release key, so a newer APK installs over the old one and you can reinstall any
// saved APK on the same phone. Read from keystore.properties (never committed) or CI secrets.
val keystoreProps = Properties().apply {
    val f = rootProject.file("keystore.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}
fun signingValue(key: String, env: String): String? = keystoreProps.getProperty(key) ?: System.getenv(env)
val releaseStoreFile = signingValue("storeFile", "NOTE20CAM_STORE_FILE")?.let { rootProject.file(it) }
val hasReleaseKey = releaseStoreFile?.exists() == true

android {
    namespace = "com.burncomputers.note20cam"
    compileSdk = 35

    defaultConfig {
        applicationId = "com.burncomputers.note20cam"
        // Note 20 Ultra shipped with Android 10 (API 29) and updates to Android 13 (API 33).
        minSdk = 29
        targetSdk = 34
        versionCode = 3
        versionName = "0.2.1"
    }

    signingConfigs {
        create("release") {
            if (hasReleaseKey) {
                storeFile = releaseStoreFile
                storePassword = signingValue("storePassword", "NOTE20CAM_STORE_PASSWORD")
                keyAlias = signingValue("keyAlias", "NOTE20CAM_KEY_ALIAS")
                keyPassword = signingValue("keyPassword", "NOTE20CAM_KEY_PASSWORD")
            }
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            signingConfig = when {
                hasReleaseKey -> signingConfigs.getByName("release")
                // CI without the key: build unsigned, then sign separately with the permanent key.
                System.getenv("NOTE20CAM_UNSIGNED") == "true" -> null
                else -> signingConfigs.getByName("debug")
            }
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
    }

    buildFeatures {
        viewBinding = true
        buildConfig = true
    }

    // The AI model is memory-mapped straight out of the APK, so it must not be compressed.
    androidResources {
        noCompress.add("tflite")
    }
}

// APK file name: Note20Cam-0.2.0-release.apk
base {
    archivesName.set("Note20Cam-${android.defaultConfig.versionName}")
}

dependencies {
    val cameraX = "1.4.2"
    implementation("androidx.camera:camera-core:$cameraX")
    implementation("androidx.camera:camera-camera2:$cameraX")
    implementation("androidx.camera:camera-lifecycle:$cameraX")
    implementation("androidx.camera:camera-video:$cameraX")
    implementation("androidx.camera:camera-view:$cameraX")

    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.appcompat:appcompat:1.7.0")
    implementation("androidx.activity:activity-ktx:1.9.3")
    implementation("androidx.exifinterface:exifinterface:1.3.7")
    implementation("com.google.android.material:material:1.12.0")

    // On-device AI super-resolution (ESRGAN) for zoomed photos.
    implementation("org.tensorflow:tensorflow-lite:2.16.1")
    implementation("org.tensorflow:tensorflow-lite-gpu:2.16.1")
    implementation("org.tensorflow:tensorflow-lite-gpu-api:2.16.1")
}
