package com.carlauncher.app

import android.content.Context
import android.net.wifi.WifiConfiguration
import android.net.wifi.WifiManager
import org.json.JSONArray
import org.json.JSONObject

/** التحكم بالواي فاي: الحالة، البحث، الاتصال، والتشغيل التلقائي (الشاشتان أندرويد 8.1 فالواجهات القديمة تعمل) */
@Suppress("DEPRECATION")
object WifiCtl {
    private fun wm(c: Context) = c.applicationContext.getSystemService(Context.WIFI_SERVICE) as WifiManager
    private fun clean(s: String?) = (s ?: "").removePrefix("\"").removeSuffix("\"").let { if (it == "<unknown ssid>") "" else it }

    fun auto(c: Context) = DriveService.prefs(c).getBoolean("wifi_auto", true)
    fun setAuto(c: Context, on: Boolean) {
        DriveService.prefs(c).edit().putBoolean("wifi_auto", on).apply()
        if (on) ensure(c, "تفعيل التلقائي")
    }

    fun status(c: Context): String = try {
        val w = wm(c); val i = w.connectionInfo
        val ssid = clean(i?.ssid)
        val connected = w.isWifiEnabled && i != null && i.networkId != -1 && ssid.isNotEmpty()
        JSONObject().put("enabled", w.isWifiEnabled).put("connected", connected)
            .put("ssid", if (connected) ssid else "")
            .put("level", if (connected) WifiManager.calculateSignalLevel(i.rssi, 5) else 0)
            .put("auto", auto(c)).toString()
    } catch (e: Throwable) { JSONObject().put("error", e.toString()).toString() }

    fun setEnabled(c: Context, on: Boolean): Boolean = try { wm(c).setWifiEnabled(on) } catch (_: Throwable) { false }

    fun scan(c: Context): Boolean = try { val w = wm(c); if (!w.isWifiEnabled) w.setWifiEnabled(true); w.startScan() } catch (_: Throwable) { false }

    private fun saved(w: WifiManager): List<WifiConfiguration> = try { w.configuredNetworks ?: emptyList() } catch (_: Throwable) { emptyList() }

    fun results(c: Context): String {
        val arr = JSONArray()
        try {
            val w = wm(c)
            val savedNames = saved(w).map { clean(it.SSID) }.toSet()
            val cur = clean(w.connectionInfo?.ssid)
            w.scanResults.filter { !it.SSID.isNullOrBlank() }
                .groupBy { it.SSID }.map { (_, l) -> l.maxByOrNull { it.level }!! }
                .sortedByDescending { it.level }.take(30)
                .forEach { r ->
                    val cap = r.capabilities ?: ""
                    arr.put(JSONObject().put("ssid", r.SSID)
                        .put("level", WifiManager.calculateSignalLevel(r.level, 5))
                        .put("secure", cap.contains("WPA") || cap.contains("WEP") || cap.contains("PSK") || cap.contains("SAE"))
                        .put("wep", cap.contains("WEP") && !cap.contains("WPA"))
                        .put("saved", r.SSID in savedNames)
                        .put("current", r.SSID == cur))
                }
        } catch (e: Throwable) { Car.log("واي فاي: خطأ بحث $e") }
        return arr.toString()
    }

    /** اتصال بشبكة: المحفوظة بدون كلمة مرور، أو جديدة بكلمة المرور (فارغة = مفتوحة) */
    fun connect(c: Context, ssid: String, pass: String, wep: Boolean): Boolean = try {
        val w = wm(c)
        if (!w.isWifiEnabled) w.setWifiEnabled(true)
        val q = "\"$ssid\""
        var id = saved(w).firstOrNull { it.SSID == q }?.networkId ?: -1
        if (pass.isNotEmpty() || id == -1) {
            if (id != -1) try { w.removeNetwork(id) } catch (_: Throwable) {}
            val cfg = WifiConfiguration().apply {
                SSID = q
                when {
                    pass.isEmpty() -> allowedKeyManagement.set(WifiConfiguration.KeyMgmt.NONE)
                    wep -> { allowedKeyManagement.set(WifiConfiguration.KeyMgmt.NONE); wepKeys[0] = "\"$pass\""; wepTxKeyIndex = 0 }
                    else -> preSharedKey = "\"$pass\""
                }
            }
            id = w.addNetwork(cfg)
            try { w.saveConfiguration() } catch (_: Throwable) {}
        }
        val ok = id != -1 && w.enableNetwork(id, true) && w.reconnect()
        Car.log("واي فاي: اتصال بـ $ssid → ${if (ok) "تم" else "فشل"}")
        ok
    } catch (e: Throwable) { Car.log("واي فاي: خطأ اتصال $e"); false }

    fun forget(c: Context, ssid: String): Boolean = try {
        val w = wm(c); val n = saved(w).firstOrNull { it.SSID == "\"$ssid\"" }
        n != null && w.removeNetwork(n.networkId).also { try { w.saveConfiguration() } catch (_: Throwable) {} }
    } catch (_: Throwable) { false }

    private var lastEnsure = 0L
    private var notConnectedTicks = 0
    /** تشغيل الواي فاي إن كان مطفأً، وإعادة الاتصال بالشبكات المحفوظة إن لم يتصل */
    fun ensure(c: Context, why: String) {
        if (!auto(c)) return
        try {
            val w = wm(c)
            if (!w.isWifiEnabled) {
                val now = System.currentTimeMillis()
                if (now - lastEnsure < 10000) return
                lastEnsure = now
                Car.log("واي فاي: تشغيل تلقائي ($why)")
                w.setWifiEnabled(true); notConnectedTicks = 0; return
            }
            val i = w.connectionInfo
            if (i == null || i.networkId == -1) {
                if (++notConnectedTicks >= 3) { notConnectedTicks = 0; w.reconnect() }
            } else notConnectedTicks = 0
        } catch (_: Throwable) {}
    }
}
