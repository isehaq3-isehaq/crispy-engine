package com.carlauncher.app

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * تشخيص عن بُعد عبر GitHub Issue:
 * اللانشر ينشر حالته في تعليقات Issue، ويقرأ أوامر تبدأ بـ "cmd " من صاحب الحساب فقط،
 * ويرد بنتيجتها. الأوامر قراءة فقط (ما عدا ربط أكواد CAN داخل اللانشر).
 * الرمز (Token) يُحفظ في الجهاز فقط ويحتاج صلاحية Issues لهذا المستودع.
 */
object RemoteDiag {
    private const val REPO = "isehaq3-isehaq/crispy-engine"
    private const val TITLE = "Car Launcher remote diag"
    private const val API = "https://api.github.com/repos/$REPO"

    @Volatile var state = "off"          // off | wait | on | err
        private set
    @Volatile var info = ""
        private set
    @Volatile var uiState = "{}"          // آخر حالة أرسلتها الواجهة
    /** أوامر تنفذ في الواجهة (JavaScript) — تنفذها MainActivity */
    @Volatile var jsRunner: ((String, (String) -> Unit) -> Unit)? = null

    private val recent = ArrayList<String>()
    private var thread: Thread? = null
    @Volatile private var running = false
    private var token = ""
    private var owner = ""

    fun addLog(line: String) = synchronized(recent) {
        recent.add(SimpleDateFormat("HH:mm:ss", Locale.US).format(Date()) + " " + line)
        if (recent.size > 300) recent.removeAt(0)
    }

    fun start(ctx: Context) {
        val p = DriveService.prefs(ctx)
        if (!p.getBoolean("rd_on", false)) { stop(); return }
        val t = p.getString("rd_token", "") ?: ""
        if (t.isEmpty()) { state = "err"; info = "لا يوجد رمز"; return }
        if (running && t == token) return
        stop()
        token = t
        running = true
        state = "wait"; info = "جاري الاتصال…"
        val app = ctx.applicationContext
        thread = Thread { loop(app) }.apply { isDaemon = true; start() }
    }

    fun stop() {
        running = false
        thread?.interrupt(); thread = null
        state = "off"; info = ""
    }

    private fun loop(ctx: Context) {
        val p = DriveService.prefs(ctx)
        var announced = false
        var errors = 0
        while (running) {
            try {
                if (owner.isEmpty()) owner = JSONObject(http("GET", "https://api.github.com/user")).getString("login")
                var num = p.getInt("rd_issue", 0)
                if (num > 0) {
                    val iss = JSONObject(http("GET", "$API/issues/$num"))
                    if (iss.optString("state") != "open") num = 0
                }
                if (num == 0) {
                    val body = JSONObject().put("title", TITLE)
                        .put("body", "قناة تشخيص لانشر السيارة. الأوامر تُكتب كتعليق يبدأ بـ `cmd` — اكتب `cmd help`.")
                    num = JSONObject(http("POST", "$API/issues", body.toString())).getInt("number")
                    try { http("PUT", "$API/issues/$num/lock", JSONObject().put("lock_reason", "resolved").toString()) } catch (_: Exception) {}
                    p.edit().putInt("rd_issue", num).putLong("rd_last", 0).apply()
                }
                if (!announced) {
                    // تجاهل الأوامر القديمة عند أول اتصال
                    if (p.getLong("rd_last", 0) == 0L) p.edit().putLong("rd_last", latestCommentId(num)).apply()
                    val crash = p.getString("last_crash", null)
                    if (crash != null) p.edit().remove("last_crash").apply()
                    post(num, "🟢 اللانشر متصل (الإصدار ${version(ctx)} — ${android.os.Build.MODEL})\n\n" + status(ctx) +
                        (if (crash != null) "\n\n⚠ آخر انهيار:\n```\n$crash\n```" else ""))
                    announced = true
                }
                state = "on"; info = "متصل — Issue #$num"; errors = 0

                var last = p.getLong("rd_last", 0)
                val arr = JSONArray(http("GET", "$API/issues/comments?per_page=50&sort=created&direction=desc"))
                val cmds = ArrayList<Pair<Long, String>>()
                for (i in 0 until arr.length()) {
                    val c = arr.getJSONObject(i)
                    val id = c.getLong("id")
                    if (id <= last || !c.optString("issue_url").endsWith("/issues/$num")) continue
                    val who = c.getJSONObject("user").optString("login")
                    val text = c.optString("body").trim()
                    if (who.equals(owner, true) && text.startsWith("cmd ")) cmds.add(id to text.lineSequence().first().removePrefix("cmd ").trim())
                }
                for ((id, cmd) in cmds.sortedBy { it.first }) {
                    last = maxOf(last, id)
                    p.edit().putLong("rd_last", last).apply()
                    val out = try { run(ctx, cmd) } catch (e: Exception) { "خطأ: ${e.message}" }
                    post(num, "↩ `$cmd`\n\n```\n" + out.take(60000) + "\n```")
                }
                Thread.sleep(if (cmds.isEmpty()) 15000 else 3000)
            } catch (_: InterruptedException) {
                break
            } catch (e: Exception) {
                errors++
                state = "err"; info = "تعذر الاتصال: ${e.message?.take(120)}"
                if (e.message?.contains("401") == true) { owner = ""; Car.log("التشخيص عن بعد: الرمز غير صالح") }
                try { Thread.sleep(minOf(120000L, 10000L * errors)) } catch (_: InterruptedException) { break }
            }
        }
    }

