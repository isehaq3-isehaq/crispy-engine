package com.carlauncher.app

import android.annotation.SuppressLint
import android.bluetooth.BluetoothAdapter
import android.bluetooth.BluetoothDevice
import android.bluetooth.BluetoothSocket
import java.io.InputStream
import java.io.OutputStream
import java.util.UUID

/**
 * اتصال بقطعة ELM327 عبر البلوتوث الكلاسيكي (SPP) — نفس طريقة تطبيقات Torque و Car Launcher.
 * يعمل في خيط مستقل ويعيد الاتصال تلقائياً عند الانقطاع (مثلاً عند إطفاء السيارة وتشغيلها).
 */
@SuppressLint("MissingPermission")
class ObdClient(private val adapter: BluetoothAdapter) {

    companion object {
        private val SPP: UUID = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB")
        @Volatile var current: ObdClient? = null
    }

    /** أوامر خام من التشخيص عن بعد: تُنفَّذ داخل خيط القراءة نفسه */
    private class RawReq(val job: (ObdClient) -> String) { val latch = java.util.concurrent.CountDownLatch(1); @Volatile var out = "" }
    private val rawQ = java.util.concurrent.LinkedBlockingQueue<RawReq>()
    fun runRaw(timeoutSec: Long, job: (ObdClient) -> String): String {
        if (Car.obdState != "on") return "OBD غير متصل (الحالة: ${Car.obdState})"
        val r = RawReq(job); rawQ.add(r)
        return if (r.latch.await(timeoutSec, java.util.concurrent.TimeUnit.SECONDS)) r.out else "انتهت المهلة"
    }
    private fun drainRaw() {
        while (true) {
            val r = rawQ.poll() ?: return
            r.out = try { r.job(this) } catch (e: Exception) { "خطأ: ${e.message}" }
            try { cmd("ATCRA"); cmd("ATSH7DF") } catch (_: Exception) {}
            r.latch.countDown()
        }
    }
    /** يحوّل الرد إلى hex متصل مع حذف ترقيم الإطارات المتعددة (0: 1: ...) وسطر الطول */
    private fun hexOf(r: String): String = r.uppercase().split('\r', '\n').map { it.trim() }
        .filter { it.isNotEmpty() && !Regex("^[0-9A-F]{3}$").matches(it) }
        .joinToString("") { it.replace(Regex("^[0-9A-F]:\\s*"), "").replace(Regex("[^0-9A-F]"), "") }
    fun send(c: String, t: Long = 2500) = cmd(c, t).replace(Regex("\\s+"), " ").trim()

    /** أكواد الأعطال: mode 03 (مخزّنة) و 07 (معلّقة) — يعيد JSON {stored:[..], pending:[..], mil, count} */
    fun readDtc(): String {
        cmd("ATSH7DF"); cmd("ATCRA")
        val o = org.json.JSONObject()
        o.put("stored", org.json.JSONArray(parseDtc(cmd("03", 5000), "43")))
        o.put("pending", org.json.JSONArray(parseDtc(cmd("07", 5000), "47")))
        try { // 0101: بت 7 من البايت A = لمبة المكينة، و بتات 0-6 = عدد الأكواد
            val h = hexOf(cmd("0101", 2500)); val i = h.indexOf("4101")
            if (i >= 0 && h.length >= i + 6) { val a = h.substring(i + 4, i + 6).toInt(16); o.put("mil", a and 0x80 != 0); o.put("count", a and 0x7F) }
        } catch (_: Exception) {}
        return o.toString()
    }
    fun clearDtc(): String { cmd("ATSH7DF"); cmd("ATCRA"); val r = cmd("04", 5000); return if (r.replace(" ", "").uppercase().contains("44")) "ok" else r.trim() }

    private fun parseDtc(raw: String, ok: String): List<String> {
        val out = LinkedHashSet<String>()
        val lines = raw.uppercase().split('\r', '\n').map { it.trim() }.filter { it.isNotEmpty() }
        fun take(codes: String) = codes.chunked(4).filter { it.length == 4 && it != "0000" }.forEach { c ->
            val b = c.substring(0, 2).toInt(16)
            out.add("PCBU"[b shr 6].toString() + ((b shr 4) and 3) + c.substring(1, 4).let { "%X".format(b and 0xF) + it.substring(1) })
        }
        if (lines.any { Regex("^[0-9A-F]:").containsMatchIn(it) }) {   // رد CAN متعدد الإطارات
            val h = hexOf(raw); val i = h.indexOf(ok)
            if (i >= 0 && h.length >= i + 4) { val n = h.substring(i + 2, i + 4).toInt(16); take(h.substring(i + 4).take(n * 4)) }
            return out.toList()
        }
        for (l in lines) {
            val h = l.replace(Regex("[^0-9A-F]"), "")
            if (!h.startsWith(ok)) continue
            val rest = h.substring(2)
            if (rest.length >= 2 && rest.substring(0, 2).toInt(16) * 4 == rest.length - 2) take(rest.substring(2))   // CAN: بايت العدد
            else take(rest)                                                                                          // بروتوكولات أقدم
        }
        return out.toList()
    }

