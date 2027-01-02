package com.carlauncher.app

import android.content.ContentUris
import android.content.Context
import android.media.AudioAttributes
import android.media.AudioManager
import android.media.MediaPlayer
import android.media.session.MediaSession
import android.media.session.PlaybackState
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.provider.MediaStore
import org.json.JSONArray
import org.json.JSONObject

/**
 * مشغل موسيقى داخل اللانشر نفسه (نفس طريقة مشغل القرآن التي يخرج صوتها على هذه الشاشة):
 * ملفات الجهاز والفلاش، قائمة تشغيل، تالي/سابق تلقائي، أزرار المقود عبر MediaSession،
 * ويتذكّر آخر أغنية وموضعها بعد إطفاء السيارة.
 */
object LocalPlayer {
    data class Item(val key: String, val path: String, val title: String, val artist: String, val ai: Long)

    private val main = Handler(Looper.getMainLooper())
    private var mp: MediaPlayer? = null
    private var queue: List<Item> = emptyList()
    @Volatile private var idx = 0
    @Volatile private var state = "stop"   // stop | loading | play | pause | error
    @Volatile var shuffle = false; @Volatile var repeat = false
    private var app: Context? = null
    private var focusReq: Any? = null
    private var session: MediaSession? = null
    private var resumeOnGain = false
    private var startAt = 0
    private var artKey = ""; private var artData = ""

    private val focusL = AudioManager.OnAudioFocusChangeListener { f ->
        main.post {
            when (f) {
                AudioManager.AUDIOFOCUS_LOSS -> { if (state == "play") { mp?.pause(); state = "pause" }; syncSession() }
                AudioManager.AUDIOFOCUS_LOSS_TRANSIENT -> mp?.let { if (ready && it.isPlaying) { it.pause(); state = "pause"; resumeOnGain = true; syncSession() } }
                AudioManager.AUDIOFOCUS_LOSS_TRANSIENT_CAN_DUCK -> mp?.setVolume(.25f, .25f)
                AudioManager.AUDIOFOCUS_GAIN -> { mp?.setVolume(1f, 1f); if (resumeOnGain) { resumeOnGain = false; resume() } }
            }
        }
    }

    private fun prefs(c: Context) = c.getSharedPreferences("localplayer", Context.MODE_PRIVATE)

    /** MediaPlayer جاهز؟ قراءة المدة/الموضع قبل الجاهزية تعطي خطأ -38 وتوقف التشغيل */
    @Volatile private var ready = false
    private var errRun = 0
    private fun posNow(): Int = try { if (ready) mp?.currentPosition ?: 0 else 0 } catch (_: Exception) { 0 }
    private fun durNow(): Int = try { if (ready) mp?.duration ?: 0 else 0 } catch (_: Exception) { 0 }

    fun play(ctx: Context, queueJson: String, start: Int) {
        app = ctx.applicationContext
        val a = JSONArray(queueJson)
        queue = (0 until a.length()).map { val o = a.getJSONObject(it); Item(o.optString("id"), o.optString("p"), o.optString("t"), o.optString("a"), o.optLong("ai")) }
        idx = start.coerceIn(0, maxOf(0, queue.size - 1)); startAt = 0
        try { prefs(ctx).edit().putString("q", queueJson).putInt("i", idx).putInt("pos", 0).apply() } catch (_: Exception) {}
        main.post { open() }
    }

    /** بعد تشغيل السيارة: استرجاع آخر قائمة (بدون تشغيل تلقائي) */
    private fun restore(c: Context): Boolean {
        if (queue.isNotEmpty()) return true
        val p = prefs(c); val q = p.getString("q", null) ?: return false
        return try {
            val a = JSONArray(q)
            queue = (0 until a.length()).map { val o = a.getJSONObject(it); Item(o.optString("id"), o.optString("p"), o.optString("t"), o.optString("a"), o.optLong("ai")) }
            idx = p.getInt("i", 0).coerceIn(0, maxOf(0, queue.size - 1)); startAt = p.getInt("pos", 0); queue.isNotEmpty()
        } catch (_: Exception) { false }
    }

    private fun uriOf(c: Context, it: Item): Uri? = when {
        it.path.isNotEmpty() && java.io.File(it.path).exists() -> null   // المسار مباشرة
        it.key.startsWith("v") && it.key.drop(1).toLongOrNull() != null -> ContentUris.withAppendedId(MediaStore.Video.Media.EXTERNAL_CONTENT_URI, it.key.drop(1).toLong())
        it.key.toLongOrNull() != null -> ContentUris.withAppendedId(MediaStore.Audio.Media.EXTERNAL_CONTENT_URI, it.key.toLong())
        else -> null
    }

