package com.burncomputers.note20cam

import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.content.SharedPreferences
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Point
import android.net.Uri
import android.provider.DocumentsContract
import android.provider.MediaStore
import android.util.Log
import android.util.Size
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * Where photos and videos are saved.
 *
 * Default = DCIM/Camera, the same folder the Samsung camera uses, so Samsung Gallery and
 * OneDrive camera upload pick the files up automatically. The user can switch to another
 * gallery folder, or pick ANY folder (SD card, OneDrive, etc.) through Android's folder picker.
 *
 * Everything is local; this app has no internet permission at all.
 */
object Storage {
    private const val TAG = "Storage"

    enum class Kind { GALLERY, FOLDER }

    data class Destination(
        val kind: Kind,
        /** GALLERY: relative path for photos, e.g. "DCIM/Camera". */
        val photoDir: String = "DCIM/Camera",
        /** GALLERY: relative path for videos (Android only allows DCIM/ or Movies/ for videos). */
        val videoDir: String = "DCIM/Camera",
        /** FOLDER: the tree Uri picked by the user. */
        val treeUri: Uri? = null,
        val label: String,
    )

    val SAMSUNG_CAMERA = Destination(Kind.GALLERY, "DCIM/Camera", "DCIM/Camera", null, "Samsung Camera folder (DCIM/Camera)")
    val DCIM_APP = Destination(Kind.GALLERY, "DCIM/Note20Cam", "DCIM/Note20Cam", null, "DCIM/Note20Cam")
    val PICTURES_APP = Destination(Kind.GALLERY, "Pictures/Note20Cam", "Movies/Note20Cam", null, "Pictures/Note20Cam (videos in Movies/Note20Cam)")
    val PRESETS = listOf(SAMSUNG_CAMERA, DCIM_APP, PICTURES_APP)

    fun load(prefs: SharedPreferences, context: Context): Destination {
        val kind = prefs.getString("dest_kind", null) ?: return SAMSUNG_CAMERA
        if (kind == Kind.FOLDER.name) {
            val uri = prefs.getString("dest_tree", null)?.let(Uri::parse) ?: return SAMSUNG_CAMERA
            // Permission can be lost (folder deleted, SD card removed, app reinstalled).
            val stillAllowed = context.contentResolver.persistedUriPermissions.any { it.uri == uri && it.isWritePermission }
            if (!stillAllowed) return SAMSUNG_CAMERA
            return Destination(Kind.FOLDER, treeUri = uri, label = prefs.getString("dest_label", null) ?: folderLabel(uri))
        }
        val photo = prefs.getString("dest_photo", null) ?: return SAMSUNG_CAMERA
        return PRESETS.firstOrNull { it.photoDir == photo } ?: SAMSUNG_CAMERA
    }

    fun save(prefs: SharedPreferences, d: Destination) {
        prefs.edit()
            .putString("dest_kind", d.kind.name)
            .putString("dest_photo", d.photoDir)
            .putString("dest_tree", d.treeUri?.toString())
            .putString("dest_label", d.label)
            .apply()
    }

    /** Called with the result of ACTION_OPEN_DOCUMENT_TREE. */
    fun fromPickedTree(context: Context, uri: Uri): Destination {
        context.contentResolver.takePersistableUriPermission(
            uri, Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_GRANT_WRITE_URI_PERMISSION
        )
        return Destination(Kind.FOLDER, treeUri = uri, label = folderLabel(uri))
    }

    /** "primary:DCIM/Holiday" -> "Phone › DCIM/Holiday", OneDrive etc. show their provider name. */
    fun folderLabel(uri: Uri): String {
        val id = try { DocumentsContract.getTreeDocumentId(uri) } catch (e: Exception) { return uri.toString() }
        val authority = uri.authority ?: ""
        return when {
            authority == "com.android.externalstorage.documents" && id.startsWith("primary:") -> "Phone › " + id.removePrefix("primary:")
            authority == "com.android.externalstorage.documents" -> "SD card › " + id.substringAfter(':')
            authority.contains("skydrive", true) || authority.contains("onedrive", true) -> "OneDrive › " + id.substringAfterLast('/')
            else -> "$authority › ${id.substringAfterLast('/')}"
        }
    }

    /** Samsung-style file names: 20261128_221530.jpg */
    fun newName(): String = SimpleDateFormat("yyyyMMdd_HHmmss", Locale.US).format(Date())

    fun galleryValues(name: String, mime: String, relativePath: String, pending: Boolean = false) = ContentValues().apply {
        put(MediaStore.MediaColumns.DISPLAY_NAME, name)
        put(MediaStore.MediaColumns.MIME_TYPE, mime)
        put(MediaStore.MediaColumns.RELATIVE_PATH, relativePath)
        if (pending) put(MediaStore.MediaColumns.IS_PENDING, 1)
    }

    /** Create an empty file inside a user-picked folder. Returns null if the folder isn't usable. */
    fun createInFolder(context: Context, tree: Uri, mime: String, displayName: String): Uri? = try {
        val parent = DocumentsContract.buildDocumentUriUsingTree(tree, DocumentsContract.getTreeDocumentId(tree))
        DocumentsContract.createDocument(context.contentResolver, parent, mime, displayName)
    } catch (e: Exception) {
        Log.w(TAG, "Cannot create file in picked folder", e)
        null
    }

    /** Save a finished bitmap (used by AI ZOOM) to the current destination. */
    fun saveJpeg(context: Context, dest: Destination, fileName: String, bitmap: Bitmap, quality: Int = 95): Uri? {
        val resolver = context.contentResolver
        if (dest.kind == Kind.FOLDER && dest.treeUri != null) {
            val uri = createInFolder(context, dest.treeUri, "image/jpeg", fileName)
            if (uri != null) {
                val ok = try {
                    resolver.openOutputStream(uri)?.use { bitmap.compress(Bitmap.CompressFormat.JPEG, quality, it) } == true
                } catch (e: Exception) { Log.w(TAG, "Write to folder failed", e); false }
                if (ok) return uri
                try { DocumentsContract.deleteDocument(resolver, uri) } catch (ignored: Exception) {}
            }
            // fall through to the Samsung camera folder so the photo is never lost
        }
        val dir = if (dest.kind == Kind.GALLERY) dest.photoDir else SAMSUNG_CAMERA.photoDir
        val uri = resolver.insert(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, galleryValues(fileName, "image/jpeg", dir, pending = true))
            ?: return null
        resolver.openOutputStream(uri)?.use { bitmap.compress(Bitmap.CompressFormat.JPEG, quality, it) }
        resolver.update(uri, ContentValues().apply { put(MediaStore.MediaColumns.IS_PENDING, 0) }, null, null)
        return uri
    }

    /** Small preview for the gallery button; works for gallery files and picked-folder files. */
    fun thumbnail(context: Context, uri: Uri): Bitmap? {
        val resolver = context.contentResolver
        try { return resolver.loadThumbnail(uri, Size(240, 240), null) } catch (ignored: Throwable) {}
        try {
            DocumentsContract.getDocumentThumbnail(resolver, uri, Point(240, 240), null)?.let { return it }
        } catch (ignored: Throwable) {}
        return try {
            val type = resolver.getType(uri) ?: ""
            if (!type.startsWith("image/")) null
            else resolver.openInputStream(uri)?.use {
                BitmapFactory.decodeStream(it, null, BitmapFactory.Options().apply { inSampleSize = 16 })
            }
        } catch (ignored: Throwable) { null }
    }
}
