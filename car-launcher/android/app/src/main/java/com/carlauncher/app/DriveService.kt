package com.carlauncher.app

import android.Manifest
import android.annotation.SuppressLint
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.bluetooth.BluetoothManager
import android.content.BroadcastReceiver
import android.content.Context
import android.content.IntentFilter
import android.content.Intent
import android.content.pm.PackageManager
import android.content.pm.ServiceInfo
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.os.Build
import android.os.Bundle
import android.os.IBinder
import android.os.Looper
import androidx.core.app.ServiceCompat

/**
 * خدمة تعمل في الخلفية: تقرأ GPS وقطعة OBD وتجمع المسافة حتى لو كان تطبيق آخر مفتوحاً.
 */
class DriveService : Service(), LocationListener {

    companion object {
        private const val CHANNEL = "drive"
        private var obd: ObdClient? = null

        // ===== إبقاء اللانشر في المقدمة بعد تشغيل السيارة =====
        @Volatile var uiResumed = false          // تضبطه MainActivity
        @Volatile var uiResumedAt = 0L
        @Volatile var frontUntil = 0L            // نهاية فترة «فوق الكل» بعد التشغيل
        @Volatile private var lastFront = 0L
        /** يفتح اللانشر ويحرسه لمدة windowMs: إن غطّاه تطبيق آخر (مثل صفحة جوجل) يُعاد للمقدمة */
        fun bringFront(c: Context, why: String, windowMs: Long = 35000) {
            if (!prefs(c).getBoolean("autostart", true) || reversing()) return
            frontUntil = System.currentTimeMillis() + windowMs
            Car.log("فتح اللانشر تلقائياً: $why")
            launchUi(c)
        }
        fun cancelFront() { frontUntil = 0 }
        internal fun launchUi(c: Context) {
            lastFront = System.currentTimeMillis()
            try {
                c.startActivity(Intent(c, MainActivity::class.java)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_REORDER_TO_FRONT or Intent.FLAG_ACTIVITY_RESET_TASK_IF_NEEDED))
            } catch (_: Exception) {}
        }
        /** الجير على R أو كاميرا الرجوع تعمل: لا نغطيها أبداً */
        private fun reversing(): Boolean {
            fun on(k: String) = (FytCan.get(k) ?: "").trim().split(Regex("[^0-9-]+")).firstOrNull() == "1"
            return on("7:41") || on("0:12")
        }
        internal fun guardTick(c: Context) {
            val now = System.currentTimeMillis()
            if (now > frontUntil) return
            if (reversing()) { frontUntil = 0; Car.log("الرجوع: إيقاف فتح اللانشر"); return }
            // ثبت في المقدمة 6 ثوانٍ متواصلة: انتهت المهمة
            if (uiResumed && now - uiResumedAt > 6000) { frontUntil = 0; return }
            if (!uiResumed && now - lastFront > 1800) launchUi(c)
        }

        fun start(ctx: Context) {
            val i = Intent(ctx, DriveService::class.java)
            try {
                if (Build.VERSION.SDK_INT >= 26) ctx.startForegroundService(i) else ctx.startService(i)
            } catch (_: Exception) {}
        }

        fun prefs(ctx: Context) = ctx.getSharedPreferences("car", Context.MODE_PRIVATE)

        fun obdConnect(ctx: Context, address: String) {
            prefs(ctx).edit().putString("obd", address).apply()
            val bm = ctx.getSystemService(Context.BLUETOOTH_SERVICE) as BluetoothManager
            val ad = bm.adapter ?: run { Car.log("الجهاز لا يدعم البلوتوث"); return }
            if (!ad.isEnabled) { Car.log("البلوتوث مطفأ — شغّله من الإعدادات"); return }
            BtHelper.register(ctx)
            if (obd == null) obd = ObdClient(ad)
            obd!!.gearCfg = prefs(ctx).getString("obd_gear", null)
            obd!!.start(address)
        }

        /** إيقاف كل شيء (زر الخروج) دون حذف القطعة المحفوظة */
        fun stopAll(ctx: Context) {
            try { obd?.stop() } catch (_: Exception) {}
            RemoteDiag.stop()
            Econ.stop()
            ctx.stopService(Intent(ctx, DriveService::class.java))
        }

