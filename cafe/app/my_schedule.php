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
ss_swap_ensure($pdo);
$uid = (int)$_SESSION['user_id'];
$emp = ss_employee_for_user($pdo, $uid);

// ───── 🔄 تغيير الشفت: إرسال طلب / قبول تغطية / إلغاء ─────
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($in['csrf'] ?? ''))) { echo json_encode(['ok' => false, 'msg' => 'انتهت الجلسة، حدّث الصفحة.'], JSON_UNESCAPED_UNICODE); exit; }
    if (!$emp) { echo json_encode(['ok' => false, 'msg' => 'حسابك غير مرتبط بموظف.'], JSON_UNESCAPED_UNICODE); exit; }
    $act = (string)($in['act'] ?? '');
    $keys = array_map('strval', (array)($in['slots'] ?? []));
    if ($act === 'swap_create') $r = ss_swap_create($pdo, $emp, $uid, $keys, (string)($in['note'] ?? ''));
    elseif ($act === 'swap_offer') {
        $rq = ss_swap_get($pdo, (int)($in['id'] ?? 0));
        $r = ($rq && in_array((int)$rq['branch_id'], ss_emp_branches($emp), true)) ? ss_swap_offer($pdo, (int)$rq['id'], $emp, $uid, $keys) : ['ok' => false, 'msg' => 'الطلب غير موجود.'];
    }
    elseif ($act === 'swap_cancel') $r = ss_swap_cancel($pdo, (int)($in['id'] ?? 0), (int)$emp['id']);
    else $r = ['ok' => false];
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}
// 🍽️ طلب طاولة من إشعار الجوال: عرضه وقبوله («✋ قبول»). أول من يقبل يُسجَّل والبقية يرون اسمه
$tblCard = null;
if (!empty($_GET['table_order']) && is_file(__DIR__ . '/table_order_lib.php')) {
    require_once __DIR__ . '/table_order_lib.php';
    to_ensure($pdo);
    $toId = (int)$_GET['table_order'];
    $st = $pdo->prepare('SELECT id, branch_id, table_number, customer_name, total_amount, cart_details, status, created_at, claimed_by_user, claimed_by_name FROM online_orders WHERE id = ? AND table_number > 0 LIMIT 1');
    $st->execute([$toId]);
    $tblCard = $st->fetch(PDO::FETCH_ASSOC) ?: ['missing' => 1];
    $isMgr = in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true);
    if (empty($tblCard['missing']) && !$isMgr && (!$emp || !in_array((int)$tblCard['branch_id'], ss_emp_branches($emp), true))) $tblCard = ['missing' => 1];
    if (empty($tblCard['missing']) && !empty($_GET['claim'])) {
        $myName = (string)($emp['name'] ?? '');
        if ($myName === '') { $q = $pdo->prepare('SELECT COALESCE(NULLIF(full_name, \'\'), username) FROM users WHERE id = ?'); $q->execute([$uid]); $myName = (string)$q->fetchColumn(); }
        $r = to_claim($pdo, $toId, $uid, $myName !== '' ? $myName : 'موظف');
        $_SESSION['tbl_claim_msg'] = $r['ok'] ? '✅ قبلت طلب الطاولة ' . (int)$tblCard['table_number'] . ' — جهّزه وخدِم الزبون' : ($r['msg'] ?? 'تعذر القبول');
        header('Location: my_schedule.php?table_order=' . $toId); exit;
    }
}
$tblMsg = $_SESSION['tbl_claim_msg'] ?? ''; unset($_SESSION['tbl_claim_msg']);
$thisWeek = ss_week_start(date('Y-m-d'));
$weeks = [$thisWeek, date('Y-m-d', strtotime($thisWeek . ' +7 days'))];
if (!empty($_GET['week'])) { $w = ss_week_start((string)$_GET['week']); if (!in_array($w, $weeks, true)) $weeks[] = $w; }
$branches = ss_branches($pdo);

