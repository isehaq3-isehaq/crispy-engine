<?php
/**
 * 🧾 الفوترة الإلكترونية — سلطنة عُمان (فوترة / Peppol PINT OM)
 * المرجع: Peppol Oman Solution Architecture v1.0.5 (2026-12-15) — القسم 4 والملحق D
 *  • QR لكل فاتورة B2C (كاملة أو مبسطة): TLV مرمّز Base64 (≤ 700 حرف)
 *  • Seller UUID = UUIDv5 (namespace ثابت) على النص "1.1|01|رقم|اسم البائع|VATIN|YYYY-MM-DD|hh:mm:ss|الإجمالي|الضريبة" بأحرف كبيرة
 *  • رقم فاتورة تسلسلي فريد + حفظ دائم + سلسلة بصمات SHA-256 تمنع التلاعب بالفواتير المحفوظة
 */

const EINV_QR_VERSION = '1.1';
const EINV_TYPE_B2C = '01';
const EINV_UUID_NS = 'e0bc4ac8-b025-46e5-a76d-0c893fc3027e';

/** UUID الإصدار 5 (RFC 4122، SHA-1) */
function einv_uuid5(string $ns, string $name): string
{
    $nsBin = hex2bin(str_replace('-', '', $ns));
    $h = sha1($nsBin . $name);
    $h = substr($h, 0, 12) . '5' . substr($h, 13, 3)
       . dechex((hexdec($h[16]) & 0x3) | 0x8) . substr($h, 17, 15);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
}

function einv_tlv(int $tag, string $value): string
{
    $len = strlen($value); // طول البايتات بترميز UTF-8
    if ($len > 255) throw new RuntimeException('TLV value too long for tag ' . $tag);
    return chr($tag) . chr($len) . $value;
}

/**
 * يبني بيانات QR الرسمية.
 * $f = [number, seller, vatin, date(Y-m-d), time(H:i:s), total(incl VAT, "0.000"), vat("0.000")]
 * => ['uuid' => ..., 'qr' => base64]
 */
function einv_build_qr(array $f): array
{
    $vals = [EINV_QR_VERSION, EINV_TYPE_B2C, (string)$f['number'], (string)$f['seller'], (string)$f['vatin'], (string)$f['date'], (string)$f['time'], (string)$f['total'], (string)$f['vat']];
    $uuid = einv_uuid5(EINV_UUID_NS, mb_strtoupper(implode('|', $vals), 'UTF-8'));
    $bin = '';
    foreach ($vals as $i => $v) $bin .= einv_tlv($i + 1, $v);
    $bin .= einv_tlv(10, $uuid);
    $qr = base64_encode($bin);
    if (strlen($qr) > 700) throw new RuntimeException('QR base64 exceeds 700 characters');
    return ['uuid' => $uuid, 'qr' => $qr];
}

/** يفك QR (للتحقق والعرض) => [tag => value] */
function einv_decode_qr(string $b64): array
{
    $bin = base64_decode($b64, true);
    $out = [];
    if ($bin === false) return $out;
    for ($i = 0, $n = strlen($bin); $i + 2 <= $n;) {
        $t = ord($bin[$i]); $l = ord($bin[$i + 1]);
        $out[$t] = substr($bin, $i + 2, $l);
        $i += 2 + $l;
    }
    return $out;
}

/* ───────────── الإعدادات ───────────── */

