package com.carlauncher.app

import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.ServiceConnection
import android.os.Binder
import android.os.IBinder
import android.os.Parcel
import org.json.JSONArray
import org.json.JSONObject

/**
 * قراءة بيانات صندوق CAN في شاشات FYT عبر خدمة النظام com.syu.ms
 * (نفس الواجهة التي يستخدمها تطبيق «معلومات المركبة»).
 * الوحدات: 7 = CAN، 8 = ضغط الإطارات، 14 = صندوق CAN، 0 = الرئيسية.
 */
object FytCan {
    private const val TOOLKIT = "com.syu.ipc.IRemoteToolkit"
    private const val MODULE = "com.syu.ipc.IRemoteModule"
    private const val CALLBACK = "com.syu.ipc.IModuleCallback"

    /** الوحدة ← نطاق الأكواد التي نستمع لها */
    private val MODULES = linkedMapOf(7 to 0..1500, 8 to 0..100, 14 to 0..300, 0 to 0..200, 2 to 0..600, 1 to 0..300, 3 to 0..300, 4 to 0..300, 5 to 0..300, 6 to 0..300, 9 to 0..200, 10 to 0..200)

    data class Value(val text: String, val at: Long, val changes: Int)

    private val values = HashMap<String, Value>()
    @Volatile var state = "off"     // off | wait | on | none
        private set
    private var bound = false
    private val callbacks = HashMap<Int, Binder>()

    private fun callbackFor(module: Int): Binder = callbacks.getOrPut(module) {
        object : Binder() {
            override fun onTransact(code: Int, data: Parcel, reply: Parcel?, flags: Int): Boolean {
                if (code == IBinder.INTERFACE_TRANSACTION) { reply?.writeString(CALLBACK); return true }
                if (code != 1) return super.onTransact(code, data, reply, flags)
                try {
                    data.enforceInterface(CALLBACK)
                    val uc = data.readInt()
                    val ints = data.createIntArray()
                    val flts = data.createFloatArray()
                    val strs = data.createStringArray()
                    onUpdate(module, uc, ints, flts, strs)
                } catch (_: Exception) {}
                return true
            }
        }
    }

    private fun onUpdate(module: Int, uc: Int, ints: IntArray?, flts: FloatArray?, strs: Array<String?>?) {
        val parts = ArrayList<String>()
        if (ints != null && ints.isNotEmpty()) parts.add(ints.take(40).joinToString(","))
        if (flts != null && flts.isNotEmpty()) parts.add("f:" + flts.take(8).joinToString(","))
        if (strs != null && strs.isNotEmpty()) parts.add("s:" + strs.take(4).joinToString("|"))
        val text = parts.joinToString("  ")
        val key = "$module:$uc"
        put(key, text)
        // إطارات صندوق CAN الخام (بروتوكول Raise: 2E نوع طول بيانات… تحقق): كل نوع في كود مستقل 7:(2000+النوع)
        if (module == 7 && uc == 1019 && ints != null && ints.size >= 3) put("7:${2000 + (ints[1] and 255)}", text)
        // أزرار المقود (Raise: الإطار 0x20 = رمز الزر، الحالة) — حدث عند الضغط فقط
        if (module == 7 && uc == 1019 && ints != null && ints.size >= 5 && (ints[1] and 255) == 0x20) {
            val key = ints[3] and 255; val st = ints[4] and 255
            if (key != 0 && st != 0 && lastSwc != key) KeyBus.push("can:$key")
            lastSwc = if (st != 0) key else 0
        }
    }

    @Volatile private var lastSwc = 0

    fun put(key: String, text: String) {
        synchronized(values) {
            val old = values[key]
            if (old == null || old.text != text)
                values[key] = Value(text, System.currentTimeMillis(), (old?.changes ?: -1) + 1)
        }
    }

    private val conn = object : ServiceConnection {
        override fun onServiceConnected(name: ComponentName?, service: IBinder) {
            Thread {
                var n = 0
                for ((m, range) in MODULES) {
                    val mod = getModule(service, m) ?: continue
                    n++
                    val cb = callbackFor(m)
                    for (uc in range) register(mod, cb, uc)
                }
                state = if (n > 0) "on" else "none"
                Car.log(if (n > 0) "CAN: متصل بخدمة الشاشة ($n وحدات)" else "CAN: الخدمة لا تعطي وحدات")
            }.start()
        }
        override fun onServiceDisconnected(name: ComponentName?) { state = "wait"; bound = false }
    }

    fun start(ctx: Context) {
        if (bound) return
        val i = Intent("com.syu.ms.toolkit").setComponent(ComponentName("com.syu.ms", "app.ToolkitService"))
        bound = try { ctx.applicationContext.bindService(i, conn, Context.BIND_AUTO_CREATE) } catch (e: Exception) { false }
        state = if (bound) "wait" else "none"
        if (!bound) Car.log("CAN: خدمة com.syu.ms غير موجودة")
    }

    private fun getModule(toolkit: IBinder, code: Int): IBinder? {
        val d = Parcel.obtain(); val r = Parcel.obtain()
        return try {
            d.writeInterfaceToken(TOOLKIT); d.writeInt(code)
            toolkit.transact(1, d, r, 0)
            r.readException()
            r.readStrongBinder()
        } catch (e: Exception) { null } finally { d.recycle(); r.recycle() }
    }

    private fun register(mod: IBinder, cb: IBinder, uc: Int) {
        val d = Parcel.obtain()
        try {
            d.writeInterfaceToken(MODULE); d.writeStrongBinder(cb); d.writeInt(uc); d.writeInt(1)
            mod.transact(3, d, null, IBinder.FLAG_ONEWAY)
        } catch (_: Exception) {} finally { d.recycle() }
    }

    /** آخر القيم، الأحدث تغيّراً أولاً */
    fun dump(): String {
        val o = JSONObject().put("state", state)
        val arr = JSONArray()
        synchronized(values) {
            values.entries.sortedByDescending { it.value.at }.forEach { (k, v) ->
                arr.put(JSONObject().put("k", k).put("v", v.text).put("at", v.at).put("n", v.changes))
            }
        }
        return o.put("values", arr).toString()
    }

    /** قيم وحدة معيّنة (مثلاً 2 = بلوتوث الشاشة) */
    fun module(m: Int): Map<Int, String> = synchronized(values) {
        values.filterKeys { it.startsWith("$m:") }.mapKeys { it.key.substringAfter(':').toIntOrNull() ?: -1 }.mapValues { it.value.text }
    }

    fun count(): Int = synchronized(values) { values.size }
    fun get(key: String): String? = synchronized(values) { values[key]?.text }
    fun at(key: String): Long = synchronized(values) { values[key]?.at ?: 0L }
    fun get(module: Int, code: Int): String? = synchronized(values) { values["$module:$code"]?.text }
}