    /** مسح أوامر PID على وحدة معيّنة: hdr مثل 7E1، mode مثل 21 */
    fun scan(hdr: String, mode: String, from: Int, to: Int): String {
        val resp = (hdr.toInt(16) + 8).toString(16).uppercase()
        cmd("ATSH$hdr"); cmd("ATCRA$resp")
        val ok = (mode.toInt(16) + 0x40).toString(16).uppercase()
        val sb = StringBuilder()
        for (pid in from..to) {
            val p = "%02X".format(pid)
            val r = hexOf(cmd("$mode$p", 1200))
            val i = r.indexOf(ok + p)
            if (i >= 0) sb.append(p).append(": ").append(r.substring(i + 4).chunked(2).joinToString(" ")).append('\n')
        }
        return if (sb.isEmpty()) "لا ردود من $hdr للأمر $mode" else sb.toString()
    }

    // قراءة الجير: hdr;cmd;index;vals  (مثال 7E1;2101;3;{"0":"P"})
    @Volatile var gearCfg: String? = null
    private var gearN = 0
    private fun pollGear() {
        val c = gearCfg ?: return
        val f = c.split(';', limit = 4); if (f.size < 4) return
        val (hdr, q, idxS, vs) = f
        val resp = (hdr.toInt(16) + 8).toString(16).uppercase()
        val r = try { cmd("ATSH$hdr"); cmd("ATCRA$resp"); cmd(q, 1500) } finally { try { cmd("ATCRA"); cmd("ATSH7DF") } catch (_: Exception) {} }
        val hex = hexOf(r)
        val ok = (q.substring(0, 2).toInt(16) + 0x40).toString(16).uppercase() + q.substring(2)
        val i = hex.indexOf(ok); if (i < 0) return
        val bi = i + ok.length + idxS.toInt() * 2
        if (bi + 2 > hex.length) return
        val v = hex.substring(bi, bi + 2).toInt(16)
        val label = try { org.json.JSONObject(vs).optString(v.toString(), "") } catch (_: Exception) { "" }
        Car.obdGear = label.ifEmpty { null }; Car.obdGearAt = System.currentTimeMillis()
        if (gearN++ % 20 == 0) Car.log("جير OBD: $v → ${label.ifEmpty { "?" }}")
    }

    @Volatile private var address: String? = null
    @Volatile private var running = false
    private var thread: Thread? = null
    private var socket: BluetoothSocket? = null
    private lateinit var input: InputStream
    private lateinit var output: OutputStream
    private val unsupported = HashSet<String>()
    private var toyotaFuel = true
    private var toyotaLogged = false

    init { current = this }

    fun start(addr: String) {
        if (running && addr == address) return
        stop()
        address = addr
        running = true
        thread = Thread({ loop() }, "obd").also { it.start() }
    }

    fun stop() {
        running = false
        try { socket?.close() } catch (_: Exception) {}
        thread?.interrupt()
        thread = null
        setState("off")
    }

    private fun setState(s: String) {
        Car.obdState = s
        if (s != "on") { Car.obdSpeed = null; Car.rpm = null }
        Car.notifyChanged()
    }

    private fun loop() {
        var attempt = 0
        while (running) {
            try {
                setState("wait")
                connect()
                attempt = 0
                init()
                setState("on")
                poll()
            } catch (e: Exception) {
                if (!running) break
                Car.log("انقطع: ${e.message ?: e.javaClass.simpleName}")
            }
            try { socket?.close() } catch (_: Exception) {}
            if (!running) break
            setState("wait")
            attempt++
            // إعادة المحاولة: 3 ثوانٍ ثم تزيد حتى 30 ثانية
            try { Thread.sleep((3000L * attempt).coerceAtMost(30000L)) } catch (_: InterruptedException) { break }
        }
        setState("off")
    }

    private fun connect() {
        val addr = address ?: throw Exception("لا توجد قطعة محددة")
        val dev: BluetoothDevice = adapter.getRemoteDevice(addr)
        try { adapter.cancelDiscovery() } catch (_: Exception) {}
        Car.log("جاري الاتصال بـ ${dev.name ?: addr}")
        val attempts = listOf<() -> BluetoothSocket>(
            { dev.createRfcommSocketToServiceRecord(SPP) },
            { dev.createInsecureRfcommSocketToServiceRecord(SPP) },
            { dev.javaClass.getMethod("createRfcommSocket", Int::class.javaPrimitiveType).invoke(dev, 1) as BluetoothSocket },
        )
        var last: Exception? = null
        for (make in attempts) {
            try {
                val s = make()
                s.connect()
                socket = s
                input = s.inputStream
                output = s.outputStream
                Car.log("تم الاتصال ✔")
                return
            } catch (e: Exception) {
                last = e
            }
        }
        throw last ?: Exception("فشل الاتصال")
    }

