package com.carlauncher.app

import android.app.Activity
import android.graphics.Color
import android.net.Uri
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.view.Gravity
import android.view.View
import android.view.WindowManager
import android.widget.Button
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextView
import androidx.media3.common.AudioAttributes
import androidx.media3.common.C
import androidx.media3.common.MediaItem
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.ui.PlayerView
import org.json.JSONArray

/** تلفزيون البث المباشر (HLS). أثناء القيادة تختفي الصورة ويستمر الصوت فقط. */
class TvActivity : Activity() {
    companion object { /** سماح بالصورة أثناء القيادة للركاب — حتى إعادة تشغيل الشاشة */ @Volatile var passengerOk = false }
    private lateinit var player: ExoPlayer
    private lateinit var view: PlayerView
    private lateinit var title: TextView
    private lateinit var drive: TextView
    private lateinit var allow: Button
    private val h = Handler(Looper.getMainLooper())
    private var list = listOf<Pair<String, String>>()
    private var idx = 0
    private var hideAt = 0L

    override fun onCreate(b: Bundle?) {
        super.onCreate(b)
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON or WindowManager.LayoutParams.FLAG_FULLSCREEN)
        @Suppress("DEPRECATION")
        window.decorView.systemUiVisibility = View.SYSTEM_UI_FLAG_FULLSCREEN or View.SYSTEM_UI_FLAG_HIDE_NAVIGATION or View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
        list = try { val a = JSONArray(intent.getStringExtra("list") ?: "[]"); (0 until a.length()).map { a.getJSONObject(it).let { o -> o.optString("n") to o.optString("u") } } } catch (_: Exception) { emptyList() }
        idx = intent.getIntExtra("i", 0).coerceIn(0, maxOf(0, list.size - 1))

        val root = FrameLayout(this).apply { setBackgroundColor(Color.BLACK) }
        view = PlayerView(this).apply { useController = false; setShowBuffering(PlayerView.SHOW_BUFFERING_ALWAYS) }
        root.addView(view, FrameLayout.LayoutParams(-1, -1))
        drive = TextView(this).apply { setTextColor(Color.WHITE); textSize = 20f; gravity = Gravity.CENTER; setBackgroundColor(Color.BLACK); visibility = View.GONE
            text = "🚗 الصورة تتوقف أثناء القيادة\nالصوت مستمر" }
        root.addView(drive, FrameLayout.LayoutParams(-1, -1))
        allow = Button(this).apply { text = "👨‍👧 الركاب يشاهدون — إظهار الصورة"; textSize = 18f; setTextColor(Color.WHITE); setBackgroundColor(Color.argb(120, 40, 120, 255)); visibility = View.GONE
            setOnClickListener {
                android.app.AlertDialog.Builder(this@TvActivity).setTitle("إظهار الصورة أثناء القيادة")
                    .setMessage("للركاب والأطفال فقط. السائق لا ينظر للشاشة أثناء القيادة.\nيبقى هذا الخيار مفعّلاً حتى تُطفأ السيارة.")
                    .setPositiveButton("موافق، للركاب") { _, _ -> passengerOk = true }.setNegativeButton("إلغاء", null).show()
            } }
        root.addView(allow, FrameLayout.LayoutParams(-2, 110, Gravity.BOTTOM or Gravity.CENTER_HORIZONTAL).apply { bottomMargin = 60 })
        val bar = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL; setPadding(12, 8, 12, 8); setBackgroundColor(Color.argb(150, 0, 0, 0)) }
        fun btn(t: String, on: () -> Unit) = Button(this).apply { text = t; textSize = 20f; setTextColor(Color.WHITE); setBackgroundColor(Color.argb(60, 255, 255, 255)); setOnClickListener { on(); showBar() } }
        bar.addView(btn("✕") { finish() }, LinearLayout.LayoutParams(120, 96))
        title = TextView(this).apply { setTextColor(Color.WHITE); textSize = 19f; gravity = Gravity.CENTER; maxLines = 1 }
        bar.addView(title, LinearLayout.LayoutParams(0, -2, 1f))
        bar.addView(btn("▲") { go(-1) }, LinearLayout.LayoutParams(120, 96).apply { marginEnd = 10 })
        bar.addView(btn("▼") { go(1) }, LinearLayout.LayoutParams(120, 96))
        root.addView(bar, FrameLayout.LayoutParams(-1, -2, Gravity.TOP))
        root.setOnClickListener { showBar() }
        view.setOnClickListener { showBar() }
        setContentView(root)

        try { LocalPlayer.pause() } catch (_: Exception) {}
        player = ExoPlayer.Builder(this).build()
        player.setAudioAttributes(AudioAttributes.Builder().setUsage(C.USAGE_MEDIA).setContentType(C.AUDIO_CONTENT_TYPE_MOVIE).build(), true)
        player.addListener(object : Player.Listener {
            override fun onPlayerError(e: PlaybackException) { title.text = "تعذّر تشغيل ${list.getOrNull(idx)?.first ?: ""} — جرّب قناة ثانية"; showBar() }
        })
        view.player = player
        play()
        tick()
    }

    private fun bar() = (title.parent as View)
    private fun showBar() { bar().visibility = View.VISIBLE; hideAt = System.currentTimeMillis() + 5000 }

    private fun go(d: Int) { if (list.isEmpty()) return; idx = (idx + d + list.size) % list.size; play() }

    private fun play() {
        val (n, u) = list.getOrNull(idx) ?: return
        title.text = "📺 $n"
        player.setMediaItem(MediaItem.fromUri(Uri.parse(u)))
        player.prepare(); player.playWhenReady = true
        showBar()
    }

    private fun speed(): Double = try { if (Car.obdSpeedFresh()) Car.obdSpeed!!.toDouble() else Car.gpsSpeed } catch (_: Exception) { 0.0 }

    private fun tick() {
        h.postDelayed({
            val block = speed() > 8 && !passengerOk
            drive.visibility = if (block) View.VISIBLE else View.GONE
            allow.visibility = drive.visibility
            if (hideAt > 0 && System.currentTimeMillis() > hideAt) { bar().visibility = View.GONE; hideAt = 0 }
            tick()
        }, 1000)
    }

    override fun onDestroy() { h.removeCallbacksAndMessages(null); try { player.release() } catch (_: Exception) {}; super.onDestroy() }
}
