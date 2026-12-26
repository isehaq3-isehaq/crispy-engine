<?php
// inv_layout.php — قالب موحّد لصفحات المخزون الجديدة (الرأس، القائمة الجانبية، الأنماط)

if (!function_exists('invl_head')) {
    function invl_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

    function invl_head(string $title, string $subtitle = '', string $extraCss = '', string $right = ''): void {
        ?><!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo invl_h($title); ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { --bg-outer:#0E121A; --bg-main:#EFEBE3; --red:#B82929; --green:#0F754C; --orange:#D97706; --blue:#1D4ED8; --text:#222; --muted:#666; --border:#E2E8F0; }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background: var(--bg-outer); min-height: 100vh; overflow-x: hidden; color: var(--text); }
        .main-wrapper { display: flex; width: 100%; min-height: 100vh; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; bottom: 0; width: 240px; z-index: 99999 !important; transition: right .4s ease; box-shadow: -5px 0 25px rgba(0,0,0,.3); }
        body.sidebar-show .sys-sidebar { right: 0 !important; }
        .dashboard-container { background: var(--bg-main); flex-grow: 1; width: 100%; padding: 14px; text-align: right; transition: all .4s ease; position: relative; right: 0; min-width: 0; }
        @media (min-width: 992px) { body.sidebar-show .dashboard-container { right: 240px; width: calc(100% - 240px); } .dashboard-container { padding: 24px; } }
        .header-zone { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184,41,41,.15); padding-bottom: 12px; margin-bottom: 16px; flex-wrap: wrap; gap: 10px; }
        .header-title-wrapper { display: inline-flex; align-items: center; gap: 10px; }
        .logo-text { color: var(--red); font-size: 19px; font-weight: 700; }
        .cup-toggle-btn { width: 44px; height: 44px; display: inline-flex; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184,41,41,.08); border: 1px solid rgba(184,41,41,.15); }
        .cup-toggle-btn img { width: 24px; height: 24px; object-fit: contain; }
        .card { background: #fff; border-radius: 14px; padding: 16px; margin-bottom: 16px; border: 1px solid var(--border); box-shadow: 0 4px 12px rgba(0,0,0,.03); }
        .card-title { font-size: 14px; font-weight: 700; color: var(--red); margin-bottom: 12px; display: flex; align-items: center; gap: 6px; border-bottom: 1px dashed var(--border); padding-bottom: 8px; }
        .alert { padding: 11px 14px; border-radius: 10px; font-size: 13px; font-weight: 700; margin-bottom: 14px; }
        .alert-success { background: #D1FAE5; color: var(--green); border: 1px solid #A7F3D0; }
        .alert-error { background: #FEE2E2; color: var(--red); border: 1px solid #FCA5A5; }
        .alert-info { background: #EFF6FF; color: #1E40AF; border: 1px solid #BFDBFE; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 5px; border: none; border-radius: 9px; padding: 9px 14px; font-size: 13px; font-weight: 700; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; }
        .btn-red { background: var(--red); color: #fff; } .btn-green { background: var(--green); color: #fff; } .btn-orange { background: var(--orange); color: #fff; }
        .btn-light { background: #fff; color: var(--text); border: 1px solid var(--border); } .btn-sm { padding: 6px 10px; font-size: 12px; border-radius: 7px; }
        .btn-ghost-red { background: #fff; color: var(--red); border: 1px solid #F3B4B4; }
        .fgrid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; }
        .fg { display: flex; flex-direction: column; gap: 4px; }
        .fg label { font-size: 12px; font-weight: 700; color: var(--muted); }
        .inp, select.inp { width: 100%; padding: 9px 10px; border: 1px solid #CBD5E0; border-radius: 8px; font-size: 13px; font-family: inherit; background: #fff; }
        .inp:focus { outline: 2px solid rgba(184,41,41,.25); border-color: var(--red); }
        .tabs { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
        .tab { padding: 8px 14px; border-radius: 20px; background: #fff; border: 1px solid var(--border); font-size: 13px; font-weight: 700; color: var(--text); text-decoration: none; }
        .tab.active { background: var(--red); color: #fff; border-color: var(--red); }
        .badge { display: inline-block; padding: 2px 7px; border-radius: 6px; font-size: 10.5px; font-weight: 700; background: #F1ECE4; color: var(--text); }
        .b-red { background: #FEE2E2; color: var(--red); } .b-green { background: #D1FAE5; color: var(--green); } .b-orange { background: #FEF3C7; color: #92400E; } .b-blue { background: #DBEAFE; color: var(--blue); }
        .muted { color: var(--muted); font-size: 12px; }
        .tbl-wrap { overflow-x: auto; }
        table.tbl { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        .tbl th { background: #F7F3EC; padding: 9px; text-align: right; font-weight: 700; border-bottom: 2px solid var(--border); white-space: nowrap; }
        .tbl td { padding: 8px 9px; border-bottom: 1px solid #EDF2F7; vertical-align: middle; }
        .num { font-variant-numeric: tabular-nums; direction: ltr; unicode-bidi: embed; }
        .exec-sw { padding: 6px 10px; border-radius: 8px; border: 1px solid var(--red); font-size: 12px; font-weight: 700; color: var(--red); background: #fff; font-family: inherit; }
        <?php echo $extraCss; ?>
    </style>
</head>
<body>
<div class="main-wrapper" id="appWrapper">
    <?php if (file_exists(__DIR__ . '/sidebar.php')) { include __DIR__ . '/sidebar.php'; } ?>
    <div class="dashboard-container">
        <div class="header-zone">
            <div class="header-title-wrapper">
                <div class="cup-toggle-btn" id="cupToggle" title="القائمة الجانبية">
                    <?php if (file_exists('logo_cup.png')): ?><img src="logo_cup.png" alt=""><?php else: ?><i class="bi bi-cup-hot-fill" style="color:var(--red); font-size:20px;"></i><?php endif; ?>
                </div>
                <div>
                    <h1 class="logo-text"><?php echo invl_h($title); ?></h1>
                    <?php if ($subtitle !== ''): ?><span class="muted" style="font-weight:700;"><?php echo $subtitle; ?></span><?php endif; ?>
                </div>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;"><?php echo $right; ?></div>
        </div>
<?php
    }

    function invl_foot(string $js = ''): void {
        ?>
    </div>
</div>
<script>
(function(){ var t = document.getElementById('cupToggle'); if (t) t.addEventListener('click', function(e){ e.stopPropagation(); document.body.classList.toggle('sidebar-show'); }); })();
<?php echo $js; ?>
</script>
</body>
</html>
<?php
    }

    /** فرع العمل: التنفيذي يختار الفرع (مشترك مع صفحة أرصدة المخازن)، وغيره فرعه فقط */
    function invl_branch(PDO $pdo): array {
        $role = $_SESSION['role'] ?? '';
        $mine = intval($_SESSION['branch_id'] ?? 1);
        $branches = [];
        try { foreach ($pdo->query("SELECT id, branch_name FROM branches ORDER BY id") as $b) $branches[(int)$b['id']] = $b['branch_name']; } catch (\Throwable $e) {}
        if (!$branches) $branches = [$mine => 'الفرع'];
        if ($role === 'executive' && isset($_GET['branch']) && isset($branches[intval($_GET['branch'])])) $_SESSION['selected_inventory_branch_id'] = intval($_GET['branch']);
        $bid = ($role === 'executive' && isset($_SESSION['selected_inventory_branch_id']) && isset($branches[intval($_SESSION['selected_inventory_branch_id'])]))
            ? intval($_SESSION['selected_inventory_branch_id']) : $mine;
        return [$bid, $branches];
    }

    function invl_branch_switcher(int $bid, array $branches, string $base): string {
        if (($_SESSION['role'] ?? '') !== 'executive' || count($branches) < 2) return '';
        $o = '<select class="exec-sw" onchange="location.href=\'' . invl_h($base) . (strpos($base, '?') === false ? '?' : '&') . 'branch=\'+this.value">';
        foreach ($branches as $id => $n) $o .= '<option value="' . (int)$id . '"' . ($id === $bid ? ' selected' : '') . '>📍 ' . invl_h($n) . '</option>';
        return $o . '</select>';
    }

    function invl_csrf(): string {
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf_token'];
    }

    function invl_check_csrf(): void {
        if (!isset($_POST['csrf_token']) || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)$_POST['csrf_token'])) {
            http_response_code(400); exit('خطأ أمني: طلب غير صالح (CSRF). حدّث الصفحة وحاول مرة أخرى.');
        }
    }

    function invl_flash(string $type, string $msg): void { $_SESSION['invl_flash'] = [$type, $msg]; }
    function invl_flash_html(): string {
        if (empty($_SESSION['invl_flash'])) return '';
        [$t, $m] = $_SESSION['invl_flash']; unset($_SESSION['invl_flash']);
        return '<div class="alert alert-' . ($t === 'ok' ? 'success' : ($t === 'info' ? 'info' : 'error')) . '">' . invl_h($m) . '</div>';
    }
}
