<?php
// المنيو والطلب من الطاولة بـ QR (باقة Pro): لكل طاولة رمز خاص، يمسحه الزبون فيطلب من جواله والطلب يصل للكاشير باسم الطاولة
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'table_qr_lib.php') { http_response_code(404); exit; }

const TABLE_QR_FEATURE = 'المنيو والطلب من الطاولة بـ QR';
const TABLE_QR_SESSION_TTL = 10800; // 3 ساعات: مدة صلاحية جلسة الطاولة على جوال الزبون

function tq_db(PDO $pdo): void
{
    static $done = false;
    if ($done || $pdo->inTransaction()) return; // أوامر الجداول تُنهي المعاملات ضمنياً
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS cafe_tables (
        id INT AUTO_INCREMENT PRIMARY KEY,
        branch_id INT NOT NULL,
        table_no INT NOT NULL,
        token CHAR(16) NOT NULL,
        active TINYINT NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_token (token),
        UNIQUE KEY uq_branch_no (branch_id, table_no)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $s = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'online_orders' AND COLUMN_NAME = 'table_number'");
    if (!(int)$s->fetchColumn()) { try { $pdo->exec("ALTER TABLE online_orders ADD COLUMN table_number INT NULL"); } catch (Throwable $e) {} }
}

function tq_allowed(): bool
{
    global $cafe_t;
    return is_array($cafe_t ?? null) && cafe_feature_on($cafe_t, TABLE_QR_FEATURE);
}

function tq_branches(PDO $pdo): array
{
    try { return $pdo->query('SELECT id, branch_name FROM branches ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [1 => 'الفرع الرئيسي']; }
    catch (Throwable $e) { return [1 => 'الفرع الرئيسي']; }
}

function tq_tables(PDO $pdo, int $branchId): array
{
    tq_db($pdo);
    $s = $pdo->prepare('SELECT * FROM cafe_tables WHERE branch_id = ? ORDER BY table_no');
    $s->execute([$branchId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

/** إضافة طاولات بالأرقام من..إلى (تتجاهل الموجود) — يُرجع عدد المضاف */
function tq_add_range(PDO $pdo, int $branchId, int $from, int $to): int
{
    tq_db($pdo);
    $from = max(1, $from); $to = min(999, max($from, $to));
    if ($to - $from > 199) $to = $from + 199;
    $n = 0;
    $ins = $pdo->prepare('INSERT IGNORE INTO cafe_tables (branch_id, table_no, token, created_at) VALUES (?, ?, ?, NOW())');
    for ($i = $from; $i <= $to; $i++) { $ins->execute([$branchId, $i, bin2hex(random_bytes(8))]); $n += $ins->rowCount(); }
    return $n;
}

function tq_by_token(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{16}$/', $token)) return null;
    tq_db($pdo);
    $s = $pdo->prepare('SELECT * FROM cafe_tables WHERE token = ? AND active = 1');
    $s->execute([$token]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** رابط ملصق الطاولة: يفتح المنيو الرقمي برقم الطاولة */
function tq_url(array $t): string
{
    return rtrim(cafe_config()['base_url'], '/') . '/' . CAFE_TENANT . '/menu.php?table=' . $t['token'];
}

/** رابط المنيو العام (بدون طاولة) للواجهة أو الكاونتر */
function tq_menu_url(): string
{
    return rtrim(cafe_config()['base_url'], '/') . '/' . CAFE_TENANT . '/menu.php';
}

/** إعداد مسح ملصق الطاولة: 'order' منيو + طلب من الطاولة، 'menu' منيو للعرض فقط */
function tq_mode(PDO $pdo): string
{
    try { $v = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'table_qr_mode'")->fetchColumn(); } catch (Throwable $e) { $v = false; }
    return $v === 'menu' ? 'menu' : 'order';
}

function tq_set_mode(PDO $pdo, string $mode): void
{
    $mode = $mode === 'menu' ? 'menu' : 'order';
    $u = $pdo->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'table_qr_mode'");
    $u->execute([$mode]);
    if (!$u->rowCount()) {
        try { $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('table_qr_mode', ?)")->execute([$mode]); } catch (Throwable $e) {}
    }
}

/** إظهار قسم «كسب نقاط الولاء» في منيو الطاولة (افتراضياً ظاهر) */
function tq_loyalty_visible(PDO $pdo): bool
{
    try { $v = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'table_qr_loyalty'")->fetchColumn(); } catch (Throwable $e) { $v = false; }
    return $v !== '0';
}

function tq_set_loyalty_visible(PDO $pdo, bool $on): void
{
    $v = $on ? '1' : '0';
    $u = $pdo->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'table_qr_loyalty'");
    $u->execute([$v]);
    if (!$u->rowCount()) {
        try { $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('table_qr_loyalty', ?)")->execute([$v]); } catch (Throwable $e) {}
    }
}

/** دخول الزبون على طاولة من رمز الملصق — يُرجع صف الطاولة أو null */
function tq_enter(PDO $pdo, string $token): ?array
{
    $row = tq_by_token($pdo, $token);
    if ($row) $_SESSION['tq_table'] = ['tenant' => CAFE_TENANT, 'id' => (int)$row['id'], 'branch' => (int)$row['branch_id'], 'no' => (int)$row['table_no'], 'at' => time()];
    else unset($_SESSION['tq_table']);
    return $row;
}

/** جلسة الطاولة الحالية لزبون صفحة الطلب (أو null) */
function tq_session(): ?array
{
    $t = $_SESSION['tq_table'] ?? null;
    if (!is_array($t) || ($t['tenant'] ?? '') !== CAFE_TENANT || time() - (int)($t['at'] ?? 0) > TABLE_QR_SESSION_TTL) return null;
    return $t;
}
