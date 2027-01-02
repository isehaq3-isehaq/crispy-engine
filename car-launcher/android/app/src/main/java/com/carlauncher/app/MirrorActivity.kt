package com.carlauncher.app

import android.app.Activity
import android.content.Context
import android.graphics.Color
import android.media.AudioAttributes
import android.media.AudioFormat
import android.media.AudioManager
import android.media.AudioTrack
import android.media.MediaCodec
import android.media.MediaFormat
import android.net.wifi.WifiManager
import android.os.Build
import android.os.Bundle
import android.view.Gravity
import android.view.MotionEvent
import android.view.SurfaceHolder
import android.view.SurfaceView
import android.view.View
import android.view.WindowManager
import android.widget.Button
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextView
import java.io.BufferedInputStream
import java.io.BufferedOutputStream
import java.io.DataInputStream
import java.io.DataOutputStream
import java.net.DatagramPacket
import java.net.DatagramSocket
import java.net.InetSocketAddress
import java.net.Socket
import java.nio.ByteBuffer
import java.util.concurrent.ArrayBlockingQueue
import java.util.concurrent.Executors

/**
 * عاكس الهاتف داخل اللانشر: يستقبل شاشة الهاتف (H.264) وصوته (PCM) من تطبيق «عاكس السيارة»
 * على الهاتف عبر الواي فاي، ويرسل اللمس للهاتف.
 */
class MirrorActivity : Activity() {
    companion object {
        const val PORT = 7800; const val DISC_PORT = 7801
        const val T_CONFIG = 1; const val T_FRAME = 2; const val T_AUDIO = 3; const val T_INFO = 4
        const val T_TOUCH = 10; const val T_KEY = 11; const val T_HELLO = 20
    }

    private lateinit var surfaceView: SurfaceView
    private lateinit var frame: FrameLayout
    private lateinit var status: TextView
    @Volatile private var alive = true
    @Volatile private var sock: Socket? = null
    @Volatile private var out: DataOutputStream? = null
    @Volatile private var decoder: MediaCodec? = null
    @Volatile private var surfaceReady = false
    private var track: AudioTrack? = null
    private val audioQ = ArrayBlockingQueue<ByteArray>(40)
    private val writer = Executors.newSingleThreadExecutor()
    private var vidW = 0; private var vidH = 0
    private var lastMove = 0L
    private var mlock: WifiManager.MulticastLock? = null
    private var focusReq: Any? = null

