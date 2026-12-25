package com.carlauncher.app

import android.content.Context
import android.media.AudioAttributes
import android.os.Build
import android.speech.tts.TextToSpeech
import org.json.JSONArray
import org.json.JSONObject
import java.util.Locale

/** النطق العربي للتنبيهات عبر محرك تحويل النص إلى كلام في الجهاز */
object Speaker {
    private var tts: TextToSpeech? = null
    @Volatile private var ready = false
    @Volatile private var lang = -99
    private val pending = ArrayList<String>()

    fun init(ctx: Context) {
        if (tts != null) return
        tts = TextToSpeech(ctx.applicationContext) { st ->
            if (st == TextToSpeech.SUCCESS) {
                val t = tts ?: return@TextToSpeech
                lang = t.setLanguage(Locale("ar"))
                if (lang < 0) lang = t.setLanguage(Locale("ar", "SA"))
                if (Build.VERSION.SDK_INT >= 21) {
                    t.setAudioAttributes(AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ASSISTANCE_NAVIGATION_GUIDANCE)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build())
                }
                t.setSpeechRate(1.0f)
                ready = true
                synchronized(pending) { pending.forEach { say(it) }; pending.clear() }
            } else {
                Car.log("النطق: محرك الكلام غير متوفر")
            }
        }
    }

    fun say(text: String) {
        val t = tts
        if (t == null || !ready) { synchronized(pending) { if (pending.size < 5) pending.add(text) }; return }
        t.speak(text, TextToSpeech.QUEUE_ADD, null, "a" + System.nanoTime())
        RemoteDiag.addLog("🔊 $text")
    }

    // ---------- مقاطع صوتية مسجّلة (ElevenLabs) داخل التطبيق: assets/sounds/<name>.mp3 ----------
    private val clipQ = java.util.ArrayDeque<String>()
    private var player: android.media.MediaPlayer? = null
    private var app: Context? = null
    private val main = android.os.Handler(android.os.Looper.getMainLooper())

    /** يشغّل مقطعاً مسجلاً؛ يعيد false إن لم يوجد (فيُستخدم النطق الآلي) */
    fun play(ctx: Context, name: String): Boolean {
        if (!name.matches(Regex("[a-z_0-9]{1,30}"))) return false
        app = ctx.applicationContext
        val ok = try { ctx.assets.open("sounds/$name.mp3").close(); true } catch (_: Exception) { false }
        if (!ok) return false
        main.post {
            if (clipQ.size < 6 && clipQ.lastOrNull() != name) clipQ.add(name)
            if (player == null) next()
        }
        RemoteDiag.addLog("🔊 مقطع $name")
        return true
    }

    private fun next() {
        val name = clipQ.poll() ?: run { abandonFocus(); return }
        val c = app ?: return
        try {
            requestFocus(c)
            val afd = c.assets.openFd("sounds/$name.mp3")
            val mp = android.media.MediaPlayer()
            if (Build.VERSION.SDK_INT >= 21) mp.setAudioAttributes(AudioAttributes.Builder()
                .setUsage(AudioAttributes.USAGE_ASSISTANCE_NAVIGATION_GUIDANCE)
                .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build())
            mp.setDataSource(afd.fileDescriptor, afd.startOffset, afd.length); afd.close()
            mp.setOnCompletionListener { it.release(); player = null; main.postDelayed({ next() }, 250) }
            mp.setOnErrorListener { m, _, _ -> m.release(); player = null; main.post { next() }; true }
            mp.prepare(); mp.start(); player = mp
        } catch (e: Exception) { Car.log("مقطع صوتي: ${e.message}"); player = null; main.post { next() } }
    }

    private var focusReq: Any? = null
    private fun requestFocus(c: Context) {
        val am = c.getSystemService(Context.AUDIO_SERVICE) as android.media.AudioManager
        try {
            if (Build.VERSION.SDK_INT >= 26) {
                val r = android.media.AudioFocusRequest.Builder(android.media.AudioManager.AUDIOFOCUS_GAIN_TRANSIENT_MAY_DUCK)
                    .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_ASSISTANCE_NAVIGATION_GUIDANCE)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build()).build()
                am.requestAudioFocus(r); focusReq = r
            } else {
                @Suppress("DEPRECATION") am.requestAudioFocus(null, android.media.AudioManager.STREAM_MUSIC, android.media.AudioManager.AUDIOFOCUS_GAIN_TRANSIENT_MAY_DUCK)
            }
        } catch (_: Exception) {}
    }
    private fun abandonFocus() {
        val c = app ?: return
        val am = c.getSystemService(Context.AUDIO_SERVICE) as android.media.AudioManager
        try {
            if (Build.VERSION.SDK_INT >= 26) (focusReq as? android.media.AudioFocusRequest)?.let { am.abandonAudioFocusRequest(it) }
            else @Suppress("DEPRECATION") am.abandonAudioFocus(null)
        } catch (_: Exception) {}
    }

    fun status(): String {
        val o = JSONObject().put("ready", ready).put("arabic", ready && lang >= 0)
        try {
            val arr = JSONArray()
            tts?.engines?.forEach { arr.put(it.label) }
            o.put("engines", arr).put("engine", tts?.defaultEngine ?: "")
        } catch (_: Exception) {}
        return o.toString()
    }
}
