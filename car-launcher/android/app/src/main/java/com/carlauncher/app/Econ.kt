package com.carlauncher.app

import android.content.Context
import org.json.JSONObject

/**
 * حساب استهلاك الوقود (لتر/100كم) في الخلفية، أثناء السير فقط.
 *
 * المصدر: متوسط الاستهلاك الذي يحسبه كمبيوتر السيارة منذ تشغيل المحرك (إطار CAN 0x21، بالميل/غالون).
 * من هذا المتوسط ومن المسافة التي نقيسها منذ تشغيل المحرك نعرف الوقود المصروف حتى الآن:
 *   الوقود = المسافة ÷ (كم/لتر)
 * ثم نجمع الزيادة في الوقود والمسافة فقط في الثواني التي تكون فيها السيارة متحركة (≥ 5 كم/س)،
 * فلا يدخل الوقود المصروف أثناء الوقوف (الإشارات والزحام) في الحساب.
 * المجموع يُحفظ ويتجدد تلقائياً (ذاكرته آخر ~300 كم تقريباً).
 */
object Econ {
    private const val MOVE_KMH = 5.0
    private const val WINDOW_KM = 300.0
    private const val MPG_TO_KMPL = 0.425144

    @Volatile var key = "7:2033"; @Volatile var idx = 5   // بايتا متوسط الاستهلاك في الإطار
    @Volatile private var running = false
    private var ctx: Context? = null

    // المجموع أثناء السير فقط
    @Volatile var fuel = 0.0; @Volatile var dist = 0.0
    // الرحلة الحالية منذ تشغيل المحرك
    @Volatile private var tripD = -1.0          // -1 = لا نعرف المسافة منذ التشغيل
    private var lastF: Double? = null; private var lastD = 0.0; private var lastMoving = false
    @Volatile private var engineOn = false
    @Volatile private var sinceBootKm = 0.0
    @Volatile var carMpg: Int? = null; @Volatile var state = "بانتظار البيانات"
    private var lastSave = 0L

    fun start(c: Context) {
        if (running) return
        running = true; ctx = c.applicationContext
        val p = DriveService.prefs(c)
        fuel = p.getFloat("econ_fuel", 0f).toDouble(); dist = p.getFloat("econ_dist", 0f).toDouble()
        Thread({
            var t = System.currentTimeMillis()
            while (running) {
                try { Thread.sleep(1000) } catch (_: InterruptedException) { break }
                val now = System.currentTimeMillis(); val dt = (now - t) / 1000.0; t = now
                try { tick(dt.coerceIn(0.0, 3.0)) } catch (_: Exception) {}
            }
        }, "econ").apply { isDaemon = true }.start()
    }

    fun stop() { running = false; save() }

    private fun ints(s: String?): List<Int> =
        Regex("-?\\d+").findAll((s ?: "").split("  ")[0]).map { it.value.toInt() }.toList()

    private fun speed(): Double = if (Car.obdSpeedFresh()) Car.obdSpeed!!.toDouble() else Car.gpsSpeed

    @Synchronized private fun tick(dt: Double) {
        val spd = speed()
        val km = if (spd >= 2) spd * dt / 3600.0 else 0.0
        sinceBootKm += km
        val rpm = ints(FytCan.get("7:57")).firstOrNull() ?: Car.rpm
        val on = rpm != null && rpm > 350
        if (on && !engineOn) {
            // تشغيل المحرك: كمبيوتر السيارة يبدأ متوسطاً جديداً
            tripD = if (sinceBootKm < 0.05 || engineSeenOff) 0.0 else -1.0
            lastF = null
        }
        if (!on && engineOn) { engineSeenOff = true; save() }
        if (rpm != null && rpm <= 350) engineSeenOff = true
        engineOn = on
        if (!on) { state = "المحرك متوقف"; return }
        if (tripD < 0) { state = "ينتظر تشغيل المحرك القادم"; return }
        tripD += km

        val b = ints(FytCan.get(key))
        val mpg = if (b.size > idx + 1) (b[idx] and 255) * 256 + (b[idx + 1] and 255) else 0
        if (mpg !in 3..99) { state = "لا يوجد متوسط من السيارة"; return }
        carMpg = mpg
        val f = tripD / (mpg * MPG_TO_KMPL)
        val moving = spd >= MOVE_KMH
        val prevF = lastF
        if (prevF != null && moving && lastMoving && tripD > 1.0) {
            val dF = f - prevF; val dD = tripD - lastD
            if (dD >= 0 && kotlin.math.abs(dF) < 0.3) {
                fuel += dF; dist += dD
                if (dist > WINDOW_KM) { val k = WINDOW_KM / dist; fuel *= k; dist *= k }
                if (fuel < 0) fuel = 0.0
            }
        }
        lastF = f; lastD = tripD; lastMoving = moving
        state = if (moving) "يحسب (أثناء السير)" else "متوقف — لا يُحسب"
        if (System.currentTimeMillis() - lastSave > 30000) save()
    }
    @Volatile private var engineSeenOff = false

    private fun save() {
        lastSave = System.currentTimeMillis()
        ctx?.let { DriveService.prefs(it).edit().putFloat("econ_fuel", fuel.toFloat()).putFloat("econ_dist", dist.toFloat()).apply() }
    }

    /** لتر/100كم أثناء السير، أو null إن لم تكتمل مسافة كافية */
    fun l100(): Double? = if (dist >= 3.0 && fuel > 0) fuel / dist * 100 else null

    fun reset() { synchronized(this) { fuel = 0.0; dist = 0.0 }; save() }

    fun json(): String = JSONObject().apply {
        l100()?.let { put("l100", it) }
        put("dist", dist); put("fuel", fuel); put("state", state)
        carMpg?.let { put("carMpg", it); put("carL100", 235.215 / it) }
        if (tripD >= 0) put("tripKm", tripD)
    }.toString()
}
