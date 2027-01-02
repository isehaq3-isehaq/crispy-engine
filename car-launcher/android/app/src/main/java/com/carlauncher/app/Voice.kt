package com.carlauncher.app

import android.Manifest
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.media.AudioManager
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.speech.RecognitionListener
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import android.view.KeyEvent
import org.json.JSONArray
import org.json.JSONObject

/** المساعد الصوتي: يسمع جملة واحدة بالعربي عبر خدمة التعرّف على الكلام في الجهاز ويعيد النص للواجهة */
object Voice {
    private val main = Handler(Looper.getMainLooper())
    private var rec: SpeechRecognizer? = null
    @Volatile private var state = "idle"
    @Volatile private var text = ""
    @Volatile private var partial = ""
    @Volatile private var alts = JSONArray()
    @Volatile private var err = 0
    @Volatile private var seq = 0
    @Volatile private var rms = 0f

    fun start(act: MainActivity, lang: String) {
        if (act.checkSelfPermission(Manifest.permission.RECORD_AUDIO) != PackageManager.PERMISSION_GRANTED) {
            state = "perm"; seq++
            act.runOnUiThread { act.requestPermissions(arrayOf(Manifest.permission.RECORD_AUDIO), 9) }
            return
        }
        main.post {
            try {
                if (!SpeechRecognizer.isRecognitionAvailable(act)) { state = "error"; err = -1; seq++; return@post }
                rec?.destroy()
                val r = SpeechRecognizer.createSpeechRecognizer(act)
                rec = r
                text = ""; partial = ""; alts = JSONArray(); err = 0; state = "listening"; seq++
                r.setRecognitionListener(object : RecognitionListener {
                    override fun onReadyForSpeech(p: Bundle?) { state = "listening"; seq++ }
                    override fun onBeginningOfSpeech() { state = "speaking"; seq++ }
                    override fun onRmsChanged(v: Float) { rms = v }
                    override fun onBufferReceived(b: ByteArray?) {}
                    override fun onEndOfSpeech() { state = "thinking"; seq++ }
                    override fun onError(e: Int) { err = e; state = "error"; seq++; RemoteDiag.addLog("🎤 خطأ $e") }
                    override fun onResults(b: Bundle?) {
                        val l = b?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION) ?: arrayListOf()
                        alts = JSONArray(l); text = l.firstOrNull() ?: ""; state = "done"; seq++
                        RemoteDiag.addLog("🎤 «$text»")
                    }
                    override fun onPartialResults(b: Bundle?) {
                        partial = b?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)?.firstOrNull() ?: partial; seq++
                    }
                    override fun onEvent(t: Int, p: Bundle?) {}
                })
                val i = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH).apply {
                    putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
                    putExtra(RecognizerIntent.EXTRA_LANGUAGE, lang)
                    putExtra(RecognizerIntent.EXTRA_LANGUAGE_PREFERENCE, lang)
                    putExtra(RecognizerIntent.EXTRA_MAX_RESULTS, 5)
                    putExtra(RecognizerIntent.EXTRA_PARTIAL_RESULTS, true)
                    putExtra(RecognizerIntent.EXTRA_CALLING_PACKAGE, act.packageName)
                }
                r.startListening(i)
            } catch (e: Exception) { state = "error"; err = -2; seq++; RemoteDiag.addLog("🎤 ${e.message}") }
        }
    }

    fun stop() { main.post { try { rec?.cancel() } catch (_: Exception) {}; if (state != "done") { state = "idle"; seq++ } } }

    fun status(): String = JSONObject().put("s", state).put("text", text).put("partial", partial).put("alts", alts)
        .put("err", err).put("seq", seq).put("rms", rms.toDouble()).toString()

    /** أزرار الوسائط لأي مشغّل يعمل (تيوب ميت، سبوتيفاي، يوتيوب…) */
    fun mediaKey(ctx: Context, what: String) {
        val code = when (what) {
            "play" -> KeyEvent.KEYCODE_MEDIA_PLAY; "pause" -> KeyEvent.KEYCODE_MEDIA_PAUSE
            "next" -> KeyEvent.KEYCODE_MEDIA_NEXT; "prev" -> KeyEvent.KEYCODE_MEDIA_PREVIOUS
            else -> KeyEvent.KEYCODE_MEDIA_PLAY_PAUSE
        }
        val am = ctx.getSystemService(Context.AUDIO_SERVICE) as AudioManager
        val t = SystemClock.uptimeMillis()
        am.dispatchMediaKeyEvent(KeyEvent(t, t, KeyEvent.ACTION_DOWN, code, 0))
        am.dispatchMediaKeyEvent(KeyEvent(t, t, KeyEvent.ACTION_UP, code, 0))
    }

    fun volume(ctx: Context, dir: Int) {
        val am = ctx.getSystemService(Context.AUDIO_SERVICE) as AudioManager
        am.adjustStreamVolume(AudioManager.STREAM_MUSIC, if (dir > 0) AudioManager.ADJUST_RAISE else AudioManager.ADJUST_LOWER, AudioManager.FLAG_SHOW_UI)
    }
}