    private fun open() {
        release()
        val c = app ?: return
        val it = queue.getOrNull(idx) ?: run { state = "stop"; abandon(); syncSession(); return }
        state = "loading"
        try {
            requestFocus(c)
            val p = MediaPlayer()
            if (Build.VERSION.SDK_INT >= 21) p.setAudioAttributes(AudioAttributes.Builder()
                .setUsage(AudioAttributes.USAGE_MEDIA).setContentType(AudioAttributes.CONTENT_TYPE_MUSIC).build())
            val u = uriOf(c, it)
            if (u != null) p.setDataSource(c, u) else p.setDataSource(it.path)
            p.setOnPreparedListener { pl -> ready = true; errRun = 0; if (startAt > 0) { try { pl.seekTo(startAt) } catch (_: Exception) {}; startAt = 0 }; pl.start(); state = "play"; syncSession() }
            val live = it.path.startsWith("http")
            p.setOnCompletionListener { if (live) { ready = false; open() } else advance(true) }   // البث إذا انقطع يعيد الاتصال
            p.setOnErrorListener { _, w, e ->
                if (w == -38) return@setOnErrorListener true   // استعلام في حالة غير صالحة: ليس خطأ في الملف أو البث
                Car.log("المشغل: تعذّر تشغيل ${it.title} ($w/$e)"); state = "error"; ready = false; errRun++
                // البث المباشر لا يقفز تلقائياً للمحطة التالية، والملفات تتوقف بعد 3 أخطاء متتالية
                if (!it.path.startsWith("http") && errRun < 3) main.postDelayed({ if (state == "error") advance(true) }, 1500) else syncSession()
                true }
            p.prepareAsync(); mp = p
            try { prefs(c).edit().putInt("i", idx).apply() } catch (_: Exception) {}
        } catch (e: Exception) { Car.log("المشغل: ${e.message}"); state = "error"; main.postDelayed({ if (state == "error") advance(true) }, 1500) }
        syncSession()
    }

    private fun advance(auto: Boolean) {
        if (queue.isEmpty()) return
        if (auto && repeat && state != "error") { open(); return }
        idx = if (shuffle && queue.size > 1) { var n: Int; do { n = (queue.indices).random() } while (n == idx); n } else idx + 1
        if (idx >= queue.size) { idx = 0; if (auto) { release(); state = "stop"; abandon(); syncSession(); return } }
        open()
    }

    fun toggle() = main.post { if (state == "play") doPause() else resume() }
    fun pause() = main.post { doPause() }
    private fun doPause() {
        mp?.let { if (ready && it.isPlaying) it.pause() }; if (state == "play") state = "pause"
        app?.let { c -> try { prefs(c).edit().putInt("pos", posNow()).apply() } catch (_: Exception) {} }
        syncSession()
    }
    fun resume() = main.post {
        val c = app ?: return@post
        val p = mp
        when {
            p != null && state == "pause" && ready -> { requestFocus(c); p.start(); state = "play"; syncSession() }
            state == "stop" || state == "error" || p == null -> if (restore(c)) open()
        }
    }
    fun next() = main.post { app?.let { restore(it) }; advance(false) }
    fun prev() = main.post {
        app?.let { restore(it) }
        val p = mp
        if (p != null && ready && posNow() > 4000) { p.seekTo(0); return@post }
        if (queue.isNotEmpty()) { idx = if (idx > 0) idx - 1 else queue.size - 1; open() }
    }
    fun stop() = main.post { release(); state = "stop"; abandon(); syncSession() }
    /** صوت من الهاتف بدأ (بلوتوث): إن لم يكن مشغل اللانشر يعزف فعلاً نترك الصوت للبلوتوث (مع حفظ الموضع للرجوع) */
    fun yieldToBt() = main.post {
        if (state == "play" || state == "loading") return@post
        val c = app
        val pos = posNow()
        release(); if (pos > 0) startAt = pos
        if (c != null) try { prefs(c).edit().putInt("pos", startAt).apply() } catch (_: Exception) {}
        state = "stop"; abandon(); session?.isActive = false
    }
    fun seek(ms: Int) = main.post { try { if (ready) mp?.seekTo(ms) } catch (_: Exception) {} }
    fun cmd(ctx: Context, c: String) {
        if (app == null) app = ctx.applicationContext
        when (c) { "play" -> toggle(); "pause" -> pause(); "next" -> next(); "prev" -> prev(); "stop" -> stop()
            "yield" -> yieldToBt(); "shuffle" -> shuffle = !shuffle; "repeat" -> repeat = !repeat }
    }