function einv_settings(PDO $pdo): array
{
    static $cache = [];
    $oid = spl_object_id($pdo);
    if (isset($cache[$oid])) return $cache[$oid];
    // افتراضياً: QR مفعّل لكل فاتورة، والضريبة 0% حتى يحدد المدير التنفيذي نسبة
    $s = ['enabled' => '1', 'seller' => '', 'vatin' => '', 'rate' => '0', 'incl' => '1', 'prefix' => 'INV-', 'start' => '1', 'show_qr' => '1'];
    try {
        $st = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'einv\\_%'");
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) $s[substr($k, 5)] = (string)$v;
    } catch (Throwable $e) {}
    // الاسم والرقم الضريبي: إن لم يُدخلا في الإعدادات يؤخذان من بيانات المنشأة في النظام
    $s['seller_eff'] = trim($s['seller']); $s['vatin_eff'] = trim($s['vatin']);
    if ($s['seller_eff'] === '' || $s['vatin_eff'] === '') {
        $bs = [];
        try { $bs = $pdo->query('SELECT * FROM branch_settings LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) {}
        if ($s['seller_eff'] === '') $s['seller_eff'] = trim((string)($bs['company_name_ar'] ?? '')) ?: (defined('CAFE_COMPANY') ? (string)CAFE_COMPANY : '');
        if ($s['vatin_eff'] === '') $s['vatin_eff'] = strtoupper(preg_replace('/\s+/', '', (string)($bs['tax_number'] ?? ($bs['vat_number'] ?? ''))));
    }
    return $cache[$oid] = $s;
}

function einv_save_setting(PDO $pdo, string $key, string $val): void
{
    $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute(['einv_' . $key, $val]);
}

function einv_vatin_valid(string $v): bool { return (bool)preg_match('/^OM\d{10}$/', $v); }

function einv_ready(PDO $pdo): bool
{
    $s = einv_settings($pdo);
    return $s['enabled'] === '1' && $s['seller_eff'] !== '';
}

/* ───────────── قاعدة البيانات ───────────── */

/** أعمدة الفوترة على orders_payments + عدّاد الترقيم. DDL — خارج أي معاملة */
function einv_ensure(PDO $pdo): void
{
    static $done = [];
    $oid = spl_object_id($pdo);
    if (isset($done[$oid])) return;
    $done[$oid] = true;
    if ($pdo->inTransaction()) return;
    try {
        $cols = array_flip($pdo->query('SHOW COLUMNS FROM orders_payments')->fetchAll(PDO::FETCH_COLUMN));
        $add = [
            'einv_number' => 'VARCHAR(40) NULL',
            'einv_seq' => 'INT NULL',
            'einv_uuid' => 'CHAR(36) NULL',
            'einv_qr' => 'TEXT NULL',
            'einv_issued_at' => 'DATETIME NULL',
            'einv_total' => 'DECIMAL(12,3) NULL',
            'einv_vat' => 'DECIMAL(12,3) NULL',
            'einv_vat_rate' => 'DECIMAL(5,2) NULL',
            'einv_seller' => 'VARCHAR(200) NULL',
            'einv_vatin' => 'VARCHAR(20) NULL',
            'einv_hash' => 'CHAR(64) NULL',
            'einv_prev_hash' => 'CHAR(64) NULL',
            'einv_status' => "VARCHAR(16) NULL",
        ];
        foreach ($add as $c => $def) if (!isset($cols[$c])) $pdo->exec("ALTER TABLE orders_payments ADD COLUMN `$c` $def");
        $idx = $pdo->query("SHOW INDEX FROM orders_payments WHERE Key_name = 'uq_einv_number'")->fetch();
        if (!$idx) $pdo->exec('ALTER TABLE orders_payments ADD UNIQUE KEY uq_einv_number (einv_number)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS einv_counter (
            id TINYINT PRIMARY KEY,
            last_seq INT NOT NULL DEFAULT 0,
            last_hash CHAR(64) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec('INSERT IGNORE INTO einv_counter (id, last_seq) VALUES (1, 0)');
        // ترحيل لمرة واحدة: QR مفعّل لكل فاتورة والضريبة 0% (يبقى تعديل المدير بعدها كما هو)
        $mig = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'einv_defaults_v2'")->fetchColumn();
        if ($mig === false) {
            einv_save_setting($pdo, 'enabled', '1');
            einv_save_setting($pdo, 'rate', '0');
            einv_save_setting($pdo, 'defaults_v2', date('Y-m-d H:i:s'));
        }
    } catch (Throwable $e) { error_log('einv_ensure: ' . $e->getMessage()); }
}

function einv_money(float $v): string { return number_format(round($v, 3), 3, '.', ''); }

/**
 * يُصدر الفاتورة الإلكترونية لعملية بيع محفوظة: رقم تسلسلي + VAT + Seller UUID + QR + بصمة.
 * يُستدعى داخل نفس معاملة الحفظ (العدّاد يُقفل ويتراجع معها، فلا فجوات في الترقيم).
 * يعيد null إذا كانت الفوترة غير مفعّلة أو الفاتورة صادرة مسبقاً.
 */
function einv_issue(PDO $pdo, int $orderId): ?array
{
    if (!einv_ready($pdo)) return null;
    $s = einv_settings($pdo);
    $st = $pdo->prepare('SELECT * FROM orders_payments WHERE id = ? FOR UPDATE');
    $st->execute([$orderId]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o || !empty($o['einv_number']) || ($o['void_status'] ?? '') === 'reversal') return null;

    // إجمالي الفاتورة شامل الضريبة = المبلغ بعد الخصومات. المحفظة وبطاقة الهدية وسائل دفع وليست خصماً
    $total = (float)$o['total_amount'] + (float)($o['wallet_deduction'] ?? 0) + (float)($o['gift_deduction'] ?? 0);
    $rate = max(0.0, (float)$s['rate']);
    if ($s['incl'] === '1') {
        $vat = $rate > 0 ? $total * $rate / (100 + $rate) : 0.0;
    } else {
        // الأسعار لا تشمل الضريبة: الضريبة تُحتسب فوق المبلغ (يجب أن يكون الكاشير حصّلها)
        $vat = $total * $rate / 100;
        $total += $vat;
    }
    $total = round($total, 3); $vat = round($vat, 3);

    $c = $pdo->query('SELECT last_seq, last_hash FROM einv_counter WHERE id = 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
    if (!$c) { $pdo->exec('INSERT IGNORE INTO einv_counter (id, last_seq) VALUES (1, 0)'); $c = ['last_seq' => 0, 'last_hash' => null]; }
    $seq = max((int)$c['last_seq'] + 1, (int)$s['start']);
    $number = $s['prefix'] . str_pad((string)$seq, 6, '0', STR_PAD_LEFT);

    $ts = strtotime((string)$o['created_at']) ?: time();
    $f = ['number' => $number, 'seller' => $s['seller_eff'], 'vatin' => $s['vatin_eff'], 'date' => date('Y-m-d', $ts), 'time' => date('H:i:s', $ts),
          'total' => einv_money($total), 'vat' => einv_money($vat)];
    $q = einv_build_qr($f);

    $prev = (string)($c['last_hash'] ?? '');
    $canon = json_encode(['id' => $orderId, 'f' => $f, 'uuid' => $q['uuid'], 'items' => (string)$o['order_details'], 'pm' => (string)$o['payment_method'], 'branch' => (int)$o['branch_id']], JSON_UNESCAPED_UNICODE);
    $hash = hash('sha256', $prev . '|' . $canon);

    $pdo->prepare("UPDATE orders_payments SET einv_number = ?, einv_seq = ?, einv_uuid = ?, einv_qr = ?, einv_issued_at = ?, einv_total = ?, einv_vat = ?, einv_vat_rate = ?, einv_seller = ?, einv_vatin = ?, einv_hash = ?, einv_prev_hash = ?, einv_status = 'pending' WHERE id = ?")
        ->execute([$number, $seq, $q['uuid'], $q['qr'], date('Y-m-d H:i:s', $ts), $f['total'], $f['vat'], $rate, $f['seller'], $f['vatin'], $hash, $prev ?: null, $orderId]);
    $pdo->prepare('UPDATE einv_counter SET last_seq = ?, last_hash = ? WHERE id = 1')->execute([$seq, $hash]);

    return ['number' => $number, 'uuid' => $q['uuid'], 'qr' => $q['qr'], 'total' => $f['total'], 'vat' => $f['vat'], 'rate' => $rate,
            'net' => einv_money($total - $vat), 'seller' => $f['seller'], 'vatin' => $f['vatin'], 'date' => $f['date'], 'time' => $f['time']];
}

/** إعادة حساب البصمة لفاتورة محفوظة (للتحقق من عدم التلاعب) */
function einv_recompute_hash(array $o): string
{
    $f = ['number' => $o['einv_number'], 'seller' => $o['einv_seller'], 'vatin' => $o['einv_vatin'], 'date' => date('Y-m-d', strtotime($o['einv_issued_at'])), 'time' => date('H:i:s', strtotime($o['einv_issued_at'])),
          'total' => einv_money((float)$o['einv_total']), 'vat' => einv_money((float)$o['einv_vat'])];
    $canon = json_encode(['id' => (int)$o['id'], 'f' => $f, 'uuid' => $o['einv_uuid'], 'items' => (string)$o['order_details'], 'pm' => (string)$o['payment_method'], 'branch' => (int)$o['branch_id']], JSON_UNESCAPED_UNICODE);
    return hash('sha256', (string)($o['einv_prev_hash'] ?? '') . '|' . $canon);
}

/** بيانات الفاتورة الإلكترونية لعرضها/طباعتها (للفواتير الصادرة) */
function einv_payload(array $o): ?array
{
    if (empty($o['einv_number'])) return null;
    return ['number' => $o['einv_number'], 'uuid' => $o['einv_uuid'], 'qr' => $o['einv_qr'], 'total' => einv_money((float)$o['einv_total']),
            'vat' => einv_money((float)$o['einv_vat']), 'rate' => (float)$o['einv_vat_rate'], 'net' => einv_money((float)$o['einv_total'] - (float)$o['einv_vat']),
            'seller' => $o['einv_seller'], 'vatin' => $o['einv_vatin']];
}
