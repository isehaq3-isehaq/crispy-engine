package com.carlauncher.app

import android.Manifest
import android.app.Activity
import android.content.BroadcastReceiver
import android.content.ContentUris
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.media.MediaMetadataRetriever
import android.net.Uri
import android.os.Build
import android.provider.MediaStore
import android.util.Base64
import org.json.JSONObject
import java.io.ByteArrayOutputStream

/**
 * الأغنية الحالية بدون أي صلاحية حساسة (صلاحية قراءة الإشعارات تجعل Play Protect يحظر التطبيق):
 * نستقبل بث «تغيّر الأغنية» الذي ترسله المشغلات (com.android.music.metachanged وأشباهه)،
 * والصورة من ملف الأغنية نفسه (id أو path في البث).
 */
object NowPlaying {
    const val ADWA = "com.adwakamma.player"
    private val ACTIONS = listOf(
        "com.android.music.metachanged", "com.android.music.playstatechanged", "com.android.music.playbackcomplete",
        "$ADWA.metachanged", "$ADWA.playstatechanged",
        "com.spotify.music.metadatachanged", "com.spotify.music.playbackstatechanged",
        "com.sec.android.app.music.metachanged", "com.sec.android.app.music.playstatechanged",
        "com.miui.player.metachanged", "com.htc.music.metachanged", "com.andrew.apollo.metachanged",
        "com.maxmpz.audioplayer.TRACK_CHANGED", "com.maxmpz.audioplayer.STATUS_CHANGED",
        "com.syu.music.metachanged", "com.android.music.musicservicecommand")
    @Volatile private var title = ""; @Volatile private var artist = ""; @Volatile private var pkg = ""
    @Volatile private var playing = false; @Volatile private var pos = 0L; @Volatile private var dur = 0L; @Volatile private var at = 0L
    @Volatile private var artKey = ""; @Volatile private var artData = ""
    private var registered = false
    private lateinit var app: Context

    fun register(ctx: Context) {
        if (registered) return
        app = ctx.applicationContext
        val f = IntentFilter(); ACTIONS.forEach { f.addAction(it) }
        val r = object : BroadcastReceiver() { override fun onReceive(c: Context, i: Intent) { onMeta(i) } }
        try {
            if (Build.VERSION.SDK_INT >= 33) app.registerReceiver(r, f, Context.RECEIVER_EXPORTED) else app.registerReceiver(r, f)
            registered = true
        } catch (_: Exception) {}
    }

    private fun onMeta(i: Intent) {
        val a = i.action ?: return
        if (a.endsWith("musicservicecommand")) return
        val ex = i.extras ?: return
        fun str(vararg k: String) = k.firstNotNullOfOrNull { ex.get(it)?.toString()?.takeIf { s -> s.isNotBlank() } }
        fun num(vararg k: String) = k.firstNotNullOfOrNull { (ex.get(it) as? Number)?.toLong() ?: ex.get(it)?.toString()?.toLongOrNull() }
        str("track", "title", "trackname")?.let { title = it }
        str("artist", "artistname")?.let { artist = it }
        if (ex.containsKey("playing")) playing = ex.getBoolean("playing") else if (ex.containsKey("isplaying")) playing = ex.getBoolean("isplaying") else if (a.contains("meta")) playing = true
        num("duration", "length")?.let { dur = it }
        pos = num("position", "pos") ?: if (a.contains("meta")) 0 else pos
        at = System.currentTimeMillis()
        pkg = when { a.startsWith(ADWA) -> ADWA; a.startsWith("com.spotify") -> "com.spotify.music"; a.startsWith("com.sec") -> "com.sec.android.app.music"
            a.startsWith("com.maxmpz") -> "com.maxmpz.audioplayer"; else -> str("package", "pkg") ?: pkg }
        // الصورة: مسار الملف/الرابط، أو رقم الأغنية في مكتبة الجهاز
        val path = str("path", "data", "uri", "file")
        val id = num("id", "audioId", "songId") ?: -1
        val key = "$title|$artist|$path|$id"
        if (key != artKey) {
            artKey = key; artData = ""
            Thread { artData = loadArt(path, id) }.start()
        }
    }

    private fun loadArt(path: String?, id: Long): String = try {
        val r = MediaMetadataRetriever()
        when {
            path != null && (path.startsWith("content:") || path.startsWith("file:")) -> r.setDataSource(app, Uri.parse(path))
            path != null -> r.setDataSource(path)
            id > 0 -> r.setDataSource(app, ContentUris.withAppendedId(MediaStore.Audio.Media.EXTERNAL_CONTENT_URI, id))
            else -> throw Exception("no source")
        }
        val pic = r.embeddedPicture; r.release()
        if (pic == null) "" else {
            var b = BitmapFactory.decodeByteArray(pic, 0, pic.size)
            val sc = 320f / maxOf(b.width, b.height)
            if (sc < 1) b = Bitmap.createScaledBitmap(b, (b.width * sc).toInt(), (b.height * sc).toInt(), true)
            val o = ByteArrayOutputStream(); b.compress(Bitmap.CompressFormat.JPEG, 82, o)
            "data:image/jpeg;base64," + Base64.encodeToString(o.toByteArray(), Base64.NO_WRAP)
        }
    } catch (e: Exception) { "" }