    /** نفس صيغة NowPlaying.status حتى تعرضها دائرة المشغل كما هي */
    fun status(ctx: Context, withArt: Boolean): String {
        if (app == null) { app = ctx.applicationContext; restore(ctx) }
        val p = mp; val live = p != null && (state == "play" || state == "pause")
        val pos = if (live && ready) posNow() else startAt
        val dur = if (live && ready) maxOf(0, durNow()) else 0
        val it = queue.getOrNull(idx)
        val o = JSONObject().put("ok", true).put("perm", NowPlaying.hasPerm(ctx)).put("pkg", "internal").put("state", state)
            .put("title", it?.title ?: "").put("artist", it?.artist ?: "").put("playing", state == "play" || state == "loading")
            .put("pos", pos).put("dur", dur).put("idx", idx).put("count", queue.size).put("shuffle", shuffle).put("repeat", repeat)
        val key = it?.let { x -> x.key + x.path } ?: ""
        o.put("artKey", key)
        if (withArt && it != null) {
            if (key != artKey) { artKey = key; artData = try { NowPlaying.albumArt(ctx, it.ai, it.key, it.path) } catch (_: Exception) { "" } }
            o.put("art", artData)
        }
        return o.toString()
    }

    private fun release() {
        val c = app
        if (c != null && mp != null && ready) try { prefs(c).edit().putInt("pos", posNow()).apply() } catch (_: Exception) {}
        ready = false
        try { mp?.release() } catch (_: Exception) {}; mp = null
    }

    /** أزرار المقود وزر التشغيل في الشاشة تصل لهذا المشغل وهو يعمل */
    private fun syncSession() {
        val c = app ?: return
        try {
            val s = session ?: MediaSession(c, "CarLauncherPlayer").also { ms ->
                ms.setCallback(object : MediaSession.Callback() {
                    override fun onPlay() { resume() }
                    override fun onPause() { pause() }
                    override fun onSkipToNext() { next() }
                    override fun onSkipToPrevious() { prev() }
                    override fun onStop() { stop() }
                    override fun onSeekTo(pos: Long) { seek(pos.toInt()) }
                })
                @Suppress("DEPRECATION") ms.setFlags(MediaSession.FLAG_HANDLES_MEDIA_BUTTONS or MediaSession.FLAG_HANDLES_TRANSPORT_CONTROLS)
                session = ms
            }
            val st = when (state) { "play" -> PlaybackState.STATE_PLAYING; "pause" -> PlaybackState.STATE_PAUSED; "loading" -> PlaybackState.STATE_BUFFERING; else -> PlaybackState.STATE_STOPPED }
            val pos = posNow().toLong()
            s.setPlaybackState(PlaybackState.Builder().setActions(PlaybackState.ACTION_PLAY or PlaybackState.ACTION_PAUSE or PlaybackState.ACTION_PLAY_PAUSE or
                PlaybackState.ACTION_SKIP_TO_NEXT or PlaybackState.ACTION_SKIP_TO_PREVIOUS or PlaybackState.ACTION_STOP or PlaybackState.ACTION_SEEK_TO)
                .setState(st, pos, 1f).build())
            queue.getOrNull(idx)?.let { x ->
                s.setMetadata(android.media.MediaMetadata.Builder().putString(android.media.MediaMetadata.METADATA_KEY_TITLE, x.title)
                    .putString(android.media.MediaMetadata.METADATA_KEY_ARTIST, x.artist)
                    .putLong(android.media.MediaMetadata.METADATA_KEY_DURATION, maxOf(0, durNow()).toLong()).build())
            }
            s.isActive = state == "play" || state == "pause" || state == "loading"
        } catch (_: Exception) {}
    }

    private fun requestFocus(c: Context) {
        val am = c.getSystemService(Context.AUDIO_SERVICE) as AudioManager
        try {
            if (Build.VERSION.SDK_INT >= 26) {
                val r = (focusReq as? android.media.AudioFocusRequest) ?: android.media.AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN)
                    .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA).setContentType(AudioAttributes.CONTENT_TYPE_MUSIC).build())
                    .setOnAudioFocusChangeListener(focusL).build()
                am.requestAudioFocus(r); focusReq = r
            } else @Suppress("DEPRECATION") am.requestAudioFocus(focusL, AudioManager.STREAM_MUSIC, AudioManager.AUDIOFOCUS_GAIN)
        } catch (_: Exception) {}
    }
    private fun abandon() {
        val c = app ?: return
        val am = c.getSystemService(Context.AUDIO_SERVICE) as AudioManager
        try {
            if (Build.VERSION.SDK_INT >= 26) (focusReq as? android.media.AudioFocusRequest)?.let { am.abandonAudioFocusRequest(it) }
            else @Suppress("DEPRECATION") am.abandonAudioFocus(focusL)
        } catch (_: Exception) {}
    }
}
