<?php
// 🗓️ تنسيق دوام الموظفين: الجداول + إشعارات الموظفين (داخل النظام + Web Push للجوال حتى لو النظام مغلق)
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'staff_schedule_lib.php') { http_response_code(404); exit; }

const SS_DAYS = ['السبت', 'الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة'];
const SS_KINDS = ['m' => '☀️ الصباح', 'e' => '🌙 المساء', 'o' => '🏖️ إجازة'];

function ss_ensure(PDO $pdo): void
{
    static $done = [];
    $oid = spl_object_id($pdo);
    if (isset($done[$oid])) return;
    $done[$oid] = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS staff_schedules (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            week_start DATE NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            data_json MEDIUMTEXT NULL,
            shifts_json TEXT NULL,
            remind_hour TINYINT NOT NULL DEFAULT 20,
            created_by_name VARCHAR(150) NULL,
            submitted_by_name VARCHAR(150) NULL,
            submitted_at DATETIME NULL,
            approved_by_name VARCHAR(150) NULL,
            approved_at DATETIME NULL,
            approved_json MEDIUMTEXT NULL,
            log_json TEXT NULL,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_branch_week (branch_id, week_start)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS staff_notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            branch_id INT NOT NULL DEFAULT 1,
            kind VARCHAR(20) NOT NULL DEFAULT 'info',
            title VARCHAR(200) NOT NULL,
            body TEXT NULL,
            url VARCHAR(255) NULL,
            dedup VARCHAR(150) NULL,
            created_at DATETIME NOT NULL,
            pushed_at DATETIME NULL,
            seen_at DATETIME NULL,
            UNIQUE KEY uq_dedup (dedup),
            KEY k_user (user_id, seen_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS staff_push_subs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            endpoint TEXT NOT NULL,
            endpoint_hash CHAR(64) NOT NULL,
            p256dh VARCHAR(200) NOT NULL,
            auth VARCHAR(100) NOT NULL,
            ua VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            last_ok DATETIME NULL,
            fails INT NOT NULL DEFAULT 0,
            UNIQUE KEY uq_ep (endpoint_hash),
            KEY k_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { error_log('staff_schedule ensure: ' . $e->getMessage()); }
}

function ss_now(): string { return date('Y-m-d H:i:s'); }

/** بداية الأسبوع (السبت) لأي تاريخ */
function ss_week_start(string $date): string
{
    $ts = strtotime($date) ?: time();
    $w = (int)date('w', $ts);            // 0=الأحد .. 6=السبت
    $back = ($w + 1) % 7;                // كم يوماً نرجع للسبت
    return date('Y-m-d', strtotime("-$back days", $ts));
}

function ss_default_shifts(): array
{
    return ['m' => ['from' => '07:00', 'to' => '15:00'], 'e' => ['from' => '15:00', 'to' => '23:00']];
}

function ss_time_ar(string $hm): string
{
    [$h, $m] = array_map('intval', explode(':', $hm . ':0'));
    $suf = $h < 12 ? 'ص' : 'م';
    $h12 = $h % 12; if ($h12 === 0) $h12 = 12;
    return $h12 . ($m ? ':' . str_pad((string)$m, 2, '0', STR_PAD_LEFT) : '') . ' ' . $suf;
}

function ss_shift_label(array $shifts, string $k): string
{
    if ($k === 'o') return SS_KINDS['o'];
    $s = $shifts[$k] ?? ss_default_shifts()[$k];
    return SS_KINDS[$k] . ' (' . ss_time_ar($s['from']) . ' – ' . ss_time_ar($s['to']) . ')';
}

function ss_branches(PDO $pdo): array
{
    try { return $pdo->query('SELECT id, branch_name FROM branches ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [1 => 'الفرع الرئيسي']; }
    catch (Throwable $e) { return [1 => 'الفرع الرئيسي']; }
}

/** موظفو الفرع النشطون: [id => ['name','role']] */
function ss_employees(PDO $pdo, int $branch): array
{
    $out = [];
    try {
        $st = $pdo->prepare("SELECT id, name, role FROM employees WHERE status = 'active' AND (branch_id = ? OR assigned_branch_id = ?) ORDER BY name");
        $st->execute([$branch, $branch]);
        foreach ($st as $r) $out[(int)$r['id']] = ['name' => (string)$r['name'], 'role' => (string)$r['role']];
    } catch (Throwable $e) {}
    return $out;
}

function ss_role_ar(string $r): string
{
    return ['executive' => 'مدير تنفيذي', 'branch_manager' => 'مدير فرع', 'cashier' => 'كاشير', 'kitchen_staff' => 'مطبخ', 'kitchen' => 'مطبخ', 'barista' => 'باريستا', 'waiter' => 'نادل'][$r] ?? $r;
}

/** حسابات الدخول المرتبطة بموظف (employee_id أو تطابق الاسم) */
function ss_users_for_employee(PDO $pdo, int $empId, string $empName): array
{
    $ids = [];
    try {
        $st = $pdo->prepare('SELECT id FROM users WHERE employee_id = ?');
        $st->execute([$empId]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids && trim($empName) !== '') {
            $st = $pdo->prepare('SELECT id FROM users WHERE TRIM(full_name) = TRIM(?)');
            $st->execute([$empName]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (Throwable $e) {}
    return $ids;
}

/** الموظف المرتبط بالمستخدم الحالي */
function ss_employee_for_user(PDO $pdo, int $userId): ?array
{
    try {
        $st = $pdo->prepare('SELECT u.employee_id, u.full_name FROM users u WHERE u.id = ?');
        $st->execute([$userId]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) return null;
        if ((int)$u['employee_id'] > 0) {
            $st = $pdo->prepare('SELECT id, name, role, branch_id, assigned_branch_id FROM employees WHERE id = ?');
            $st->execute([(int)$u['employee_id']]);
            if ($e = $st->fetch(PDO::FETCH_ASSOC)) return $e;
        }
        if (trim((string)$u['full_name']) !== '') {
            $st = $pdo->prepare('SELECT id, name, role, branch_id, assigned_branch_id FROM employees WHERE TRIM(name) = TRIM(?) ORDER BY status = \'active\' DESC LIMIT 1');
            $st->execute([$u['full_name']]);
            if ($e = $st->fetch(PDO::FETCH_ASSOC)) return $e;
        }
    } catch (Throwable $e) {}
    return null;
}

function ss_empty_data(): array
{
    $d = [];
    for ($i = 0; $i < 7; $i++) $d[$i] = ['m' => [], 'e' => [], 'o' => []];
    return $d;
}

function ss_clean_data($raw, array $validIds): array
{
    $d = ss_empty_data();
    if (!is_array($raw)) return $d;
    for ($i = 0; $i < 7; $i++) {
        foreach (['m', 'e', 'o'] as $k) {
            $list = $raw[$i][$k] ?? ($raw[(string)$i][$k] ?? []);
            if (!is_array($list)) continue;
            foreach ($list as $id) {
                $id = (int)$id;
                if ($id > 0 && isset($validIds[$id]) && !in_array($id, $d[$i][$k], true)) $d[$i][$k][] = $id;
            }
        }
    }
    return $d;
}

function ss_load(PDO $pdo, int $branch, string $weekStart): ?array
{
    $st = $pdo->prepare('SELECT * FROM staff_schedules WHERE branch_id = ? AND week_start = ?');
    $st->execute([$branch, $weekStart]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $r['data'] = json_decode((string)$r['data_json'], true) ?: ss_empty_data();
    $r['approved'] = json_decode((string)$r['approved_json'], true) ?: null;
    $r['shifts'] = json_decode((string)$r['shifts_json'], true) ?: ss_default_shifts();
    $r['log'] = json_decode((string)$r['log_json'], true) ?: [];
    return $r;
}

/** نص دوام موظف خلال أسبوع: "السبت مساء، الأحد صباح ..." */
function ss_employee_week_text(array $data, int $empId): string
{
    $parts = [];
    $short = ['m' => 'صباح', 'e' => 'مساء', 'o' => 'إجازة'];
    for ($i = 0; $i < 7; $i++) {
        $t = [];
        foreach (['m', 'e', 'o'] as $k) if (in_array($empId, $data[$i][$k] ?? [], true)) $t[] = $short[$k];
        if ($t) $parts[] = SS_DAYS[$i] . ' ' . implode(' + ', $t);
    }
    return $parts ? implode('، ', $parts) : 'لا يوجد لك دوام مسجّل هذا الأسبوع';
}

function ss_employee_slots(array $data, int $empId): array
{
    $out = [];
    for ($i = 0; $i < 7; $i++) foreach (['m', 'e', 'o'] as $k) if (in_array($empId, $data[$i][$k] ?? [], true)) $out[] = $i . $k;
    return $out;
}

/* ═════════════ الإشعارات ═════════════ */

/** يسجل إشعاراً للمستخدم ويرسله فوراً لأجهزته المفعّلة. يرجع false إن كان مكرراً (dedup) */
function ss_notify(PDO $pdo, int $userId, int $branch, string $kind, string $title, string $body, string $url = 'my_schedule.php', ?string $dedup = null): bool
{
    ss_ensure($pdo);
    try {
        $pdo->prepare('INSERT INTO staff_notifications (user_id, branch_id, kind, title, body, url, dedup, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $branch, $kind, mb_substr($title, 0, 200), $body, $url, $dedup, ss_now()]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) == 1062) return false; // أُرسل سابقاً
        error_log('ss_notify: ' . $e->getMessage());
        return false;
    }
    $nid = (int)$pdo->lastInsertId();
    ss_push_user($pdo, $userId, ['title' => $title, 'body' => $body, 'url' => $url, 'tag' => 'ss-' . $nid, 'nid' => $nid]);
    $pdo->prepare('UPDATE staff_notifications SET pushed_at = ? WHERE id = ?')->execute([ss_now(), $nid]);
    return true;
}

function ss_push_user(PDO $pdo, int $userId, array $payload): int
{
    $sent = 0;
    try {
        $st = $pdo->prepare('SELECT * FROM staff_push_subs WHERE user_id = ?');
        $st->execute([$userId]);
        $subs = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return 0; }
    if (!$subs) return 0;
    $keys = ss_vapid_keys($pdo);
    if (!$keys) return 0;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    foreach ($subs as $s) {
        $code = ss_webpush_send($s['endpoint'], $s['p256dh'], $s['auth'], $json, $keys);
        if ($code >= 200 && $code < 300) {
            $sent++;
            $pdo->prepare('UPDATE staff_push_subs SET last_ok = ?, fails = 0 WHERE id = ?')->execute([ss_now(), $s['id']]);
        } elseif (in_array($code, [404, 410], true) || (int)$s['fails'] >= 20) {
            $pdo->prepare('DELETE FROM staff_push_subs WHERE id = ?')->execute([$s['id']]); // الاشتراك انتهى من المتصفح
        } else {
            $pdo->prepare('UPDATE staff_push_subs SET fails = fails + 1 WHERE id = ?')->execute([$s['id']]);
            error_log('staff push http ' . $code);
        }
    }
    return $sent;
}

/* ═════════════ Web Push (VAPID + aes128gcm) بدون مكتبات خارجية ═════════════ */

function ss_b64u(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function ss_b64u_dec(string $s): string { $s = strtr(trim($s), '-_', '+/'); return (string)base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

function ss_setting_get(PDO $pdo, string $k): string
{
    try { $st = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $st->execute([$k]); return (string)$st->fetchColumn(); }
    catch (Throwable $e) { return ''; }
}

function ss_setting_set(PDO $pdo, string $k, string $v): void
{
    $u = $pdo->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?');
    $u->execute([$v, $k]);
    if ($u->rowCount() === 0 && ss_setting_get($pdo, $k) !== $v) $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, $v]);
}

function ss_ec_public_raw($key): string
{
    $d = openssl_pkey_get_details($key);
    $x = str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT);
    $y = str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    return "\x04" . $x . $y;
}

function ss_ec_new()
{
    return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
}

/** مفاتيح VAPID للعميل (تُنشأ مرة واحدة وتُحفظ في إعدادات النظام) */
function ss_vapid_keys(PDO $pdo): ?array
{
    static $cache = [];
    $oid = spl_object_id($pdo);
    if (isset($cache[$oid])) return $cache[$oid];
    $pem = ss_setting_get($pdo, 'staff_vapid_private');
    $pub = ss_setting_get($pdo, 'staff_vapid_public');
    if ($pem === '' || $pub === '') {
        $k = ss_ec_new();
        if (!$k) { error_log('staff push: cannot create EC key'); return null; }
        openssl_pkey_export($k, $pem);
        $pub = ss_b64u(ss_ec_public_raw($k));
        ss_setting_set($pdo, 'staff_vapid_private', $pem);
        ss_setting_set($pdo, 'staff_vapid_public', $pub);
    }
    $priv = openssl_pkey_get_private($pem);
    if (!$priv) return null;
    return $cache[$oid] = ['priv' => $priv, 'pub' => $pub];
}

/** توقيع DER → R||S بطول 64 */
function ss_der_to_raw(string $der): string
{
    $o = 3; // 0x30 len 0x02
    if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
    $rl = ord($der[$o]); $r = substr($der, $o + 1, $rl); $o += 1 + $rl + 1;
    $sl = ord($der[$o]); $s = substr($der, $o + 1, $sl);
    $r = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT);
    $s = str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    return $r . $s;
}

function ss_vapid_jwt(string $endpoint, $priv): string
{
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $h = ss_b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = ss_b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'https://cafe.adwa-kamma.com']));
    openssl_sign($h . '.' . $c, $sig, $priv, OPENSSL_ALGO_SHA256);
    return $h . '.' . $c . '.' . ss_b64u(ss_der_to_raw($sig));
}

/** تشفير الرسالة حسب RFC 8291 (aes128gcm) */
function ss_webpush_encrypt(string $payload, string $uaPubB64, string $authB64): ?string
{
    $uaPub = ss_b64u_dec($uaPubB64);
    $auth = ss_b64u_dec($authB64);
    if (strlen($uaPub) !== 65 || strlen($auth) < 16) return null;
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $uaPub;
    $uaKey = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
    $eph = ss_ec_new();
    if (!$uaKey || !$eph) return null;
    $asPub = ss_ec_public_raw($eph);
    $shared = openssl_pkey_derive($uaKey, $eph, 32);
    if ($shared === false) return null;
    $prkKey = hash_hmac('sha256', $shared, $auth, true);
    $ikm = substr(hash_hmac('sha256', "WebPush: info\0" . $uaPub . $asPub . "\x01", $prkKey, true), 0, 32);
    $salt = random_bytes(16);
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
    $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
    $tag = '';
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ct === false) return null;
    return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}

function ss_webpush_send(string $endpoint, string $p256dh, string $auth, string $payload, array $keys): int
{
    if (!preg_match('~^https://~', $endpoint)) return 400;
    $body = ss_webpush_encrypt($payload, $p256dh, $auth);
    if ($body === null) return 400;
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high',
            'Authorization: vapid t=' . ss_vapid_jwt($endpoint, $keys['priv']) . ', k=' . $keys['pub'],
        ],
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}

/* ═════════════ إرسال الجدول المعتمد + التذكير ═════════════ */

/** بعد الاعتماد: إشعار لكل موظف بجدوله، أو «تم تعديل دوامك» لمن تغيّر دوامه فقط */
function ss_publish(PDO $pdo, array $sched, array $employees): array
{
    $data = $sched['data'];
    $prev = $sched['approved'];           // آخر نسخة معتمدة (قبل هذا الاعتماد)
    $ws = $sched['week_start'];
    $we = date('Y-m-d', strtotime($ws . ' +6 days'));
    $range = date('j/n', strtotime($ws)) . ' – ' . date('j/n', strtotime($we));
    $stats = ['employees' => 0, 'notified' => 0, 'no_account' => []];
    foreach ($employees as $eid => $e) {
        $now = ss_employee_slots($data, $eid);
        $old = $prev ? ss_employee_slots($prev, $eid) : null;
        if ($old !== null && $old === $now) continue;            // لم يتغير دوامه
        if ($old === null && !$now) continue;                   // ليس في الجدول
        $stats['employees']++;
        $users = ss_users_for_employee($pdo, $eid, $e['name']);
        if (!$users) { $stats['no_account'][] = $e['name']; continue; }
        $txt = ss_employee_week_text($data, $eid);
        if ($old === null) { $title = '📅 جدول دوامك الجديد (' . $range . ')'; $kind = 'publish'; }
        else { $title = '✏️ تم تعديل دوامك (' . $range . ')'; $kind = 'change'; }
        foreach ($users as $uid) {
            ss_notify($pdo, $uid, (int)$sched['branch_id'], $kind, $title, $txt, 'my_schedule.php?week=' . $ws, $kind . ':' . $sched['id'] . ':' . $uid . ':' . substr(md5(json_encode($now)), 0, 10));
            $stats['notified']++;
        }
    }
    return $stats;
}

/** تذكير قبل يوم (يُستدعى من المهمة الدورية، ويُستدعى أيضاً عند فتح النظام احتياطياً) */
function ss_run_reminders(PDO $pdo): int
{
    ss_ensure($pdo);
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $hour = (int)date('G');
    $ws = ss_week_start($tomorrow);
    $dayIdx = (int)round((strtotime($tomorrow) - strtotime($ws)) / 86400);
    $st = $pdo->prepare("SELECT * FROM staff_schedules WHERE week_start = ? AND approved_json IS NOT NULL");
    $st->execute([$ws]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($hour < (int)$r['remind_hour']) continue;
        $data = json_decode((string)$r['approved_json'], true) ?: [];
        $shifts = json_decode((string)$r['shifts_json'], true) ?: ss_default_shifts();
        $emps = ss_employees($pdo, (int)$r['branch_id']);
        $day = $data[$dayIdx] ?? ['m' => [], 'e' => [], 'o' => []];
        foreach ($emps as $eid => $e) {
            $t = [];
            foreach (['m', 'e'] as $k) if (in_array($eid, $day[$k] ?? [], true)) $t[] = ss_shift_label($shifts, $k);
            if (!$t) continue;
            $body = 'غداً ' . SS_DAYS[$dayIdx] . ' ' . date('j/n', strtotime($tomorrow)) . ' — ' . implode(' + ', $t) . '.';
            foreach (ss_users_for_employee($pdo, $eid, $e['name']) as $uid) {
                if (ss_notify($pdo, $uid, (int)$r['branch_id'], 'reminder', '⏰ تذكير بدوام الغد', $body, 'my_schedule.php', 'rem:' . $r['branch_id'] . ':' . $tomorrow . ':' . $eid . ':' . $uid)) $n++;
            }
        }
    }
    return $n;
}

/* ═════════════ صندوق «تفعيل الإشعارات على هذا الجهاز» (دوامي + صفحة التنسيق للمدراء) ═════════════ */
function ss_push_box_html(): string
{
    return <<<'HTML'
<div class="pushbox" style="border:2px dashed #A7F3D0;background:#F0FDF4;border-radius:14px;padding:14px;line-height:1.9">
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
HTML;
}

function ss_push_box_js(string $csrf): string
{
    return '<script>window.SSP={csrf:' . json_encode($csrf) . '};</script><script>' . <<<'JS'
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

JS
    . '</script>';
}

/** إشعار المدراء المخوّلين بالاعتماد: كل مدير تنفيذي + مدير الفرع نفسه (عدا من رفع الجدول) */
function ss_notify_approvers(PDO $pdo, int $branch, int $exceptUser, string $title, string $body, string $url, string $dedupBase): int
{
    $n = 0;
    try {
        $st = $pdo->prepare("SELECT id FROM users WHERE id <> ? AND (role = 'executive' OR (role = 'branch_manager' AND branch_id = ?))");
        $st->execute([$exceptUser, $branch]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) if (ss_notify($pdo, (int)$uid, $branch, 'approval', $title, $body, $url, $dedupBase . ':' . $uid)) $n++;
    } catch (Throwable $e) { error_log('ss_notify_approvers: ' . $e->getMessage()); }
    return $n;
}

/* ═════════════ إشعار الطلبات الأونلاين للموظفين المداومين الآن ═════════════ */

/** موظفو الشفت الحالي حسب الجدول المعتمد (يدعم الشفت الممتد بعد منتصف الليل) => [employee_id, ...] */
function ss_on_shift_employees(PDO $pdo, int $branch, ?int $ts = null): array
{
    ss_ensure($pdo);
    $ts = $ts ?? time();
    $now = date('H:i', $ts);
    $get = function (string $date) use ($pdo, $branch) {
        $ws = ss_week_start($date);
        $st = $pdo->prepare('SELECT approved_json, shifts_json FROM staff_schedules WHERE branch_id = ? AND week_start = ? AND approved_json IS NOT NULL');
        $st->execute([$branch, $ws]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $idx = (int)round((strtotime($date) - strtotime($ws)) / 86400);
        return ['day' => (json_decode((string)$r['approved_json'], true) ?: [])[$idx] ?? [], 'shifts' => json_decode((string)$r['shifts_json'], true) ?: ss_default_shifts()];
    };
    $out = [];
    $today = $get(date('Y-m-d', $ts));
    $yest = $get(date('Y-m-d', $ts - 86400));
    foreach (['m', 'e'] as $k) {
        if ($today) {
            $f = $today['shifts'][$k]['from'] ?? ''; $t = $today['shifts'][$k]['to'] ?? '';
            $in = $f <= $t ? ($now >= $f && $now < $t) : ($now >= $f);          // شفت عادي / بدايته اليوم ويمتد بعد منتصف الليل
            if ($in) $out = array_merge($out, $today['day'][$k] ?? []);
        }
        if ($yest) {
            $f = $yest['shifts'][$k]['from'] ?? ''; $t = $yest['shifts'][$k]['to'] ?? '';
            if ($f > $t && $now < $t) $out = array_merge($out, $yest['day'][$k] ?? []); // تكملة شفت الأمس بعد منتصف الليل
        }
    }
    return array_values(array_unique(array_map('intval', $out)));
}

/** يرسل إشعار «طلب جديد» لأجهزة المداومين الآن. يُستدعى بعد إرسال الرد للزبون حتى لا يتأخر */
function ss_order_push(PDO $pdo, int $branch, int $orderId, string $custName, float $total, string $tableNo = '', string $car = ''): int
{
    $emps = ss_on_shift_employees($pdo, $branch);
    if (!$emps) return 0;
    $names = ss_employees($pdo, $branch);
    $where = $tableNo !== '' ? '🍽️ طاولة ' . $tableNo : ($car !== '' ? '🚗 سيارة ' . $car : '📱 أونلاين');
    $payload = [
        'title' => ($tableNo !== '' ? '🍽️ طلب جديد من الطاولة ' . $tableNo : '🛎️ طلب أونلاين جديد') . ' #' . $orderId,
        'body' => 'الزبون: ' . ($custName !== '' ? $custName : 'زائر') . ' — ' . number_format($total, 3) . ' ر.ع · ' . $where,
        'url' => 'pos.php', 'tag' => 'order-' . $orderId,
    ];
    $sent = 0; $seen = [];
    foreach ($emps as $eid) {
        foreach (ss_users_for_employee($pdo, $eid, $names[$eid]['name'] ?? '') as $uid) {
            if (isset($seen[$uid])) continue;
            $seen[$uid] = 1;
            $sent += ss_push_user($pdo, $uid, $payload);
        }
    }
    return $sent;
}

/** يجدول الإشعار ليُرسل بعد انتهاء الطلب (الزبون لا ينتظر اتصال خوادم الإشعارات) */
function ss_order_push_later(PDO $pdo, int $branch, int $orderId, string $custName, float $total, string $tableNo = '', string $car = ''): void
{
    register_shutdown_function(function () use ($pdo, $branch, $orderId, $custName, $total, $tableNo, $car) {
        if (function_exists('litespeed_finish_request')) @litespeed_finish_request();
        elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        @set_time_limit(40);
        try { ss_order_push($pdo, $branch, $orderId, $custName, $total, $tableNo, $car); } catch (Throwable $e) { error_log('ss_order_push: ' . $e->getMessage()); }
    });
}

/* ═════════════ 🔄 تغيير الشفت: طلب ← قبول زميل ← اعتماد المدير ═════════════ */

function ss_swap_ensure(PDO $pdo): void
{
    static $done = [];
    $oid = spl_object_id($pdo);
    if (isset($done[$oid])) return;
    $done[$oid] = true;
    ss_ensure($pdo);
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS staff_swap_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            requester_emp_id INT NOT NULL,
            requester_user_id INT NOT NULL,
            requester_name VARCHAR(150) NULL,
            slots_json TEXT NOT NULL,
            note VARCHAR(255) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            created_at DATETIME NOT NULL,
            decided_by_name VARCHAR(150) NULL,
            decided_at DATETIME NULL,
            result_json TEXT NULL,
            KEY k_branch (branch_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS staff_swap_offers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id INT NOT NULL,
            emp_id INT NOT NULL,
            user_id INT NOT NULL,
            emp_name VARCHAR(150) NULL,
            slot VARCHAR(20) NOT NULL,
            created_at DATETIME NOT NULL,
            chosen TINYINT NOT NULL DEFAULT 0,
            UNIQUE KEY uq_offer (request_id, emp_id, slot),
            KEY k_req (request_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { error_log('ss_swap_ensure: ' . $e->getMessage()); }
}

function ss_slot_key(string $d, string $k): string { return $d . '|' . $k; }
function ss_slot_parse(string $key): ?array
{
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})\|([me])$/', $key, $m)) return null;
    return ['d' => $m[1], 'k' => $m[2]];
}
function ss_slot_label(string $d, string $k): string
{
    $idx = (int)round((strtotime($d) - strtotime(ss_week_start($d))) / 86400);
    return SS_DAYS[$idx] . ' ' . date('j/n', strtotime($d)) . ' ' . ($k === 'm' ? '☀️ صباح' : '🌙 مساء');
}

/** يوم من الجدول المعتمد: ['sched'=>row, 'idx'=>i, 'day'=>[m,e,o]] */
function ss_day_of(PDO $pdo, int $branch, string $date): ?array
{
    $s = ss_load($pdo, $branch, ss_week_start($date));
    if (!$s || !$s['approved']) return null;
    $idx = (int)round((strtotime($date) - strtotime($s['week_start'])) / 86400);
    return ['sched' => $s, 'idx' => $idx, 'day' => $s['approved'][$idx] ?? ['m' => [], 'e' => [], 'o' => []]];
}

function ss_emp_branches(array $emp): array
{
    return array_values(array_unique(array_filter([(int)($emp['assigned_branch_id'] ?? 0), (int)($emp['branch_id'] ?? 0)])));
}

/** المربعات التي يقدر الموظف يغطيها من الطلب (ليس عنده دوام في نفس الفترة، والطالب ما زال فيها) */
function ss_swap_free_slots(PDO $pdo, array $req, int $empId): array
{
    $out = [];
    if ($empId === (int)$req['requester_emp_id']) return $out;
    foreach (json_decode((string)$req['slots_json'], true) ?: [] as $s) {
        if ($s['d'] < date('Y-m-d')) continue;
        $day = ss_day_of($pdo, (int)$req['branch_id'], $s['d']);
        if (!$day) continue;
        if (!in_array((int)$req['requester_emp_id'], $day['day'][$s['k']] ?? [], true)) continue; // تغيّر الجدول
        if (in_array($empId, $day['day'][$s['k']] ?? [], true)) continue;                         // عنده دوام في نفس الفترة
        $out[] = ['key' => ss_slot_key($s['d'], $s['k']), 'label' => ss_slot_label($s['d'], $s['k']), 'off' => in_array($empId, $day['day']['o'] ?? [], true), 'dbl' => in_array($empId, $day['day'][$s['k'] === 'm' ? 'e' : 'm'] ?? [], true)];
    }
    return $out;
}

/** إنشاء طلب تغيير شفت وإشعار كل زميل غير مداوم في تلك الفترات */
function ss_swap_create(PDO $pdo, array $emp, int $uid, array $keys, string $note): array
{
    ss_swap_ensure($pdo);
    $eid = (int)$emp['id'];
    $slots = []; $branch = 0;
    foreach (array_unique($keys) as $key) {
        $s = ss_slot_parse((string)$key);
        if (!$s || $s['d'] < date('Y-m-d')) continue;
        foreach (ss_emp_branches($emp) as $b) {
            $day = ss_day_of($pdo, $b, $s['d']);
            if ($day && in_array($eid, $day['day'][$s['k']] ?? [], true)) {
                if ($branch && $branch !== $b) return ['ok' => false, 'msg' => 'اختر فترات من نفس الفرع فقط.'];
                $branch = $b; $slots[] = $s; break;
            }
        }
    }
    if (!$slots) return ['ok' => false, 'msg' => 'اختر مربعاً واحداً على الأقل من شفتاتك القادمة.'];
    // منع تكرار نفس الفترة في طلب مفتوح آخر
    $st = $pdo->prepare("SELECT slots_json FROM staff_swap_requests WHERE requester_emp_id = ? AND status = 'open'");
    $st->execute([$eid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $j) foreach (json_decode($j, true) ?: [] as $o) foreach ($slots as $s)
        if ($o['d'] === $s['d'] && $o['k'] === $s['k']) return ['ok' => false, 'msg' => 'يوجد لك طلب مفتوح يشمل ' . ss_slot_label($s['d'], $s['k']) . '.'];
    usort($slots, fn($a, $b) => strcmp($a['d'] . $a['k'], $b['d'] . $b['k']));
    $pdo->prepare('INSERT INTO staff_swap_requests (branch_id, requester_emp_id, requester_user_id, requester_name, slots_json, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$branch, $eid, $uid, $emp['name'], json_encode($slots), mb_substr(trim($note), 0, 250), ss_now()]);
    $id = (int)$pdo->lastInsertId();
    $req = ss_swap_get($pdo, $id);
    $n = 0;
    foreach (ss_employees($pdo, $branch) as $oid => $o) {
        if ($oid === $eid) continue;
        $free = ss_swap_free_slots($pdo, $req, $oid);
        if (!$free) continue;
        $body = 'يبحث عن بديل في: ' . implode('، ', array_column($free, 'label')) . ($req['note'] ? ' — «' . $req['note'] . '»' : '') . '. هل تقدر تغطي؟';
        foreach (ss_users_for_employee($pdo, $oid, $o['name']) as $u)
            if (ss_notify($pdo, $u, $branch, 'swap', '🔄 ' . $emp['name'] . ' يطلب تغيير شفت', $body, 'my_schedule.php#swaps', 'swapreq:' . $id . ':' . $u)) $n++;
    }
    return ['ok' => true, 'id' => $id, 'notified' => $n, 'msg' => '✅ أُرسل طلب تغيير الشفت' . ($n ? ' لـ ' . $n . ' من زملائك غير المداومين في تلك الفترات.' : '. لا يوجد حالياً زميل متاح في تلك الفترات (أو لم يفعّل حسابه).')];
}

function ss_swap_get(PDO $pdo, int $id): ?array
{
    ss_swap_ensure($pdo);
    $st = $pdo->prepare('SELECT * FROM staff_swap_requests WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function ss_swap_offers(PDO $pdo, int $reqId): array
{
    $st = $pdo->prepare('SELECT * FROM staff_swap_offers WHERE request_id = ? ORDER BY id');
    $st->execute([$reqId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** زميل يقبل تغطية فترة أو أكثر */
function ss_swap_offer(PDO $pdo, int $reqId, array $emp, int $uid, array $keys): array
{
    $req = ss_swap_get($pdo, $reqId);
    if (!$req || $req['status'] !== 'open') return ['ok' => false, 'msg' => 'هذا الطلب لم يعد مفتوحاً.'];
    $free = array_column(ss_swap_free_slots($pdo, $req, (int)$emp['id']), 'label', 'key');
    $added = [];
    foreach (array_unique($keys) as $k) {
        if (!isset($free[$k])) continue;
        $ins = $pdo->prepare('INSERT IGNORE INTO staff_swap_offers (request_id, emp_id, user_id, emp_name, slot, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([$reqId, (int)$emp['id'], $uid, $emp['name'], $k, ss_now()]);
        if ($ins->rowCount()) $added[] = $free[$k];
    }
    if (!$added) return ['ok' => false, 'msg' => 'اختر فترة واحدة على الأقل متاحة لك (أو سبق أن قبلتها).'];
    $txt = implode('، ', $added);
    ss_notify($pdo, (int)$req['requester_user_id'], (int)$req['branch_id'], 'swap', '🤝 ' . $emp['name'] . ' وافق يغطي شفتك', $txt . ' — بانتظار اعتماد المدير.', 'my_schedule.php#swaps', 'swapoffer:' . $reqId . ':' . $emp['id'] . ':' . md5($txt));
    ss_notify_approvers($pdo, (int)$req['branch_id'], 0, '🔄 تغيير شفت بانتظار اعتمادك',
        $req['requester_name'] . ' ← ' . $emp['name'] . ': ' . $txt . '.', 'staff_schedule.php?branch=' . $req['branch_id'] . '#swaps', 'swapappr:' . $reqId . ':' . $emp['id'] . ':' . md5($txt));
    return ['ok' => true, 'msg' => '✅ شكراً! وصل قبولك لـ ' . $req['requester_name'] . ' وللمدير لاعتماده: ' . $txt];
}

/** اعتماد (أو رفض) المدير: $choice = [slotKey => empId] */
function ss_swap_decide(PDO $pdo, int $reqId, bool $approve, array $choice, string $who): array
{
    $req = ss_swap_get($pdo, $reqId);
    if (!$req || $req['status'] !== 'open') return ['ok' => false, 'msg' => 'هذا الطلب لم يعد مفتوحاً.'];
    $branch = (int)$req['branch_id'];
    $offers = ss_swap_offers($pdo, $reqId);
    $now = ss_now();
    if (!$approve) {
        $pdo->prepare("UPDATE staff_swap_requests SET status = 'rejected', decided_by_name = ?, decided_at = ? WHERE id = ?")->execute([$who, $now, $reqId]);
        ss_notify($pdo, (int)$req['requester_user_id'], $branch, 'swap', '❌ لم يُعتمد طلب تغيير الشفت', 'رفضه ' . $who . '. دوامك يبقى كما هو.', 'my_schedule.php#swaps', 'swaprej:' . $reqId);
        foreach (array_unique(array_column($offers, 'user_id')) as $u) ss_notify($pdo, (int)$u, $branch, 'swap', 'ℹ️ لم يُعتمد تغيير الشفت', 'طلب ' . $req['requester_name'] . ' لم يُعتمد — لا تغيير على دوامك.', 'my_schedule.php#swaps', 'swaprej:' . $reqId . ':' . $u);
        return ['ok' => true, 'msg' => 'تم رفض الطلب وإبلاغ الموظفين.'];
    }
    $byEmp = [];
    foreach ($offers as $o) $byEmp[$o['slot']][(int)$o['emp_id']] = $o;
    $done = []; $skipped = []; $perUser = [];
    $emps = ss_employees($pdo, $branch);
    $rq = (int)$req['requester_emp_id'];
    $pdo->beginTransaction();
    try {
        foreach (json_decode((string)$req['slots_json'], true) ?: [] as $s) {
            $key = ss_slot_key($s['d'], $s['k']);
            $lbl = ss_slot_label($s['d'], $s['k']);
            $cid = (int)($choice[$key] ?? 0);
            if (!$cid || !isset($byEmp[$key][$cid])) { $skipped[] = $lbl . ' (لم يُختر بديل)'; continue; }
            if ($s['d'] < date('Y-m-d')) { $skipped[] = $lbl . ' (فات موعده)'; continue; }
            $ws = ss_week_start($s['d']);
            $st = $pdo->prepare('SELECT * FROM staff_schedules WHERE branch_id = ? AND week_start = ? FOR UPDATE');
            $st->execute([$branch, $ws]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            $idx = (int)round((strtotime($s['d']) - strtotime($ws)) / 86400);
            $ap = $row ? json_decode((string)$row['approved_json'], true) : null;
            if (!$ap || !in_array($rq, $ap[$idx][$s['k']] ?? [], true)) { $skipped[] = $lbl . ' (تغيّر الجدول)'; continue; }
            if (in_array($cid, $ap[$idx][$s['k']] ?? [], true)) { $skipped[] = $lbl . ' (البديل أصبح مداوماً)'; continue; }
            $dr = json_decode((string)$row['data_json'], true) ?: $ap;
            foreach (['ap', 'dr'] as $v) {
                $d = &$$v;
                $d[$idx][$s['k']] = array_values(array_filter($d[$idx][$s['k']] ?? [], fn($x) => (int)$x !== $rq));
                if (!in_array($cid, $d[$idx][$s['k']], true)) $d[$idx][$s['k']][] = $cid;
                $d[$idx]['o'] = array_values(array_filter($d[$idx]['o'] ?? [], fn($x) => (int)$x !== $cid)); // البديل لم يعد في إجازة ذلك اليوم
                unset($d);
            }
            $log = json_decode((string)$row['log_json'], true) ?: [];
            $log[] = [$now, '🔄 تغيير شفت ' . $lbl . ': ' . $req['requester_name'] . ' ← ' . ($emps[$cid]['name'] ?? $byEmp[$key][$cid]['emp_name']) . ' — اعتمده ' . $who];
            $pdo->prepare('UPDATE staff_schedules SET approved_json = ?, data_json = ?, log_json = ?, updated_at = ? WHERE id = ?')
                ->execute([json_encode($ap), json_encode($dr), json_encode(array_slice($log, -30), JSON_UNESCAPED_UNICODE), $now, $row['id']]);
            $pdo->prepare('UPDATE staff_swap_offers SET chosen = 1 WHERE request_id = ? AND emp_id = ? AND slot = ?')->execute([$reqId, $cid, $key]);
            $done[] = ['slot' => $key, 'label' => $lbl, 'emp' => $cid, 'name' => $emps[$cid]['name'] ?? $byEmp[$key][$cid]['emp_name']];
            $perUser[(int)$byEmp[$key][$cid]['user_id']][] = $lbl;
        }
        if (!$done) { $pdo->rollBack(); return ['ok' => false, 'msg' => 'لم يُعتمد شيء: ' . ($skipped ? implode('، ', $skipped) : 'اختر بديلاً لفترة واحدة على الأقل.')]; }
        $pdo->prepare("UPDATE staff_swap_requests SET status = 'approved', decided_by_name = ?, decided_at = ?, result_json = ? WHERE id = ?")
            ->execute([$who, $now, json_encode(['done' => $done, 'skipped' => $skipped], JSON_UNESCAPED_UNICODE), $reqId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('ss_swap_decide: ' . $e->getMessage());
        return ['ok' => false, 'msg' => 'تعذّر الاعتماد، حاول مرة أخرى.'];
    }
    $sum = implode('، ', array_map(fn($x) => $x['label'] . ' ← ' . $x['name'], $done));
    ss_notify($pdo, (int)$req['requester_user_id'], $branch, 'change', '✅ اعتُمد تغيير شفتك', $sum . ($skipped ? ' · لم يتغير: ' . implode('، ', $skipped) : '') . '.', 'my_schedule.php', 'swapok:' . $reqId);
    foreach ($perUser as $u => $lbls) ss_notify($pdo, $u, $branch, 'change', '✅ اعتُمدت تغطيتك للشفت', 'أصبح عليك دوام: ' . implode('، ', $lbls) . ' (بدلاً من ' . $req['requester_name'] . ').', 'my_schedule.php', 'swapok:' . $reqId . ':' . $u);
    foreach (array_unique(array_column($offers, 'user_id')) as $u) if (!isset($perUser[(int)$u]))
        ss_notify($pdo, (int)$u, $branch, 'swap', 'ℹ️ تم اختيار زميل آخر للتغطية', 'شكراً لقبولك — اعتمد المدير زميلاً آخر لطلب ' . $req['requester_name'] . '.', 'my_schedule.php#swaps', 'swapok:' . $reqId . ':' . $u);
    return ['ok' => true, 'msg' => '✅ اعتُمد التغيير وعُدّل الجدول: ' . $sum . ($skipped ? ' · لم يتغير: ' . implode('، ', $skipped) : '') . '. أُرسل الإشعار للموظفين.'];
}

function ss_swap_cancel(PDO $pdo, int $reqId, int $empId): array
{
    $req = ss_swap_get($pdo, $reqId);
    if (!$req || (int)$req['requester_emp_id'] !== $empId || $req['status'] !== 'open') return ['ok' => false, 'msg' => 'لا يمكن إلغاء هذا الطلب.'];
    $pdo->prepare("UPDATE staff_swap_requests SET status = 'cancelled', decided_at = ? WHERE id = ?")->execute([ss_now(), $reqId]);
    foreach (array_unique(array_column(ss_swap_offers($pdo, $reqId), 'user_id')) as $u)
        ss_notify($pdo, (int)$u, (int)$req['branch_id'], 'swap', 'ℹ️ أُلغي طلب تغيير الشفت', $req['requester_name'] . ' ألغى طلبه — لا تغيير على دوامك.', 'my_schedule.php#swaps', 'swapcan:' . $reqId . ':' . $u);
    return ['ok' => true, 'msg' => 'تم إلغاء الطلب.'];
}

function ss_swap_status_ar(string $s): string
{
    return ['open' => '⏳ مفتوح', 'approved' => '✅ معتمد', 'rejected' => '❌ مرفوض', 'cancelled' => '🚫 ملغى'][$s] ?? $s;
}