    /** إذن قراءة ملفات الأغاني (لصورة الألبوم) */
    fun askPerm(act: Activity) {
        val p = if (Build.VERSION.SDK_INT >= 33) Manifest.permission.READ_MEDIA_AUDIO else Manifest.permission.READ_EXTERNAL_STORAGE
        if (Build.VERSION.SDK_INT >= 23 && act.checkSelfPermission(p) != PackageManager.PERMISSION_GRANTED) act.requestPermissions(arrayOf(p), 11)
    }
    fun hasPerm(ctx: Context): Boolean {
        if (Build.VERSION.SDK_INT < 23) return true
        val p = if (Build.VERSION.SDK_INT >= 33) Manifest.permission.READ_MEDIA_AUDIO else Manifest.permission.READ_EXTERNAL_STORAGE
        return ctx.checkSelfPermission(p) == PackageManager.PERMISSION_GRANTED
    }

    fun status(ctx: Context, withArt: Boolean): String {
        register(ctx)
        val p = if (playing && at > 0) pos + (System.currentTimeMillis() - at) else pos
        val o = JSONObject().put("ok", true).put("perm", hasPerm(ctx)).put("pkg", pkg).put("title", title).put("artist", artist)
            .put("playing", playing).put("pos", if (dur > 0) p.coerceAtMost(dur) else 0).put("dur", dur)
            .put("artKey", if (artData.isNotEmpty()) artKey else "")
        if (withArt && artData.isNotEmpty()) o.put("art", artData)
        return o.toString()
    }

    fun cmd(ctx: Context, what: String) {
        // مشغل الأضواء: بث صريح لمستقبل أزراره (أزرار الوسائط العامة تذهب لمشغل الشاشة فيأخذ الصوت)
        val adwa = pkg == ADWA || (pkg.isEmpty() && try { ctx.packageManager.getPackageInfo(ADWA, 0); true } catch (_: Exception) { false })
        if (adwa) {
            val act = when (what) { "next" -> "next"; "prev" -> "previous"; "pause" -> "pause"; else -> "togglepause" }
            try {
                ctx.sendBroadcast(Intent("com.android.music.musicservicecommand.$act").setComponent(android.content.ComponentName(ADWA, "$ADWA.MediaButtons")).putExtra("command", act))
                if (what == "play") playing = !playing
                return
            } catch (_: Exception) {}
        }
        if (what == "play") playing = !playing
        Voice.mediaKey(ctx, what)
    }

    /** كل أغاني الجهاز (MediaStore) — للقائمة داخل اللانشر */
    fun songs(ctx: Context): String {
        if (!hasPerm(ctx)) return "{\"perm\":false,\"list\":[]}"
        val arr = org.json.JSONArray()
        val proj = arrayOf(MediaStore.Audio.Media._ID, MediaStore.Audio.Media.TITLE, MediaStore.Audio.Media.ARTIST, MediaStore.Audio.Media.DURATION, MediaStore.Audio.Media.DATA)
        ctx.contentResolver.query(MediaStore.Audio.Media.EXTERNAL_CONTENT_URI, proj, MediaStore.Audio.Media.DURATION + ">15000", null, MediaStore.Audio.Media.TITLE + " COLLATE NOCASE")?.use { c ->
            while (c.moveToNext() && arr.length() < 3000) {
                val a = c.getString(2) ?: ""
                arr.put(JSONObject().put("id", c.getLong(0)).put("t", c.getString(1) ?: "").put("a", if (a == "<unknown>") "" else a).put("d", c.getLong(3)).put("p", c.getString(4) ?: ""))
            }
        }
        return JSONObject().put("perm", true).put("list", arr).toString()
    }

    /** تشغيل أغنية مختارة في مشغل الأضواء (بث صريح، ثم فتح الملف بالمشغل كاحتياط) */
    fun playSong(ctx: Context, id: Long, path: String) {
        val uri = ContentUris.withAppendedId(MediaStore.Audio.Media.EXTERNAL_CONTENT_URI, id)
        try {
            ctx.sendBroadcast(Intent("$ADWA.play").setComponent(android.content.ComponentName(ADWA, "$ADWA.MediaButtons"))
                .putExtra("id", id).putExtra("path", path).putExtra("uri", uri.toString()))
        } catch (_: Exception) {}
        // احتياط: إن لم يستجب المشغل للبث خلال ثانيتين افتحه على الملف
        val before = System.currentTimeMillis()
        android.os.Handler(android.os.Looper.getMainLooper()).postDelayed({
            if (at < before) try {
                ctx.startActivity(Intent(Intent.ACTION_VIEW).setDataAndType(uri, "audio/*").setPackage(ADWA)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_GRANT_READ_URI_PERMISSION))
            } catch (_: Exception) {}
        }, 2000)
    }
}
