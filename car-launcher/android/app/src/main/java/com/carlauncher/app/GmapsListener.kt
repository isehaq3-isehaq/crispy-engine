package com.carlauncher.app

import android.app.Notification
import android.content.ComponentName
import android.content.Context
import android.graphics.Bitmap
import android.graphics.Canvas
import android.provider.Settings
import android.service.notification.NotificationListenerService
import android.service.notification.StatusBarNotification
import android.util.Base64
import org.json.JSONObject
import java.io.ByteArrayOutputStream

/**
 * يقرأ إشعار الملاحة الدائم من خرائط جوجل (المسافة، التعليمات، وقت الوصول، وصورة السهم)
 * ليعرضه اللانشر في شاشة الملاحة الوسطى. يحتاج إذن «الوصول إلى الإشعارات» من المستخدم.
 */
class GmapsListener : NotificationListenerService() {
    companion object {
        const val MAPS = "com.google.android.apps.maps"
        @Volatile var data: JSONObject? = null
        @Volatile var icon: String = ""
        @Volatile var version = 0
        @Volatile private var iconHash = 0

        fun hasAccess(c: Context): Boolean {
            val s = Settings.Secure.getString(c.contentResolver, "enabled_notification_listeners") ?: return false
            return s.contains(ComponentName(c, GmapsListener::class.java).flattenToString())
        }
    }

    override fun onListenerConnected() {
        try { activeNotifications?.forEach { onNotificationPosted(it) } } catch (_: Exception) {}
    }

    override fun onNotificationPosted(sbn: StatusBarNotification) {
        if (sbn.packageName != MAPS) return
        val n = sbn.notification
        if (n.flags and Notification.FLAG_ONGOING_EVENT == 0) return   // فقط إشعار الملاحة الجارية
        val ex = n.extras
        fun cs(k: String) = ex.getCharSequence(k)?.toString()?.trim().orEmpty()
        val title = cs(Notification.EXTRA_TITLE)
        val text = cs(Notification.EXTRA_TEXT).ifEmpty { cs(Notification.EXTRA_BIG_TEXT) }
        val sub = cs(Notification.EXTRA_SUB_TEXT).ifEmpty { cs(Notification.EXTRA_INFO_TEXT) }
        if (title.isEmpty() && text.isEmpty()) return
        try {
            val d = n.getLargeIcon()?.loadDrawable(this)
            if (d != null) {
                val w = d.intrinsicWidth.coerceIn(16, 160); val h = d.intrinsicHeight.coerceIn(16, 160)
                val bm = Bitmap.createBitmap(w, h, Bitmap.Config.ARGB_8888)
                d.setBounds(0, 0, w, h); d.draw(Canvas(bm))
                val out = ByteArrayOutputStream(); bm.compress(Bitmap.CompressFormat.PNG, 100, out); bm.recycle()
                val b = out.toByteArray(); val hsh = b.contentHashCode()
                if (hsh != iconHash) { iconHash = hsh; icon = "data:image/png;base64," + Base64.encodeToString(b, Base64.NO_WRAP) }
            }
        } catch (_: Exception) {}
        version++
        data = JSONObject().put("t", title).put("x", text).put("s", sub).put("v", version).put("ih", iconHash)
    }

    override fun onNotificationRemoved(sbn: StatusBarNotification) {
        if (sbn.packageName == MAPS && sbn.notification.flags and Notification.FLAG_ONGOING_EVENT != 0) { data = null; version++ }
    }

    override fun onListenerDisconnected() { data = null }
}