// آخر الإشعارات (وتُعلَّم كمقروءة)
$st = $pdo->prepare('SELECT id, kind, title, body, created_at, seen_at FROM staff_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 8');
$st->execute([$uid]);
$notes = $st->fetchAll(PDO::FETCH_ASSOC);
$pdo->prepare('UPDATE staff_notifications SET seen_at = ? WHERE user_id = ? AND seen_at IS NULL')->execute([ss_now(), $uid]);

// طلباتي + طلبات زملائي المفتوحة التي أقدر أغطيها
$myReqs = []; $colReqs = []; $pendSlots = [];
if ($emp) {
    $st = $pdo->prepare("SELECT * FROM staff_swap_requests WHERE requester_emp_id = ? AND (status = 'open' OR decided_at >= ?) ORDER BY id DESC LIMIT 6");
    $st->execute([(int)$emp['id'], date('Y-m-d H:i:s', strtotime('-7 days'))]);
    $myReqs = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($myReqs as $r) if ($r['status'] === 'open') foreach (json_decode($r['slots_json'], true) ?: [] as $sl) $pendSlots[ss_slot_key($sl['d'], $sl['k'])] = 1;
    $br = ss_emp_branches($emp);
    if ($br) {
        $st = $pdo->query("SELECT * FROM staff_swap_requests WHERE status = 'open' AND requester_emp_id <> " . (int)$emp['id'] . " AND branch_id IN (" . implode(',', array_map('intval', $br)) . ") ORDER BY id");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $free = ss_swap_free_slots($pdo, $r, (int)$emp['id']);
            if (!$free) continue;
            $mine = $pdo->prepare('SELECT slot FROM staff_swap_offers WHERE request_id = ? AND emp_id = ?');
            $mine->execute([(int)$r['id'], (int)$emp['id']]);
            $r['free'] = $free; $r['offered'] = array_flip($mine->fetchAll(PDO::FETCH_COLUMN));
            $colReqs[] = $r;
        }
    }
}

