package com.carlauncher.app

import android.Manifest
import android.annotation.SuppressLint
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.bluetooth.BluetoothManager
import android.content.Context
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
        val nm = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= 26) {
            nm.createNotificationChannel(NotificationChannel(CHANNEL, "لانشر السيارة", NotificationManager.IMPORTANCE_MIN))
        }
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

        startGps()
        FytCan.start(this)   // بيانات صندوق CAN في شاشات FYT
        RemoteDiag.start(this)   // التشخيص عن بعد (إن كان مفعّلاً)
        Speaker.init(this)       // النطق العربي للتنبيهات
        prefs(this).let { p -> Econ.key = p.getString("econ_key", "7:2033") ?: "7:2033"; Econ.idx = p.getInt("econ_idx", 5) }
        Econ.start(this)         // حساب الاستهلاك أثناء السير في الخلفية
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
        try { (getSystemService(Context.LOCATION_SERVICE) as LocationManager).removeUpdates(this) } catch (_: Exception) {}
        gpsOn = false
        super.onDestroy()
    }
}
