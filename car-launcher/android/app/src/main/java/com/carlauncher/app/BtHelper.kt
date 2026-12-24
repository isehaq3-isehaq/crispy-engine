package com.carlauncher.app

import android.annotation.SuppressLint
import android.bluetooth.BluetoothAdapter
import android.bluetooth.BluetoothDevice
import android.bluetooth.BluetoothManager
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.os.Build
import androidx.core.content.ContextCompat
import org.json.JSONArray
import org.json.JSONObject

/**
 * بحث واقتران بقطعة OBD من داخل التطبيق (بدون إعدادات النظام)،
 * مع إدخال الرمز 1234 ثم 0000 تلقائياً.
 */
@SuppressLint("MissingPermission")
object BtHelper {
    private var registered = false
    private var pinTry = 0
    private val found = LinkedHashMap<String, String>()

    fun adapter(ctx: Context): BluetoothAdapter? =
        (ctx.getSystemService(Context.BLUETOOTH_SERVICE) as? BluetoothManager)?.adapter

    fun status(ctx: Context): String {
        val o = JSONObject()
        val ad = adapter(ctx)
        o.put("sdk", Build.VERSION.SDK_INT)
        o.put("android", Build.VERSION.RELEASE)
        o.put("hasAdapter", ad != null)
        if (ad != null) {
            o.put("enabled", try { ad.isEnabled } catch (e: Exception) { false })
            o.put("name", try { ad.name ?: "" } catch (e: Exception) { "" })
            o.put("bonded", try { ad.bondedDevices?.size ?: 0 } catch (e: Exception) { -1 })
            o.put("scanning", try { ad.isDiscovering } catch (e: Exception) { false })
        }
        return o.toString()
    }

    fun enable(ctx: Context) {
        val ad = adapter(ctx) ?: return
        try {
            if (!enableAdapter(ad)) throw Exception()
            Car.log("جاري تشغيل البلوتوث…")
        } catch (e: Exception) {
            Car.log("شغّل البلوتوث يدوياً من إعدادات الشاشة")
        }
    }

    /** الأجهزة المقترنة + الأجهزة التي ظهرت في البحث */
    fun devices(ctx: Context): String {
        val arr = JSONArray()
        val seen = HashSet<String>()
        try {
            adapter(ctx)?.bondedDevices?.forEach {
                seen.add(it.address)
                arr.put(JSONObject().put("name", it.name ?: it.address).put("address", it.address).put("paired", true))
            }
        } catch (e: Exception) { Car.log("لا يمكن قراءة الأجهزة المقترنة: ${e.message}") }
        synchronized(found) {
            found.forEach { (addr, name) ->
                if (addr !in seen) arr.put(JSONObject().put("name", name).put("address", addr).put("paired", false))
            }
        }
        return arr.toString()
    }

    private val receiver = object : BroadcastReceiver() {
        override fun onReceive(c: Context, i: Intent) {
            val dev = deviceOf(i)
            when (i.action) {
                BluetoothDevice.ACTION_FOUND -> dev?.let {
                    val name = try { it.name } catch (e: Exception) { null } ?: it.address
                    val isNew = synchronized(found) { found.put(it.address, name) == null }
                    if (isNew) { Car.log("ظهر: $name (${it.address})"); Car.devicesChanged = true; Car.notifyChanged() }
                }
                BluetoothAdapter.ACTION_DISCOVERY_FINISHED -> {
                    val n = synchronized(found) { found.size }
                    Car.log("انتهى البحث — عدد الأجهزة: $n")
                    Car.devicesChanged = true; Car.notifyChanged()
                }
                BluetoothDevice.ACTION_PAIRING_REQUEST -> dev?.let {
                    val pin = if (pinTry++ % 2 == 0) "1234" else "0000"
                    try { it.setPin(pin.toByteArray()); Car.log("إدخال الرمز $pin تلقائياً") } catch (e: Exception) {}
                }
                BluetoothDevice.ACTION_BOND_STATE_CHANGED -> dev?.let {
                    when (i.getIntExtra(BluetoothDevice.EXTRA_BOND_STATE, -1)) {
                        BluetoothDevice.BOND_BONDED -> { Car.log("تم الاقتران ✔"); Car.devicesChanged = true; Car.notifyChanged() }
                        BluetoothDevice.BOND_NONE -> Car.log("فشل الاقتران — جرّب مرة أخرى")
                    }
                }
            }
        }
    }

    @Suppress("DEPRECATION")
    private fun enableAdapter(ad: BluetoothAdapter): Boolean = ad.enable()

    @Suppress("DEPRECATION")
    private fun deviceOf(i: Intent): BluetoothDevice? =
        if (Build.VERSION.SDK_INT >= 33) i.getParcelableExtra(BluetoothDevice.EXTRA_DEVICE, BluetoothDevice::class.java)
        else i.getParcelableExtra<BluetoothDevice>(BluetoothDevice.EXTRA_DEVICE)