lp_head('📅 دوامي', '<link rel="manifest" href="staff_manifest.json"><meta name="theme-color" content="#0F754C"><meta name="apple-mobile-web-app-capable" content="yes"><link rel="apple-touch-icon" href="logo_cup.png"><style>
.wk{border:1px solid var(--pos-border);border-radius:12px;overflow:hidden;margin-bottom:6px}
.wk .r{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border-top:1px solid var(--pos-border);font-size:14px}
.wk .r:first-child{border-top:0}.wk .r.today{background:#ECFDF5}.wk .r b{min-width:110px}
.tg{display:inline-block;border-radius:20px;padding:3px 10px;font-weight:700;font-size:12.5px;margin-inline-start:4px}
.tg.m{background:#FEF3C7;color:#92400E}.tg.e{background:#E0E7FF;color:#3730A3}.tg.o{background:#F3F4F6;color:#4B5563}
.nt{border-right:4px solid #0F754C;background:#fff;border-radius:10px;padding:8px 12px;margin-bottom:8px;border:1px solid var(--pos-border)}
.nt.reminder{border-right:4px solid #D97706}.nt.change{border-right:4px solid #1D4ED8}.nt.swap{border-right:4px solid #7C3AED}
.tg.sel{cursor:pointer;user-select:none;border:2px solid transparent}.tg.sel:hover{border-color:#93C5FD}
.tg.sel.on{border-color:#DC2626;box-shadow:0 0 0 2px #FECACA;background:#FEE2E2;color:#991B1B}.tg.sel.on::before{content:"🔄 "}
.tg.pend{outline:2px dashed #A78BFA}
#swBar{position:fixed;bottom:14px;left:50%;transform:translateX(-50%);z-index:900;background:#1E293B;color:#fff;border-radius:16px;padding:10px 14px;box-shadow:0 10px 30px rgba(0,0,0,.3);display:none;gap:8px;align-items:center;flex-wrap:wrap;width:min(560px,94vw)}
#swBar input{flex:1;min-width:140px;border:0;border-radius:10px;padding:8px 10px;font-family:inherit}
.swc{border:1px solid var(--pos-border);border-radius:12px;padding:10px 12px;margin-bottom:9px}
.swc.mine{border-right:4px solid #7C3AED;background:#FAF5FF}.swc.col{border-right:4px solid #1D4ED8;background:#F8FAFF}
.swk{display:flex;align-items:center;gap:6px;background:#fff;border:1px solid #C7D2FE;border-radius:10px;padding:6px 9px;margin-top:5px;font-size:13px;cursor:pointer}
.swk.done{opacity:.6;cursor:default}
</style>');
lp_head_end();
?>
<div class="grid">
  <div>
    <?php if ($tblCard): ?>
    <div class="card" style="border:2px solid #0F754C">
      <?php if ($tblMsg !== ''): ?><div class="alert <?php echo strpos($tblMsg, '✅') === 0 ? 'ok' : 'err'; ?>" style="margin-bottom:10px"><?php echo $h($tblMsg); ?></div><?php endif; ?>
      <?php if (!empty($tblCard['missing'])): ?>
        <div class="alert err">طلب الطاولة غير موجود أو ليس من فرعك.</div>
      <?php else:
        $items = json_decode((string)$tblCard['cart_details'], true) ?: [];
        $done = in_array($tblCard['status'], ['completed', 'cancelled'], true); ?>
        <h3 style="margin:0 0 6px">🍽️ طاولة <?php echo (int)$tblCard['table_number']; ?> — طلب #<?php echo (int)$tblCard['id']; ?></h3>
        <div style="color:#64748B;font-size:13px;margin-bottom:8px">⏱️ منذ <?php echo max(0, (int)floor((time() - strtotime($tblCard['created_at'])) / 60)); ?> دقيقة · <?php echo $h($tblCard['customer_name']); ?></div>
        <ul style="margin:0 0 10px;padding-inline-start:18px;line-height:1.8">
          <?php foreach ($items as $ci): ?><li><?php echo (int)($ci['quantity'] ?? $ci['qty'] ?? 1); ?> × <?php echo $h($ci['product_name'] ?? ''); ?><?php if (!empty($ci['vessel_name']) && $ci['vessel_name'] !== 'بدون وعاء'): ?> <small>(🥤 <?php echo $h($ci['vessel_name']); ?>)</small><?php endif; ?></li><?php endforeach; ?>
        </ul>
        <?php if ($done): ?>
          <div class="alert err">هذا الطلب منتهٍ أو ملغى.</div>
        <?php elseif (!empty($tblCard['claimed_by_user'])): ?>
          <div class="alert ok"><?php echo (int)$tblCard['claimed_by_user'] === $uid ? '✋ أنت قبلت هذا الطلب' : '✋ قبله ' . $h($tblCard['claimed_by_name']); ?></div>
        <?php else: ?>
          <a href="my_schedule.php?table_order=<?php echo (int)$tblCard['id']; ?>&amp;claim=1" style="display:block;text-align:center;background:#0F754C;color:#fff;border-radius:12px;padding:13px;font-weight:bold;font-size:17px;text-decoration:none">✋ قبول — أنا أخدم الطاولة</a>
        <?php endif; ?>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (!$emp): ?>
      <?php if (in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true)): ?>
      <div class="card"><div class="alert ok">👔 حسابك إداري وغير مدرج في جدول الدوام. فعّل الإشعارات من الصندوق المجاور ليصلك إشعار عند رفع أي جدول للاعتماد — وجدول الدوام تديره من <a href="staff_schedule.php">«تنسيق دوام الموظفين»</a>.</div></div>
      <?php else: ?>
      <div class="card"><div class="alert err">حسابك غير مرتبط بموظف في «طاقم الموظفين»، لذلك لا يظهر لك جدول. اطلب من المدير ربط حسابك.</div></div>
      <?php endif; ?>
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
              $sel = $k !== 'o' && $date >= date('Y-m-d');
              $skey = ss_slot_key($date, $k);
              $tags .= $sel
                ? '<span class="tg ' . $k . ' sel' . (isset($pendSlots[$skey]) ? ' pend' : '') . '" data-slot="' . $h($skey) . '" data-label="' . $h(ss_slot_label($date, $k)) . '" title="اضغط لتحديده لطلب تغيير الشفت">' . $h($txt) . '</span>'
                : '<span class="tg ' . $k . '">' . $h($txt) . '</span>';
            } ?>
            <div class="r<?= $date === date('Y-m-d') ? ' today' : '' ?>"><b><?= SS_DAYS[$i] ?> <span style="font-weight:500;color:#888"><?= date('j/n', strtotime($date)) ?></span></b><span><?= $tags ?: '<span style="color:#bbb">—</span>' ?></span></div>
          <?php endfor; ?>
          </div>
          <div class="muted" style="font-size:12px">الفرع: <?= $h($branches[$fb] ?? '') ?> · اعتمده: <?= $h($found['approved_by_name'] ?? '') ?></div>
        <?php endif; ?>
      </div>
    <?php endforeach; endif; ?>
    <?php if ($emp): ?>
    <div class="card" id="swaps">
      <h2>🔄 تغيير الشفت</h2>
      <div class="muted" style="font-size:12.5px;margin-bottom:8px">لطلب تغيير: اضغط على مربع الشفت (أو أكثر) في جدولك أعلاه ← اكتب السبب ← «إرسال طلب التغيير». يصل الطلب لزملائك غير المداومين في ذلك الوقت، وبعد قبول أحدهم يعتمده المدير.</div>
      <?php if ($colReqs): ?><h3 style="font-size:14px;margin:6px 0">🙋 زملاء يحتاجون بديلاً</h3><?php endif; ?>
      <?php foreach ($colReqs as $r): ?>
        <div class="swc col" data-id="<?= (int)$r['id'] ?>">
          <b>👤 <?= $h($r['requester_name']) ?></b> يطلب بديلاً<?= $r['note'] ? ' — <span class="muted">«' . $h($r['note']) . '»</span>' : '' ?>
          <div class="muted" style="font-size:12px">اختر الأوقات التي تقدر تغطيها (ليس عندك فيها دوام):</div>
          <?php foreach ($r['free'] as $f): $done = isset($r['offered'][$f['key']]); ?>
            <label class="swk<?= $done ? ' done' : '' ?>"><input type="checkbox" value="<?= $h($f['key']) ?>"<?= $done ? ' checked disabled' : '' ?>> <?= $h($f['label']) ?><?= $f['off'] ? ' <span class="tg o">إجازتك</span>' : '' ?><?= !empty($f['dbl']) ? ' <span style="color:#B45309;font-size:11.5px">⚠️ عندك الشفت الآخر نفس اليوم</span>' : '' ?><?= $done ? ' <span class="pill gold">✔ قبلتها</span>' : '' ?></label>
          <?php endforeach; ?>
          <?php if (count($r['offered']) < count($r['free'])): ?><button class="btn green" type="button" style="margin-top:8px" onclick="swOffer(<?= (int)$r['id'] ?>)">✋ أقبل التغطية</button><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($myReqs): ?><h3 style="font-size:14px;margin:10px 0 6px">📨 طلباتي</h3><?php endif; ?>
      <?php foreach ($myReqs as $r): $offers = ss_swap_offers($pdo, (int)$r['id']); $res = json_decode((string)$r['result_json'], true) ?: []; ?>
        <div class="swc mine">
          <b><?= ss_swap_status_ar($r['status']) ?></b> <span class="muted" style="font-size:11.5px"><?= $h(substr($r['created_at'], 5, 11)) ?></span>
          <?php foreach (json_decode($r['slots_json'], true) ?: [] as $sl): $key = ss_slot_key($sl['d'], $sl['k']);
            $who = array_column(array_filter($offers, fn($o) => $o['slot'] === $key), 'emp_name'); ?>
            <div style="font-size:13px;margin-top:4px">• <?= $h(ss_slot_label($sl['d'], $sl['k'])) ?> — <?= $who ? '🤝 ' . $h(implode('، ', $who)) : '<span class="muted">⏳ لم يقبل أحد بعد</span>' ?></div>
          <?php endforeach; ?>
          <?php foreach ($res['done'] ?? [] as $d): ?><div style="font-size:12.5px;color:#065F46">✅ <?= $h($d['label']) ?> ← <?= $h($d['name']) ?></div><?php endforeach; ?>
          <?php if ($r['decided_by_name']): ?><div class="muted" style="font-size:11.5px"><?= $h($r['decided_by_name']) ?></div><?php endif; ?>
          <?php if ($r['status'] === 'open'): ?><div class="muted" style="font-size:12px;margin-top:4px"><?= $offers ? '⏳ بانتظار اعتماد المدير' : '⏳ بانتظار قبول زميل' ?> · <a href="#" onclick="swCancel(<?= (int)$r['id'] ?>);return false" style="color:#B91C1C">إلغاء الطلب</a></div><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (!$colReqs && !$myReqs): ?><div class="muted" style="font-size:12.5px">لا توجد طلبات حالياً.</div><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
  <div>
    <div class="card">
      <h2>🔔 الإشعارات على هذا الجهاز</h2>
      <?= ss_push_box_html() ?>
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
?>
<div id="swBar"><b id="swCnt"></b><input id="swNote" maxlength="200" placeholder="السبب (اختياري)"><button class="btn green" type="button" id="swSend">📨 إرسال طلب التغيير</button><button class="btn ghost" type="button" id="swClr" style="background:#334155;color:#fff">✕</button></div>
<?php
lp_foot(ss_push_box_js($_SESSION['csrf_token']) . <<<'JS'
<script>
(function(){
function post(d){d.csrf=SSP.csrf;return fetch("my_schedule.php",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json"},body:JSON.stringify(d)}).then(function(r){return r.json();});}
var bar=document.getElementById("swBar"),sel={};
function upd(){var n=Object.keys(sel).length;bar.style.display=n?"flex":"none";document.getElementById("swCnt").textContent="🔄 "+n+" شفت محدد";}
document.querySelectorAll(".tg.sel").forEach(function(t){t.addEventListener("click",function(){
  if(t.classList.contains("pend")){alert("هذا الشفت عليه طلب تغيير مفتوح.");return;}
  var k=t.dataset.slot;if(sel[k]){delete sel[k];t.classList.remove("on");}else{sel[k]=t.dataset.label;t.classList.add("on");}upd();});});
document.getElementById("swClr").onclick=function(){sel={};document.querySelectorAll(".tg.sel.on").forEach(function(t){t.classList.remove("on");});upd();};
document.getElementById("swSend").onclick=function(){
  var ks=Object.keys(sel);if(!ks.length)return;
  if(!confirm("إرسال طلب تغيير:\n• "+ks.map(function(k){return sel[k];}).join("\n• ")+"\n\nسيصل لزملائك غير المداومين في هذه الأوقات."))return;
  this.disabled=true;var b=this;
  post({act:"swap_create",slots:ks,note:document.getElementById("swNote").value}).then(function(j){alert(j.msg||"تم");if(j.ok)location.hash="swaps",location.reload();else b.disabled=false;}).catch(function(){alert("تعذّر الاتصال");b.disabled=false;});
};
window.swOffer=function(id){
  var box=document.querySelector('.swc.col[data-id="'+id+'"]'),ks=[];
  box.querySelectorAll("input[type=checkbox]:checked:not(:disabled)").forEach(function(c){ks.push(c.value);});
  if(!ks.length){alert("اختر وقتاً واحداً على الأقل.");return;}
  post({act:"swap_offer",id:id,slots:ks}).then(function(j){alert(j.msg||"تم");if(j.ok)location.reload();});
};
window.swCancel=function(id){if(!confirm("إلغاء طلب تغيير الشفت؟"))return;post({act:"swap_cancel",id:id}).then(function(j){alert(j.msg||"تم");if(j.ok)location.reload();});};
})();
</script>
JS);
