package com.carlauncher.mirror

import android.accessibilityservice.AccessibilityService
import android.accessibilityservice.GestureDescription
import android.graphics.Path
import android.hardware.display.DisplayManager
import android.os.SystemClock
import android.util.DisplayMetrics
import android.view.accessibility.AccessibilityEvent

/** ينفّذ لمسات شاشة السيارة على الهاتف (نقرة، سحب، ضغط مطوّل) وأزرار الرجوع/الرئيسية. لا يقرأ محتوى الشاشة. */
class TouchService : AccessibilityService() {
    companion object { @Volatile var instance: TouchService? = null; @Volatile var received = 0; @Volatile var done = 0; @Volatile var failed = 0 }
    private val main = android.os.Handler(android.os.Looper.getMainLooper())

    private var path: Path? = null
    private var t0 = 0L
    private var lx = 0f; private var ly = 0f; private var sx = 0f; private var sy = 0f

    override fun onServiceConnected() { instance = this }
    override fun onDestroy() { if (instance === this) instance = null; super.onDestroy() }
    override fun onAccessibilityEvent(event: AccessibilityEvent?) {}
    override fun onInterrupt() {}

    private fun toPx(x: Float, y: Float): Pair<Float, Float> {
        val d = getSystemService(DisplayManager::class.java).getDisplay(0)
        val m = DisplayMetrics(); @Suppress("DEPRECATION") d.getRealMetrics(m)
        return (x.coerceIn(0f, 1f) * (m.widthPixels - 1)) to (y.coerceIn(0f, 1f) * (m.heightPixels - 1))
    }

    /** a: 0 ضغط، 1 تحريك، 2 رفع */
    fun touch(a: Int, x: Float, y: Float) { received++; main.post { touchMain(a, x, y) } }

    private fun touchMain(a: Int, x: Float, y: Float) {
        val (px, py) = toPx(x, y)
        when (a) {
            0 -> { path = Path().apply { moveTo(px, py) }; t0 = SystemClock.uptimeMillis(); lx = px; ly = py; sx = px; sy = py }
            1 -> { val p = path ?: return; if (Math.hypot((px - lx).toDouble(), (py - ly).toDouble()) > 6) { p.lineTo(px, py); lx = px; ly = py } }
            2 -> {
                val p = path ?: return; path = null
                if (px != lx || py != ly) p.lineTo(px, py) else if (lx == sx && ly == sy) p.lineTo(px + 1f, py)   // نقرة: مسار بطول صغير بدل نقطة واحدة
                val moved = Math.hypot((px - sx).toDouble(), (py - sy).toDouble())
                val dt = (SystemClock.uptimeMillis() - t0).coerceAtLeast(1)
                val dur = when { moved < 12 && dt < 300 -> 40L; moved < 12 -> dt.coerceAtMost(3000); else -> dt.coerceIn(80, 2500) }
                val cb = object : GestureResultCallback() {
                    override fun onCompleted(g: GestureDescription?) { done++ }
                    override fun onCancelled(g: GestureDescription?) { failed++ }
                }
                try { if (!dispatchGesture(GestureDescription.Builder().addStroke(GestureDescription.StrokeDescription(p, 0, dur)).build(), cb, null)) failed++ } catch (_: Exception) { failed++ }
            }
        }
    }

    /** 1 رجوع، 2 الرئيسية، 3 التطبيقات الأخيرة */
    fun key(k: Int) = main.post { received++
        performGlobalAction(when (k) { 1 -> GLOBAL_ACTION_BACK; 2 -> GLOBAL_ACTION_HOME; 3 -> GLOBAL_ACTION_RECENTS; else -> return@post })
    }
}
