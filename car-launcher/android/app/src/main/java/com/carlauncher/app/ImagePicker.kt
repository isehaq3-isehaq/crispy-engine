package com.carlauncher.app

import android.Manifest
import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Matrix
import android.media.ExifInterface
import android.os.Build
import android.provider.MediaStore
import android.util.Base64
import org.json.JSONArray
import org.json.JSONObject
import java.io.ByteArrayOutputStream
import java.io.File

/** منتقي صور داخلي: لأن بعض شاشات السيارات لا يوجد فيها تطبيق لاختيار الصور */
object ImagePicker {
    private val EXT = Regex(".*\\.(jpe?g|png|webp|bmp)$", RegexOption.IGNORE_CASE)

    fun perm(): String = if (Build.VERSION.SDK_INT >= 33) Manifest.permission.READ_MEDIA_IMAGES else Manifest.permission.READ_EXTERNAL_STORAGE

    fun list(act: MainActivity): String {
        if (act.checkSelfPermission(perm()) != PackageManager.PERMISSION_GRANTED) {
            act.runOnUiThread { act.requestPermissions(arrayOf(perm()), 8) }
            return JSONObject().put("perm", false).toString()
        }
        val found = LinkedHashMap<String, Long>()
        // 1) مكتبة الوسائط في النظام
        try {
            act.contentResolver.query(MediaStore.Images.Media.EXTERNAL_CONTENT_URI,
                arrayOf(MediaStore.Images.Media.DATA, MediaStore.Images.Media.DATE_MODIFIED),
                null, null, MediaStore.Images.Media.DATE_MODIFIED + " DESC")?.use { c ->
                while (c.moveToNext() && found.size < 400) {
                    val p = c.getString(0) ?: continue
                    if (File(p).canRead()) found[p] = c.getLong(1) * 1000
                }
            }
        } catch (_: Exception) {}
        // 2) بحث مباشر في الذاكرة والفلاشة (USB/SD) — لأن بعض الشاشات لا تفهرس الفلاشة
        val roots = ArrayList<File>()
        listOf("/storage", "/mnt/media_rw", "/mnt").forEach { d -> File(d).listFiles()?.forEach { if (it.isDirectory && it.canRead()) roots.add(it) } }
        roots.add(File("/sdcard"))
        val seen = HashSet<String>()
        fun scan(dir: File, depth: Int) {
            if (depth > 5 || found.size >= 600) return
            val cp = try { dir.canonicalPath } catch (_: Exception) { return }
            if (!seen.add(cp) || dir.name.startsWith(".") || dir.name == "Android") return
            dir.listFiles()?.forEach { f ->
                if (f.isDirectory) scan(f, depth + 1)
                else if (EXT.matches(f.name) && f.length() > 20_000) found.putIfAbsent(f.absolutePath, f.lastModified())
            }
        }
        roots.forEach { if (it.name != "self" && it.name != "secure" && it.name != "asec" && it.name != "obb") scan(it, 0) }
        val arr = JSONArray()
        found.entries.sortedByDescending { it.value }.take(500).forEach { (p, t) ->
            arr.put(JSONObject().put("p", p).put("t", t).put("usb", !p.startsWith("/storage/emulated") && !p.startsWith("/sdcard")))
        }
        return JSONObject().put("perm", true).put("items", arr).toString()
    }

    /** الصورة مصغّرة كـ data URL (للمعاينة max=200، وللخلفية max=1280) */
    fun load(path: String, max: Int): String {
        val f = File(path)
        if (!f.canRead() || !EXT.matches(f.name)) return ""
        val o = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(path, o)
        var s = 1; while (o.outWidth / (s * 2) >= max || o.outHeight / (s * 2) >= max) s *= 2
        var bm = BitmapFactory.decodeFile(path, BitmapFactory.Options().apply { inSampleSize = s }) ?: return ""
        val sc = minOf(1f, max.toFloat() / maxOf(bm.width, bm.height))
        val rot = try {
            when (ExifInterface(path).getAttributeInt(ExifInterface.TAG_ORIENTATION, 1)) {
                ExifInterface.ORIENTATION_ROTATE_90 -> 90f; ExifInterface.ORIENTATION_ROTATE_180 -> 180f
                ExifInterface.ORIENTATION_ROTATE_270 -> 270f; else -> 0f
            }
        } catch (_: Exception) { 0f }
        if (sc < 1f || rot != 0f) {
            val m = Matrix().apply { postScale(sc, sc); postRotate(rot) }
            val nb = Bitmap.createBitmap(bm, 0, 0, bm.width, bm.height, m, true)
            if (nb != bm) bm.recycle(); bm = nb
        }
        val out = ByteArrayOutputStream()
        bm.compress(Bitmap.CompressFormat.JPEG, if (max <= 300) 70 else 82, out)
        bm.recycle()
        return "data:image/jpeg;base64," + Base64.encodeToString(out.toByteArray(), Base64.NO_WRAP)
    }
}