        fun obdDisconnect(ctx: Context) {
            prefs(ctx).edit().remove("obd").apply()
            obd?.stop()
        }
    }

    private var last: Location? = null
    private var gpsOn = false

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onCreate() {
        super.onCreate()
        // حفظ سبب أي انهيار ليُرسل مع رسالة الاتصال التالية
        val prev = Thread.getDefaultUncaughtExceptionHandler()
        val app = applicationContext
        Thread.setDefaultUncaughtExceptionHandler { t, e ->
            try { prefs(app).edit().putString("last_crash", "[${t.name}] " + android.util.Log.getStackTraceString(e).take(3000)).commit() } catch (_: Throwable) {}
            prev?.uncaughtException(t, e)
        }
        val nm = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= 26) {
            nm.createNotificationChannel(NotificationChannel(CHANNEL, "لانشر السيارة", NotificationManager.IMPORTANCE_MIN))
        }
        registerWake()
    }

    // ===== فتح اللانشر تلقائياً عند تشغيل السيارة =====
    // شاشات FYT لا تُعيد التشغيل عند إطفاء السيارة بل تنام، فلا يصل BOOT_COMPLETED.
    // لذلك نلتقط إشارات الاستيقاظ (تشغيل الشاشة + إشارات ACC الخاصة بالشاشات الصينية).
    private var screenOffAt = 0L
    private var lastLaunch = 0L
    private val wakeRx = object : BroadcastReceiver() {
        override fun onReceive(c: Context, i: Intent) {
            val a = i.action ?: return
            Car.log("حدث النظام: $a")
            WifiCtl.ensure(c, a)
            if (a == Intent.ACTION_SCREEN_OFF || a.contains("ACCOFF", true) || a.contains("acc_off", true) || a.contains("SLEEP", true)) {
                screenOffAt = System.currentTimeMillis(); return
            }
            val now = System.currentTimeMillis()
            val wasAsleep = screenOffAt > 0 && now - screenOffAt > 15000
            val accOn = a.contains("ACCON", true) || a.contains("acc_on", true) || a.contains("POWERON", true) || a.contains("WAKE", true)
            if (!(accOn || wasAsleep) || now - lastLaunch < 20000) return
            if (!prefs(c).getBoolean("autostart", true)) return
            lastLaunch = now; screenOffAt = 0
            bringFront(c, a)
        }
    }
    // حارس: يكتشف استيقاظ الشاشة من النوم (قفزة في الساعة) حتى لو لم يصل أي إشعار من النظام،
    // ويعيد اللانشر للمقدمة خلال فترة التشغيل
    @Volatile private var guardOn = false
    private var wifiTick = 15
    private fun startGuard() {
        if (guardOn) return
        guardOn = true
        bringFront(this, "بدء التشغيل")
        Thread({
            var last = System.currentTimeMillis()
            while (guardOn) {
                try { Thread.sleep(1000) } catch (_: InterruptedException) { break }
                val now = System.currentTimeMillis()
                if (now - last > 45000 && now - lastLaunch > 20000) { lastLaunch = now; bringFront(this, "استيقاظ من النوم") }
                last = now
                try { guardTick(this) } catch (_: Exception) {}
                if (++wifiTick >= 20) { wifiTick = 0; WifiCtl.ensure(this, "فحص دوري") }
            }
        }, "front-guard").apply { isDaemon = true }.start()
    }

    private fun registerWake() {
        val f = IntentFilter().apply {
            addAction(Intent.ACTION_SCREEN_ON); addAction(Intent.ACTION_SCREEN_OFF); addAction(Intent.ACTION_USER_PRESENT)
            listOf("com.fyt.boot.ACCON", "com.fyt.boot.ACCOFF", "com.syu.acc.on", "com.syu.acc.off",
                "com.microntek.bootcheck", "com.ts.main.ACC_ON", "com.ts.main.ACC_OFF",
                "autochips.intent.action.QB_POWERON", "autochips.intent.action.QB_POWEROFF",
                "android.intent.action.QUICKBOOT_POWERON", "com.android.action.ACC_ON", "com.android.action.ACC_OFF").forEach { addAction(it) }
        }
        try { registerReceiver(wakeRx, f) } catch (_: Exception) {}
    }

    @Suppress("DEPRECATION")
    private fun builder(): Notification.Builder =
        if (Build.VERSION.SDK_INT >= 26) Notification.Builder(this, CHANNEL) else Notification.Builder(this)

    private fun has(p: String) = checkSelfPermission(p) == PackageManager.PERMISSION_GRANTED

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val open = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
        val n = builder().setContentTitle("لانشر السيارة يعمل")
            .setContentText("قراءة السرعة والوقود")
            .setSmallIcon(android.R.drawable.ic_menu_compass)
            .setContentIntent(open)
            .setOngoing(true)
            .build()

        var type = 0
        if (Build.VERSION.SDK_INT >= 29) {
            if (has(Manifest.permission.ACCESS_FINE_LOCATION)) type = type or ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION
            if (Build.VERSION.SDK_INT < 31 || has(Manifest.permission.BLUETOOTH_CONNECT))
                type = type or ServiceInfo.FOREGROUND_SERVICE_TYPE_CONNECTED_DEVICE
        }
        try {
            ServiceCompat.startForeground(this, 1, n, type)
        } catch (e: Exception) {
            // بعض الشاشات القديمة: نكمل بدون إشعار دائم
        }

        WifiCtl.ensure(this, "بدء التشغيل")   // تشغيل الواي فاي تلقائياً
        startGps()
        FytCan.start(this)   // بيانات صندوق CAN في شاشات FYT
        RemoteDiag.start(this)   // التشخيص عن بعد (إن كان مفعّلاً)
        Speaker.init(this)       // النطق العربي للتنبيهات
        prefs(this).let { p -> Econ.key = p.getString("econ_key2", "7:2035") ?: "7:2035"; Econ.idx = p.getInt("econ_idx2", 4) }
        Econ.start(this)         // حساب الاستهلاك أثناء السير في الخلفية
        startGuard()
        // إعادة الاتصال تلقائياً بآخر قطعة OBD
        prefs(this).getString("obd", null)?.let { addr ->
            if (Build.VERSION.SDK_INT < 31 || has(Manifest.permission.BLUETOOTH_CONNECT)) obdConnect(this, addr)
        }
        return START_STICKY
    }

    @SuppressLint("MissingPermission")
    private fun startGps() {
        if (gpsOn || !has(Manifest.permission.ACCESS_FINE_LOCATION)) return
        val lm = getSystemService(Context.LOCATION_SERVICE) as LocationManager
        try {
            lm.requestLocationUpdates(LocationManager.GPS_PROVIDER, 1000L, 0f, this, Looper.getMainLooper())
            gpsOn = true
        } catch (e: Exception) {
            Car.log("GPS غير متاح: ${e.message}")
        }
    }

    override fun onLocationChanged(loc: Location) {
        val prev = last
        var speed = if (loc.hasSpeed()) loc.speed * 3.6 else -1.0
        var km = 0.0
        var dt = 0.0
        val accurate = !loc.hasAccuracy() || loc.accuracy < 35f
        if (prev != null) {
            dt = (loc.time - prev.time) / 1000.0
            val d = prev.distanceTo(loc) / 1000.0
            if (accurate && dt > 0 && d / (dt / 3600.0) < 260) {
                km = d
                if (speed < 0) speed = d / (dt / 3600.0)
            }
        }
        if (accurate || prev == null) last = loc
        if (speed < 0) speed = 0.0

        Car.gpsSpeed = speed
        Car.gpsFixAt = System.currentTimeMillis()
        Car.lat = loc.latitude; Car.lon = loc.longitude; Car.acc = if (loc.hasAccuracy()) loc.accuracy else null
        if (loc.hasBearing() && speed > 4) Car.heading = loc.bearing.toDouble()
        if (loc.hasAltitude()) Car.altitude = loc.altitude
        // إذا كانت قطعة OBD تعمل فهي مصدر المسافة (أدق من GPS)
        if (!Car.obdSpeedFresh()) Car.addMotion(km, if (speed > 3) dt else 0.0)
        Car.notifyChanged()
    }

    @Deprecated("Deprecated in Java")
    override fun onStatusChanged(provider: String?, status: Int, extras: Bundle?) {}
    override fun onProviderEnabled(provider: String) {}
    override fun onProviderDisabled(provider: String) { Car.log("GPS مطفأ") }

    override fun onDestroy() {
        try { unregisterReceiver(wakeRx) } catch (_: Exception) {}
        guardOn = false
        try { (getSystemService(Context.LOCATION_SERVICE) as LocationManager).removeUpdates(this) } catch (_: Exception) {}
        gpsOn = false
        super.onDestroy()
    }
}
