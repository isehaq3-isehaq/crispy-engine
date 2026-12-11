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
