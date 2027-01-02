package com.carlauncher.app

import org.json.JSONObject

/**
 * حالة السيارة المشتركة بين الخدمة والواجهة.
 * تتجمع المسافة وزمن القيادة هنا حتى لو كانت الواجهة في الخلفية (مثلاً أثناء فتح الخرائط)،
 * وتأخذها الواجهة عند عودتها.
 */
object Car {
    // GPS
    @Volatile var gpsSpeed = 0.0
    @Volatile var heading: Double? = null
    @Volatile var altitude: Double? = null
    @Volatile var gpsFixAt = 0L
    @Volatile var lat: Double? = null     // للخريطة في الواجهة فقط (لا يُرسل في التشخيص عن بعد)
    @Volatile var lon: Double? = null
    @Volatile var acc: Float? = null

    // OBD
    @Volatile var obdState = "off"          // off | wait | on
    @Volatile var obdSpeed: Int? = null
    @Volatile var obdSpeedAt = 0L
    @Volatile var fuelPct: Double? = null
    @Volatile var fuelLiters: Double? = null
    @Volatile var fuelUnsupported = false
    @Volatile var rpm: Int? = null
    @Volatile var coolant: Int? = null
    @Volatile var battV: Double? = null      // جهد بطارية السيارة من قطعة OBD (ATRV)
    @Volatile var obdGear: String? = null   // وضع الجير من OBD (إن عُرف أمره)
    @Volatile var obdGearAt = 0L

    // متراكمات لم تستلمها الواجهة بعد
    private var pendingKm = 0.0
    private var pendingDriveSec = 0.0
    private val logs = ArrayList<String>()

    @Volatile var devicesChanged = false
    @Volatile var listener: (() -> Unit)? = null

    fun notifyChanged() { listener?.invoke() }

    /** السرعة المعتمدة: من كمبيوتر السيارة إن كانت حديثة، وإلا من GPS */
    fun obdSpeedFresh(): Boolean = obdState == "on" && obdSpeed != null && System.currentTimeMillis() - obdSpeedAt < 4000

    @Synchronized fun addMotion(km: Double, driveSec: Double) {
        if (km > 0 && km < 1) pendingKm += km
        if (driveSec > 0 && driveSec < 30) pendingDriveSec += driveSec
    }

    @Synchronized fun log(line: String) {
        logs.add(line)
        RemoteDiag.addLog(line)
        if (logs.size > 200) logs.removeAt(0)
        notifyChanged()
    }

    /** يبني رسالة للواجهة ويصفّر المتراكمات */
    @Synchronized fun snapshot(): JSONObject {
        val o = JSONObject()
        val fromObd = obdSpeedFresh()
        o.put("speed", if (fromObd) obdSpeed!!.toDouble() else gpsSpeed)
        o.put("src", if (fromObd) "OBD" else "GPS")
        o.put("km", pendingKm)
        o.put("drive", pendingDriveSec)
        pendingKm = 0.0; pendingDriveSec = 0.0
        o.put("gps", System.currentTimeMillis() - gpsFixAt < 10000)
        heading?.let { o.put("heading", it) }
        altitude?.let { o.put("alt", it) }
        lat?.let { o.put("lat", it) }; lon?.let { o.put("lon", it) }; acc?.let { o.put("acc", it.toDouble()) }
        o.put("obd", obdState)
        fuelPct?.let { o.put("fuel", it) }
        fuelLiters?.let { o.put("fuelL", it) }
        if (fuelUnsupported) o.put("fuelUnsupported", true)
        rpm?.let { o.put("rpm", it) }
        if (obdGear != null && System.currentTimeMillis() - obdGearAt < 5000) o.put("gear", obdGear)
        coolant?.let { o.put("coolant", it) }
        battV?.let { o.put("batt", it) }
        if (devicesChanged) { o.put("devices", true); devicesChanged = false }
        if (logs.isNotEmpty()) { o.put("log", logs.joinToString("\n")); logs.clear() }
        return o
    }
}
