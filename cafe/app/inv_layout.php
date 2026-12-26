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
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { --bg-outer:#0E121A; --bg-main:#F5F2ED; --ink:#1C1F2A; --red:#B82929; --red-d:#8E1D1D; --green:#0F754C; --green-d:#0A5034; --orange:#D97706; --orange-d:#A85A04; --blue:#1D4ED8; --text:#1C1F2A; --muted:#7A7F8C; --border:#ECE6DC; --fill:#F7F4EF; --card:#FFFFFF; --shadow:0 1px 2px rgba(28,31,42,.04), 0 6px 20px rgba(28,31,42,.06); }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; -webkit-tap-highlight-color: transparent; }
        body { background: var(--bg-outer); min-height: 100vh; overflow-x: hidden; color: var(--text); }
        a { color: var(--red); }
        .main-wrapper { display: flex; width: 100%; min-height: 100vh; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; bottom: 0; width: 240px; z-index: 99999 !important; transition: right .4s ease; box-shadow: -5px 0 25px rgba(0,0,0,.3); }
        body.sidebar-show .sys-sidebar { right: 0 !important; }
        .dashboard-container { background: var(--bg-main); flex-grow: 1; width: 100%; padding: 0 14px 90px; text-align: right; transition: all .4s ease; position: relative; right: 0; min-width: 0; }
        @media (min-width: 992px) { body.sidebar-show .dashboard-container { right: 240px; width: calc(100% - 240px); } .dashboard-container { padding: 0 28px 60px; } }
        .header-zone { position: sticky; top: 0; z-index: 50; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin: 0 -14px 14px; padding: 10px 14px; background: rgba(245,242,237,.88); backdrop-filter: saturate(1.6) blur(14px); -webkit-backdrop-filter: saturate(1.6) blur(14px); border-bottom: 1px solid rgba(28,31,42,.06); }
        @media (min-width: 992px) { .header-zone { margin: 0 -28px 18px; padding: 12px 28px; } }
        .header-title-wrapper { display: inline-flex; align-items: center; gap: 10px; min-width: 0; }
        .logo-text { color: var(--ink); font-size: 18px; font-weight: 800; letter-spacing: -.2px; line-height: 1.25; }
        .header-zone .muted { font-size: 11.5px !important; font-weight: 500 !important; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 70vw; }
        .cup-toggle-btn { width: 42px; height: 42px; flex: 0 0 42px; display: inline-flex; justify-content: center; align-items: center; cursor: pointer; border-radius: 14px; background: #fff; box-shadow: var(--shadow); }
        .cup-toggle-btn img { width: 24px; height: 24px; object-fit: contain; }
        .card { background: var(--card); border-radius: 18px; padding: 16px; margin-bottom: 14px; border: none; box-shadow: var(--shadow); }
        .card-title { font-size: 15px; font-weight: 800; color: var(--ink); margin-bottom: 12px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .card-title .bi { color: var(--red); }
        .alert { padding: 12px 14px; border-radius: 14px; font-size: 13px; font-weight: 600; margin-bottom: 14px; line-height: 1.7; border: none; }
        .alert-success { background: #E3F5EC; color: #0B5E3D; } .alert-error { background: #FDE8E8; color: #9B1C1C; } .alert-info { background: #EAF1FE; color: #1E3A8A; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: none; border-radius: 12px; padding: 10px 16px; font-size: 13.5px; font-weight: 700; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; transition: transform .08s, box-shadow .08s; }
        .btn:active { transform: translateY(2px); }
        .btn-red { background: var(--red); color: #fff; box-shadow: 0 3px 0 var(--red-d); } .btn-red:active { box-shadow: 0 1px 0 var(--red-d); }
        .btn-green { background: var(--green); color: #fff; box-shadow: 0 3px 0 var(--green-d); } .btn-green:active { box-shadow: 0 1px 0 var(--green-d); }
        .btn-orange { background: var(--orange); color: #fff; box-shadow: 0 3px 0 var(--orange-d); } .btn-orange:active { box-shadow: 0 1px 0 var(--orange-d); }
        .btn-light { background: #fff; color: var(--ink); box-shadow: 0 0 0 1px var(--border) inset, 0 2px 0 var(--border); } .btn-light:active { box-shadow: 0 0 0 1px var(--border) inset; }
        .btn-ghost-red { background: #FDF0F0; color: var(--red); }
        .btn-sm { padding: 7px 12px; font-size: 12.5px; border-radius: 10px; }
        .btn:disabled { opacity: .55; }
        .fgrid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; }
        .fg { display: flex; flex-direction: column; gap: 5px; min-width: 0; }
        .fg label { font-size: 12px; font-weight: 700; color: var(--muted); }
        .inp, select.inp { width: 100%; min-height: 44px; padding: 10px 12px; border: 1px solid var(--border); border-radius: 12px; font-size: 14px; font-family: inherit; background: var(--fill); color: var(--ink); transition: border-color .15s, background .15s, box-shadow .15s; }
        .inp:focus { outline: none; background: #fff; border-color: var(--red); box-shadow: 0 0 0 4px rgba(184,41,41,.10); }
        .inp:disabled { opacity: .6; }
        .tabs { display: flex; gap: 4px; flex-wrap: nowrap; overflow-x: auto; scrollbar-width: none; margin-bottom: 14px; padding: 4px; background: #EBE5DB; border-radius: 14px; }
        .tabs::-webkit-scrollbar { display: none; }
        .tab { flex: 1 0 auto; text-align: center; padding: 9px 14px; border-radius: 11px; font-size: 13px; font-weight: 700; color: #5B606C; text-decoration: none; white-space: nowrap; }
        .tab.active { background: #fff; color: var(--red); box-shadow: 0 1px 3px rgba(28,31,42,.12); }
        .badge { display: inline-flex; align-items: center; gap: 3px; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; background: #F1ECE4; color: #4B4F5B; white-space: nowrap; }
        .b-red { background: #FDE8E8; color: #B42318; } .b-green { background: #E3F5EC; color: #0B5E3D; } .b-orange { background: #FEF3DC; color: #93370D; } .b-blue { background: #EAF1FE; color: #1E40AF; }
        .muted { color: var(--muted); font-size: 12px; }
        .tbl-wrap { overflow-x: auto; margin: 0 -4px; }
        table.tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
        .tbl th { padding: 8px 10px; text-align: right; font-weight: 700; font-size: 11.5px; color: var(--muted); border-bottom: 1px solid var(--border); white-space: nowrap; }
        .tbl td { padding: 10px; border-bottom: 1px solid #F2EEE7; vertical-align: middle; }
        .tbl tbody tr:last-child td { border-bottom: none; }
        /* جداول الإدخال تتحول لبطاقات في الجوال */
        @media (max-width: 640px) {
            .tbl-stack thead { display: none; }
            .tbl-stack tr { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 10px; background: var(--fill); border-radius: 14px; padding: 10px; margin-bottom: 8px; position: relative; }
            .tbl-stack td { padding: 0; border: none !important; min-width: 0; }
            .tbl-stack td:first-child { grid-column: 1 / -1; padding-left: 40px; }
            .tbl-stack td[data-l]::before { content: attr(data-l); display: block; font-size: 11px; color: var(--muted); font-weight: 700; margin-bottom: 3px; }
            .tbl-stack td.x-cell { position: absolute; left: 8px; top: 8px; }
            .tbl-stack .inp { background: #fff; }
        }
        .num { font-variant-numeric: tabular-nums; direction: ltr; unicode-bidi: embed; }
        .exec-sw { min-height: 38px; padding: 6px 10px; border-radius: 12px; border: none; box-shadow: var(--shadow); font-size: 12.5px; font-weight: 700; color: var(--ink); background: #fff; font-family: inherit; }
        .stats { display: flex; gap: 10px; overflow-x: auto; scrollbar-width: none; margin: 0 -14px 14px; padding: 2px 14px 6px; }
        .stats::-webkit-scrollbar { display: none; }
        .stat { flex: 0 0 auto; min-width: 128px; background: #fff; border-radius: 16px; padding: 12px 14px; box-shadow: var(--shadow); text-decoration: none; color: var(--ink); display: flex; gap: 10px; align-items: center; }
        .stat .si { width: 36px; height: 36px; border-radius: 11px; display: grid; place-items: center; font-size: 17px; background: #F1ECE4; }
        .stat small { display: block; font-size: 11px; color: var(--muted); font-weight: 700; } .stat strong { font-size: 17px; font-weight: 800; }
        .stat.s-red .si { background: #FDE8E8; color: #B42318; } .stat.s-red strong { color: #B42318; }
        .stat.s-orange .si { background: #FEF3DC; } .stat.s-green .si { background: #E3F5EC; } .stat.s-blue .si { background: #EAF1FE; }
        .omr { display: inline-block; width: 1.9em; height: 1em; vertical-align: -0.12em; background: currentColor; -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='280 145 880 461'%3E%3Cg transform='translate%280.000000,704.000000%29 scale%280.100000,-0.100000%29' fill='%23000' stroke='none'%3E%3Cpath d='M7115 5544 c-198 -41 -347 -123 -482 -268 -184 -196 -394 -539 -506 -827 -127 -324 -189 -617 -203 -946 -4 -90 -8 -164 -8 -165 -1 -1 -364 -5 -807 -8 -650 -4 -809 -8 -822 -18 -9 -8 -30 -39 -48 -70 -32 -58 -291 -502 -320 -550 -9 -15 -35 -56 -57 -92 -92 -146 -105 -171 -93 -183 9 -9 310 -11 1229 -9 669 2 1227 0 1239 -5 12 -4 51 -48 88 -98 76 -102 134 -172 218 -263 32 -34 55 -67 52 -72 -4 -7 -529 -10 -1468 -11 -804 -1 -1527 -4 -1607 -8 l-144 -6 -65 -110 c-150 -257 -301 -509 -383 -640 -49 -77 -87 -147 -86 -155 3 -13 413 -15 3633 -15 l3630 0 20 21 c11 12 43 62 71 110 28 49 133 231 233 404 220 378 209 356 187 378 -15 15 -56 18 -389 23 -205 3 -573 4 -819 2 -494 -5 -532 -2 -692 51 -219 74 -441 182 -741 363 -29 17 -19 18 440 25 259 4 950 6 1537 5 1034 -2 1067 -1 1087 17 17 16 115 177 336 556 18 30 59 100 92 155 78 129 95 164 88 175 -3 5 -24 11 -48 14 -23 3 -1117 8 -2431 10 l-2389 4 -71 78 c-39 42 -97 111 -128 153 -65 85 -152 247 -144 268 3 7 0 13 -6 13 -7 0 -9 27 -6 83 5 100 30 150 106 218 125 111 259 160 442 160 157 0 283 -31 457 -112 278 -129 514 -327 826 -693 87 -101 92 -93 187 279 73 284 100 387 174 670 36 138 68 264 70 280 2 17 6 37 10 46 14 33 -23 86 -125 181 -331 307 -666 491 -1031 568 -86 18 -273 26 -333 14z'/%3E%3C/g%3E%3C/svg%3E") no-repeat center/contain; mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='280 145 880 461'%3E%3Cg transform='translate%280.000000,704.000000%29 scale%280.100000,-0.100000%29' fill='%23000' stroke='none'%3E%3Cpath d='M7115 5544 c-198 -41 -347 -123 -482 -268 -184 -196 -394 -539 -506 -827 -127 -324 -189 -617 -203 -946 -4 -90 -8 -164 -8 -165 -1 -1 -364 -5 -807 -8 -650 -4 -809 -8 -822 -18 -9 -8 -30 -39 -48 -70 -32 -58 -291 -502 -320 -550 -9 -15 -35 -56 -57 -92 -92 -146 -105 -171 -93 -183 9 -9 310 -11 1229 -9 669 2 1227 0 1239 -5 12 -4 51 -48 88 -98 76 -102 134 -172 218 -263 32 -34 55 -67 52 -72 -4 -7 -529 -10 -1468 -11 -804 -1 -1527 -4 -1607 -8 l-144 -6 -65 -110 c-150 -257 -301 -509 -383 -640 -49 -77 -87 -147 -86 -155 3 -13 413 -15 3633 -15 l3630 0 20 21 c11 12 43 62 71 110 28 49 133 231 233 404 220 378 209 356 187 378 -15 15 -56 18 -389 23 -205 3 -573 4 -819 2 -494 -5 -532 -2 -692 51 -219 74 -441 182 -741 363 -29 17 -19 18 440 25 259 4 950 6 1537 5 1034 -2 1067 -1 1087 17 17 16 115 177 336 556 18 30 59 100 92 155 78 129 95 164 88 175 -3 5 -24 11 -48 14 -23 3 -1117 8 -2431 10 l-2389 4 -71 78 c-39 42 -97 111 -128 153 -65 85 -152 247 -144 268 3 7 0 13 -6 13 -7 0 -9 27 -6 83 5 100 30 150 106 218 125 111 259 160 442 160 157 0 283 -31 457 -112 278 -129 514 -327 826 -693 87 -101 92 -93 187 279 73 284 100 387 174 670 36 138 68 264 70 280 2 17 6 37 10 46 14 33 -23 86 -125 181 -331 307 -666 491 -1031 568 -86 18 -273 26 -333 14z'/%3E%3C/g%3E%3C/svg%3E") no-repeat center/contain; }
        @media print { .omr { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
        .empty { text-align: center; padding: 28px 10px; color: var(--muted); font-size: 13px; } .empty .e-ic { font-size: 34px; display: block; margin-bottom: 6px; }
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
