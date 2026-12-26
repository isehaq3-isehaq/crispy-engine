<?php
// 🔔 شريط إشعارات الموظف (ينزل من أعلى الصفحة) — يُضمَّن من القائمة الجانبية في كل صفحات النظام
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'staff_notify_widget.php') { http_response_code(404); exit; }
if (empty($_SESSION['user_id']) || defined('SS_WIDGET_DONE')) return;
define('SS_WIDGET_DONE', 1);
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
?>
<style>
#ssNotifStack{position:fixed;top:10px;left:50%;transform:translateX(-50%);z-index:2147483000;display:flex;flex-direction:column;gap:8px;width:min(440px,94vw);pointer-events:none;font-family:'Tajawal',Tahoma,sans-serif;direction:rtl}
.ss-nt{pointer-events:auto;background:#fff;border-radius:16px;box-shadow:0 12px 34px rgba(0,0,0,.22);padding:12px 14px;border-right:6px solid #0F754C;transform:translateY(-140%);opacity:0;transition:transform .45s cubic-bezier(.2,.9,.3,1.2),opacity .3s}
.ss-nt.in{transform:translateY(0);opacity:1}
.ss-nt.k-reminder{border-right-color:#D97706}.ss-nt.k-change{border-right-color:#1D4ED8}
.ss-nt.k-inv_low{border-right-color:#F5A524}.ss-nt.k-inv_out{border-right-color:#B82929}.ss-nt.k-prep{border-right-color:#1D4ED8}.ss-nt.k-prep_done{border-right-color:#0F754C}
.ss-nt .b{white-space:pre-line}
.ss-nt .h{display:flex;justify-content:space-between;align-items:center;gap:8px}
.ss-nt .t{font-weight:800;font-size:14.5px;color:#111}
.ss-nt .x{border:0;background:none;font-size:18px;color:#999;cursor:pointer;line-height:1}
.ss-nt .b{font-size:13px;color:#374151;line-height:1.7;margin-top:3px}
.ss-nt .a{display:flex;gap:8px;margin-top:8px}
.ss-nt .a a,.ss-nt .a button{border:0;border-radius:9px;padding:6px 12px;font-weight:700;font-size:12.5px;cursor:pointer;text-decoration:none;font-family:inherit}
.ss-nt .a a{background:#0F754C;color:#fff}.ss-nt .a button{background:#F3F4F6;color:#374151}
</style>
<div id="ssNotifStack"></div>
<script>
(function () {
  var CSRF = <?php echo json_encode($_SESSION['csrf_token']); ?>;
  var shown = {};
  var INV = { inv_low: 1, inv_out: 1, prep: 1, prep_done: 1 };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function post(d) { d.csrf = CSRF; return fetch('staff_notify.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(d) }).then(function (r) { return r.json(); }).catch(function () { return {}; }); }
  function chime() { try { var C = window.AudioContext || window.webkitAudioContext; if (!C) return; var c = new C(); [660, 880].forEach(function (f, i) { var o = c.createOscillator(), g = c.createGain(); o.type = 'sine'; o.frequency.value = f; g.gain.setValueAtTime(0.0001, c.currentTime + i * 0.18); g.gain.exponentialRampToValueAtTime(0.08, c.currentTime + i * 0.18 + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, c.currentTime + i * 0.18 + 0.35); o.connect(g); g.connect(c.destination); o.start(c.currentTime + i * 0.18); o.stop(c.currentTime + i * 0.18 + 0.4); }); } catch (e) {} }
  function dismiss(el, id) { el.classList.remove('in'); setTimeout(function () { el.remove(); }, 400); post({ a: 'seen', ids: [id] }); }
  function show(n) {
    if (shown[n.id]) return; shown[n.id] = 1;
    var st = document.getElementById('ssNotifStack'); if (!st) return;
    var el = document.createElement('div'); el.className = 'ss-nt k-' + esc(n.kind);
    el.innerHTML = '<div class="h"><div class="t" dir="auto">' + esc(n.title) + '</div><button class="x" title="إغلاق">×</button></div>'
      + '<div class="b" dir="auto">' + esc(n.body) + '</div>'
      + '<div class="a"><a href="' + esc(n.url || 'my_schedule.php') + '">' + (INV[n.kind] ? '↗ ' + esc(n.open || 'فتح') : '📅 عرض دوامي') + '</a><button type="button">تم ✓</button></div>';
    el.querySelector('.x').onclick = function () { dismiss(el, n.id); };
    el.querySelector('.a button').onclick = function () { dismiss(el, n.id); };
    el.querySelector('.a a').addEventListener('click', function () { post({ a: 'seen', ids: [n.id] }); });
    st.appendChild(el); requestAnimationFrame(function () { el.classList.add('in'); });
  }
  function poll() {
    fetch('staff_notify.php?a=unseen', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !d.items) return; var fresh = false;
      d.items.slice().reverse().forEach(function (n) { if (!shown[n.id]) { fresh = true; show(n); } });
      if (fresh) chime();
    }).catch(function () {});
  }
  // إن كان الموظف فعّل الإشعارات سابقاً على هذا الجهاز: نجدّد الاشتراك بهدوء (بدون سؤال)
  function resync() {
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !window.Notification || Notification.permission !== 'granted') return;
    navigator.serviceWorker.register('staff_sw.js').then(function (reg) {
      return reg.pushManager.getSubscription().then(function (sub) {
        if (sub) return sub;
        return fetch('staff_notify.php?a=key', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (k) {
          if (!k.key) return null; var s = k.key.replace(/-/g, '+').replace(/_/g, '/'); s += '==='.slice((s.length + 3) % 4);
          var raw = atob(s), arr = new Uint8Array(raw.length); for (var i = 0; i < raw.length; i++) arr[i] = raw.charCodeAt(i);
          return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: arr });
        });
      });
    }).then(function (sub) { if (sub) { var j = sub.toJSON(); post({ a: 'subscribe', endpoint: j.endpoint, keys: j.keys }); } }).catch(function () {});
  }
  window.ssNotifyPoll = poll;
  setTimeout(poll, 2500); setInterval(poll, 60000);
  setTimeout(resync, 4000);
})();
</script>
