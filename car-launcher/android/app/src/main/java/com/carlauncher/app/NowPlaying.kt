package com.carlauncher.app

import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.drawable.BitmapDrawable
import android.graphics.drawable.Icon
import android.media.MediaMetadata
import android.media.session.MediaController
import android.media.session.MediaSessionManager
import android.media.session.PlaybackState
import android.os.Build
import android.provider.Settings
import android.service.notification.NotificationListenerService
import android.util.Base64
import org.json.JSONObject
import java.io.ByteArrayOutputStream

/** يلزم لقراءة الأغنية الحالية (العنوان والصورة) من أي مشغل */
class MediaListener : NotificationListenerService() {
    override fun onListenerConnected() { MediaListenerRef.svc = this }
    override fun onListenerDisconnected() { if (MediaListenerRef.svc === this) MediaListenerRef.svc = null }
}

/**
 * الأغنية الحالية من أي مشغل: من جلسة الوسائط (MediaSession)،
 * وإلا من إشعار المشغل (مثل مشغل الأضواء) — العنوان والفنان وصورة الألبوم.
 */
object NowPlaying {
    const val ADWA = "com.adwakamma.player"
    private var artKey = ""; private var artData = ""

    fun allowed(ctx: Context): Boolean {
        val s = Settings.Secure.getString(ctx.contentResolver, "enabled_notification_listeners") ?: return false
        return s.contains(ctx.packageName)
    }

    fun openAccess(ctx: Context) {
        try { ctx.startActivity(Intent("android.settings.ACTION_NOTIFICATION_LISTENER_SETTINGS").addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) }
        catch (e: Exception) { try { ctx.startActivity(Intent(Settings.ACTION_SETTINGS).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) } catch (_: Exception) {} }
    }

    private fun controllers(ctx: Context): List<MediaController> = try {
        val m = ctx.getSystemService(Context.MEDIA_SESSION_SERVICE) as MediaSessionManager
        m.getActiveSessions(ComponentName(ctx, MediaListener::class.java))
    } catch (e: Exception) { emptyList() }

    private fun pick(ctx: Context): MediaController? {
        val cs = controllers(ctx)
        return cs.firstOrNull { it.playbackState?.state == PlaybackState.STATE_PLAYING }
            ?: cs.firstOrNull { it.packageName == ADWA } ?: cs.firstOrNull()
    }

    private fun enc(b: Bitmap?, key: String): String {
        if (b == null) return ""
        if (key == artKey) return artData
        val sz = 320; val sc = sz.toFloat() / maxOf(b.width, b.height)
        val s = if (sc < 1) Bitmap.createScaledBitmap(b, (b.width * sc).toInt().coerceAtLeast(1), (b.height * sc).toInt().coerceAtLeast(1), true) else b
        val o = ByteArrayOutputStream(); s.compress(Bitmap.CompressFormat.JPEG, 82, o)
        artKey = key; artData = "data:image/jpeg;base64," + Base64.encodeToString(o.toByteArray(), Base64.NO_WRAP)
        return artData
    }

    /** withArt=false: بدون الصورة (تُطلب فقط عند تغيّر artKey) */
    fun status(ctx: Context, withArt: Boolean): String {
        val o = JSONObject().put("ok", allowed(ctx))
        if (!allowed(ctx)) return o.toString()
        val c = pick(ctx)
        if (c != null) {
            val md = c.metadata; val st = c.playbackState
            val title = md?.getString(MediaMetadata.METADATA_KEY_TITLE) ?: md?.getString(MediaMetadata.METADATA_KEY_DISPLAY_TITLE) ?: ""
            val artist = md?.getString(MediaMetadata.METADATA_KEY_ARTIST) ?: md?.getString(MediaMetadata.METADATA_KEY_ALBUM_ARTIST) ?: ""
            val bmp = md?.getBitmap(MediaMetadata.METADATA_KEY_ALBUM_ART) ?: md?.getBitmap(MediaMetadata.METADATA_KEY_ART) ?: md?.getBitmap(MediaMetadata.METADATA_KEY_DISPLAY_ICON)
            val key = c.packageName + "|" + title + "|" + artist + "|" + (bmp?.generationId ?: 0)
            o.put("src", "session").put("pkg", c.packageName).put("title", title).put("artist", artist)
                .put("playing", st?.state == PlaybackState.STATE_PLAYING)
                .put("pos", st?.position ?: 0).put("dur", md?.getLong(MediaMetadata.METADATA_KEY_DURATION) ?: 0)
                .put("artKey", if (bmp != null) key else "")
            if (withArt && bmp != null) o.put("art", enc(bmp, key))
            return o.toString()
        }
        // بدون جلسة: إشعار المشغل
        val n = try { MediaListenerRef.active()?.firstOrNull { it.packageName == ADWA } ?: MediaListenerRef.active()?.firstOrNull { it.notification.extras.containsKey("android.mediaSession") } } catch (e: Exception) { null }
        if (n != null) {
            val ex = n.notification.extras
            val title = ex.getCharSequence("android.title")?.toString() ?: ""
            val artist = ex.getCharSequence("android.text")?.toString() ?: ""
            var bmp: Bitmap? = null
            try {
                bmp = if (Build.VERSION.SDK_INT >= 23) (n.notification.getLargeIcon()?.loadDrawable(ctx) as? BitmapDrawable)?.bitmap else null
            } catch (_: Exception) {}
            if (bmp == null) bmp = try { ex.getParcelable("android.largeIcon") as? Bitmap } catch (_: Exception) { null }
            val key = n.packageName + "|" + title + "|" + artist + "|" + (bmp?.generationId ?: 0)
            o.put("src", "notif").put("pkg", n.packageName).put("title", title).put("artist", artist).put("playing", true)
                .put("artKey", if (bmp != null) key else "")
            if (withArt && bmp != null) o.put("art", enc(bmp, key))
        }
        return o.toString()
    }

    /** تحكم مباشر بالمشغل الحالي، وإلا أزرار الوسائط العامة */
    fun cmd(ctx: Context, what: String) {
        val c = if (allowed(ctx)) pick(ctx) else null
        val t = c?.transportControls
        if (t == null) { Voice.mediaKey(ctx, what); return }
        when (what) {
            "next" -> t.skipToNext(); "prev" -> t.skipToPrevious()
            "play" -> if (c?.playbackState?.state == PlaybackState.STATE_PLAYING) t.pause() else t.play()
            "pause" -> t.pause()
            else -> Voice.mediaKey(ctx, what)
        }
    }
}

/** مرجع لخدمة الإشعارات (لقراءة إشعار المشغل إن لم يكن له جلسة وسائط) */
object MediaListenerRef {
    @Volatile var svc: NotificationListenerService? = null
    fun active() = svc?.activeNotifications?.toList()
}
