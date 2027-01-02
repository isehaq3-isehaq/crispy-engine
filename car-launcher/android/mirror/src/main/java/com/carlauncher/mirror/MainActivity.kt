package com.carlauncher.mirror

import android.app.Activity
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.media.projection.MediaProjectionManager
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.view.Gravity
import android.view.View
import android.widget.Button
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import java.net.NetworkInterface

class MainActivity : Activity() {
    private lateinit var st: TextView
    private lateinit var touchBtn: Button
    private lateinit var startBtn: Button
    private val h = Handler(Looper.getMainLooper())

    override fun onCreate(b: Bundle?) {
        super.onCreate(b)
        val root = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(48, 80, 48, 48); setBackgroundColor(Color.parseColor("#0b1020")); layoutDirection = View.LAYOUT_DIRECTION_RTL }
        fun tv(t: String, size: Float, bold: Boolean = false, c: String = "#ffffff") = TextView(this).apply { text = t; textSize = size; setTextColor(Color.parseColor(c)); if (bold) typeface = Typeface.DEFAULT_BOLD; setPadding(0, 12, 0, 12); gravity = Gravity.START }
        fun btn(t: String, on: () -> Unit) = Button(this).apply { text = t; textSize = 17f; setOnClickListener { on() } }
        root.addView(tv("📱 عاكس السيارة", 26f, true))
        root.addView(tv("يعرض شاشة هاتفك وصوته في شاشة السيارة عبر الواي فاي، وتتحكم بالهاتف باللمس من السيارة.", 15f, c = "#b0bec5"))
        root.addView(tv("١) اربط شاشة السيارة بنقطة اتصال هاتفك (أو بنفس شبكة الواي فاي).", 15f))
        touchBtn = btn("٢) فعّل اللمس من السيارة") { startActivity(Intent(Settings.ACTION_ACCESSIBILITY_SETTINGS)) }
        root.addView(touchBtn)
        root.addView(tv("في الإعدادات: الخدمات المثبّتة (أو التطبيقات المنزّلة) ← «عاكس السيارة» ← تشغيل.\nإذا كان الخيار رمادياً ولا يتفعّل: افتح «معلومات التطبيق» لعاكس السيارة ← ⋮ أعلى الشاشة ← «السماح بالإعدادات المقيدة»، ثم ارجع وفعّله.", 13f, c = "#90a4ae"))
        root.addView(btn("فتح معلومات التطبيق") { startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, android.net.Uri.parse("package:$packageName"))) })
        startBtn = btn("٣) ابدأ العكس") { start() }
        root.addView(startBtn)
        root.addView(btn("إيقاف العكس") { startService(Intent(this, MirrorService::class.java).setAction("stop")) })
        root.addView(tv("ثم في شاشة السيارة اضغط زر 📱 «عاكس الهاتف».", 15f))
        st = tv("", 15f, true, "#4dd0e1"); root.addView(st)
        setContentView(ScrollView(this).apply { addView(root) })
        val perms = mutableListOf(android.Manifest.permission.RECORD_AUDIO)
        if (Build.VERSION.SDK_INT >= 33) perms.add(android.Manifest.permission.POST_NOTIFICATIONS)
        requestPermissions(perms.toTypedArray(), 1)
    }

    override fun onResume() { super.onResume(); tick() }
    override fun onPause() { super.onPause(); h.removeCallbacksAndMessages(null) }

    private fun tick() {
        val touchOn = TouchService.instance != null
        touchBtn.text = if (touchOn) "٢) اللمس مفعّل ✓" else "٢) فعّل اللمس من السيارة"
        val ips = try { NetworkInterface.getNetworkInterfaces().toList().flatMap { it.inetAddresses.toList() }.filter { !it.isLoopbackAddress && it.hostAddress?.contains(':') == false }.joinToString(" ، ") { it.hostAddress ?: "" } } catch (_: Exception) { "" }
        st.text = "الحالة: ${MirrorService.status}\nاللمس: " + (if (touchOn) "مفعّل — وصلت ${TouchService.received} لمسة، نُفّذت ${TouchService.done}" + (if (TouchService.failed > 0) "، فشلت ${TouchService.failed}" else "") else "غير مفعّل ✗") + (if (ips.isNotEmpty()) "\nعنوان الهاتف: $ips" else "")
        startBtn.isEnabled = !MirrorService.running
        h.postDelayed({ tick() }, 1000)
    }

    private fun start() {
        val mpm = getSystemService(MediaProjectionManager::class.java)
        startActivityForResult(mpm.createScreenCaptureIntent(), 5)
    }

    override fun onActivityResult(req: Int, res: Int, data: Intent?) {
        super.onActivityResult(req, res, data)
        if (req == 5 && res == RESULT_OK && data != null) {
            val i = Intent(this, MirrorService::class.java).putExtra("code", res).putExtra("data", data)
            if (Build.VERSION.SDK_INT >= 26) startForegroundService(i) else startService(i)
        }
    }
}
