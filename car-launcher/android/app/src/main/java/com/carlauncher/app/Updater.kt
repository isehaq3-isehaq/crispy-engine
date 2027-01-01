package com.carlauncher.app

import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.core.content.FileProvider
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.net.HttpURLConnection
import java.net.URL

/** تحديث اللانشر من داخل الإعدادات: يفحص آخر إصدار على GitHub، ينزّله ويفتح شاشة التثبيت */
object Updater {
    private const val API = "https://api.github.com/repos/isehaq3-isehaq/crispy-engine/releases?per_page=30"
    @Volatile var state = "idle"; @Volatile var pct = 0; @Volatile var err = ""
    @Volatile var latest = 0; @Volatile var url = ""; @Volatile var notes = ""

    fun current(ctx: Context): Int = try {
        val pi = ctx.packageManager.getPackageInfo(ctx.packageName, 0)
        if (Build.VERSION.SDK_INT >= 28) pi.longVersionCode.toInt() else @Suppress("DEPRECATION") pi.versionCode
    } catch (e: Exception) { 0 }

    fun check(ctx: Context) {
        if (state == "checking" || state == "downloading") return
        state = "checking"; err = ""
        Thread {
            try {
                val c = URL(API).openConnection() as HttpURLConnection
                c.connectTimeout = 12000; c.readTimeout = 15000
                c.setRequestProperty("Accept", "application/vnd.github+json"); c.setRequestProperty("User-Agent", "CarLauncher")
                val arr = JSONArray(c.inputStream.bufferedReader().readText())
                var best = 0; var bu = ""; var bn = ""
                for (i in 0 until arr.length()) {
                    val r = arr.getJSONObject(i)
                    val n = Regex("^car-launcher-v1\\.0\\.(\\d+)$").find(r.optString("tag_name"))?.groupValues?.get(1)?.toIntOrNull() ?: continue
                    if (r.optBoolean("draft") || n <= best) continue
                    val assets = r.optJSONArray("assets") ?: continue
                    for (j in 0 until assets.length()) {
                        val a = assets.getJSONObject(j)
                        if (a.optString("name") == "CarLauncher.apk") { best = n; bu = a.optString("browser_download_url"); bn = r.optString("body").take(600) }
                    }
                }
                latest = best; url = bu; notes = bn
                state = if (best > current(ctx)) "available" else "uptodate"
            } catch (e: Exception) { err = e.message ?: "خطأ"; state = "error" }
        }.start()
    }

    fun install(ctx: Context) {
        if (url.isEmpty() || state == "downloading") return
        state = "downloading"; pct = 0; err = ""
        Thread {
            try {
                val dir = File(ctx.cacheDir, "upd").apply { mkdirs(); listFiles()?.forEach { it.delete() } }
                val f = File(dir, "CarLauncher-$latest.apk")
                var u = URL(url); var c: HttpURLConnection
                var hops = 0
                while (true) {   // GitHub يحوّل لرابط تخزين
                    c = u.openConnection() as HttpURLConnection
                    c.instanceFollowRedirects = false; c.connectTimeout = 15000; c.readTimeout = 30000
                    c.setRequestProperty("User-Agent", "CarLauncher")
                    val code = c.responseCode
                    if (code in 300..399 && hops++ < 6) { u = URL(u, c.getHeaderField("Location")); c.disconnect(); continue }
                    if (code != 200) throw Exception("HTTP $code")
                    break
                }
                val total = c.contentLength.toLong()
                c.inputStream.use { ins -> f.outputStream().use { out ->
                    val buf = ByteArray(32 * 1024); var got = 0L
                    while (true) { val n = ins.read(buf); if (n < 0) break; out.write(buf, 0, n); got += n
                        if (total > 0) pct = (got * 100 / total).toInt() }
                } }
                if (f.length() < 100_000) throw Exception("الملف ناقص")
                pct = 100; state = "ready"
                openInstaller(ctx, f)
            } catch (e: Exception) { err = e.message ?: "خطأ"; state = "error" }
        }.start()
    }

    fun openInstaller(ctx: Context, f: File? = null) {
        val file = f ?: File(ctx.cacheDir, "upd").listFiles()?.firstOrNull { it.name.endsWith(".apk") } ?: return
        if (Build.VERSION.SDK_INT >= 26 && !ctx.packageManager.canRequestPackageInstalls()) {
            state = "needperm"
            try { ctx.startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:" + ctx.packageName)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) } catch (_: Exception) {}
            return
        }
        val uri = if (Build.VERSION.SDK_INT >= 24) FileProvider.getUriForFile(ctx, ctx.packageName + ".files", file) else Uri.fromFile(file)
        val i = Intent(Intent.ACTION_VIEW).setDataAndType(uri, "application/vnd.android.package-archive")
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_GRANT_READ_URI_PERMISSION)
        ctx.startActivity(i)
    }

    fun status(ctx: Context): String = JSONObject().put("state", state).put("pct", pct).put("err", err)
        .put("cur", current(ctx)).put("latest", latest).put("notes", notes).toString()
}
