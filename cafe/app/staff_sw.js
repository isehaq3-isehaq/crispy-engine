/* عامل الخدمة لإشعارات الموظفين: يُظهر الإشعار من أعلى الشاشة حتى لو النظام مغلق */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (e) {
  var d = {};
  try { d = e.data ? e.data.json() : {}; } catch (x) { d = { title: 'إشعار جديد', body: e.data ? e.data.text() : '' }; }
  var title = d.title || '🔔 إشعار من نظام المقهى';
  e.waitUntil(self.registration.showNotification(title, {
    body: d.body || '',
    tag: d.tag || 'staff',
    renotify: true,
    requireInteraction: !!d.require,
    actions: Array.isArray(d.actions) ? d.actions.slice(0, 2) : [],
    icon: 'logo_cup.png',
    badge: 'logo_cup.png',
    dir: 'rtl',
    lang: 'ar',
    vibrate: [200, 100, 200],
    data: { url: d.url || 'my_schedule.php', claim: d.claim_url || '' }
  }));
});

self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var dd = e.notification.data || {};
  // ✋ زر «قبول» في إشعار طلب الطاولة يفتح رابط القبول مباشرة
  var url = new URL((e.action === 'claim' && dd.claim) ? dd.claim : (dd.url || 'my_schedule.php'), self.registration.scope).href;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
    for (var i = 0; i < list.length; i++) {
      if (list[i].url.indexOf(self.registration.scope) === 0 && 'focus' in list[i]) { list[i].navigate(url); return list[i].focus(); }
    }
    return self.clients.openWindow(url);
  }));
});
