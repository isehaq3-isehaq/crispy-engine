package com.carlauncher.mirror

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.hardware.display.DisplayManager
import android.hardware.display.VirtualDisplay
import android.media.AudioAttributes
import android.media.AudioFormat
import android.media.AudioPlaybackCaptureConfiguration
import android.media.AudioRecord
import android.media.MediaCodec
import android.media.MediaCodecInfo
import android.media.MediaFormat
import android.media.projection.MediaProjection
import android.media.projection.MediaProjectionManager
import android.os.Build
import android.os.Handler
import android.os.HandlerThread
import android.os.IBinder
import android.os.PowerManager
import android.util.DisplayMetrics
import android.view.Surface
import java.io.BufferedInputStream
import java.io.BufferedOutputStream
import java.io.DataInputStream
import java.io.DataOutputStream
import java.net.DatagramPacket
import java.net.DatagramSocket
import java.net.InetAddress
import java.net.NetworkInterface
import java.net.ServerSocket
import java.net.Socket

/**
 * يعكس شاشة الهاتف وصوته إلى لانشر السيارة:
 * - الصورة: VirtualDisplay → مشفّر H.264 → TCP 7800
 * - الصوت: AudioPlaybackCapture (PCM 48kHz ستيريو)
 * - اللمس: يستقبل إحداثيات من السيارة وينفّذها عبر TouchService
 * - الاكتشاف: بث UDP على 7801 كل ثانية
 */
class MirrorService : Service() {
    companion object {
        const val PORT = 7800; const val DISC_PORT = 7801
        @Volatile var status = "متوقف"; @Volatile var running = false
        const val T_CONFIG = 1; const val T_FRAME = 2; const val T_AUDIO = 3; const val T_INFO = 4
        const val T_TOUCH = 10; const val T_KEY = 11; const val T_HELLO = 20; const val T_PING = 21
    }

