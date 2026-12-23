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
.nt{border-right:4px solid #0F754C;background:#fff;border-radius:10px;padding:8px 12px;margin-bottom:8px;border:1px solid var(--pos-border)}
.nt.reminder{border-right:4px solid #D97706}.nt.change{border-right:4px solid #1D4ED8}
</style>');
lp_head_end();
?>
<div class="grid">
  <div>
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
lp_foot(ss_push_box_js($_SESSION['csrf_token']));