    /** يرسل أمراً ويقرأ حتى علامة الجاهزية ">" */
    private fun cmd(c: String, timeout: Long = 2500): String {
        while (input.available() > 0) input.read()
        output.write((c + "\r").toByteArray())
        output.flush()
        val sb = StringBuilder()
        val end = System.currentTimeMillis() + timeout
        while (System.currentTimeMillis() < end) {
            if (input.available() > 0) {
                val ch = input.read()
                if (ch < 0) throw Exception("انتهى الاتصال")
                if (ch.toChar() == '>') break
                sb.append(ch.toChar())
            } else {
                Thread.sleep(8)
            }
        }
        return sb.toString().replace("SEARCHING...", "").trim()
    }

    private fun init() {
        for ((c, t) in listOf("ATZ" to 3000L, "ATE0" to 1500L, "ATL0" to 1500L, "ATS0" to 1500L,
                              "ATH0" to 1500L, "ATAT1" to 1500L, "ATSP0" to 1500L)) {
            val r = cmd(c, t)
            Car.log("$c → ${r.replace(Regex("\\s+"), " ")}")
        }
        val r = cmd("0100", 10000)
        Car.log("0100 → ${r.replace(Regex("\\s+"), " ")}")
        if (r.contains("UNABLE") || r.contains("ERROR")) throw Exception("السيارة لم ترد — تأكد أن المحرك يعمل")
        unsupported.clear()
        toyotaFuel = true
        toyotaLogged = false
        Car.fuelUnsupported = false
    }

    private fun bytes(res: String, pid: String): IntArray? {
        val hex = res.uppercase().replace(Regex("[^0-9A-F]"), "")
        val i = hex.indexOf("41$pid")
        if (i < 0) return null
        val out = ArrayList<Int>()
        var j = i + 4
        while (j + 2 <= hex.length && out.size < 4) { out.add(hex.substring(j, j + 2).toInt(16)); j += 2 }
        return if (out.isEmpty()) null else out.toIntArray()
    }

    private fun query(pid: String): IntArray? {
        if (pid in unsupported) return null
        val r = cmd("01$pid")
        val b = bytes(r, pid)
        if (b == null && (r.contains("NO DATA") || r.contains("?") || r.contains("ERROR"))) {
            unsupported.add(pid)
            Car.log("PID $pid غير مدعوم")
        }
        return b
    }

    /**
     * مستوى الوقود الخاص بتويوتا من عدّاد الطبلون:
     * الطلب على العنوان 7C0 والرد من 7C8، الأمر 21 29، القيمة A/2 = لترات.
     */
    private fun toyotaFuelLiters(): Double? {
        for (attempt in 1..3) {
            var r = ""
            try {
                cmd("ATSH7C0")
                cmd("ATCRA7C8")
                r = cmd("2129", 3000)
            } finally {
                try { cmd("ATCRA"); cmd("ATSH7DF") } catch (_: Exception) {}
            }
            val hex = r.uppercase().replace(Regex("[^0-9A-F]"), "")
            val i = hex.indexOf("6129")
            if (i >= 0 && i + 6 <= hex.length) {
                val liters = hex.substring(i + 4, i + 6).toInt(16) / 2.0
                if (!toyotaLogged) { Car.log("وقود تويوتا ✔ ${liters} لتر"); toyotaLogged = true }
                return liters
            }
            Car.log("وقود تويوتا (محاولة $attempt): ${r.replace(Regex("\\s+"), " ").ifEmpty { "لا رد" }}")
        }
        toyotaFuel = false
        Car.log("قراءة وقود تويوتا غير متاحة — سيستمر الحساب التقديري")
        return null
    }

    private fun poll() {
        var n = 0
        var lastSpeedAt = System.currentTimeMillis()
        while (running) {
            query("0D")?.let {
                val now = System.currentTimeMillis()
                val dt = (now - lastSpeedAt) / 1000.0
                lastSpeedAt = now
                val v = it[0]
                Car.obdSpeed = v
                Car.obdSpeedAt = now
                if (dt in 0.0..5.0) Car.addMotion(v * dt / 3600.0, if (v > 3) dt else 0.0)
            }
            query("0C")?.let { if (it.size >= 2) Car.rpm = ((it[0] shl 8) + it[1]) / 4 }
            if (n % 10 == 0) {
                query("05")?.let { Car.coolant = it[0] - 40 }
                try {
                    Regex("(\\d{1,2}(?:\\.\\d)?)\\s*V", RegexOption.IGNORE_CASE).find(cmd("ATRV", 1500))?.groupValues?.get(1)?.toDoubleOrNull()
                        ?.let { if (it in 6.0..18.0) Car.battV = it }
                } catch (_: Exception) {}
                val f = query("2F")
                if (f != null) {
                    Car.fuelPct = f[0] * 100.0 / 255.0
                    Car.fuelLiters = null
                } else if ("2F" in unsupported) {
                    val l = if (toyotaFuel) toyotaFuelLiters() else null
                    if (l != null) { Car.fuelLiters = l; Car.fuelPct = null }
                    else if (!toyotaFuel) Car.fuelUnsupported = true
                }
            }
            drainRaw()
            if (gearCfg != null && n % 3 == 0) try { pollGear() } catch (_: Exception) {}
            Car.notifyChanged()
            n++
            Thread.sleep(150)
        }
    }
}