    private var projection: MediaProjection? = null
    private var vd: VirtualDisplay? = null
    private var server: ServerSocket? = null
    @Volatile private var client: Socket? = null
    @Volatile private var out: DataOutputStream? = null
    private var encoder: MediaCodec? = null
    private var inputSurface: Surface? = null
    private var audio: AudioRecord? = null
    private var wake: PowerManager.WakeLock? = null
    private val bg = HandlerThread("mirror").apply { start() }
    private val h = Handler(bg.looper)
    @Volatile private var encW = 0; @Volatile private var encH = 0; @Volatile private var rot = -1

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        if (intent?.action == "stop") { stopSelf(); return START_NOT_STICKY }
        startFg()
        val code = intent?.getIntExtra("code", 0) ?: 0
        val data: Intent? = if (Build.VERSION.SDK_INT >= 33) intent?.getParcelableExtra("data", Intent::class.java) else @Suppress("DEPRECATION") intent?.getParcelableExtra("data")
        if (data == null || projection != null) return START_NOT_STICKY
        val mpm = getSystemService(MediaProjectionManager::class.java)
        projection = mpm.getMediaProjection(code, data)
        projection?.registerCallback(object : MediaProjection.Callback() { override fun onStop() { stopSelf() } }, h)
        running = true; status = "ينتظر اتصال السيارة…"
        Thread { serve() }.start()
        Thread { discover() }.start()
        return START_NOT_STICKY
    }

    private fun startFg() {
        val nm = getSystemService(NotificationManager::class.java)
        nm.createNotificationChannel(NotificationChannel("m", "العاكس", NotificationManager.IMPORTANCE_LOW))
        val stop = PendingIntent.getService(this, 1, Intent(this, MirrorService::class.java).setAction("stop"), PendingIntent.FLAG_IMMUTABLE)
        val open = PendingIntent.getActivity(this, 2, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE)
        val n = Notification.Builder(this, "m").setSmallIcon(android.R.drawable.ic_menu_share)
            .setContentTitle("عاكس السيارة يعمل").setContentText("الشاشة والصوت تُرسل لشاشة السيارة")
            .setContentIntent(open).addAction(Notification.Action.Builder(null, "إيقاف", stop).build()).setOngoing(true).build()
        val type = ServiceInfo.FOREGROUND_SERVICE_TYPE_MEDIA_PROJECTION or
            (if (checkSelfPermission(android.Manifest.permission.RECORD_AUDIO) == android.content.pm.PackageManager.PERMISSION_GRANTED) ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE else 0)
        startForeground(7, n, type)
    }

    // ---------- الشبكة ----------
    private fun serve() {
        try {
            server = ServerSocket(PORT).apply { reuseAddress = true }
            while (running) {
                val s = server?.accept() ?: break
                closeClient()
                s.tcpNoDelay = true; s.sendBufferSize = 512 * 1024
                client = s
                out = DataOutputStream(BufferedOutputStream(s.getOutputStream(), 256 * 1024))
                status = "متصل بالسيارة (${s.inetAddress.hostAddress})"
                Thread { readLoop(s) }.start()
                Thread { while (running && client === s) { val b = "{\"touch\":${TouchService.instance != null},\"rx\":${TouchService.received},\"ok\":${TouchService.done},\"bad\":${TouchService.failed}}".toByteArray(); send(T_INFO, b, 0, b.size); Thread.sleep(2000) } }.start()
            }
        } catch (e: Exception) { if (running) status = "خطأ في الشبكة: ${e.message}" }
    }

    private fun readLoop(s: Socket) {
        var maxW = 1024; var maxH = 600
        try {
            val inp = DataInputStream(BufferedInputStream(s.getInputStream()))
            while (running && client === s) {
                val t = inp.readUnsignedByte(); val len = inp.readInt()
                when (t) {
                    T_HELLO -> { maxW = inp.readInt(); maxH = inp.readInt(); if (len > 8) inp.skipBytes(len - 8); h.post { startSession(maxW, maxH) } }
                    T_TOUCH -> { val a = inp.readUnsignedByte(); val x = inp.readFloat(); val y = inp.readFloat(); if (len > 9) inp.skipBytes(len - 9); TouchService.instance?.touch(a, x, y) }
                    T_KEY -> { val k = inp.readUnsignedByte(); if (len > 1) inp.skipBytes(len - 1); TouchService.instance?.key(k) }
                    else -> inp.skipBytes(len)
                }
            }
        } catch (_: Exception) {}
        if (client === s) { h.post { stopSession() }; closeClient(); status = "ينتظر اتصال السيارة…" }
    }

    private fun send(type: Int, a: ByteArray, off: Int, len: Int, head: ((DataOutputStream) -> Unit)? = null, headLen: Int = 0) {
        val o = out ?: return
        try {
            synchronized(o) {
                o.writeByte(type); o.writeInt(len + headLen); head?.invoke(o); o.write(a, off, len); o.flush()
            }
        } catch (_: Exception) { closeClient() }
    }

    private fun closeClient() {
        try { client?.close() } catch (_: Exception) {}
        client = null; out = null
    }

    private fun discover() {
        try {
            DatagramSocket().use { ds ->
                ds.broadcast = true
                val msg = "CARMIRROR1|${Build.MANUFACTURER} ${Build.MODEL}".toByteArray()
                while (running) {
                    val targets = HashSet<InetAddress>()
                    targets.add(InetAddress.getByName("255.255.255.255"))
                    try { NetworkInterface.getNetworkInterfaces()?.toList()?.forEach { ni -> ni.interfaceAddresses.forEach { ia -> ia.broadcast?.let { targets.add(it) } } } } catch (_: Exception) {}
                    for (t in targets) try { ds.send(DatagramPacket(msg, msg.size, t, DISC_PORT)) } catch (_: Exception) {}
                    Thread.sleep(1000)
                }
            }
        } catch (_: Exception) {}
    }

    // ---------- الصورة ----------
    private fun realMetrics(): DisplayMetrics {
        val d = getSystemService(DisplayManager::class.java).getDisplay(0)
        val m = DisplayMetrics(); @Suppress("DEPRECATION") d.getRealMetrics(m); return m
    }
    private fun rotation(): Int = try { getSystemService(DisplayManager::class.java).getDisplay(0).rotation } catch (_: Exception) { 0 }

    private var boxW = 1024; private var boxH = 600
    private fun startSession(maxW: Int, maxH: Int) {
        boxW = maxW; boxH = maxH
        stopSession()
        setupEncoder()
        startAudio()
        try {
            val pm = getSystemService(PowerManager::class.java)
            @Suppress("DEPRECATION")
            wake = pm.newWakeLock(PowerManager.SCREEN_DIM_WAKE_LOCK or PowerManager.ACQUIRE_CAUSES_WAKEUP, "mirror:screen").apply { acquire(6 * 3600_000L) }
        } catch (_: Exception) {}
        watchRotation()
    }

    private fun setupEncoder() {
        val m = realMetrics()
        rot = rotation()
        // الضلع الأطول 1280 كحد أقصى (وضوح جيد وحركة سلسة على الواي فاي)
        val sc = minOf(1f, 1280f / maxOf(m.widthPixels, m.heightPixels))
        val w = ((m.widthPixels * sc).toInt() / 16) * 16; val hgt = ((m.heightPixels * sc).toInt() / 16) * 16
        encW = w; encH = hgt
        try { encoder?.stop() } catch (_: Exception) {}; try { encoder?.release() } catch (_: Exception) {}
        val f = MediaFormat.createVideoFormat(MediaFormat.MIMETYPE_VIDEO_AVC, w, hgt).apply {
            setInteger(MediaFormat.KEY_COLOR_FORMAT, MediaCodecInfo.CodecCapabilities.COLOR_FormatSurface)
            setInteger(MediaFormat.KEY_BIT_RATE, 5_000_000)
            setInteger(MediaFormat.KEY_FRAME_RATE, 30)
            setInteger(MediaFormat.KEY_I_FRAME_INTERVAL, 2)
            setLong(MediaFormat.KEY_REPEAT_PREVIOUS_FRAME_AFTER, 100_000)
        }
        val enc = MediaCodec.createEncoderByType(MediaFormat.MIMETYPE_VIDEO_AVC)
        enc.configure(f, null, null, MediaCodec.CONFIGURE_FLAG_ENCODE)
        val surf = enc.createInputSurface()
        enc.start()
        encoder = enc; val old = inputSurface; inputSurface = surf
        val dpi = m.densityDpi
        if (vd == null) vd = projection?.createVirtualDisplay("CarMirror", w, hgt, dpi, DisplayManager.VIRTUAL_DISPLAY_FLAG_AUTO_MIRROR, surf, null, h)
        else { vd?.resize(w, hgt, dpi); vd?.surface = surf }
        try { old?.release() } catch (_: Exception) {}
        Thread { drain(enc) }.start()
    }

    private fun drain(enc: MediaCodec) {
        val info = MediaCodec.BufferInfo()
        try {
            while (running && encoder === enc) {
                val i = enc.dequeueOutputBuffer(info, 100_000)
                if (i < 0) continue
                val b = enc.getOutputBuffer(i)
                if (b != null && info.size > 0) {
                    val a = ByteArray(info.size); b.position(info.offset); b.get(a)
                    if (info.flags and MediaCodec.BUFFER_FLAG_CODEC_CONFIG != 0) {
                        send(T_CONFIG, a, 0, a.size, { it.writeInt(encW); it.writeInt(encH) }, 8)
                    } else {
                        val key = if (info.flags and MediaCodec.BUFFER_FLAG_KEY_FRAME != 0) 1 else 0
                        send(T_FRAME, a, 0, a.size, { it.writeLong(info.presentationTimeUs); it.writeByte(key) }, 9)
                    }
                }
                enc.releaseOutputBuffer(i, false)
            }
        } catch (_: Exception) {}
    }

    private fun watchRotation() {
        h.postDelayed(object : Runnable {
            override fun run() {
                if (!running || out == null) return
                if (rotation() != rot) setupEncoder()   // الهاتف انقلب: مشفّر بالأبعاد الجديدة + إعداد جديد للسيارة
                h.postDelayed(this, 500)
            }
        }, 500)
    }

    // ---------- الصوت ----------
    private fun startAudio() {
        if (checkSelfPermission(android.Manifest.permission.RECORD_AUDIO) != android.content.pm.PackageManager.PERMISSION_GRANTED) return
        val p = projection ?: return
        try {
            val cfg = AudioPlaybackCaptureConfiguration.Builder(p)
                .addMatchingUsage(AudioAttributes.USAGE_MEDIA).addMatchingUsage(AudioAttributes.USAGE_GAME).addMatchingUsage(AudioAttributes.USAGE_UNKNOWN).build()
            val fmt = AudioFormat.Builder().setEncoding(AudioFormat.ENCODING_PCM_16BIT).setSampleRate(48000).setChannelMask(AudioFormat.CHANNEL_IN_STEREO).build()
            val min = AudioRecord.getMinBufferSize(48000, AudioFormat.CHANNEL_IN_STEREO, AudioFormat.ENCODING_PCM_16BIT)
            @Suppress("MissingPermission")
            val r = AudioRecord.Builder().setAudioFormat(fmt).setBufferSizeInBytes(maxOf(min, 3840 * 8)).setAudioPlaybackCaptureConfig(cfg).build()
            r.startRecording(); audio = r
            Thread {
                val buf = ByteArray(3840)   // 20ms
                while (running && audio === r) {
                    val n = try { r.read(buf, 0, buf.size) } catch (_: Exception) { -1 }
                    if (n > 0) send(T_AUDIO, buf, 0, n)
                }
            }.start()
        } catch (e: Exception) { status = "الصوت غير متاح: ${e.message}" }
    }

    private fun stopSession() {
        val e = encoder; encoder = null
        try { e?.stop() } catch (_: Exception) {}; try { e?.release() } catch (_: Exception) {}
        val a = audio; audio = null
        try { a?.stop() } catch (_: Exception) {}; try { a?.release() } catch (_: Exception) {}
        try { vd?.surface = null } catch (_: Exception) {}
        try { if (wake?.isHeld == true) wake?.release() } catch (_: Exception) {}
        h.removeCallbacksAndMessages(null)
    }

    override fun onDestroy() {
        running = false; status = "متوقف"
        stopSession(); closeClient()
        try { server?.close() } catch (_: Exception) {}
        try { vd?.release() } catch (_: Exception) {}; vd = null
        try { projection?.stop() } catch (_: Exception) {}; projection = null
        bg.quitSafely()
        super.onDestroy()
    }
}
