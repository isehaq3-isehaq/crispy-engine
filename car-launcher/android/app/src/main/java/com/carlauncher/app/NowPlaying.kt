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
    @Volatile private var curId = -1L; @Volatile private var curPath = ""; @Volatile private var artKey = ""; @Volatile private var artData = ""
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
        curPath = path ?: ""
        if (id > 0) curId = id else path?.substringAfterLast('/')?.toLongOrNull()?.let { curId = it }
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

    /** target: المشغل الذي اختاره المستخدم من تطبيقات الجهاز ("" = مشغل الأضواء إن وُجد) */
    fun cmd(ctx: Context, what: String, target: String = "") {
        val adwaInstalled = try { ctx.packageManager.getPackageInfo(ADWA, 0); true } catch (_: Exception) { false }
        val t = target.ifEmpty { if (adwaInstalled) ADWA else "" }
        if (what == "play") playing = !playing
        if (t == ADWA) {
            val act = when (what) { "next" -> "next"; "prev" -> "previous"; "pause" -> "pause"; else -> "togglepause" }
            val send = { try { ctx.sendBroadcast(Intent("com.android.music.musicservicecommand.$act").setComponent(android.content.ComponentName(ADWA, "$ADWA.MediaButtons")).putExtra("command", act)) } catch (_: Exception) {} }
            if (adwaAlive() || what == "pause") { send(); return }
            // المشغل مغلق (لا بث منه منذ مدة): افتحه أولاً، أرسل الأمر، ثم ارجع للانشر
            wakeAdwa(ctx) { send() }
            return
        }
        if (t.isNotEmpty()) {
            // زر وسائط موجّه لتطبيق المشغل المختار نفسه (حتى لا يذهب لمشغل الشاشة الأصلي)
            val code = when (what) { "next" -> android.view.KeyEvent.KEYCODE_MEDIA_NEXT; "prev" -> android.view.KeyEvent.KEYCODE_MEDIA_PREVIOUS
                "pause" -> android.view.KeyEvent.KEYCODE_MEDIA_PAUSE; else -> android.view.KeyEvent.KEYCODE_MEDIA_PLAY_PAUSE }
            val probe = Intent(Intent.ACTION_MEDIA_BUTTON).setPackage(t)
            val rs = try { ctx.packageManager.queryBroadcastReceivers(probe, 0) } catch (_: Exception) { emptyList() }
            if (rs.isNotEmpty() && pkg != t) {
                val ri = rs[0].activityInfo
                for (ac in intArrayOf(android.view.KeyEvent.ACTION_DOWN, android.view.KeyEvent.ACTION_UP))
                    try { ctx.sendBroadcast(Intent(Intent.ACTION_MEDIA_BUTTON).setComponent(android.content.ComponentName(ri.packageName, ri.name)).putExtra(Intent.EXTRA_KEY_EVENT, android.view.KeyEvent(ac, code))) } catch (_: Exception) {}
                return
            }
        }
        // المشغل المختار هو الذي يعمل الآن: زر الوسائط يذهب لجلسته النشطة
        Voice.mediaKey(ctx, what)
    }

    private val AUDIO_EXT = setOf("mp3", "m4a", "aac", "wav", "ogg", "flac", "opus", "wma", "amr")
    private val VIDEO_EXT = setOf("mp4", "mkv", "3gp", "webm", "mov", "avi", "m4v", "ts")

    /** مشغل الأضواء يرسل بثاً كل ~10 ثوانٍ أثناء التشغيل؛ آخر بث حديث = شاشته حية */
    /** 2.8 فما فوق: يشغّل في خدمة بالخلفية ويستقبل الأوامر وهو مغلق — لا حاجة لفتحه */
    @Volatile private var adwaNativeChecked = 0L; @Volatile private var adwaNative = false
    private fun adwaHasService(): Boolean {
        val now = System.currentTimeMillis()
        if (now - adwaNativeChecked > 60_000) {
            adwaNativeChecked = now
            adwaNative = try {
                val v = app.packageManager.getPackageInfo(ADWA, 0).versionName ?: ""
                val (ma, mi) = v.split('.').map { it.filter(Char::isDigit).toIntOrNull() ?: 0 }.let { (it.getOrElse(0) { 0 }) to (it.getOrElse(1) { 0 }) }
                ma > 2 || (ma == 2 && mi >= 8)
            } catch (_: Exception) { false }
        }
        return adwaNative
    }
    private fun adwaAlive() = adwaHasService() || (pkg == ADWA && System.currentTimeMillis() - at < 45_000)
    private fun wakeAdwa(ctx: Context, then: () -> Unit) {
        val h = android.os.Handler(android.os.Looper.getMainLooper())
        try {
            val li = ctx.packageManager.getLaunchIntentForPackage(ADWA) ?: return then()
            ctx.startActivity(li.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
            Car.log("الأغاني: المشغل كان مغلقاً — فتحته")
        } catch (_: Exception) { return then() }
        h.postDelayed({ then() }, 1800)
        h.postDelayed({ try { ctx.startActivity(Intent(ctx, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_REORDER_TO_FRONT)) } catch (_: Exception) {} }, 3000)
    }

    /** كل الأغاني والفيديو: فهرس الجهاز (MediaStore) + بحث مباشر في مجلدات الذاكرة والفلاش (الفهرس قد يكون قديماً) */
    fun songs(ctx: Context): String {
        if (!hasPerm(ctx)) return "{\"perm\":false,\"list\":[]}"
        val arr = org.json.JSONArray(); val seen = HashSet<String>()
        fun add(id: String, t: String, a: String, d: Long, p: String, al: String, ai: Long, v: Boolean) {
            if (p.isNotEmpty() && !seen.add(p)) return
            arr.put(JSONObject().put("id", id).put("t", t).put("a", if (a == "<unknown>") "" else a).put("d", d).put("p", p).put("al", al).put("ai", ai).put("v", v))
        }
        try {
            val proj = arrayOf(MediaStore.Audio.Media._ID, MediaStore.Audio.Media.TITLE, MediaStore.Audio.Media.ARTIST, MediaStore.Audio.Media.DURATION, MediaStore.Audio.Media.DATA, MediaStore.Audio.Media.ALBUM, MediaStore.Audio.Media.ALBUM_ID)
            ctx.contentResolver.query(MediaStore.Audio.Media.EXTERNAL_CONTENT_URI, proj, null, null, null)?.use { c ->
                while (c.moveToNext() && arr.length() < 4000) {
                    val fp = c.getString(4) ?: ""
                    if (fp.isNotEmpty() && !java.io.File(fp).exists()) continue   // فهرس قديم لملف محذوف
                    add(c.getLong(0).toString(), c.getString(1) ?: fp.substringAfterLast('/'), c.getString(2) ?: "", c.getLong(3), fp, c.getString(5) ?: "", c.getLong(6), false)
                }
            }
        } catch (_: Exception) {}
        try {
            val proj = arrayOf(MediaStore.Video.Media._ID, MediaStore.Video.Media.TITLE, MediaStore.Video.Media.ARTIST, MediaStore.Video.Media.DURATION, MediaStore.Video.Media.DATA, MediaStore.Video.Media.BUCKET_DISPLAY_NAME)
            ctx.contentResolver.query(MediaStore.Video.Media.EXTERNAL_CONTENT_URI, proj, null, null, null)?.use { c ->
                while (c.moveToNext() && arr.length() < 4000) {
                    val fp = c.getString(4) ?: ""
                    if (fp.isNotEmpty() && !java.io.File(fp).exists()) continue
                    add("v" + c.getLong(0), c.getString(1) ?: fp.substringAfterLast('/'), c.getString(2) ?: "", c.getLong(3), fp, c.getString(5) ?: "", 0, true)
                }
            }
        } catch (_: Exception) {}
        // البحث المباشر في الملفات (حد 4 ثوانٍ)
        val until = System.currentTimeMillis() + 4000
        val roots = LinkedHashSet<java.io.File>()
        roots.add(java.io.File("/storage/emulated/0"))
        java.io.File("/storage").listFiles()?.forEach { if (it.isDirectory && it.canRead() && it.name != "emulated" && it.name != "self") roots.add(it) }
        fun walk(d: java.io.File, depth: Int) {
            if (depth > 7 || System.currentTimeMillis() > until || arr.length() >= 4000) return
            val fs = d.listFiles() ?: return
            for (f in fs) {
                if (f.name.startsWith(".")) continue
                if (f.isDirectory) { if (!(depth == 0 && f.name == "Android")) walk(f, depth + 1); continue }
                val ext = f.name.substringAfterLast('.', "").lowercase()
                val v = ext in VIDEO_EXT
                if (!v && ext !in AUDIO_EXT) continue
                if (f.length() < 150_000) continue   // نغمات وتنبيهات قصيرة
                add("f", f.name.substringBeforeLast('.'), "", 0, f.absolutePath, d.name, 0, v)
            }
        }
        roots.forEach { walk(it, 0) }
        return JSONObject().put("perm", true).put("list", arr).toString()
    }

    private fun uriFor(ctx: Context, key: String, path: String): Uri = when {
        key.startsWith("v") && key.drop(1).toLongOrNull() != null -> ContentUris.withAppendedId(MediaStore.Video.Media.EXTERNAL_CONTENT_URI, key.drop(1).toLong())
        key.toLongOrNull() != null -> ContentUris.withAppendedId(MediaStore.Audio.Media.EXTERNAL_CONTENT_URI, key.toLong())
        else -> androidx.core.content.FileProvider.getUriForFile(ctx, ctx.packageName + ".files", java.io.File(path))
    }

    /** تشغيل أغنية/فيديو مختار. key: رقم الصوت، أو v+رقم الفيديو، أو f لملف وجدناه بالبحث المباشر */
    fun playSong(ctx: Context, key: String, path: String, target: String = "") {
        val uri = try { uriFor(ctx, key, path) } catch (e: Exception) { Car.log("الأغاني: ${e.message}"); return }
        val video = key.startsWith("v") || path.substringAfterLast('.', "").lowercase() in VIDEO_EXT
        val adwa = target.isEmpty() || target == ADWA
        val h = android.os.Handler(android.os.Looper.getMainLooper())
        fun openView() {
            try {
                val i = Intent(Intent.ACTION_VIEW).setDataAndType(uri, if (video) "video/*" else "audio/*").addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_GRANT_READ_URI_PERMISSION)
                val pk = if (adwa) ADWA else target
                try { ctx.startActivity(Intent(i).setPackage(pk)) } catch (_: Exception) { ctx.startActivity(i) }
                if (!video) h.postDelayed({
                    try { ctx.startActivity(Intent(ctx, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_REORDER_TO_FRONT)) } catch (_: Exception) {}
                }, 2000)
            } catch (e: Exception) { Car.log("الأغاني: تعذّر فتح الملف (${e.message})") }
        }
        if (!adwa || video) { openView(); return }   // الفيديو يُعرض في المشغل نفسه
        if (!adwaAlive()) { openView(); return }   // المشغل مغلق: افتح الملف به مباشرة (يشتغل الصوت) ثم نرجع للانشر
        val id = key.toLongOrNull() ?: 0L
        try {
            val i = Intent("$ADWA.play").setComponent(android.content.ComponentName(ADWA, "$ADWA.MediaButtons")).putExtra("path", path).putExtra("command", "play")
            if (id > 0) i.putExtra("id", id).putExtra("uri", uri.toString())
            ctx.sendBroadcast(i)
        } catch (e: Exception) { Car.log("الأغاني: فشل البث ${e.message}") }
        h.postDelayed({
            if ((id > 0 && curId == id) || (path.isNotEmpty() && curPath == path)) { Car.log("الأغاني: اشتغلت بالبث"); return@postDelayed }
            Car.log("الأغاني: المشغل لم يغيّر الأغنية — فتح الملف مباشرة")
            openView()
        }, 2500)
    }

    /** صورة صغيرة (data URI) لألبوم أو أغنية أو فيديو، أو "" */
    fun albumArt(ctx: Context, albumId: Long, key: String, path: String): String {
        var b: Bitmap? = null
        if (albumId > 0) {
            try { if (Build.VERSION.SDK_INT >= 29) b = ctx.contentResolver.loadThumbnail(ContentUris.withAppendedId(MediaStore.Audio.Albums.EXTERNAL_CONTENT_URI, albumId), android.util.Size(200, 200), null) } catch (_: Exception) {}
            if (b == null) try { ctx.contentResolver.openInputStream(ContentUris.withAppendedId(Uri.parse("content://media/external/audio/albumart"), albumId))?.use { b = BitmapFactory.decodeStream(it) } } catch (_: Exception) {}
        }
        if (b == null) try {
            val r = MediaMetadataRetriever()
            if (path.isNotEmpty() && java.io.File(path).exists()) r.setDataSource(path) else r.setDataSource(ctx, uriFor(ctx, key, path))
            val pic = r.embeddedPicture
            b = if (pic != null) BitmapFactory.decodeByteArray(pic, 0, pic.size) else r.getFrameAtTime(3_000_000)
            r.release()
        } catch (_: Exception) {}
        var bm = b ?: return ""
        val sc = 200f / maxOf(bm.width, bm.height)
        if (sc < 1) bm = Bitmap.createScaledBitmap(bm, (bm.width * sc).toInt(), (bm.height * sc).toInt(), true)
        val o = ByteArrayOutputStream(); bm.compress(Bitmap.CompressFormat.JPEG, 80, o)
        return "data:image/jpeg;base64," + Base64.encodeToString(o.toByteArray(), Base64.NO_WRAP)
    }

    /** أغنية الهاتف عبر بلوتوث الشاشة (وحدة 2 في خدمة FYT: 0=العنوان، 1=الفنان، 3=المدة) */
    fun btStatus(): String {
        fun str(k: String) = (FytCan.get(k) ?: "").let { if (it.startsWith("s:")) it.substring(2) else "" }.trim().takeIf { it != "null" } ?: ""
        val title = str("2:0"); val artist = str("2:1")
        val dur = FytCan.get("2:3")?.trim()?.toLongOrNull() ?: 0L
        val at = FytCan.at("2:0")
        val pos = if (at > 0) System.currentTimeMillis() - at else 0L
        return JSONObject().put("ok", true).put("pkg", "bt").put("src", "bt").put("title", title).put("artist", artist)
            .put("dur", dur).put("pos", if (dur > 0) minOf(pos, dur) else 0L).put("age", pos).put("playing", title.isNotEmpty() && (dur == 0L || pos < dur + 5000))
            .put("artKey", "").toString()
    }
}
