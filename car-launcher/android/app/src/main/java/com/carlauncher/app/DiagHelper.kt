package com.carlauncher.app

import android.content.ContentValues
import android.content.Context
import android.content.pm.ApplicationInfo
import android.content.pm.PackageManager
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.io.InputStream

/**
 * تشخيص نوع الشاشة: يحدد نظام الشركة المصنعة وتطبيقات السيارة (CAN / MCU / بلوتوث)
 * حتى نعرف من أين تأتي بيانات «معلومات المركبة».
 */
object DiagHelper {
    private val CAR = Regex("(syu|canbus|can\\b|\\.can|carinfo|vehicle|car\\.|\\.car|goc|mcu|fyt|tw\\.|topway|hct|xy|microntek|mtc|ts\\.|carsetting|carservice|canservice|carlink|zlink|ms$|\\.ms\\.)", RegexOption.IGNORE_CASE)
    private val LABEL = Regex("(مركبة|السيارة|CAN|Vehicle|Car|MCU|Bluetooth|بلوتوث)", RegexOption.IGNORE_CASE)

    private fun prop(name: String): String = try {
        val c = Class.forName("android.os.SystemProperties")
        c.getMethod("get", String::class.java).invoke(null, name) as String
    } catch (e: Exception) { "" }

    private fun carPackages(ctx: Context): List<Triple<String, String, ApplicationInfo>> {
        val pm = ctx.packageManager
        @Suppress("DEPRECATION")
        return pm.getInstalledApplications(PackageManager.GET_META_DATA)
            .map { Triple(it.packageName, pm.getApplicationLabel(it).toString(), it) }
            .filter { (pkg, label, _) -> pkg != ctx.packageName && (CAR.containsMatchIn(pkg) || LABEL.containsMatchIn(label)) }
            .sortedBy { it.first }
    }

    fun report(ctx: Context): String {
        val o = JSONObject()
        o.put("manufacturer", Build.MANUFACTURER).put("brand", Build.BRAND).put("model", Build.MODEL)
            .put("device", Build.DEVICE).put("board", Build.BOARD).put("hardware", Build.HARDWARE)
            .put("android", Build.VERSION.RELEASE).put("sdk", Build.VERSION.SDK_INT)
            .put("fingerprint", Build.FINGERPRINT).put("display", Build.DISPLAY)
        for (p in listOf("ro.product.customize", "ro.fyt.uiid", "ro.build.fytmanufacturer", "sys.fyt.platform",
                         "ro.sw.version", "ro.build.version.incremental", "persist.sys.platform", "ro.board.platform",
                         "ro.product.board", "ro.lsec.app.version", "ro.mcu.version", "persist.sys.mcu.version")) {
            val v = prop(p); if (v.isNotEmpty()) o.put(p, v)
        }
        val pm = ctx.packageManager
        val arr = JSONArray()
        for ((pkg, label, ai) in carPackages(ctx)) {
            val ver = try { pm.getPackageInfo(pkg, 0).versionName ?: "" } catch (e: Exception) { "" }
            arr.put(JSONObject().put("pkg", pkg).put("name", label).put("ver", ver)
                .put("system", ai.flags and ApplicationInfo.FLAG_SYSTEM != 0)
                .put("size", File(ai.sourceDir).length()))
        }
        o.put("carApps", arr)
        return o.toString(2)
    }

    /** يحفظ التقرير وملفات تطبيقات السيارة في Download/CarLauncherDiag */
    fun export(ctx: Context): String {
        var n = 0
        val skipped = ArrayList<String>()
        save(ctx, "report.json", report(ctx).byteInputStream())
        for ((pkg, _, ai) in carPackages(ctx)) {
            val f = File(ai.sourceDir)
            if (!f.canRead() || f.length() > 60L * 1024 * 1024) { skipped.add(pkg); continue }
            try { f.inputStream().use { save(ctx, "$pkg.apk", it) }; n++ } catch (e: Exception) { skipped.add(pkg) }
        }
        return "تم حفظ التقرير و $n ملف في مجلد Download/CarLauncherDiag" +
            if (skipped.isNotEmpty()) "\nلم تُحفظ: ${skipped.joinToString()}" else ""
    }

    private fun save(ctx: Context, name: String, data: InputStream) {
        if (Build.VERSION.SDK_INT >= 29) {
            val cv = ContentValues().apply {
                put(MediaStore.Downloads.DISPLAY_NAME, name)
                put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS + "/CarLauncherDiag")
            }
            val uri = ctx.contentResolver.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, cv) ?: throw Exception("تعذّر الحفظ")
            ctx.contentResolver.openOutputStream(uri)!!.use { data.copyTo(it) }
        } else {
            @Suppress("DEPRECATION")
            val dir = File(Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS), "CarLauncherDiag")
            dir.mkdirs()
            File(dir, name).outputStream().use { data.copyTo(it) }
        }
    }
}
