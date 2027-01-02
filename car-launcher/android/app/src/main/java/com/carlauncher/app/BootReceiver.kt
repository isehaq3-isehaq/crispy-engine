package com.carlauncher.app

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/** تشغيل اللانشر والخدمة تلقائياً عند تشغيل الشاشة */
class BootReceiver : BroadcastReceiver() {
    override fun onReceive(ctx: Context, intent: Intent) {
        DriveService.start(ctx)
        if (intent.action != Intent.ACTION_MY_PACKAGE_REPLACED) {
            try {
                ctx.startActivity(Intent(ctx, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
            } catch (_: Exception) {}
        }
    }
}