    override fun onCreate(b: Bundle?) {
        super.onCreate(b)
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON or WindowManager.LayoutParams.FLAG_FULLSCREEN)
        @Suppress("DEPRECATION")
        window.decorView.systemUiVisibility = View.SYSTEM_UI_FLAG_FULLSCREEN or View.SYSTEM_UI_FLAG_HIDE_NAVIGATION or View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
        frame = FrameLayout(this).apply { setBackgroundColor(Color.BLACK) }
        surfaceView = SurfaceView(this)
        frame.addView(surfaceView, FrameLayout.LayoutParams(1, 1, Gravity.CENTER))
        status = TextView(this).apply { setTextColor(Color.WHITE); textSize = 18f; gravity = Gravity.CENTER; setPadding(40, 40, 40, 40)
            text = "ابحث عن الهاتف…\n\nعلى الهاتف: افتح «عاكس السيارة» واضغط «ابدأ العكس»\nوتأكد أن الشاشة متصلة بنقطة اتصال الهاتف أو بنفس الواي فاي" }
        frame.addView(status, FrameLayout.LayoutParams(-1, -1))
        // أزرار جانبية: إغلاق، رجوع، الرئيسية، التطبيقات
        val bar = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(6, 6, 6, 6); setBackgroundColor(Color.argb(110, 0, 0, 0)) }
        fun btn(t: String, on: () -> Unit) = Button(this).apply { text = t; textSize = 18f; setTextColor(Color.WHITE); setBackgroundColor(Color.argb(60, 255, 255, 255)); setOnClickListener { on() } }
        bar.addView(btn("✕") { finish() }, LinearLayout.LayoutParams(110, 100).apply { bottomMargin = 10 })
        bar.addView(btn("◀") { sendKey(1) }, LinearLayout.LayoutParams(110, 100).apply { bottomMargin = 10 })
        bar.addView(btn("⌂") { sendKey(2) }, LinearLayout.LayoutParams(110, 100).apply { bottomMargin = 10 })
        bar.addView(btn("▢") { sendKey(3) }, LinearLayout.LayoutParams(110, 100))
        frame.addView(bar, FrameLayout.LayoutParams(-2, -2, Gravity.START or Gravity.CENTER_VERTICAL))
        warn = TextView(this).apply { setTextColor(Color.WHITE); textSize = 15f; setBackgroundColor(Color.argb(200, 180, 60, 0)); setPadding(24, 12, 24, 12); visibility = View.GONE }
        frame.addView(warn, FrameLayout.LayoutParams(-2, -2, Gravity.TOP or Gravity.CENTER_HORIZONTAL))
        setContentView(frame)

        surfaceView.holder.addCallback(object : SurfaceHolder.Callback {
            override fun surfaceCreated(h: SurfaceHolder) { surfaceReady = true }
            override fun surfaceChanged(h: SurfaceHolder, f: Int, w: Int, hh: Int) {}
            override fun surfaceDestroyed(h: SurfaceHolder) { surfaceReady = false; releaseDecoder() }
        })
        surfaceView.setOnTouchListener { v, e -> onTouch(v, e); true }

        try { mlock = (applicationContext.getSystemService(Context.WIFI_SERVICE) as WifiManager).createMulticastLock("mirror").apply { setReferenceCounted(false); acquire() } } catch (_: Exception) {}
        try { LocalPlayer.pause() } catch (_: Exception) {}
        Thread { connectLoop() }.start()
        Thread { audioLoop() }.start()
    }

    private fun setStatus(t: String?) = runOnUiThread { status.visibility = if (t == null) View.GONE else View.VISIBLE; if (t != null) status.text = t }

    // ---------- الاتصال ----------
    private fun findPhone(): String? {
        // ١) بث الهاتف على UDP 7801
        try {
            DatagramSocket(null).use { ds ->
                ds.reuseAddress = true; ds.broadcast = true; ds.soTimeout = 2500; ds.bind(InetSocketAddress(DISC_PORT))
                val p = DatagramPacket(ByteArray(256), 256)
                ds.receive(p)
                if (String(p.data, 0, p.length).startsWith("CARMIRROR1")) return p.address.hostAddress
            }
        } catch (_: Exception) {}
        // ٢) الهاتف هو نقطة الاتصال: عنوان البوابة
        return try {
            val g = (applicationContext.getSystemService(Context.WIFI_SERVICE) as WifiManager).dhcpInfo.gateway
            if (g == 0) null else "${g and 255}.${g shr 8 and 255}.${g shr 16 and 255}.${g shr 24 and 255}"
        } catch (_: Exception) { null }
    }

    private fun connectLoop() {
        while (alive) {
            val ip = findPhone()
            if (ip != null) try {
                val s = Socket(); s.tcpNoDelay = true; s.receiveBufferSize = 1024 * 1024
                s.connect(InetSocketAddress(ip, PORT), 3000)
                sock = s
                out = DataOutputStream(BufferedOutputStream(s.getOutputStream()))
                setStatus("متصل بالهاتف ($ip) — انتظر الصورة…")
                val dm = resources.displayMetrics
                writer.execute { try { out?.apply { writeByte(T_HELLO); writeInt(8); writeInt(dm.widthPixels); writeInt(dm.heightPixels); flush() } } catch (_: Exception) {} }
                requestFocus()
                readLoop(DataInputStream(BufferedInputStream(s.getInputStream(), 512 * 1024)))
            } catch (_: Exception) {}
            try { sock?.close() } catch (_: Exception) {}
            sock = null; out = null; releaseDecoder()
            if (alive) { setStatus("انقطع الاتصال — ابحث عن الهاتف…\n\nعلى الهاتف: «عاكس السيارة» ← «ابدأ العكس»"); Thread.sleep(1500) }
        }
    }

    private fun readLoop(inp: DataInputStream) {
        var buf = ByteArray(256 * 1024)
        while (alive) {
            val t = inp.readUnsignedByte(); val len = inp.readInt()
            if (len < 0 || len > 8_000_000) throw Exception("bad")
            when (t) {
                T_CONFIG -> {
                    val w = inp.readInt(); val h = inp.readInt(); val csd = ByteArray(len - 8); inp.readFully(csd)
                    configure(w, h, csd)
                }
                T_FRAME -> {
                    val pts = inp.readLong(); inp.readUnsignedByte(); val n = len - 9
                    if (buf.size < n) buf = ByteArray(n * 2)
                    inp.readFully(buf, 0, n)
                    feed(buf, n, pts)
                }
                T_INFO -> { val a = ByteArray(len); inp.readFully(a); onInfo(String(a)) }
                T_AUDIO -> { val a = ByteArray(len); inp.readFully(a); if (!audioQ.offer(a)) { audioQ.clear(); audioQ.offer(a) } }
                else -> inp.skipBytes(len)
            }
        }
    }

    private lateinit var warn: TextView
    private var sent = 0
    private fun onInfo(j: String) {
        val o = try { org.json.JSONObject(j) } catch (_: Exception) { return }
        val msg = when {
            !o.optBoolean("touch") -> "⚠ اللمس غير مفعّل في الهاتف: افتح «عاكس السيارة» في الهاتف ← «فعّل اللمس من السيارة»"
            sent > 0 && o.optInt("rx") == 0 -> "⚠ اللمسات لا تصل للهاتف"
            o.optInt("bad") > 0 && o.optInt("ok") == 0 -> "⚠ الهاتف رفض تنفيذ اللمس (${o.optInt("bad")})"
            else -> null
        }
        runOnUiThread { warn.visibility = if (msg == null) View.GONE else View.VISIBLE; if (msg != null) warn.text = msg }
    }

    // ---------- الصورة ----------
    private fun splitCsd(c: ByteArray): List<ByteArray> {
        val starts = ArrayList<Int>()
        var i = 0
        while (i + 3 < c.size) {
            if (c[i] == 0.toByte() && c[i + 1] == 0.toByte() && (c[i + 2] == 1.toByte() || (c[i + 2] == 0.toByte() && c[i + 3] == 1.toByte()))) { starts.add(i); i += 3 } else i++
        }
        if (starts.size < 2) return listOf(c)
        return starts.mapIndexed { k, s -> c.copyOfRange(s, if (k + 1 < starts.size) starts[k + 1] else c.size) }
    }

    private fun configure(w: Int, h: Int, csd: ByteArray) {
        var tries = 0
        while (!surfaceReady && tries++ < 50) Thread.sleep(50)
        releaseDecoder()
        vidW = w; vidH = h
        runOnUiThread { fitSurface() }
        val f = MediaFormat.createVideoFormat(MediaFormat.MIMETYPE_VIDEO_AVC, w, h)
        val parts = splitCsd(csd)
        f.setByteBuffer("csd-0", ByteBuffer.wrap(parts[0]))
        if (parts.size > 1) f.setByteBuffer("csd-1", ByteBuffer.wrap(parts.drop(1).reduce { a, b -> a + b }))
        if (Build.VERSION.SDK_INT >= 30) f.setInteger(MediaFormat.KEY_LOW_LATENCY, 1)
        val d = MediaCodec.createDecoderByType(MediaFormat.MIMETYPE_VIDEO_AVC)
        d.configure(f, surfaceView.holder.surface, null, 0)
        d.start(); decoder = d
        setStatus(null)
        Thread { drainDecoder(d) }.start()
    }

    private fun fitSurface() {
        if (vidW <= 0) return
        val W = frame.width.toFloat(); val H = frame.height.toFloat()
        val sc = minOf(W / vidW, H / vidH)
        surfaceView.layoutParams = FrameLayout.LayoutParams((vidW * sc).toInt(), (vidH * sc).toInt(), Gravity.CENTER)
    }

    private fun feed(a: ByteArray, n: Int, pts: Long) {
        val d = decoder ?: return
        try {
            val i = d.dequeueInputBuffer(20_000)
            if (i < 0) return   // متأخر: نسقط الإطار
            val ib = d.getInputBuffer(i) ?: return
            ib.clear(); ib.put(a, 0, n)
            d.queueInputBuffer(i, 0, n, pts, 0)
        } catch (_: Exception) {}
    }

    private fun drainDecoder(d: MediaCodec) {
        val info = MediaCodec.BufferInfo()
        try {
            while (alive && decoder === d) {
                val o = d.dequeueOutputBuffer(info, 50_000)
                if (o >= 0) d.releaseOutputBuffer(o, true)
            }
        } catch (_: Exception) {}
    }

    private fun releaseDecoder() {
        val d = decoder; decoder = null
        try { d?.stop() } catch (_: Exception) {}; try { d?.release() } catch (_: Exception) {}
    }

    // ---------- الصوت ----------
    private fun audioLoop() {
        try {
            val min = AudioTrack.getMinBufferSize(48000, AudioFormat.CHANNEL_OUT_STEREO, AudioFormat.ENCODING_PCM_16BIT)
            val t = AudioTrack.Builder()
                .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA).setContentType(AudioAttributes.CONTENT_TYPE_MUSIC).build())
                .setAudioFormat(AudioFormat.Builder().setEncoding(AudioFormat.ENCODING_PCM_16BIT).setSampleRate(48000).setChannelMask(AudioFormat.CHANNEL_OUT_STEREO).build())
                .setBufferSizeInBytes(maxOf(min, 3840 * 6)).setTransferMode(AudioTrack.MODE_STREAM).build()
            t.play(); track = t
            while (alive) {
                val a = audioQ.poll(200, java.util.concurrent.TimeUnit.MILLISECONDS) ?: continue
                if (audioQ.size > 15) audioQ.clear()   // تأخير كبير: نقفز للحاضر
                t.write(a, 0, a.size)
            }
        } catch (_: Exception) {}
    }

    private fun requestFocus() {
        val am = getSystemService(Context.AUDIO_SERVICE) as AudioManager
        try {
            if (Build.VERSION.SDK_INT >= 26) {
                val r = android.media.AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN)
                    .setAudioAttributes(AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA).setContentType(AudioAttributes.CONTENT_TYPE_MUSIC).build()).build()
                am.requestAudioFocus(r); focusReq = r
            } else @Suppress("DEPRECATION") am.requestAudioFocus(null, AudioManager.STREAM_MUSIC, AudioManager.AUDIOFOCUS_GAIN)
        } catch (_: Exception) {}
    }

    // ---------- اللمس ----------
    private fun onTouch(v: View, e: MotionEvent) {
        val a = when (e.actionMasked) { MotionEvent.ACTION_DOWN -> 0; MotionEvent.ACTION_MOVE -> 1; MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> 2; else -> return }
        if (a == 1) { val now = System.currentTimeMillis(); if (now - lastMove < 16) return; lastMove = now }
        val x = e.x / v.width; val y = e.y / v.height; sent++
        writer.execute { try { out?.apply { writeByte(T_TOUCH); writeInt(9); writeByte(a); writeFloat(x); writeFloat(y); flush() } } catch (_: Exception) {} }
    }

    private fun sendKey(k: Int) = writer.execute { try { out?.apply { writeByte(T_KEY); writeInt(1); writeByte(k); flush() } } catch (_: Exception) {} }

    override fun onDestroy() {
        alive = false
        try { sock?.close() } catch (_: Exception) {}
        releaseDecoder()
        try { track?.stop() } catch (_: Exception) {}; try { track?.release() } catch (_: Exception) {}
        try { mlock?.release() } catch (_: Exception) {}
        try {
            val am = getSystemService(Context.AUDIO_SERVICE) as AudioManager
            if (Build.VERSION.SDK_INT >= 26) (focusReq as? android.media.AudioFocusRequest)?.let { am.abandonAudioFocusRequest(it) }
        } catch (_: Exception) {}
        writer.shutdownNow()
        super.onDestroy()
    }
}
