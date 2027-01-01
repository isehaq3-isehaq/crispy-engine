package com.carlauncher.app

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.view.WindowManager
import android.webkit.WebChromeClient
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import androidx.webkit.WebViewAssetLoader

class MainActivity : Activity() {

    private lateinit var web: WebView
    private val ui = Handler(Looper.getMainLooper())
    private var resumed = false
    private var pageReady = false
    private var pushQueued = false
    private var lastPush = 0L
    private var fileCb: android.webkit.ValueCallback<Array<Uri>>? = null

    private val ticker = object : Runnable {
        override fun run() { push(); ui.postDelayed(this, 1000) }
    }

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        NowPlaying.register(this)
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)

        val loader = WebViewAssetLoader.Builder()
            .addPathHandler("/assets/", WebViewAssetLoader.AssetsPathHandler(this))
            .build()

        web = WebView(this)
        web.setBackgroundColor(0xFF05080D.toInt())
        web.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            databaseEnabled = true
            mediaPlaybackRequiresUserGesture = false
            allowFileAccess = false
            textZoom = 100
        }
        web.webChromeClient = object : WebChromeClient() {
            // اختيار صورة للخلفية من الجهاز
            override fun onShowFileChooser(view: WebView, cb: android.webkit.ValueCallback<Array<Uri>>, params: FileChooserParams): Boolean {
                fileCb?.onReceiveValue(null)
                fileCb = cb
                val i = Intent(Intent.ACTION_GET_CONTENT).addCategory(Intent.CATEGORY_OPENABLE).setType("image/*")
                return try { startActivityForResult(Intent.createChooser(i, "اختر صورة"), 42); true }
                catch (_: Exception) { fileCb = null; false }
            }
        }
        web.webViewClient = object : WebViewClient() {
            override fun shouldInterceptRequest(view: WebView, request: WebResourceRequest): WebResourceResponse? =
                loader.shouldInterceptRequest(request.url)

            override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
                val url = request.url
                if (url.host == "appassets.androidplatform.net") return false
                openExternal(url.toString())
                return true
            }

            override fun onPageFinished(view: WebView, url: String) {
                pageReady = true
                push()
            }
        }
        web.addJavascriptInterface(JsBridge(this), "Android")
        setContentView(web)
        web.loadUrl("https://appassets.androidplatform.net/assets/index.html")

        Car.listener = {
            // تحديث الواجهة بحد أقصى 4 مرات في الثانية
            if (!pushQueued) {
                pushQueued = true
                val wait = (250 - (System.currentTimeMillis() - lastPush)).coerceAtLeast(0)
                ui.postDelayed({ pushQueued = false; push() }, wait)
            }
        }
        RemoteDiag.jsRunner = { code, cb ->
            ui.post { try { web.evaluateJavascript(code) { cb(it ?: "null") } } catch (_: Exception) { cb("خطأ") } }
        }
        askPermissions()
    }

    /** خروج كامل: إيقاف الخدمة والانتقال للشاشة الرئيسية الأصلية للجهاز */
    fun exitApp() {
        DriveService.stopAll(this)
        val q = Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_HOME)
        val other = packageManager.queryIntentActivities(q, 0)
            .firstOrNull { it.activityInfo.packageName != packageName && it.activityInfo.packageName != "com.android.settings" }
        if (other != null) {
            try {
                startActivity(Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_HOME)
                    .setClassName(other.activityInfo.packageName, other.activityInfo.name)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
            } catch (_: Exception) {}
        }
        finishAndRemoveTask()
        ui.postDelayed({ android.os.Process.killProcess(android.os.Process.myPid()) }, 600)
    }

    fun openExternal(url: String) {
        try {
            val i = if (url.startsWith("intent:")) Intent.parseUri(url, Intent.URI_INTENT_SCHEME) else Intent(Intent.ACTION_VIEW, Uri.parse(url))
            i.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
            startActivity(i)
        } catch (_: Exception) {}
    }

    private fun push() {
        if (!resumed || !pageReady) return   // في الخلفية: تبقى المسافة متراكمة حتى نعود
        lastPush = System.currentTimeMillis()
        val json = Car.snapshot().toString()
        web.evaluateJavascript("window.onNative && window.onNative($json)", null)
    }

    private fun askPermissions() {
        val need = ArrayList<String>()
        need.add(Manifest.permission.ACCESS_FINE_LOCATION)
        need.add(Manifest.permission.ACCESS_COARSE_LOCATION)
        if (Build.VERSION.SDK_INT >= 31) { need.add(Manifest.permission.BLUETOOTH_CONNECT); need.add(Manifest.permission.BLUETOOTH_SCAN) }
        if (Build.VERSION.SDK_INT >= 33) need.add(Manifest.permission.POST_NOTIFICATIONS)
        val missing = need.filter { checkSelfPermission(it) != PackageManager.PERMISSION_GRANTED }
        if (missing.isEmpty()) DriveService.start(this)
        else requestPermissions(missing.toTypedArray(), 7)
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode == 9) { web.evaluateJavascript("window.onMicPerm && window.onMicPerm(${grantResults.firstOrNull() == PackageManager.PERMISSION_GRANTED})", null); return }
        if (requestCode == 8) { web.evaluateJavascript("window.onImgPerm && window.onImgPerm(${grantResults.firstOrNull() == PackageManager.PERMISSION_GRANTED})", null); return }
        DriveService.start(this)
    }

    fun setFullscreen(on: Boolean) {
        val c = WindowCompat.getInsetsController(window, window.decorView)
        if (on) {
            c.systemBarsBehavior = WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
            c.hide(WindowInsetsCompat.Type.systemBars())
        } else {
            c.show(WindowInsetsCompat.Type.systemBars())
        }
        DriveService.prefs(this).edit().putBoolean("full", on).apply()
    }

    @Deprecated("Deprecated in Java")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode == 42) {
            fileCb?.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultCode, data))
            fileCb = null
        }
    }

    // مفاتيح أندرويد (قد تُرسلها الشاشة لأزرار المقود) — تُسجَّل ولا تُستهلك
    override fun dispatchKeyEvent(event: android.view.KeyEvent): Boolean {
        if (event.action == android.view.KeyEvent.ACTION_DOWN && event.repeatCount == 0 &&
            event.keyCode != android.view.KeyEvent.KEYCODE_BACK) KeyBus.push("key:${event.keyCode}")
        return super.dispatchKeyEvent(event)
    }

    override fun onResume() {
        super.onResume()
        resumed = true
        DriveService.uiResumed = true; DriveService.uiResumedAt = System.currentTimeMillis()
        web.onResume()
        if (DriveService.prefs(this).getBoolean("full", false)) setFullscreen(true)
        ui.removeCallbacks(ticker)
        ui.post(ticker)
    }

    override fun onPause() {
        resumed = false
        DriveService.uiResumed = false
        ui.removeCallbacks(ticker)
        web.onPause()
        super.onPause()
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        // ضغط زر Home وهو مفتوح: إغلاق أي نافذة مفتوحة
        web.evaluateJavascript("window.onBack && window.onBack(true)", null)
    }

    @Deprecated("Deprecated in Java")
    override fun onBackPressed() {
        // اللانشر لا يُغلق بزر الرجوع؛ يغلق النوافذ المفتوحة فقط
        web.evaluateJavascript("window.onBack && window.onBack(false)", null)
    }

    override fun onWindowFocusChanged(hasFocus: Boolean) {
        super.onWindowFocusChanged(hasFocus)
        if (hasFocus && DriveService.prefs(this).getBoolean("full", false)) setFullscreen(true)
    }

    override fun onDestroy() {
        Car.listener = null
        RemoteDiag.jsRunner = null
        web.destroy()
        super.onDestroy()
    }
}
