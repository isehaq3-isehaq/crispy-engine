<?php
// 🗓️ تنسيق دوام الموظفين — للمدير التنفيذي ومدير الفرع فقط
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
if (empty($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true) && !cafe_page_allowed('staff_schedule'))) { header('Location: login.php'); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/staff_schedule_lib.php';
require_once __DIR__ . '/loyalty_layout.php';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
ss_ensure($pdo);
$isExec = ($_SESSION['role'] ?? '') === 'executive';
$roleAr = $isExec ? 'المدير التنفيذي' : 'مدير الفرع';
$me = (string)($_SESSION['user_name'] ?? 'المدير');
$branches = ss_branches($pdo);
$branch = (int)($_GET['branch'] ?? ($_SESSION['branch_id'] ?? array_key_first($branches)));
if (!$isExec) $branch = (int)($_SESSION['branch_id'] ?? 1);   // مدير الفرع: فرعه فقط
if (!isset($branches[$branch])) $branch = (int)array_key_first($branches);
$week = ss_week_start((string)($_GET['week'] ?? date('Y-m-d', strtotime('+1 day'))));
$employees = ss_employees($pdo, $branch);

// ───── حفظ / رفع للاعتماد / اعتماد وإرسال ─────
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($in['csrf'] ?? ''))) { echo json_encode(['ok' => false, 'msg' => 'انتهت الجلسة، حدّث الصفحة.']); exit; }
    $act = (string)($in['act'] ?? '');
    $wk = ss_week_start((string)($in['week'] ?? $week));

    if ($act === 'copy') {
        $prev = ss_load($pdo, $branch, date('Y-m-d', strtotime($wk . ' -7 days')));
        echo json_encode(['ok' => (bool)$prev, 'data' => $prev ? ss_clean_data($prev['data'], $employees) : null, 'msg' => $prev ? '' : 'لا يوجد جدول للأسبوع الماضي.'], JSON_UNESCAPED_UNICODE); exit;
    }
    if ($act === 'swap_approve' || $act === 'swap_reject') {
        $rq = ss_swap_get($pdo, (int)($in['id'] ?? 0));
        if (!$rq || (!$isExec && (int)$rq['branch_id'] !== $branch)) { echo json_encode(['ok' => false, 'msg' => 'الطلب غير موجود.'], JSON_UNESCAPED_UNICODE); exit; }
        $choice = [];
        foreach ((array)($in['choice'] ?? []) as $k => $v) $choice[(string)$k] = (int)$v;
        echo json_encode(ss_swap_decide($pdo, (int)$rq['id'], $act === 'swap_approve', $choice, $me . ' (' . $roleAr . ')'), JSON_UNESCAPED_UNICODE); exit;
    }
    if (!in_array($act, ['save', 'submit', 'approve'], true)) { echo json_encode(['ok' => false]); exit; }

    $data = ss_clean_data($in['data'] ?? [], $employees);
    $shifts = ss_default_shifts();
    foreach (['m', 'e'] as $k) foreach (['from', 'to'] as $f) {
        $v = (string)($in['shifts'][$k][$f] ?? '');
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) $shifts[$k][$f] = $v;
    }
    $remind = max(0, min(23, (int)($in['remind_hour'] ?? 20)));
    $now = ss_now();
    $who = $me . ' (' . $roleAr . ')';

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM staff_schedules WHERE branch_id = ? AND week_start = ? FOR UPDATE');
        $st->execute([$branch, $wk]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $log = $row ? (json_decode((string)$row['log_json'], true) ?: []) : [];
        $dataJson = json_encode($data);
        $shiftsJson = json_encode($shifts);
        $approvedSame = $row && $row['approved_json'] !== null && $row['approved_json'] === $dataJson && $row['shifts_json'] === $shiftsJson;
        $status = $row['status'] ?? 'draft';
        if ($act === 'save') { $status = $approvedSame ? 'approved' : ($status === 'pending' ? 'pending' : 'draft'); $log[] = [$now, '💾 حفظ — ' . $who]; }
        if ($act === 'submit') { $status = 'pending'; $log[] = [$now, '📤 رُفع للاعتماد — ' . $who]; }
        if ($act === 'approve') { $status = 'approved'; }
        if ($row && $row['status'] === 'approved' && $status === 'draft') $log[] = [$now, '✏️ عُدّل بعد الاعتماد — يحتاج إعادة اعتماد ليصل التعديل للموظفين'];
        $log = array_slice($log, -30);
        if ($row) {
            $pdo->prepare('UPDATE staff_schedules SET status = ?, data_json = ?, shifts_json = ?, remind_hour = ?, updated_at = ?, log_json = ?'
                . ($act === 'submit' ? ', submitted_by_name = ' . $pdo->quote($who) . ', submitted_at = ' . $pdo->quote($now) : '') . ' WHERE id = ?')
                ->execute([$status, $dataJson, $shiftsJson, $remind, $now, json_encode($log, JSON_UNESCAPED_UNICODE), $row['id']]);
            $id = (int)$row['id'];
        } else {
            $log = [[$now, '📝 أنشأه ' . $who]] + [];
            if ($act === 'submit') $log[] = [$now, '📤 رُفع للاعتماد — ' . $who];
            $pdo->prepare('INSERT INTO staff_schedules (branch_id, week_start, status, data_json, shifts_json, remind_hour, created_by_name, submitted_by_name, submitted_at, updated_at, log_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$branch, $wk, $status, $dataJson, $shiftsJson, $remind, $who, $act === 'submit' ? $who : null, $act === 'submit' ? $now : null, $now, json_encode($log, JSON_UNESCAPED_UNICODE)]);
            $id = (int)$pdo->lastInsertId();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('staff_schedule save: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'msg' => 'تعذّر الحفظ، حاول مرة أخرى.']); exit;
    }

    $msg = $act === 'submit' ? '📤 رُفع الجدول للاعتماد.' : '💾 تم الحفظ.';
    if ($act === 'submit') {
        $n = ss_notify_approvers($pdo, $branch, (int)$_SESSION['user_id'], '📤 جدول دوام بانتظار اعتمادك',
            'رفعه ' . $who . ' — فرع ' . ($branches[$branch] ?? '') . '، أسبوع ' . date('j/n', strtotime($wk)) . ' – ' . date('j/n', strtotime($wk . ' +6 days')) . '.',
            'staff_schedule.php?branch=' . $branch . '&week=' . $wk, 'submit:' . $id . ':' . time());
        if ($n) $msg .= ' أُرسل إشعار لـ ' . $n . ' من المدراء.';
    }
    if ($act === 'save' && $status === 'draft') $msg = '💾 حُفظت المسودة — لم يُرسل شيء للموظفين.';
    if ($act === 'approve') {
        $sched = ss_load($pdo, $branch, $wk);
        $stats = ss_publish($pdo, $sched, $employees);
        $line = '✅ اعتمده ' . $who . ' — أُرسل لـ ' . $stats['notified'] . ' حساب';
        if ($stats['no_account']) $line .= ' · بدون حساب دخول: ' . implode('، ', $stats['no_account']);
        $log = $sched['log']; $log[] = [$now, $line]; $log = array_slice($log, -30);
        $pdo->prepare('UPDATE staff_schedules SET approved_json = data_json, approved_by_name = ?, approved_at = ?, log_json = ? WHERE id = ?')
            ->execute([$who, $now, json_encode($log, JSON_UNESCAPED_UNICODE), $id]);
        $msg = $stats['notified'] || $stats['employees'] ? '✅ اعتُمد الجدول وأُرسل الإشعار لـ ' . $stats['notified'] . ' موظف.' : '✅ اعتُمد الجدول (لا تغييرات تحتاج إشعاراً).';
        if ($stats['no_account']) $msg .= ' ⚠️ بدون حساب دخول (لا يصلهم إشعار): ' . implode('، ', $stats['no_account']);
    }
    $s = ss_load($pdo, $branch, $wk);
    echo json_encode(['ok' => true, 'msg' => $msg, 'status' => $s['status'], 'log' => $s['log']], JSON_UNESCAPED_UNICODE); exit;
}

// ───── عرض الصفحة ─────
$sched = ss_load($pdo, $branch, $week);
$data = $sched ? ss_clean_data($sched['data'], $employees) : ss_empty_data();
$shifts = $sched['shifts'] ?? ss_default_shifts();
$remind = (int)($sched['remind_hour'] ?? 20);
$status = $sched['status'] ?? 'new';
$hasApproved = !empty($sched['approved_json']);

// 🔄 طلبات تغيير الشفت لهذا الفرع (المفتوحة + آخر 5 منتهية)
ss_swap_ensure($pdo);
$swOpen = $pdo->prepare("SELECT * FROM staff_swap_requests WHERE branch_id = ? AND status = 'open' ORDER BY id");
$swOpen->execute([$branch]);
$swOpen = $swOpen->fetchAll(PDO::FETCH_ASSOC);
$swDone = $pdo->prepare("SELECT * FROM staff_swap_requests WHERE branch_id = ? AND status <> 'open' ORDER BY id DESC LIMIT 5");
$swDone->execute([$branch]);
$swDone = $swDone->fetchAll(PDO::FETCH_ASSOC);

// من فعّل الإشعارات على جواله
$bellUsers = [];
try { $bellUsers = array_flip(array_map('intval', $pdo->query('SELECT DISTINCT user_id FROM staff_push_subs')->fetchAll(PDO::FETCH_COLUMN))); } catch (Throwable $e) {}
$empJs = [];
foreach ($employees as $id => $e) {
    $uids = ss_users_for_employee($pdo, $id, $e['name']);
    $bell = false; foreach ($uids as $u) if (isset($bellUsers[$u])) $bell = true;
    $empJs[] = ['id' => $id, 'n' => $e['name'], 'r' => ss_role_ar($e['role']), 'acc' => (bool)$uids, 'bell' => $bell];
}
$days = [];
for ($i = 0; $i < 7; $i++) { $ts = strtotime($week . " +$i days"); $days[] = [SS_DAYS[$i], date('j/n', $ts), date('Y-m-d', $ts)]; }
$prevW = date('Y-m-d', strtotime($week . ' -7 days')); $nextW = date('Y-m-d', strtotime($week . ' +7 days'));
$base = 'staff_schedule.php?branch=' . $branch . '&week=';
$hourOpts = '';
for ($i = 0; $i <= 23; $i++) $hourOpts .= '<option value="' . $i . '"' . ($i === $remind ? ' selected' : '') . '>' . ss_time_ar(sprintf('%02d:00', $i)) . '</option>';

lp_head('🗓️ تنسيق دوام الموظفين', '<link rel="manifest" href="staff_manifest.json"><meta name="apple-mobile-web-app-capable" content="yes"><link rel="apple-touch-icon" href="logo_cup.png"><style>
.ssw{display:flex;align-items:center;gap:8px;background:#fff;border:1px solid var(--pos-border);border-radius:12px;padding:6px 10px;font-weight:700}
.ssw a{display:inline-flex;width:30px;height:30px;align-items:center;justify-content:center;border:1px solid var(--pos-border);border-radius:8px;text-decoration:none;color:#222;background:#F9FAFB}
.steps{display:flex;gap:6px;flex-wrap:wrap}.step{padding:6px 12px;border-radius:20px;font-size:12.5px;font-weight:700;background:#F3F4F6;color:#9CA3AF;border:1px solid #E5E7EB}
.step.on{background:#ECFDF5;color:#0F754C;border-color:#A7F3D0}.step.cur{background:#0F754C;color:#fff;border-color:#0F754C}
.sslay{display:grid;grid-template-columns:1fr 290px;gap:16px}@media(max-width:1050px){.sslay{grid-template-columns:1fr}}
.shdefs{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px}.shd{display:flex;align-items:center;gap:6px;border-radius:10px;padding:6px 10px;font-weight:700;font-size:13px}
.shd input,.shd select{border:1px solid #CBD5E0;border-radius:6px;padding:3px 5px;font-size:13px;background:#fff;font-family:inherit}
.shd.m{background:#FEF3C7;color:#92400E}.shd.e{background:#E0E7FF;color:#3730A3}.shd.r{background:#F9FAFB;color:#555;border:1px dashed #CBD5E0}
#ssGrid{width:100%;border-collapse:separate;border-spacing:0;border:1px solid var(--pos-border);border-radius:14px;overflow:hidden;font-size:13px}
#ssGrid th{padding:10px;text-align:center;font-size:14px;font-weight:800}#ssGrid th small{display:block;font-weight:500;font-size:11.5px;opacity:.8}
#ssGrid th.d{background:#F9FAFB;width:96px}#ssGrid th.m{background:#FEF3C7;color:#92400E}#ssGrid th.e{background:#E0E7FF;color:#3730A3}#ssGrid th.o{background:#F3F4F6;color:#4B5563;width:22%}
#ssGrid td{border-top:1px solid var(--pos-border);padding:8px;vertical-align:top}#ssGrid td+td,#ssGrid th+th{border-right:1px solid var(--pos-border)}
#ssGrid td.day{font-weight:800;background:#FCFCFD;text-align:center;vertical-align:middle}#ssGrid td.day small{display:block;color:#888;font-weight:500;font-size:11.5px}
#ssGrid tr.today td.day{background:#ECFDF5;color:#0F754C}
.cell{display:flex;flex-wrap:wrap;gap:5px;align-items:center;min-height:32px}
.chip{display:inline-flex;align-items:center;gap:4px;padding:4px 9px;border-radius:20px;font-size:12.8px;font-weight:700;border:1px solid transparent;white-space:nowrap}
td.m .chip{background:#FEF3C7;color:#92400E;border-color:#FDE68A}td.e .chip{background:#E0E7FF;color:#3730A3;border-color:#C7D2FE}td.o .chip{background:#F3F4F6;color:#4B5563;border-color:#E5E7EB}
.chip.bad{background:#FEE2E2!important;color:#B82929!important;border-color:#FCA5A5!important}.chip.dbl{box-shadow:0 0 0 2px #F59E0B inset}
.chip b{cursor:pointer;opacity:.55;font-size:14px}.chip b:hover{opacity:1}
.addb{border:1px dashed #CBD5E1;background:#fff;color:#888;border-radius:20px;padding:3px 10px;cursor:pointer;font-size:12.5px;font-weight:700}.addb:hover{border-color:#0F754C;color:#0F754C}
.empty{color:#CBD5E1;font-size:12px}
.ssPick{position:absolute;z-index:100000;background:#fff;border:1px solid var(--pos-border);border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,.15);padding:6px;min-width:200px;max-height:320px;overflow:auto}
.ssPick div{padding:7px 10px;border-radius:8px;cursor:pointer;font-weight:600;display:flex;justify-content:space-between;gap:10px;font-size:13px}.ssPick div:hover{background:#F0FDF4}.ssPick div span{color:#888;font-size:11px}
.warn{background:#FEF2F2;border:1px solid #FECACA;color:#B82929;border-radius:12px;padding:9px 12px;font-size:13px;font-weight:600;margin-top:10px;display:none;line-height:1.8}
.acts{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}.btn.orange{background:#FFF7ED;color:#9A3412;border:1px solid #FDBA74}.btn:disabled{opacity:.45;cursor:not-allowed}
.emp{display:flex;justify-content:space-between;align-items:center;gap:6px;padding:8px 10px;border-radius:10px;border:1px solid var(--pos-border);margin-bottom:6px}
.emp .n{font-weight:700;font-size:13.5px}.emp .r{color:#888;font-size:11.5px}
.cnt{display:flex;gap:3px}.cp{font-size:11.5px;font-weight:800;border-radius:12px;padding:2px 6px}.cp.m{background:#FEF3C7;color:#92400E}.cp.e{background:#E0E7FF;color:#3730A3}.cp.o{background:#F3F4F6;color:#4B5563}
.info{background:#F0FDF4;border:1px solid #BBF7D0;color:#166534;border-radius:12px;padding:9px 12px;font-size:12.5px;margin-top:12px;line-height:1.8}
.sslog{font-size:12.5px;color:#666;line-height:1.9;margin-top:8px}
#ssToast{position:fixed;top:-90px;left:50%;transform:translateX(-50%);background:#111827;color:#fff;padding:12px 20px;border-radius:12px;font-weight:700;transition:top .4s;z-index:2147483001;max-width:92vw;text-align:center;line-height:1.7}#ssToast.show{top:16px}
@media print{.sys-sidebar,.pos-header-zone,.acts,.addb,.chip b,.sscol,.info,.sslog,.shd.r,#ssNotifStack{display:none!important}.sslay{grid-template-columns:1fr}.pos-content-container{right:0!important;width:100%!important}body{background:#fff}.card{box-shadow:none;border:0}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style>');
$stepCls = function (int $n) use ($status) { $cur = ['new' => 1, 'draft' => 1, 'pending' => 2, 'approved' => 3][$status] ?? 1; return 'step' . ($n < $cur ? ' on' : '') . ($n === $cur ? ' cur' : ''); };
$branchSel = '';
if ($isExec && count($branches) > 1) {
    $branchSel = '<select onchange="location.href=\'staff_schedule.php?week=' . $h($week) . '&branch=\'+this.value" style="padding:8px;border-radius:10px;border:1px solid #CBD5E0;font-family:inherit;font-weight:700">';
    foreach ($branches as $bid => $bn) $branchSel .= '<option value="' . (int)$bid . '"' . ($bid == $branch ? ' selected' : '') . '>' . $h($bn) . '</option>';
    $branchSel .= '</select>';
}
lp_head_end($branchSel . '<div class="ssw"><a href="' . $h($base . $prevW) . '" title="الأسبوع السابق">›</a> الأسبوع: ' . $h($days[0][0] . ' ' . $days[0][1] . ' — ' . $days[6][0] . ' ' . $days[6][1]) . ' <a href="' . $h($base . $nextW) . '" title="الأسبوع التالي">‹</a></div>'
    . '<div class="steps" id="ssSteps"><span class="' . $stepCls(1) . '" id="st1">✏️ مسودة</span><span class="' . $stepCls(2) . '" id="st2">⏳ بانتظار الاعتماد</span><span class="' . $stepCls(3) . '" id="st3">✅ معتمد ومُرسَل</span></div>');
?>
<div class="sslay">
  <div class="card">
    <div class="shdefs">
      <div class="shd m">☀️ الصباح من <input type="time" id="mFrom" value="<?= $h($shifts['m']['from']) ?>"> إلى <input type="time" id="mTo" value="<?= $h($shifts['m']['to']) ?>"></div>
      <div class="shd e">🌙 المساء من <input type="time" id="eFrom" value="<?= $h($shifts['e']['from']) ?>"> إلى <input type="time" id="eTo" value="<?= $h($shifts['e']['to']) ?>"></div>
      <div class="shd r">⏰ التذكير قبل الدوام بيوم، الساعة <select id="remHour"><?= $hourOpts ?></select></div>
    </div>
    <?php if (!$employees): ?>
      <div class="alert err">لا يوجد موظفون نشطون في هذا الفرع. أضفهم من «طاقم الموظفين» أولاً.</div>
    <?php endif; ?>
    <table id="ssGrid"><thead><tr><th class="d">اليوم</th><th class="m">☀️ الصباح<small id="mLbl"></small></th><th class="e">🌙 المساء<small id="eLbl"></small></th><th class="o">🏖️ الإجازة</th></tr></thead><tbody></tbody></table>
    <div class="warn" id="ssWarn"></div>
    <div class="acts">
      <button class="btn ghost" onclick="ssSend('save')">💾 حفظ كمسودة</button>
      <button class="btn orange" id="bSubmit" onclick="ssSend('submit')">📤 رفع للاعتماد</button>
      <button class="btn green" id="bApprove" onclick="ssApprove()">✅ اعتماد وإرسال للموظفين</button>
      <button class="btn ghost" onclick="ssCopy()">📋 نسخ الأسبوع الماضي</button>
      <button class="btn ghost" onclick="window.print()">🖨️ طباعة</button>
    </div>
    <div class="info">
      • الجدول لا يصل للموظفين إلا بعد <b>الاعتماد</b> من المدير التنفيذي أو مدير الفرع.<br>
      • عند الاعتماد يصل كل موظف إشعار بجدوله فقط، وقبل كل دوام بيوم يصله <b>تذكير</b> ينزل من أعلى الشاشة (حتى لو النظام مغلق إذا فعّل الإشعارات من صفحة «دوامي»).<br>
      • أي تعديل بعد الاعتماد يرجع الجدول «مسودة» ويبقى المعتمد السابق ساري، وبعد إعادة الاعتماد يصل للموظف المتأثر فقط إشعار «تم تعديل دوامك».
    </div>
    <div class="sslog" id="ssLog"></div>
  </div>
  <div class="sscol">
    <div class="card" id="swaps">
      <h2>🔄 طلبات تغيير الشفت <?php if ($swOpen): ?><span class="pill gold"><?= count($swOpen) ?></span><?php endif; ?></h2>
      <?php if (!$swOpen): ?><div class="muted" style="font-size:12.5px">لا توجد طلبات مفتوحة. يطلب الموظف التغيير من صفحة «دوامي».</div><?php endif; ?>
      <?php foreach ($swOpen as $rq): $offers = ss_swap_offers($pdo, (int)$rq['id']); $byS = []; foreach ($offers as $o) $byS[$o['slot']][] = $o; ?>
        <div class="swr" data-id="<?= (int)$rq['id'] ?>">
          <b>👤 <?= $h($rq['requester_name']) ?></b> <span class="muted" style="font-size:11.5px"><?= $h(substr($rq['created_at'], 5, 11)) ?></span>
          <?php if ($rq['note']): ?><div class="muted" style="font-size:12px">«<?= $h($rq['note']) ?>»</div><?php endif; ?>
          <?php foreach (json_decode($rq['slots_json'], true) ?: [] as $sl): $key = ss_slot_key($sl['d'], $sl['k']); ?>
            <div class="sws"><div class="swl"><?= $h(ss_slot_label($sl['d'], $sl['k'])) ?></div>
              <?php if (empty($byS[$key])): ?><span class="muted" style="font-size:12px">⏳ لم يقبل أحد بعد</span>
              <?php else: foreach ($byS[$key] as $j => $o): ?>
                <?php $dd = ss_day_of($pdo, (int)$rq['branch_id'], $sl['d']); $oth = $sl['k'] === 'm' ? 'e' : 'm'; $dbl = $dd && in_array((int)$o['emp_id'], $dd['day'][$oth] ?? [], true); ?>
                <label class="swo"><input type="radio" name="sw<?= (int)$rq['id'] ?>_<?= $h($key) ?>" data-slot="<?= $h($key) ?>" value="<?= (int)$o['emp_id'] ?>"<?= $j === 0 ? ' checked' : '' ?>> 🤝 <?= $h($o['emp_name']) ?><?= $dbl ? ' <span title="عنده الشفت الآخر في نفس اليوم" style="color:#B45309">⚠️ شفتين</span>' : '' ?></label>
              <?php endforeach; ?>
                <label class="swo none"><input type="radio" name="sw<?= (int)$rq['id'] ?>_<?= $h($key) ?>" data-slot="<?= $h($key) ?>" value="0"> بدون تغيير</label>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <div style="display:flex;gap:6px;margin-top:8px">
            <button class="btn green" type="button" onclick="ssSwap(<?= (int)$rq['id'] ?>,1)"<?= $offers ? '' : ' disabled title="بانتظار قبول زميل"' ?>>✅ اعتماد التغيير</button>
            <button class="btn ghost" type="button" onclick="ssSwap(<?= (int)$rq['id'] ?>,0)">❌ رفض</button>
          </div>
        </div>
      <?php endforeach; ?>
      <?php if ($swDone): ?>
        <details style="margin-top:8px"><summary class="muted" style="cursor:pointer;font-size:12.5px">آخر الطلبات المنتهية</summary>
        <?php foreach ($swDone as $rq): $res = json_decode((string)$rq['result_json'], true) ?: []; ?>
          <div style="font-size:12px;border-top:1px dashed var(--pos-border);padding:5px 0"><?= ss_swap_status_ar($rq['status']) ?> · <b><?= $h($rq['requester_name']) ?></b>
            <?php foreach ($res['done'] ?? [] as $d): ?><div>↩️ <?= $h($d['label']) ?> ← <?= $h($d['name']) ?></div><?php endforeach; ?>
            <?php if ($rq['decided_by_name']): ?><div class="muted"><?= $h($rq['decided_by_name']) ?></div><?php endif; ?></div>
        <?php endforeach; ?></details>
      <?php endif; ?>
    </div>
    <div class="card">
      <h2>👥 الموظفون <span style="font-weight:500;color:#888;font-size:12px">(شفتات هذا الأسبوع)</span></h2>
      <div id="ssEmps"></div>
      <div class="muted" style="font-size:11.5px">🔔 = فعّل الإشعارات على جواله · 🔕 = لم يفعّل بعد (يصله الإشعار داخل النظام عند الدخول) · ⚠️ = بدون حساب دخول</div>
    </div>
    <div class="card">
      <h2>🔔 إشعاراتي على هذا الجهاز</h2>
      <?= ss_push_box_html() ?>
      <div class="muted" style="margin-top:8px;font-size:12px">يصلك إشعار عند رفع جدول للاعتماد أو اعتماده، وكذلك دوامك إن كنت مدرجاً في الجدول.</div>
    </div>
  </div>
</div>
<div id="ssToast"></div>
<style>
.swr{border:1px solid var(--pos-border);border-right:4px solid #1D4ED8;border-radius:10px;padding:9px 11px;margin-bottom:9px;background:#F8FAFF}
.sws{margin-top:6px}.swl{font-weight:700;font-size:12.5px;color:#1E3A8A}
.swo{display:inline-flex;align-items:center;gap:4px;background:#fff;border:1px solid #C7D2FE;border-radius:20px;padding:3px 10px;margin:3px 0 0 4px;font-size:12.5px;cursor:pointer}
.swo.none{border-style:dashed;color:#888}
</style>
<script>
function ssSwap(id, ok){
  var box=document.querySelector('.swr[data-id="'+id+'"]'), ch={};
  box.querySelectorAll('input[type=radio]:checked').forEach(function(r){ch[r.dataset.slot]=+r.value;});
  if(!confirm(ok?'اعتماد التغيير؟ سيتعدل الجدول المعتمد ويصل إشعار للموظف والبديل.':'رفض طلب تغيير الشفت؟'))return;
  fetch('staff_schedule.php?branch='+SS.branch+'&week='+SS.week,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({csrf:SS.csrf,act:ok?'swap_approve':'swap_reject',id:id,choice:ch})}).then(function(r){return r.json();}).then(function(j){
      alert(j.msg||'تم'); if(j.ok) location.reload();
  }).catch(function(){alert('تعذّر الاتصال');});
}
</script>
<?php
$cfg = ['csrf' => $_SESSION['csrf_token'], 'week' => $week, 'branch' => $branch, 'status' => $status, 'hasApproved' => $hasApproved,
        'emps' => $empJs, 'data' => $data, 'days' => $days, 'today' => date('Y-m-d'), 'log' => $sched['log'] ?? []];
lp_foot(ss_push_box_js($_SESSION['csrf_token']) . '<script>window.SS=' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script><script>
(function(){
var S=SS.data, EMP={}, dirty=false; SS.emps.forEach(function(e){EMP[e.id]=e;});
function esc(s){return String(s==null?"":s).replace(/[&<>"\']/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","\'":"&#39;"}[c];});}
function t12(v){if(!v)return"";var p=v.split(":"),h=+p[0],m=+p[1];var s=h<12?"ص":"م";h=h%12||12;return h+(m?":"+(m<10?"0":"")+m:"")+" "+s;}
function lbls(){document.getElementById("mLbl").textContent=t12(mFrom.value)+" – "+t12(mTo.value);document.getElementById("eLbl").textContent=t12(eFrom.value)+" – "+t12(eTo.value);}
["mFrom","mTo","eFrom","eTo","remHour"].forEach(function(id){document.getElementById(id).addEventListener("change",function(){lbls();dirty=true;});});
function toast(t,ms){var e=document.getElementById("ssToast");e.textContent=t;e.classList.add("show");clearTimeout(e._t);e._t=setTimeout(function(){e.classList.remove("show");},ms||3200);}
function render(){
  var tb=document.querySelector("#ssGrid tbody");tb.innerHTML="";var warns=[];
  S.forEach(function(d,i){
    var tr=document.createElement("tr");if(SS.days[i][2]===SS.today)tr.className="today";
    tr.innerHTML="<td class=\"day\">"+SS.days[i][0]+"<small>"+SS.days[i][1]+"</small></td>";
    ["m","e","o"].forEach(function(k){
      var td=document.createElement("td");td.className=k;var c=document.createElement("div");c.className="cell";
      d[k].forEach(function(id){
        var e=EMP[id];if(!e)return;
        var bad=(k==="o"&&(d.m.indexOf(id)>=0||d.e.indexOf(id)>=0))||(k!=="o"&&d.o.indexOf(id)>=0);
        var dbl=k!=="o"&&d.m.indexOf(id)>=0&&d.e.indexOf(id)>=0;
        if(bad&&k==="o")warns.push(SS.days[i][0]+": «"+e.n+"» في إجازة ومسجّل في دوام");
        if(dbl&&k==="m")warns.push(SS.days[i][0]+": «"+e.n+"» عنده شفتين (صباح ومساء)");
        var ch=document.createElement("span");ch.className="chip"+(bad?" bad":"")+(dbl?" dbl":"");
        ch.innerHTML=esc(e.n)+" <b title=\"حذف\">×</b>";ch.querySelector("b").onclick=function(){d[k]=d[k].filter(function(x){return x!==id;});changed();};
        c.appendChild(ch);
      });
      if(!d[k].length&&k!=="o"){var em=document.createElement("span");em.className="empty";em.textContent="— لا أحد —";c.appendChild(em);}
      var a=document.createElement("button");a.type="button";a.className="addb";a.textContent="＋";a.onclick=function(ev){pick(ev,i,k);};c.appendChild(a);
      td.appendChild(c);tr.appendChild(td);
    });
    tb.appendChild(tr);
  });
  var w=document.getElementById("ssWarn");w.style.display=warns.length?"block":"none";w.innerHTML="⚠️ تنبيهات قبل الاعتماد:<br>• "+warns.map(esc).join("<br>• ");
  document.getElementById("ssEmps").innerHTML=SS.emps.map(function(e){var m=0,ev=0,o=0;S.forEach(function(d){if(d.m.indexOf(e.id)>=0)m++;if(d.e.indexOf(e.id)>=0)ev++;if(d.o.indexOf(e.id)>=0)o++;});
    var st=!e.acc?"<span style=\"color:#B82929\">⚠️ بدون حساب دخول</span>":(e.bell?"<span style=\"color:#0F754C\">🔔 مفعّل</span>":"<span style=\"color:#999\">🔕 لم يفعّل</span>");
    return "<div class=\"emp\"><div><div class=\"n\">"+esc(e.n)+"</div><div class=\"r\">"+esc(e.r)+" · "+st+"</div></div><div class=\"cnt\"><span class=\"cp m\">☀️"+m+"</span><span class=\"cp e\">🌙"+ev+"</span><span class=\"cp o\">🏖️"+o+"</span></div></div>";}).join("")||"<div class=\"muted\">لا يوجد موظفون.</div>";
  steps();
}
function steps(){var cur={"new":1,draft:1,pending:2,approved:3}[SS.status]||1;if(dirty&&SS.status==="approved")cur=1;
  ["st1","st2","st3"].forEach(function(id,ix){document.getElementById(id).className="step"+(ix+1<cur?" on":"")+(ix+1===cur?" cur":"");});
  document.getElementById("bSubmit").disabled=(cur===2&&!dirty);document.getElementById("bApprove").disabled=(cur===3&&!dirty);}
function changed(){dirty=true;render();}
function closePick(){var p=document.getElementById("ssPick");if(p)p.remove();}
function pick(ev,i,k){
  ev.stopPropagation();closePick();var p=document.createElement("div");p.className="ssPick";p.id="ssPick";var d=S[i];
  var avail=SS.emps.filter(function(e){return d[k].indexOf(e.id)<0;});
  if(!avail.length)p.innerHTML="<div style=\"color:#999\">الكل مضاف</div>";
  avail.forEach(function(e){var it=document.createElement("div");var busy=k==="o"?(d.m.indexOf(e.id)>=0||d.e.indexOf(e.id)>=0):d.o.indexOf(e.id)>=0;
    it.innerHTML=esc(e.n)+" <span>"+(busy?(k==="o"?"⚠️ عنده دوام":"⚠️ في إجازة"):esc(e.r))+"</span>";it.onclick=function(){d[k].push(e.id);closePick();changed();};p.appendChild(it);});
  document.body.appendChild(p);var r=ev.target.getBoundingClientRect();p.style.top=(r.bottom+window.scrollY+4)+"px";p.style.left=Math.max(8,r.left+window.scrollX-150)+"px";
}
document.addEventListener("click",function(e){if(!e.target.closest("#ssPick"))closePick();});
function payload(act){return{csrf:SS.csrf,act:act,week:SS.week,data:S,remind_hour:+remHour.value,shifts:{m:{from:mFrom.value,to:mTo.value},e:{from:eFrom.value,to:eTo.value}}};}
function showLog(l){document.getElementById("ssLog").innerHTML=(l||[]).slice(-8).map(function(x){return esc(x[1])+" <span style=\"color:#aaa\">— "+esc(String(x[0]).slice(5,16))+"</span>";}).join("<br>");}
var busy=false;
window.ssSend=function(act){
  if(busy)return;busy=true;document.querySelectorAll(".acts .btn").forEach(function(b){b.dataset.d=b.disabled?1:"";b.disabled=true;});
  fetch("staff_schedule.php?branch="+SS.branch+"&week="+SS.week,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json"},body:JSON.stringify(payload(act))})
  .then(function(r){return r.json();}).then(function(j){toast(j.msg||(j.ok?"تم":"تعذّر"),j.ok&&act==="approve"?6000:3500);if(j.ok){SS.status=j.status;dirty=false;showLog(j.log);}})
  .catch(function(){toast("تعذّر الاتصال، حاول مرة أخرى.");})
  .finally(function(){busy=false;document.querySelectorAll(".acts .btn").forEach(function(b){b.disabled=!!b.dataset.d;});render();});
};
window.ssApprove=function(){
  if(document.getElementById("ssWarn").style.display==="block"&&!confirm("يوجد تنبيهات في الجدول. هل تريد الاعتماد والإرسال للموظفين؟"))return;
  if(!confirm("اعتماد الجدول وإرسال الإشعار للموظفين الآن؟"))return;ssSend("approve");
};
window.ssCopy=function(){
  if(!confirm("نسخ جدول الأسبوع الماضي إلى هذا الأسبوع؟ (يُستبدل الموجود ولا يُحفظ حتى تضغط حفظ)"))return;
  fetch("staff_schedule.php?branch="+SS.branch+"&week="+SS.week,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json"},body:JSON.stringify({csrf:SS.csrf,act:"copy",week:SS.week})})
  .then(function(r){return r.json();}).then(function(j){if(j.ok&&j.data){S=j.data;changed();toast("📋 نُسخ جدول الأسبوع الماضي — راجعه ثم احفظ أو اعتمد.");}else toast(j.msg||"لا يوجد جدول للأسبوع الماضي.");});
};
window.addEventListener("beforeunload",function(e){if(dirty){e.preventDefault();e.returnValue="";}});
lbls();render();showLog(SS.log);
})();
</script>');