    fun register(ctx: Context) {
        if (registered) return
        val f = IntentFilter().apply {
            addAction(BluetoothDevice.ACTION_FOUND)
            addAction(BluetoothAdapter.ACTION_DISCOVERY_FINISHED)
            addAction(BluetoothDevice.ACTION_PAIRING_REQUEST)
            addAction(BluetoothDevice.ACTION_BOND_STATE_CHANGED)
            priority = 1000
        }
        ContextCompat.registerReceiver(ctx.applicationContext, receiver, f, ContextCompat.RECEIVER_EXPORTED)
        registered = true
    }

    fun scan(ctx: Context) {
        val ad = adapter(ctx) ?: run { Car.log("لا يوجد بلوتوث أندرويد في هذا الجهاز"); return }
        if (!ad.isEnabled) { Car.log("البلوتوث مطفأ — اضغط «تشغيل البلوتوث»"); return }
        register(ctx)
        try {
            if (ad.isDiscovering) ad.cancelDiscovery()
            if (ad.startDiscovery()) Car.log("جاري البحث (12 ثانية)… تأكد أن السيارة تعمل")
            else Car.log("تعذّر بدء البحث — تأكد من صلاحية الموقع والبلوتوث")
        } catch (e: Exception) {
            Car.log("تعذّر البحث: ${e.message}")
        }
    }

    fun pair(ctx: Context, address: String) {
        val ad = adapter(ctx) ?: return
        register(ctx)
        try {
            ad.cancelDiscovery()
            pinTry = 0
            if (ad.getRemoteDevice(address).createBond()) Car.log("جاري الاقتران…")
        } catch (e: Exception) { Car.log("تعذّر الاقتران: ${e.message}") }
    }

    /** الهاتف المتصل بالشاشة: من بلوتوث أندرويد أولاً، ثم من وحدة بلوتوث FYT (2) */
    fun phone(ctx: Context): String {
        val o = JSONObject().put("connected", false).put("name", "")
        val obd = DriveService.prefs(ctx).getString("obd", "") ?: ""
        try {
            val ad = adapter(ctx)
            o.put("enabled", ad?.isEnabled == true)
            ad?.bondedDevices?.forEach { d ->
                if (d.address == obd) return@forEach
                val cls = try { d.bluetoothClass?.majorDeviceClass } catch (_: Exception) { null }
                if (cls != null && cls != android.bluetooth.BluetoothClass.Device.Major.PHONE && cls != android.bluetooth.BluetoothClass.Device.Major.UNCATEGORIZED) return@forEach
                val on = try { d.javaClass.getMethod("isConnected").invoke(d) as Boolean } catch (_: Exception) { false }
                if (on && !o.getBoolean("connected")) o.put("connected", true).put("name", d.name ?: d.address).put("src", "android")
            }
        } catch (_: Exception) {}
        if (!o.getBoolean("connected")) {
            // شاشات FYT: البلوتوث في وحدة مستقلة؛ نأخذ أطول نص يشبه اسم جهاز
            val m = FytCan.module(2)
            if (m.isNotEmpty()) {
                o.put("fyt", JSONObject(m.mapKeys { it.key.toString() }.mapValues { it.value.take(60) }))
                val st = FytCan.module(2)[BT_STATE_CODE]?.trim()?.toIntOrNull()
                val nm = m.entries.filter { it.key != BT_STATE_CODE && it.value.startsWith("s:") }
                    .map { it.value.removePrefix("s:").replace(Regex("[\\u0000-\\u001f]|\\^@"), "").trim() }
                    .firstOrNull { it.length in 2..40 && !Regex("^[0-9A-Fa-f:]{12,17}$").matches(it) && !it.startsWith("V") }
                if (st != null && st >= BT_CONNECTED_MIN && nm != null) o.put("connected", true).put("name", nm).put("src", "fyt")
            }
        }
        return o.toString()
    }
    // تُضبط بعد الاكتشاف عن بعد (cmd can 2:)
    @Volatile var BT_STATE_CODE = -1
    @Volatile var BT_CONNECTED_MIN = 1

    /** تطبيق البلوتوث الخاص بالشاشة، وإلا إعدادات البلوتوث */
    fun openPhoneApp(ctx: Context) {
        val pm = ctx.packageManager
        for (pkg in listOf("com.syu.bt", "com.tw.bt", "com.fyt.bt", "com.android.bluetooth.bt", "com.ts.bt", "com.microntek.bluetooth")) {
            val i = pm.getLaunchIntentForPackage(pkg) ?: continue
            ctx.startActivity(i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)); return
        }
        ctx.startActivity(Intent(android.provider.Settings.ACTION_BLUETOOTH_SETTINGS).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
    }
}
