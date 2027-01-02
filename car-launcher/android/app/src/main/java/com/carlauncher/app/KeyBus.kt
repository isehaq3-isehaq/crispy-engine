package com.carlauncher.app

import org.json.JSONArray

/** أحداث أزرار المقود (من صندوق CAN أو مفاتيح أندرويد) تقرأها الواجهة بالتسلسل */
object KeyBus {
    private val buf = ArrayDeque<Pair<Int, String>>()
    @Volatile private var seq = 0

    @Synchronized fun push(id: String) {
        seq++; buf.addLast(seq to id)
        while (buf.size > 64) buf.removeFirst()
        RemoteDiag.addLog("زر: $id")
    }

    @Synchronized fun since(s: Int): String {
        val a = JSONArray()
        for ((n, id) in buf) if (n > s) a.put(JSONArray().put(n).put(id))
        return a.toString()
    }

    fun last(): Int = seq
}
