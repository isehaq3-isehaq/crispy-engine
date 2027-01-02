package com.carlauncher.app

import android.Manifest
import android.app.Activity
import android.content.pm.PackageManager
import android.media.audiofx.Visualizer
import android.os.Build
import kotlin.math.hypot
import kotlin.math.ln
import kotlin.math.max
import kotlin.math.min

/** اهتزاز الأعمدة مع الموسيقى: يقرأ طيف الصوت الخارج من الشاشة (Visualizer على المزيج العام) */
object Viz {
    private var v: Visualizer? = null
    @Volatile private var bands = FloatArray(0)
    @Volatile private var lastAt = 0L
    var state = "off"

    fun start(act: Activity, n: Int): String {
        if (v != null) return state
        if (Build.VERSION.SDK_INT >= 23 && act.checkSelfPermission(Manifest.permission.RECORD_AUDIO) != PackageManager.PERMISSION_GRANTED) {
            act.requestPermissions(arrayOf(Manifest.permission.RECORD_AUDIO), 9); state = "perm"; return state
        }
        try {
            val vz = Visualizer(0)
            vz.captureSize = Visualizer.getCaptureSizeRange()[1].coerceAtMost(1024)
            val nb = n.coerceIn(4, 64)
            vz.setDataCaptureListener(object : Visualizer.OnDataCaptureListener {
                override fun onWaveFormDataCapture(x: Visualizer?, w: ByteArray?, r: Int) {}
                override fun onFftDataCapture(x: Visualizer?, f: ByteArray?, r: Int) {
                    if (f == null) return
                    val half = f.size / 2; val out = FloatArray(nb)
                    for (b in 0 until nb) {   // نطاقات لوغاريتمية (الجهير يسار)
                        val a = max(1, Math.pow(half.toDouble(), b.toDouble() / nb).toInt())
                        val e = max(a + 1, Math.pow(half.toDouble(), (b + 1).toDouble() / nb).toInt()).coerceAtMost(half)
                        var m = 0.0
                        for (k in a until e) m = max(m, hypot(f[2 * k].toDouble(), f[2 * k + 1].toDouble()))
                        out[b] = min(1.0, max(0.0, ln(1 + m) / 4.8)).toFloat()
                    }
                    bands = out; lastAt = System.currentTimeMillis()
                }
            }, Visualizer.getMaxCaptureRate() / 2, false, true)
            vz.enabled = true
            v = vz; state = "on"
        } catch (e: Exception) { state = "err:" + (e.message ?: "?"); v = null }
        return state
    }

    fun stop() { try { v?.enabled = false; v?.release() } catch (_: Exception) {}; v = null; state = "off" }

    /** "" إن لا توجد بيانات حديثة، وإلا أرقام 0..99 مفصولة بفواصل */
    fun levels(): String {
        if (System.currentTimeMillis() - lastAt > 800) return ""
        return bands.joinToString(",") { (it * 99).toInt().toString() }
    }
}