    private fun latestCommentId(num: Int): Long {
        val arr = JSONArray(http("GET", "$API/issues/comments?per_page=1&sort=created&direction=desc"))
        return if (arr.length() > 0) arr.getJSONObject(0).getLong("id") else 1
    }

    /** حماية: حذف أي مفتاح أو رمز من التقرير قبل نشره (المستودع عام) */
    private fun redact(t: String): String =
        t.replace(Regex("(\\\\?\"[A-Za-z_]*(?:[Kk]ey|[Tt]oken|[Ss]ecret)\\\\?\"\\s*:\\s*\\\\?\")[^\"\\\\]{6,}"), "$1***")
            .replace(Regex("(key=)[A-Za-z0-9_-]{12,}"), "$1***")
            .replace(Regex("(gh[pousr]_|github_pat_)[A-Za-z0-9_]{10,}"), "***")
            // الموقع لا يُنشر أبداً (التقارير عامة): أي إحداثيات تُخفى
            .replace(Regex("(\\\\?\"(?:lat|lon|lng|latitude|longitude|home)\\\\?\"\\s*:\\s*)(-?\\d+(?:\\.\\d+)?|\\{[^}]*\\})"), "$1\"hidden\"")
            .replace(Regex("-?\\d{1,3}\\.\\d{4,}\\s*,\\s*-?\\d{1,3}\\.\\d{4,}"), "hidden")
            // اسم الهاتف المتصل وعناوين البلوتوث (وحدة 2) لا تُنشر
            .replace(Regex("(2:(?:6|7|14) = s:)[^\\n]*?(\\s{2,}\\(|\\n|$)"), "$1[hidden]$2")

    private fun post(num: Int, text: String) {
        http("POST", "$API/issues/$num/comments", JSONObject().put("body", redact(text).take(65000)).toString())
    }

    private fun version(ctx: Context) = try { ctx.packageManager.getPackageInfo(ctx.packageName, 0).versionName } catch (_: Exception) { "?" }

    private fun status(ctx: Context): String {
        val o = JSONObject()
        o.put("can", FytCan.state).put("canValues", FytCan.count())
        o.put("obd", Car.obdState).put("rpm", Car.rpm).put("coolant", Car.coolant)
            .put("fuelPct", Car.fuelPct).put("obdSpeed", Car.obdSpeed)
            .put("gpsSpeed", Car.gpsSpeed).put("gpsFix", System.currentTimeMillis() - Car.gpsFixAt < 10000)
        o.put("ui", try { JSONObject(uiState) } catch (_: Exception) { uiState })
        return "```json\n" + o.toString(1) + "\n```"
    }

