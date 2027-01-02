package com.carlauncher.app

import android.annotation.SuppressLint
import android.bluetooth.BluetoothManager
import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.Canvas
import android.provider.Settings
import android.util.Base64
import android.webkit.JavascriptInterface
import org.json.JSONArray
import org.json.JSONObject
import java.io.ByteArrayOutputStream

/** الأوامر التي تستدعيها واجهة اللانشر (JavaScript) من النظام: window.Android */
class JsBridge(private val act: MainActivity) {

    private val icons = HashMap<String, String>()

    @JavascriptInterface fun isNative(): Boolean = true

    @JavascriptInterface fun version(): String =
        act.packageManager.getPackageInfo(act.packageName, 0).versionName ?: ""

    /** تشغيل تطبيق باسم الحزمة */
    /** شاشة الإيكولايزر في الشاشة الصينية (FYT): نجرب الحزم المعروفة، ثم أي تطبيق نظام اسمه فيه eq، ثم لوحة المؤثرات الصوتية في أندرويد */
    @JavascriptInterface fun openEq(): String {
        val pm = act.packageManager
        val known = listOf("com.syu.eq", "com.syu.equalizer", "com.fyt.eq", "com.syu.sound", "com.syu.audio", "com.android.fyt.eq")
        val cand = known + try { pm.getInstalledPackages(0).map { it.packageName }.filter { (it.contains("syu") || it.contains("fyt")) && (it.contains("eq") || it.contains("sound") || it.contains("audio")) } } catch (_: Exception) { emptyList() }
        for (p in cand.distinct()) {
            val i = pm.getLaunchIntentForPackage(p) ?: continue
            try { act.startActivity(i.addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)); Car.log("الإيكولايزر: $p"); return p } catch (_: Exception) {}
        }
        try { act.startActivity(android.content.Intent("android.media.action.DISPLAY_AUDIO_EFFECT_CONTROL_PANEL").addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)); return "android" } catch (_: Exception) {}
        try { act.startActivity(android.content.Intent(android.provider.Settings.ACTION_SOUND_SETTINGS).addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)); return "settings" } catch (_: Exception) {}
        return ""
    }
    /** مستقبل AirPlay للآيفون (تطبيق مفتوح المصدر io.github.jqssun.airplay): يفتحه، وإن لم يكن مثبتاً يفتح صفحته في المتجر */
    @JavascriptInterface fun openAirplay(): String {
        val pkg = "io.github.jqssun.airplay"
        act.packageManager.getLaunchIntentForPackage(pkg)?.let {
            return try { act.startActivity(it.addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)); "ok" } catch (_: Exception) { "err" }
        }
        for (u in listOf("market://details?id=$pkg", "https://play.google.com/store/apps/details?id=$pkg", "https://f-droid.org/packages/$pkg")) {
            try { act.startActivity(android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(u)).addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)); return "store" } catch (_: Exception) {}
        }
        return "none"
    }
    @JavascriptInterface fun tvPlay(list: String, i: Int) = act.runOnUiThread { try { act.startActivity(android.content.Intent(act, TvActivity::class.java).putExtra("list", list).putExtra("i", i)) } catch (e: Exception) { Car.log("التلفزيون: ${e.message}") } }
    @JavascriptInterface fun speedNow(): Double = try { if (Car.obdSpeedFresh()) Car.obdSpeed!!.toDouble() else Car.gpsSpeed } catch (_: Exception) { 0.0 }
    @JavascriptInterface fun openMirror() = act.runOnUiThread { try { act.startActivity(android.content.Intent(act, MirrorActivity::class.java)) } catch (_: Exception) {} }
    @JavascriptInterface fun launch(pkg: String): Boolean {
        DriveService.cancelFront()   // المستخدم اختار تطبيقاً بنفسه: لا نسحبه للانشر
        if (pkg.startsWith("http") || pkg.startsWith("intent:") || pkg.startsWith("geo:")) {
            act.runOnUiThread { act.openExternal(pkg) }; return true
        }
        val i = act.packageManager.getLaunchIntentForPackage(pkg) ?: return false
        i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        act.runOnUiThread { try { act.startActivity(i) } catch (_: Exception) {} }
        return true
    }

    // ---------- القرآن ----------
    /** فتح مساعد جوجل: يجرّب أكثر من طريقة لأن الشاشات القديمة تختلف. يعيد اسم الطريقة التي نجحت أو "" */
    @JavascriptInterface fun googleAssistant(): String {
        val g = "com.google.android.googlequicksearchbox"
        val tries = listOf(
            "assist" to Intent(Intent.ACTION_VOICE_COMMAND).setPackage(g),
            "assistant" to Intent("android.intent.action.ASSIST").setPackage(g),
            "voice" to Intent(Intent.ACTION_VOICE_COMMAND),
            "search" to Intent("android.speech.action.WEB_SEARCH").setPackage(g),
            "app" to (act.packageManager.getLaunchIntentForPackage(g) ?: Intent())
        )
        for ((name, i) in tries) {
            try {
                if (i.component == null && i.action == null) continue
                i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                if (i.resolveActivity(act.packageManager) == null) continue
                act.startActivity(i); RemoteDiag.addLog("🎤 مساعد جوجل ($name)"); return name
            } catch (_: Exception) {}
        }
        RemoteDiag.addLog("🎤 مساعد جوجل غير متاح"); return ""
    }
    /** نسخة دائمة من بيانات الواجهة المهمة (الرحلة، العدّاد، الإعدادات…) في SharedPreferences.
     *  تخزين WebView قد يضيع آخر التعديلات عند فصل كهرباء الشاشة مع إطفاء السيارة؛ commit() يكتب على القرص فوراً. */
    private val kv by lazy { act.getSharedPreferences("webkv", Context.MODE_PRIVATE) }
    private val kvCache = HashMap<String, String>()
    @JavascriptInterface fun kvSet(key: String, value: String) {
        synchronized(kvCache) { if (kvCache[key] == value) return; kvCache[key] = value }
        kv.edit().putString(key, value).commit()
    }
    @JavascriptInterface fun kvRemove(key: String) { synchronized(kvCache) { kvCache.remove(key) }; kv.edit().remove(key).commit() }
    @JavascriptInterface fun kvAll(): String {
        val o = JSONObject()
        for ((k, v) in kv.all) if (v is String) { o.put(k, v); synchronized(kvCache) { kvCache[k] = v } }
        return o.toString()
    }
    @JavascriptInterface fun voiceListen(lang: String) = Voice.start(act, lang)
    @JavascriptInterface fun voiceStop() = Voice.stop()
    @JavascriptInterface fun voiceStatus(): String = Voice.status()
    @JavascriptInterface fun mediaKey(what: String) = Voice.mediaKey(act, what)
    @JavascriptInterface fun nowPlaying(withArt: Boolean): String = try { NowPlaying.status(act, withArt) } catch (e: Exception) { "{}" }
    @JavascriptInterface fun mediaCmd(what: String) = NowPlaying.cmd(act, what)
    @JavascriptInterface fun mediaCmdFor(what: String, target: String) = NowPlaying.cmd(act, what, target)
    @JavascriptInterface fun songList(): String = try { NowPlaying.songs(act) } catch (e: Exception) { "{\"list\":[]}" }
    @JavascriptInterface fun albumArt(albumId: String, key: String): String = try { NowPlaying.albumArt(act, albumId.toLongOrNull() ?: 0L, key, "") } catch (e: Exception) { "" }
    @JavascriptInterface fun mediaArt(albumId: String, key: String, path: String): String = try { NowPlaying.albumArt(act, albumId.toLongOrNull() ?: 0L, key, path) } catch (e: Exception) { "" }
    @JavascriptInterface fun playSong(id: String, path: String) = NowPlaying.playSong(act, id, path)
    @JavascriptInterface fun playSongIn(id: String, path: String, target: String) = NowPlaying.playSong(act, id, path, target)
    @JavascriptInterface fun updCheck() = Updater.check(act)
    @JavascriptInterface fun updInstall() { if (Updater.state == "ready" || Updater.state == "needperm") Updater.openInstaller(act) else Updater.install(act) }
    @JavascriptInterface fun updStatus(): String = Updater.status(act)
    @JavascriptInterface fun vizStart(n: Int): String { var r = ""; val l = Object(); act.runOnUiThread { r = Viz.start(act, n); synchronized(l) { l.notifyAll() } }; synchronized(l) { try { l.wait(1500) } catch (_: Exception) {} }; return r }
    @JavascriptInterface fun vizStop() { act.runOnUiThread { Viz.stop() } }
    @JavascriptInterface fun vizLevels(): String = Viz.levels()
    @JavascriptInterface fun openMediaAccess() { act.runOnUiThread { NowPlaying.askPerm(act) } }
    @JavascriptInterface fun volume(dir: Int) = Voice.volume(act, dir)
    @JavascriptInterface fun quranPlay(urls: String, titles: String, start: Int) = QuranPlayer.play(act, urls, titles, start)
    @JavascriptInterface fun quranCmd(c: String) { when (c) { "pause" -> QuranPlayer.pause(); "resume" -> QuranPlayer.resume(); "next" -> QuranPlayer.next(); "prev" -> QuranPlayer.prev(); "stop" -> QuranPlayer.stop() } }
    @JavascriptInterface fun quranSeek(ms: Int) = QuranPlayer.seek(ms)
    @JavascriptInterface fun quranStatus(): String = QuranPlayer.status()
    @JavascriptInterface fun lpPlay(queue: String, start: Int) = try { LocalPlayer.play(act, queue, start) } catch (e: Exception) { Car.log("المشغل: ${e.message}") }
    @JavascriptInterface fun lpCmd(c: String) = LocalPlayer.cmd(act, c)
    @JavascriptInterface fun lpSeek(ms: Int) = LocalPlayer.seek(ms)
    @JavascriptInterface fun btToFront() = act.runOnUiThread {
        // تطبيق بلوتوث الشاشة يصبح مصدر الصوت، ثم نرجع للانشر بعد ثانيتين
        try { act.packageManager.getLaunchIntentForPackage("com.syu.bt")?.let { act.startActivity(it.addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)) } } catch (_: Exception) {}
        android.os.Handler(android.os.Looper.getMainLooper()).postDelayed({
            try { act.startActivity(android.content.Intent(act, MainActivity::class.java).addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK or android.content.Intent.FLAG_ACTIVITY_REORDER_TO_FRONT)) } catch (_: Exception) {}
        }, 2200)
    }
    @JavascriptInterface fun btMusic(): String = try { NowPlaying.btStatus() } catch (e: Exception) { "{}" }
    @JavascriptInterface fun lpStatus(withArt: Boolean): String = try { LocalPlayer.status(act, withArt) } catch (e: Exception) { "{}" }

    // ---------- أكواد الأعطال (OBD) ----------
    @JavascriptInterface fun obdState(): String = Car.obdState
    @Volatile private var dtcOut = ""
    /** يبدأ القراءة في الخلفية (لا يجمّد الواجهة)؛ النتيجة عبر dtcResult() */
    @JavascriptInterface fun obdDtcStart(clear: Boolean) {
        dtcOut = "..."
        Thread {
            dtcOut = ObdClient.current?.runRaw(30) { if (clear) it.clearDtc() else it.readDtc() } ?: "OBD غير متصل"
        }.start()
    }
    @JavascriptInterface fun dtcResult(): String = dtcOut

    /** كل التطبيقات المثبتة القابلة للتشغيل */
    @JavascriptInterface fun listApps(): String {
        val pm = act.packageManager
        val q = Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_LAUNCHER)
        val arr = JSONArray()
        pm.queryIntentActivities(q, 0)
            .filter { it.activityInfo.packageName != act.packageName }
            .map { it.loadLabel(pm).toString() to it.activityInfo.packageName }
            .distinctBy { it.second }
            .sortedBy { it.first.lowercase() }
            .forEach { arr.put(JSONObject().put("name", it.first).put("pkg", it.second)) }
        return arr.toString()
    }

    /** أيقونة التطبيق الحقيقية كصورة data:URL */
    @JavascriptInterface fun appIcon(pkg: String): String {
        icons[pkg]?.let { return it }
        return try {
            val d = act.packageManager.getApplicationIcon(pkg)
            val size = 112
            val bmp = Bitmap.createBitmap(size, size, Bitmap.Config.ARGB_8888)
            val c = Canvas(bmp)
            d.setBounds(0, 0, size, size)
            d.draw(c)
            val out = ByteArrayOutputStream()
            bmp.compress(Bitmap.CompressFormat.PNG, 100, out)
            val url = "data:image/png;base64," + Base64.encodeToString(out.toByteArray(), Base64.NO_WRAP)
            icons[pkg] = url
            url
        } catch (_: Exception) { "" }
    }

    /** أجهزة البلوتوث المقترنة (يجب اقتران قطعة OBD أولاً من إعدادات البلوتوث، الرمز 1234) */
    @SuppressLint("MissingPermission")
    @JavascriptInterface fun pairedDevices(): String {
        val arr = JSONArray()
        try {
            val bm = act.getSystemService(Context.BLUETOOTH_SERVICE) as BluetoothManager
            bm.adapter?.bondedDevices?.forEach {
                arr.put(JSONObject().put("name", it.name ?: it.address).put("address", it.address))
            }
        } catch (e: Exception) {
            Car.log("لا يمكن قراءة أجهزة البلوتوث: ${e.message}")
        }
        return arr.toString()
    }

    @JavascriptInterface fun btStatus(): String = BtHelper.status(act)
    @JavascriptInterface fun btEnable() = BtHelper.enable(act)
    @JavascriptInterface fun btScan() = BtHelper.scan(act)
    @JavascriptInterface fun btDevices(): String = BtHelper.devices(act)
    @JavascriptInterface fun btPair(address: String) = BtHelper.pair(act, address)

    @JavascriptInterface fun canStart() = FytCan.start(act)
    @JavascriptInterface fun canDump(): String = FytCan.dump()
    @JavascriptInterface fun canGet(key: String): String {
        val p = key.split(":")
        return if (p.size == 2) FytCan.get(p[0].toIntOrNull() ?: -1, p[1].toIntOrNull() ?: -1) ?: "" else ""
    }

    @JavascriptInterface fun diagReport(): String = DiagHelper.report(act)
    @JavascriptInterface fun diagExport(): String {
        if (android.os.Build.VERSION.SDK_INT < 29 &&
            act.checkSelfPermission(android.Manifest.permission.WRITE_EXTERNAL_STORAGE) != android.content.pm.PackageManager.PERMISSION_GRANTED) {
            act.runOnUiThread { act.requestPermissions(arrayOf(android.Manifest.permission.WRITE_EXTERNAL_STORAGE), 8) }
            return "وافق على صلاحية التخزين ثم اضغط الزر مرة أخرى"
        }
        return try { DiagHelper.export(act) } catch (e: Exception) { "خطأ: ${e.message}" }
    }

    /** التشخيص عن بعد عبر GitHub */
    @JavascriptInterface fun rdSet(token: String, on: Boolean) {
        val e = DriveService.prefs(act).edit().putBoolean("rd_on", on)
        if (token.isNotBlank()) e.putString("rd_token", token.trim())
        e.apply()
        if (on) RemoteDiag.start(act) else RemoteDiag.stop()
    }
    @JavascriptInterface fun rdStatus(): String {
        val p = DriveService.prefs(act)
        return JSONObject().put("on", p.getBoolean("rd_on", false))
            .put("hasToken", !p.getString("rd_token", "").isNullOrEmpty())
            .put("state", RemoteDiag.state).put("info", RemoteDiag.info).toString()
    }
    @JavascriptInterface fun reportUi(json: String) { RemoteDiag.uiState = json.take(20000) }
    @JavascriptInterface fun listImages(): String = ImagePicker.list(act)
    @JavascriptInterface fun loadImage(path: String, max: Int): String = try { ImagePicker.load(path, max.coerceIn(64, 1920)) } catch (_: Throwable) { "" }
    @JavascriptInterface fun autostart(): Boolean = DriveService.prefs(act).getBoolean("autostart", true)
    @JavascriptInterface fun setAutostart(on: Boolean) { DriveService.prefs(act).edit().putBoolean("autostart", on).apply() }
    @JavascriptInterface fun isDefaultHome(): Boolean {
        val i = Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_HOME)
        return act.packageManager.resolveActivity(i, android.content.pm.PackageManager.MATCH_DEFAULT_ONLY)?.activityInfo?.packageName == act.packageName
    }
    @JavascriptInterface fun econ(): String = Econ.json()
    @JavascriptInterface fun econReset() = Econ.reset()
    @JavascriptInterface fun keyEvents(since: Int): String = KeyBus.since(since)
    @JavascriptInterface fun keySeq(): Int = KeyBus.last()
    @JavascriptInterface fun setEconKey(key: String, idx: Int) {
        Econ.key = key; Econ.idx = idx; Econ.carMpg = null
        DriveService.prefs(act).edit().putString("econ_key2", key).putInt("econ_idx2", idx).apply()
    }
    @JavascriptInterface fun btPhone(): String = BtHelper.phone(act)
    @JavascriptInterface fun openPhoneApp() { act.runOnUiThread { try { BtHelper.openPhoneApp(act) } catch (_: Exception) {} } }
    @JavascriptInterface fun wifiStatus(): String = WifiCtl.status(act)
    @JavascriptInterface fun wifiEnable(on: Boolean): Boolean = WifiCtl.setEnabled(act, on)
    @JavascriptInterface fun wifiScan(): Boolean = WifiCtl.scan(act)
    @JavascriptInterface fun wifiResults(): String = WifiCtl.results(act)
    @JavascriptInterface fun wifiConnect(ssid: String, pass: String, wep: Boolean): Boolean = WifiCtl.connect(act, ssid, pass, wep)
    @JavascriptInterface fun wifiForget(ssid: String): Boolean = WifiCtl.forget(act, ssid)
    @JavascriptInterface fun wifiAuto(): Boolean = WifiCtl.auto(act)
    @JavascriptInterface fun setWifiAuto(on: Boolean) = WifiCtl.setAuto(act, on)
    @JavascriptInterface fun openWifiSettings() = open(Settings.ACTION_WIFI_SETTINGS)
    @JavascriptInterface fun exitApp() { act.runOnUiThread { act.exitApp() } }

    /** التنبيهات الصوتية */
    @JavascriptInterface fun playClip(name: String): Boolean = Speaker.play(act, name)
    @JavascriptInterface fun speak(text: String) { Speaker.init(act); Speaker.say(text) }
    @JavascriptInterface fun ttsStatus(): String { Speaker.init(act); return Speaker.status() }
    @JavascriptInterface fun openTtsSettings() = open("com.android.settings.TTS_SETTINGS")

    @JavascriptInterface fun savedObd(): String = DriveService.prefs(act).getString("obd", "") ?: ""
    @JavascriptInterface fun obdConnect(address: String) { DriveService.obdConnect(act, address) }
    @JavascriptInterface fun obdDisconnect() { DriveService.obdDisconnect(act) }

    @JavascriptInterface fun setFullscreen(on: Boolean) { act.runOnUiThread { act.setFullscreen(on) } }
    @JavascriptInterface fun isFullscreen(): Boolean = DriveService.prefs(act).getBoolean("full", false)

    /** مهلة سكون الشاشة من إعدادات أندرويد بالمللي ثانية (-1 = غير معروفة، 0 = أبداً) */
    @JavascriptInterface fun screenTimeout(): Long = try {
        val v = Settings.System.getLong(act.contentResolver, Settings.System.SCREEN_OFF_TIMEOUT)
        if (v <= 0 || v >= Int.MAX_VALUE.toLong() || v > 24L * 3600_000) 0L else v
    } catch (_: Exception) { -1L }
    @JavascriptInterface fun openDisplaySettings() = open(Settings.ACTION_DISPLAY_SETTINGS)
    @JavascriptInterface fun openBluetoothSettings() = open(Settings.ACTION_BLUETOOTH_SETTINGS)
    @JavascriptInterface fun openHomeSettings() = open(Settings.ACTION_HOME_SETTINGS)

    private fun open(action: String) {
        DriveService.cancelFront()
        act.runOnUiThread {
            try { act.startActivity(Intent(action).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) }
            catch (_: Exception) { try { act.startActivity(Intent(Settings.ACTION_SETTINGS).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) } catch (_: Exception) {} }
        }
    }
}
