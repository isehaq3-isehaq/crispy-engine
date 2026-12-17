package com.carlauncher.app

import android.content.Context
import android.os.Build
import java.io.File

/** فحص منصّة الشاشة (لشاشات غير FYT مثل TS7/Topway): الحزم والخدمات والأجهزة المتعلقة بالسيارة. */
object Probe {
    private val PAT = Regex("(?i)(tw|can|car|syu|vehicle|mcu|topway|ts7|ts10|hct|microntek|autochips|bus|gm|chevro|sl8141|unisoc)")

    fun report(ctx: Context): String {
        val sb = StringBuilder()
        sb.append("جهاز: ${Build.MANUFACTURER} | ${Build.MODEL} | ${Build.DEVICE} | ${Build.HARDWARE} | ${Build.BOARD} | SDK ${Build.VERSION.SDK_INT}\n")
        sb.append("TW: ${TwCan.state} متاح=${TwCan.available()}\n")
        sb.append("FYT (com.syu.ms): ${"${FytCan.state} (${FytCan.count()} قيمة)"}\n\n")
        try {
            val pk = ctx.packageManager.getInstalledPackages(0).map { it.packageName }
                .filter { !it.startsWith("com.google") && !it.startsWith("com.android") && !it.startsWith("android") }.sorted()
            sb.append("الحزم غير القياسية (${pk.size}):\n").append(pk.joinToString(", ")).append("\n\n")
        } catch (e: Exception) { sb.append("الحزم: خطأ ${e.message}\n\n") }
        for (pkg in listOf("com.tw.carinfoservice", "com.tw.service", "com.tw.core", "com.dofun.carsetting", "com.tw.jar1")) try {
            val pi = ctx.packageManager.getPackageInfo(pkg, 0x1 or 0x2 or 0x4 or 0x8 or 0x1000)
            sb.append("[$pkg]\n")
            pi.services?.forEach { sb.append("  svc ${it.name} exp=${it.exported} perm=${it.permission}\n") }
            pi.receivers?.forEach { sb.append("  rcv ${it.name} exp=${it.exported}\n") }
            pi.providers?.forEach { sb.append("  prov ${it.name} auth=${it.authority} exp=${it.exported}\n") }
            pi.requestedPermissions?.filter { !it.startsWith("android.") }?.let { if (it.isNotEmpty()) sb.append("  perms ${it.joinToString()}\n") }
        } catch (e: Exception) { sb.append("[$pkg] —\n") }
        sb.append('\n')
        val classes = listOf("android.tw.john.TWUtil", "com.tw.john.TWUtil", "android.tw.TWUtil", "com.ts.can.CanManager",
            "android.os.CanManager", "com.syu.ipc.RemoteModuleProxy", "android.microntek.CarManager", "com.hct.HctManager",
            "android.car.Car", "android.os.ServiceManager")
        sb.append("الأصناف:\n")
        for (c in classes) sb.append("  $c: ").append(try { Class.forName(c); "موجود" } catch (_: Throwable) { "—" }).append('\n')
        try {
            val sm = Class.forName("android.os.ServiceManager")
            @Suppress("UNCHECKED_CAST")
            val list = (sm.getMethod("listServices").invoke(null) as Array<String>).toList()
            val f = list.filter { PAT.containsMatchIn(it) }
            sb.append("\nالخدمات (${list.size}، المتعلقة ${f.size}):\n").append(f.joinToString(", ")).append('\n')
        } catch (e: Throwable) { sb.append("\nالخدمات: غير متاحة (${e.javaClass.simpleName})\n") }
        try {
            val d = File("/dev").list()?.filter { PAT.containsMatchIn(it) || it.startsWith("ttyS") }?.sorted()
            sb.append("\n/dev: ").append(d?.joinToString(", ") ?: "—").append('\n')
        } catch (_: Exception) {}
        try {
            val p = Runtime.getRuntime().exec("getprop").inputStream.bufferedReader().readLines()
                .filter { PAT.containsMatchIn(it) && !it.contains("dalvik") }.take(80)
            sb.append("\nخصائص النظام:\n").append(p.joinToString("\n")).append('\n')
        } catch (_: Exception) {}
        return sb.toString()
    }
}
