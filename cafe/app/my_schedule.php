<?php
// 📅 دوامي: جدول دوام الموظف المعتمد + تفعيل الإشعارات على جواله
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/staff_schedule_lib.php';
require_once __DIR__ . '/loyalty_layout.php';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
ss_ensure($pdo);
$uid = (int)$_SESSION['user_id'];
$emp = ss_employee_for_user($pdo, $uid);
$thisWeek = ss_week_start(date('Y-m-d'));
$weeks = [$thisWeek, date('Y-m-d', strtotime($thisWeek . ' +7 days'))];
if (!empty($_GET['week'])) { $w = ss_week_start((string)$_GET['week']); if (!in_array($w, $weeks, true)) $weeks[] = $w; }
$branches = ss_branches($pdo);

// آخر الإشعارات (وتُعلَّم كمقروءة)
$st = $pdo->prepare('SELECT id, kind, title, body, created_at, seen_at FROM staff_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 8');
$st->execute([$uid]);
$notes = $st->fetchAll(PDO::FETCH_ASSOC);
$pdo->prepare('UPDATE staff_notifications SET seen_at = ? WHERE user_id = ? AND seen_at IS NULL')->execute([ss_now(), $uid]);

lp_head('📅 دوامي', '<link rel="manifest" href="staff_manifest.json"><meta name="theme-color" content="#0F754C"><meta name="apple-mobile-web-app-capable" content="yes"><link rel="apple-touch-icon" href="logo_cup.png"><style>
.wk{border:1px solid var(--pos-border);border-radius:12px;overflow:hidden;margin-bottom:6px}
.wk .r{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border-top:1px solid var(--pos-border);font-size:14px}
.wk .r:first-child{border-top:0}.wk .r.today{background:#ECFDF5}.wk .r b{min-width:110px}
.tg{display:inline-block;border-radius:20px;padding:3px 10px;font-weight:700;font-size:12.5px;margin-inline-start:4px}
.tg.m{background:#FEF3C7;color:#92400E}.tg.e{background:#E0E7FF;color:#3730A3}.tg.o{background:#F3F4F6;color:#4B5563}
.pushbox{border:2px dashed #A7F3D0;background:#F0FDF4;border-radius:14px;padding:14px;line-height:1.9}
.nt{border-right:4px solid #0F754C;background:#fff;border-radius:10px;padding:8px 12px;margin-bottom:8px;border:1px solid var(--pos-border)}
.nt.reminder{border-right:4px solid #D97706}.nt.change{border-right:4px solid #1D4ED8}
</style>');
lp_head_end();
?>
<div class="grid">
  <div>
    <?php if (!$emp): ?>
      <div class="card"><div class="alert err">حسابك غير مرتبط بموظف في «طاقم الموظفين»، لذلك لا يظهر لك جدول. اطلب من المدير ربط حسابك.</div></div>
    <?php else:
      $eid = (int)$emp['id'];
      foreach ($weeks as $w):
        $found = false;
        foreach ([(int)$emp['assigned_branch_id'], (int)$emp['branch_id']] as $b) {
          $s = ss_load($pdo, $b, $w);
          if ($s && $s['approved']) { $found = $s; $fb = $b; break; }
        }
        $we = date('Y-m-d', strtotime($w . ' +6 days'));
    ?>
      <div class="card">
        <h2>🗓️ <?= $w === $thisWeek ? 'هذا الأسبوع' : 'الأسبوع القادم' ?> <span style="font-weight:500;color:#888;font-size:12.5px">(<?= date('j/n', strtotime($w)) ?> – <?= date('j/n', strtotime($we)) ?>)</span></h2>
        <?php if (!$found): ?>
          <div class="muted">لم يُعتمد جدول هذا الأسبوع بعد. سيصلك إشعار فور اعتماده.</div>
        <?php else: $shifts = $found['shifts']; ?>
          <div class="wk">
          <?php for ($i = 0; $i < 7; $i++): $date = date('Y-m-d', strtotime($w . " +$i days")); $tags = '';
            foreach (['m', 'e', 'o'] as $k) if (in_array($eid, $found['approved'][$i][$k] ?? [], true)) {
              $txt = $k === 'o' ? '🏖️ إجازة' : (SS_KINDS[$k] . ' ' . ss_time_ar($shifts[$k]['from']) . ' – ' . ss_time_ar($shifts[$k]['to']));
              $tags .= '<span class="tg ' . $k . '">' . $h($txt) . '</span>';
            } ?>
            <div class="r<?= $date === date('Y-m-d') ? ' today' : '' ?>"><b><?= SS_DAYS[$i] ?> <span style="font-weight:500;color:#888"><?= date('j/n', strtotime($date)) ?></span></b><span><?= $tags ?: '<span style="color:#bbb">—</span>' ?></span></div>
          <?php endfor; ?>
          </div>
          <div class="muted" style="font-size:12px">الفرع: <?= $h($branches[$fb] ?? '') ?> · اعتمده: <?= $h($found['approved_by_name'] ?? '') ?></div>
        <?php endif; ?>
      </div>
    <?php endforeach; endif; ?>
  </div>
  <div>
    <div class="card">
      <h2>🔔 الإشعارات على هذا الجهاز</h2>
      <div class="pushbox">
        <div id="pushState">جاري الفحص...</div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
          <button class="btn green" id="btnPushOn" style="display:none">🔔 تفعيل الإشعارات</button>
          <button class="btn ghost" id="btnPushTest" style="display:none">📨 إرسال إشعار تجريبي</button>
          <button class="btn ghost" id="btnPushOff" style="display:none">🔕 إيقاف على هذا الجهاز</button>
        </div>
        <div id="iosHint" class="muted" style="display:none;margin-top:10px;font-size:12.5px">
          📱 <b>على الآيفون:</b> افتح هذه الصفحة من Safari ← زر المشاركة <b>⬆️</b> ← «إضافة إلى الشاشة الرئيسية»، ثم افتح «دوامي» من أيقونته واضغط «تفعيل الإشعارات».
        </div>
      </div>
      <div class="muted" style="margin-top:8px;font-size:12.5px">بعد التفعيل يصلك جدول دوامك عند اعتماده، وتذكير قبل كل دوام بيوم — ينزل من أعلى الشاشة حتى لو النظام مغلق.</div>
    </div>
    <div class="card">
      <h2>📬 آخر الإشعارات</h2>
      <?php if (!$notes): ?><div class="muted">لا توجد إشعارات بعد.</div><?php endif; ?>
      <?php foreach ($notes as $n): ?>
        <div class="nt <?= $h($n['kind']) ?>"><b style="font-size:13.5px"><?= $h($n['title']) ?></b><?= $n['seen_at'] ? '' : ' <span class="pill gold">جديد</span>' ?><div class="muted" style="font-size:12.5px"><?= $h($n['body']) ?></div><div style="font-size:11px;color:#aaa"><?= $h(substr($n['created_at'], 0, 16)) ?></div></div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php
lp_foot('<script>window.SSP={csrf:' . json_encode($_SESSION['csrf_token']) . '};</script><script>
(function(){
var st=document.getElementById("pushState"),on=document.getElementById("btnPushOn"),off=document.getElementById("btnPushOff"),test=document.getElementById("btnPushTest");
var ios=/iPhone|iPad|iPod/.test(navigator.userAgent),standalone=window.navigator.standalone||window.matchMedia("(display-mode: standalone)").matches;
function post(d){d.csrf=SSP.csrf;return fetch("staff_notify.php",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json"},body:JSON.stringify(d)}).then(function(r){return r.json();});}
function b64(k){var s=k.replace(/-/g,"+").replace(/_/g,"/");s+="===".slice((s.length+3)%4);var r=atob(s),a=new Uint8Array(r.length);for(var i=0;i<r.length;i++)a[i]=r.charCodeAt(i);return a;}
function show(t,a,b,c){st.innerHTML=t;on.style.display=a?"":"none";test.style.display=b?"":"none";off.style.display=c?"":"none";}
function check(){
  if(!("serviceWorker" in navigator)||!("PushManager" in window)||!window.Notification){
    if(ios&&!standalone){show("⚠️ لتصلك الإشعارات على الآيفون يجب إضافة الصفحة للشاشة الرئيسية أولاً.");document.getElementById("iosHint").style.display="";}
    else show("⚠️ هذا المتصفح لا يدعم الإشعارات. استخدم Chrome على أندرويد، أو Safari على الآيفون بعد إضافة الصفحة للشاشة الرئيسية.");return;}
  if(Notification.permission==="denied"){show("🚫 الإشعارات محظورة لهذا الموقع. افتح إعدادات المتصفح ← الإشعارات ← اسمح لهذا الموقع، ثم حدّث الصفحة.");return;}
  navigator.serviceWorker.register("staff_sw.js").then(function(reg){return reg.pushManager.getSubscription();}).then(function(sub){
    if(sub&&Notification.permission==="granted"){var j=sub.toJSON();post({a:"subscribe",endpoint:j.endpoint,keys:j.keys});show("✅ الإشعارات <b>مفعّلة</b> على هذا الجهاز.",false,true,true);}
    else show("🔕 الإشعارات غير مفعّلة على هذا الجهاز.",true);
  }).catch(function(){show("🔕 الإشعارات غير مفعّلة على هذا الجهاز.",true);});
}
on.onclick=function(){
  on.disabled=true;
  Notification.requestPermission().then(function(p){
    if(p!=="granted"){on.disabled=false;check();return;}
    return Promise.all([navigator.serviceWorker.register("staff_sw.js").then(function(){return navigator.serviceWorker.ready;}),fetch("staff_notify.php?a=key",{credentials:"same-origin"}).then(function(r){return r.json();})])
    .then(function(x){return x[0].pushManager.subscribe({userVisibleOnly:true,applicationServerKey:b64(x[1].key)});})
    .then(function(sub){var j=sub.toJSON();return post({a:"subscribe",endpoint:j.endpoint,keys:j.keys});})
    .then(function(r){on.disabled=false;if(r&&r.ok){check();post({a:"test"});}else{st.textContent=(r&&r.msg)||"تعذّر التفعيل";}});
  }).catch(function(e){on.disabled=false;st.textContent="تعذّر التفعيل: "+(e&&e.message?e.message:"");});
};
test.onclick=function(){test.disabled=true;post({a:"test"}).then(function(r){test.disabled=false;alert(r.msg||"تم");});};
off.onclick=function(){navigator.serviceWorker.ready.then(function(reg){return reg.pushManager.getSubscription();}).then(function(sub){if(!sub)return;var ep=sub.endpoint;return sub.unsubscribe().then(function(){return post({a:"unsubscribe",endpoint:ep});});}).then(check);};
if(ios&&!standalone)document.getElementById("iosHint").style.display="";
check();
})();
</script>');