    /** تنفيذ أمر (قراءة فقط عدا map) */
    private fun run(ctx: Context, cmd: String): String {
        val parts = cmd.split(Regex("\\s+"), limit = 3)
        return when (parts[0].lowercase()) {
            "help" -> """
                status        حالة اللانشر والقيم الحالية
                can [بادئة]    كل قيم CAN (مثلاً: can 8:  لوحدة الإطارات)
                watch [ثوانٍ] [بادئة]  تسجيل كل تغيّر في CAN لمدة (حتى 180 ثانية)
                get 7:300     قيمة كود واحد
                log           آخر السجلات
                diag          تقرير الجهاز
                logcat [نص]   سجل النظام الخاص باللانشر (الانهيارات)
                probe         فحص منصّة الشاشة (لشاشات غير FYT)
                tw methods | tw open 0101,0200-02ff | tw write 0x0101 0 0   شاشات Topway
                ui            حالة الواجهة (الإعدادات والرحلة والربط)
                map <اسم> <json>   ربط قيمة: map range {"k":"7:300","i":1,"n":1,"scale":1,"mile":true}
                unmap <اسم>    إلغاء ربط
                say <نص>       نطق نص على الشاشة (تجربة الصوت)
                voice          حالة محرك النطق
                econ           حساب الاستهلاك أثناء السير
                econ key 7:2033 5   تغيير مصدر متوسط السيارة (كود وبايت)
                econ reset     تصفير حساب الاستهلاك
            """.trimIndent()
            "say" -> { Speaker.init(ctx); Speaker.say(cmd.removePrefix(parts[0]).trim()); "تم النطق" }
            "voice" -> Speaker.status()
            "econ" -> {
                val a = cmd.split(Regex("\\s+"))
                when (a.getOrNull(1)) {
                    "reset" -> { Econ.reset(); "تم التصفير" }
                    "key" -> {
                        val k = a.getOrNull(2) ?: return "اكتب الكود"
                        if (!k.matches(Regex("\\d+:\\d+"))) return "كود غير صالح"
                        Econ.key = k; Econ.idx = a.getOrNull(3)?.toIntOrNull() ?: 4
                        DriveService.prefs(ctx).edit().putString("econ_key2", k).putInt("econ_idx2", Econ.idx).apply()
                        "تم — ${Econ.key} بايت ${Econ.idx}"
                    }
                    else -> JSONObject(Econ.json()).toString(1)
                }
            }
            "status" -> status(ctx).removePrefix("```json\n").removeSuffix("\n```")
            "can" -> canText(parts.getOrNull(1) ?: "")
            "get" -> FytCan.get(parts.getOrNull(1) ?: "") ?: "لا توجد قيمة"
            "watch" -> watch((parts.getOrNull(1)?.toIntOrNull() ?: 30).coerceIn(1, 180), parts.getOrNull(2) ?: "")
            "log" -> synchronized(recent) { recent.takeLast(150).joinToString("\n") }.ifEmpty { "لا يوجد" }
            "diag" -> JSONObject(DiagHelper.report(ctx)).toString(1)
            "probe" -> Probe.report(ctx)
            "logcat" -> try {
                val f = parts.getOrNull(1)
                val lines = Runtime.getRuntime().exec(arrayOf("logcat", "-d", "-v", "time", "-t", "2000")).inputStream.bufferedReader().readLines()
                val sel = if (f != null) lines.filter { it.contains(f, true) } else lines.filter { Regex("(?i)(fatal|crash|abort|signal|tombstone|TWUtil|AndroidRuntime|libc|DEBUG|carlauncher|jni)").containsMatchIn(it) }
                sel.takeLast(120).joinToString("\n").ifEmpty { "لا شيء (${lines.size} سطر)" }.take(12000)
            } catch (e: Exception) { "خطأ: ${e.message}" }
            "tw" -> {
                val a = cmd.split(Regex("\\s+"))
                when (a.getOrNull(1)) {
                    "methods" -> TwCan.methods()
                    "poll" -> try { val n = a.drop(2).map { if (it.startsWith("0x")) it.drop(2).toInt(16) else it.toInt() }; TwCan.poll(n[0], n.getOrElse(1) { 0 }, n.getOrElse(2) { 0 }) } catch (e: Exception) { "صيغة: tw poll 0x0101 0 0" }
                    "open" -> try { TwCan.openSafe(TwCan.parseIds(a.drop(2).joinToString(","))) } catch (e: Exception) { "صيغة: tw open 0101,0200-02ff (ست عشري)" }
                    "write" -> try { TwCan.write(a.drop(2).map { if (it.startsWith("0x")) it.drop(2).toInt(16) else it.toInt() }) } catch (e: Exception) { "صيغة: tw write 0x0101 0 0" }
                    else -> "TW: ${TwCan.state} | متاح=${TwCan.available()} | مفتوح=${TwCan.opened.size}"
                }
            }
            "obd" -> {
                val a = cmd.trim().split(Regex("\\s+"), limit = 3)
                val o = ObdClient.current
                when (a.getOrNull(1)) {
                    null -> "OBD: ${Car.obdState} | جير=${Car.obdGear} | إعداد الجير=${o?.gearCfg}"
                    "raw" -> o?.runRaw(30) { c -> (a.getOrNull(2) ?: "").split(';').filter { it.isNotBlank() }.take(20).joinToString("\n") { x -> "$x → " + c.send(x.trim(), 4000) } } ?: "لا يوجد اتصال OBD"
                    "scan" -> try {
                        val b = (a.getOrNull(2) ?: "").split(Regex("\\s+"))
                        val (f, t) = b.getOrElse(2) { "00-ff" }.split('-').map { it.toInt(16) }
                        o?.runRaw(400) { c -> c.scan(b[0].uppercase(), b[1], f, t) } ?: "لا يوجد اتصال OBD"
                    } catch (e: Exception) { "صيغة: obd scan 7E1 21 00-ff" }
                    "gear" -> {
                        val v = a.getOrNull(2) ?: ""
                        val p = DriveService.prefs(ctx)
                        if (v == "off") { p.edit().remove("obd_gear").apply(); o?.gearCfg = null; Car.obdGear = null; "أُلغيت قراءة الجير" }
                        else try {
                            val f = v.split(Regex("\\s+"), limit = 4)
                            require(f[0].matches(Regex("[0-9A-Fa-f]{3}")) && f[1].matches(Regex("[0-9A-Fa-f]{4,6}")))
                            val vals = JSONObject(f[3]); val clean = JSONObject()
                            vals.keys().forEach { k -> val x = vals.optString(k); if (k.matches(Regex("\\d{1,3}")) && x.matches(Regex("[A-Z0-9]{1,3}"))) clean.put(k, x) }
                            val cfg = "${f[0].uppercase()};${f[1].uppercase()};${f[2].toInt()};$clean"
                            p.edit().putString("obd_gear", cfg).apply(); o?.gearCfg = cfg; "تم: $cfg"
                        } catch (e: Exception) { "صيغة: obd gear 7E1 2101 3 {\"0\":\"P\"}" }
                    }
                    else -> "obd | obd raw ATSH7E1;2101 | obd scan 7E1 21 00-ff | obd gear hdr cmd idx {vals} | obd gear off"
                }
            }
            "ui" -> try { JSONObject(uiState).toString(1) } catch (_: Exception) { uiState }
            "apps" -> try {   // تطبيقات النظام ذات الصلة (لمعرفة اسم حزمة الإيكولايزر/الصوت)
                val f = parts.getOrNull(1)?.lowercase() ?: ""
                ctx.packageManager.getInstalledPackages(0).map { it.packageName }
                    .filter { f.isEmpty() && (it.contains("syu") || it.contains("fyt") || it.contains("eq") || it.contains("audio") || it.contains("sound")) || f.isNotEmpty() && it.lowercase().contains(f) }
                    .sorted().joinToString("\n").ifEmpty { "لا شيء" }
            } catch (e: Exception) { "خطأ: ${e.message}" }
            "map", "unmap" -> {
                val name = parts.getOrNull(1) ?: return "اكتب الاسم"
                if (!name.matches(Regex("[a-zA-Z0-9_]{1,20}"))) return "اسم غير صالح"
                val m = if (parts[0].lowercase() == "map") {
                    val j = JSONObject(parts.getOrNull(2) ?: return "اكتب json")
                    val clean = JSONObject().put("k", j.getString("k")).put("i", j.optInt("i", 0)).put("n", j.optInt("n", 1))
                        .put("scale", j.optDouble("scale", 1.0)).put("le", j.optBoolean("le", false)).put("mile", j.optBoolean("mile", false))
                    if (j.has("bit")) clean.put("bit", j.getInt("bit"))
                    if (j.optBoolean("inv", false)) clean.put("inv", true)
                    j.optJSONObject("vals")?.let { v ->
                        val o = JSONObject()
                        v.keys().forEach { key -> val x = v.optString(key); if (key.matches(Regex("-?\\d{1,4}")) && x.matches(Regex("[A-Z0-9]{1,3}"))) o.put(key, x) }
                        clean.put("vals", o)
                    }
                    if (!clean.getString("k").matches(Regex("\\d+:\\d+"))) return "كود غير صالح"
                    clean.toString()
                } else "null"
                js("window.remoteSetMap && window.remoteSetMap('$name', $m)")
            }
            else -> "أمر غير معروف — اكتب cmd help"
        }
    }

