package com.carlauncher.app

import android.os.Handler
import android.os.HandlerThread
import android.os.Message

/**
 * شاشات Topway/TW (com.tw.service): القراءة عبر الصنف المخفي android.tw.john.TWUtil بالانعكاس.
 * كل رسالة تُحفظ في نفس مخزن القيم بالمفتاح 9:<what> = arg1,arg2,بايتات obj — فتعمل أوامر can/watch/get/map كما هي.
 */
object TwCan {
    @Volatile var state = "off"
    private var tw: Any? = null
    private var cls: Class<*>? = null
    private var thread: HandlerThread? = null
    val opened = sortedSetOf<Int>()

    fun available(): Boolean = try { Class.forName("android.tw.john.TWUtil"); true } catch (_: Throwable) { false }

    private fun objText(o: Any?): String = when (o) {
        null -> ""
        is ByteArray -> o.take(64).joinToString(",") { (it.toInt() and 255).toString() }
        is IntArray -> o.take(64).joinToString(",")
        is ShortArray -> o.take(64).joinToString(",")
        is String -> "s:" + o.take(80)
        else -> "o:" + o.toString().take(80)
    }

    /** يفتح المعرّفات المطلوبة (يمكن الاستدعاء أكثر من مرة لإضافة معرّفات) */
    /** يُنفَّذ في خيط مستقل بمهلة، حتى لا يعلق التشخيص إن تأخّر المشغّل */
    fun openSafe(ids: List<Int>, timeoutMs: Long = 8000): String {
        var out = "انتهت المهلة (${timeoutMs / 1000} ث) — قد يكون العدد كبيراً"
        val t = Thread { out = open(ids) }.apply { isDaemon = true; start() }
        t.join(timeoutMs)
        return out
    }

    @Synchronized fun open(ids: List<Int>): String {
        try {
            val c = cls ?: Class.forName("android.tw.john.TWUtil").also { cls = it }
            if (tw == null) {
                val t = HandlerThread("twcan").also { it.start(); thread = it }
                // TWUtil ينشئ معالجه الداخلي على Looper الخيط الحالي: ننشئه داخل خيط له Looper
                val lock = Object(); var made: Any? = null; var err: Throwable? = null
                Handler(t.looper).post {
                    try { made = c.getDeclaredConstructor().newInstance() } catch (e: Throwable) { err = e }
                    synchronized(lock) { lock.notifyAll() }
                }
                synchronized(lock) { if (made == null && err == null) lock.wait(5000) }
                err?.let { throw it }
                tw = made ?: throw IllegalStateException("لم يُنشأ TWUtil")
                // الحقل الثابت mTW يستخدمه pollEventFromNative لتوجيه الرسائل؛ إن بقي null ينهار المشغّل الأصلي
                try {
                    val f = c.getDeclaredField("mTW"); f.isAccessible = true
                    if (java.lang.reflect.Modifier.isStatic(f.modifiers) && f.get(null) == null && f.type.isInstance(tw)) f.set(null, tw)
                } catch (_: Throwable) {}
                val h = object : Handler(t.looper) {
                    override fun handleMessage(m: Message) {
                        FytCan.put("9:${m.what}", "${m.arg1},${m.arg2}" + objText(m.obj).let { if (it.isEmpty()) "" else ",$it" })
                    }
                }
                c.getMethod("addHandler", String::class.java, Handler::class.java).invoke(tw, "carlauncher", h)
            }
            val all = (opened + ids).toSortedSet()
            val r = c.getMethod("open", ShortArray::class.java).invoke(tw, ShortArray(all.size) { all.elementAt(it).toShort() })
            try { c.getMethod("start").invoke(tw) } catch (_: Throwable) {}
            opened.clear(); opened.addAll(all)
            state = "on"
            return "open=${r} معرّفات=${all.size}"
        } catch (e: Throwable) {
            state = "error"
            return "خطأ: ${e.javaClass.simpleName} ${e.message ?: e.cause?.message ?: ""}"
        }
    }

    @Synchronized fun write(args: List<Int>): String = try {
        val c = cls ?: throw IllegalStateException("افتح أولاً")
        val r = when (args.size) {
            1 -> c.getMethod("write", Int::class.java).invoke(tw, args[0])
            2 -> c.getMethod("write", Int::class.java, Int::class.java).invoke(tw, args[0], args[1])
            else -> c.getMethod("write", Int::class.java, Int::class.java, Int::class.java).invoke(tw, args[0], args[1], args[2])
        }
        "write=$r"
    } catch (e: Throwable) { "خطأ: ${e.javaClass.simpleName} ${e.message ?: e.cause?.message ?: ""}" }

    /** محاكاة وصول رسالة لمعرفة الاستثناء الذي يُسقط التطبيق داخل الاستدعاء الأصلي */
    fun poll(what: Int, a1: Int, a2: Int): String = try {
        val c = cls ?: throw IllegalStateException("افتح أولاً")
        c.getMethod("pollEventFromNative", Int::class.java, Int::class.java, Int::class.java, Any::class.java, Any::class.java)
            .invoke(tw, what, a1, a2, byteArrayOf(1, 2, 3), null)
        "تم بدون خطأ — " + (FytCan.get("9:$what") ?: "لم تصل للمعالج")
    } catch (e: Throwable) {
        val t = (e as? java.lang.reflect.InvocationTargetException)?.targetException ?: e
        android.util.Log.getStackTraceString(t).take(2500)
    }

    /** توقيعات الصنف (لمعرفة الدوال المتاحة) */
    fun methods(): String = try {
        val c = Class.forName("android.tw.john.TWUtil")
        (c.declaredConstructors.map { "ctor(" + it.parameterTypes.joinToString { p -> p.simpleName } + ")" } +
            c.declaredMethods.map { java.lang.reflect.Modifier.toString(it.modifiers) + " " + it.name + "(" + it.parameterTypes.joinToString { p -> p.simpleName } + "):" + it.returnType.simpleName } +
            c.declaredFields.map { f -> "field " + java.lang.reflect.Modifier.toString(f.modifiers) + " " + f.type.simpleName + " " + f.name + try { f.isAccessible = true; "=" + (if (java.lang.reflect.Modifier.isStatic(f.modifiers)) f.get(null) else if (tw != null) f.get(tw) else "?") } catch (_: Throwable) { "" } }
        ).sorted().joinToString("\n")
    } catch (e: Throwable) { "غير موجود: ${e.javaClass.simpleName}" }

    fun parseIds(s: String): List<Int> {
        val out = ArrayList<Int>()
        for (p in s.split(',', ' ').filter { it.isNotBlank() }) {
            val r = p.split('-')
            val a = r[0].toInt(16); val b = if (r.size > 1) r[1].toInt(16) else a
            if (b - a > 65535 || a < 0 || b > 0xffff) continue
            for (i in a..b) out.add(i)
        }
        return out
    }
}
