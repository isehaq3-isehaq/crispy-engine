package com.carlauncher.app

import android.content.Context
import android.media.AudioAttributes
import android.media.AudioManager
import android.media.MediaPlayer
import android.os.Build
import android.os.Handler
import android.os.Looper
import org.json.JSONArray
import org.json.JSONObject

/** مشغّل القرآن: يبث السور (قائمة روابط) ويستمر حتى لو انتقلت لتطبيق آخر */
object QuranPlayer {
    private val main = Handler(Looper.getMainLooper())
    private var mp: MediaPlayer? = null
    private var list: List<String> = emptyList()
    private var titles: List<String> = emptyList()
    @Volatile private var idx = 0
    @Volatile private var state = "stop"   // stop | loading | play | pause | error
    private var app: Context? = null
    private var focusReq: Any? = null
    private val focusL = AudioManager.OnAudioFocusChangeListener { f ->
        main.post {
            when (f) {
                AudioManager.AUDIOFOCUS_LOSS -> pause()
                AudioManager.AUDIOFOCUS_LOSS_TRANSIENT -> mp?.let { if (it.isPlaying) { it.pause(); state = "pause"; resumeOnGain = true } }
                AudioManager.AUDIOFOCUS_LOSS_TRANSIENT_CAN_DUCK -> mp?.setVolume(.3f, .3f)
                AudioManager.AUDIOFOCUS_GAIN -> { mp?.setVolume(1f, 1f); if (resumeOnGain) { resumeOnGain = false; resume() } }
            }
        }
    }
    private var resumeOnGain = false

    fun play(ctx: Context, urlsJson: String, titlesJson: String, start: Int) {
        app = ctx.applicationContext
        val a = JSONArray(urlsJson); val t = JSONArray(titlesJson)
        list = (0 until a.length()).map { a.getString(it) }.filter { it.startsWith("https://") }
        titles = (0 until t.length()).map { t.getString(it) }
        idx = start.coerceIn(0, maxOf(0, list.size - 1))
        main.post { open() }
    }

    private fun open() {
        release()
        val c = app ?: return
        val url = list.getOrNull(idx) ?: run { state = "stop"; abandon(); return }
        state = "loading"
        try {
            requestFocus(c)
            val p = MediaPlayer()
            if (Build.VERSION.SDK_INT >= 21) p.setAudioAttributes(AudioAttributes.Builder()
                .setUsage(AudioAttributes.USAGE_MEDIA).setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build())
            p.setDataSource(url)
            p.setOnPreparedListener { it.start(); state = "play" }
            p.setOnCompletionListener { idx++; if (idx < list.size) open() else { state = "stop"; release(); abandon() } }
            p.setOnErrorListener { _, w, e -> Car.log("القرآن: خطأ $w/$e"); state = "error"; true }
            p.prepareAsync(); mp = p
        } catch (e: Exception) { Car.log("القرآن: ${e.message}"); state = "error" }
    }

    fun pause() = main.post { mp?.let { if (it.isPlaying) it.pause() }; if (state == "play") state = "pause" }
    fun resume() = main.post { val p = mp; if (p != null && state == "pause") { app?.let { requestFocus(it) }; p.start(); state = "play" } else if (state == "error") open() }
    fun next() = main.post { if (idx + 1 < list.size) { idx++; open() } }
    fun prev() = main.post { if (idx > 0) { idx--; open() } }
    fun stop() = main.post { release(); state = "stop"; abandon() }
    fun seek(ms: Int) = main.post { try { mp?.seekTo(ms) } catch (_: Exception) {} }

    fun status(): String {
        val p = mp
        val pos = try { if (p != null && (state == "play" || state == "pause")) p.currentPosition else 0 } catch (_: Exception) { 0 }
        val dur = try { if (p != null && (state == "play" || state == "pause")) p.duration else 0 } catch (_: Exception) { 0 }
        return JSONObject().put("state", state).put("idx", idx).put("count", list.size)
            .put("title", titles.getOrNull(idx) ?: "").put("pos", pos).put("dur", dur).toString()
    }

    private fun release() { try { mp?.release() } catch (_: Exception) {}; mp = null }

    private fun requestFocus(c: Context) {
        val am = c.getSystemService(Context.AUDIO_SERVICE) as AudioManager
        try {
            if (Build.VERSION.SDK_INT >= 26) {
                val r = android.media.AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN)
                    .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build())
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