    private fun js(code: String): String {
        val r = jsRunner ?: return "واجهة اللانشر غير مفتوحة"
        val done = java.util.concurrent.CountDownLatch(1)
        val box = arrayOfNulls<String>(1)
        r(code) { box[0] = it; done.countDown() }
        done.await(5, java.util.concurrent.TimeUnit.SECONDS)
        val result = box[0]
        return result ?: "لا رد من الواجهة"
    }

    private fun canText(prefix: String): String {
        val d = JSONObject(FytCan.dump())
        val arr = d.getJSONArray("values")
        val now = System.currentTimeMillis()
        val sb = StringBuilder("CAN: ${d.optString("state")}\n")
        for (i in 0 until arr.length()) {
            val v = arr.getJSONObject(i)
            val k = v.getString("k")
            if (prefix.isNotEmpty() && !k.startsWith(prefix)) continue
            sb.append(k).append(" = ").append(v.getString("v"))
                .append("   (تغيّر ").append(v.getInt("n")).append(" مرة، قبل ").append((now - v.getLong("at")) / 1000).append(" ث)\n")
        }
        return sb.toString()
    }

    private fun watch(sec: Int, prefix: String): String {
        val start = System.currentTimeMillis()
        val prev = HashMap<String, String>()
        val sb = StringBuilder("مراقبة $sec ثانية\n")
        var lines = 0
        fun snap(): Map<String, String> {
            val arr = JSONObject(FytCan.dump()).getJSONArray("values")
            val m = HashMap<String, String>()
            for (i in 0 until arr.length()) { val v = arr.getJSONObject(i); m[v.getString("k")] = v.getString("v") }
            return m
        }
        prev.putAll(snap())
        while (System.currentTimeMillis() - start < sec * 1000L && lines < 1500) {
            Thread.sleep(500)
            val t = (System.currentTimeMillis() - start) / 100 / 10.0
            for ((k, v) in snap()) {
                if (prefix.isNotEmpty() && !k.startsWith(prefix)) continue
                if (prev[k] != v) {
                    if (k != "7:1019" || prefix.isNotEmpty()) { sb.append("+").append(t).append("s ").append(k).append(" = ").append(v).append('\n'); lines++ }
                    prev[k] = v
                }
            }
        }
        return sb.toString()
    }

    private fun http(method: String, url: String, body: String? = null): String {
        val c = URL(url).openConnection() as HttpURLConnection
        try {
            c.requestMethod = method
            c.connectTimeout = 15000; c.readTimeout = 20000
            c.setRequestProperty("Authorization", "Bearer $token")
            c.setRequestProperty("Accept", "application/vnd.github+json")
            c.setRequestProperty("User-Agent", "CarLauncher")
            if (body != null) {
                c.doOutput = true
                c.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                c.outputStream.use { it.write(body.toByteArray(Charsets.UTF_8)) }
            }
            val code = c.responseCode
            val stream = if (code in 200..299) c.inputStream else c.errorStream
            val text = stream?.bufferedReader(Charsets.UTF_8)?.use { it.readText() } ?: ""
            if (code !in 200..299) throw RuntimeException("HTTP $code ${text.take(150)}")
            return text
        } finally { c.disconnect() }
    }
}
