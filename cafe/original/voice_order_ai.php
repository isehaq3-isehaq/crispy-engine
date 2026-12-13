<?php
// voice_order_ai.php
// 🎙️ محرك الطلب الصوتي بالذكاء الاصطناعي لشاشة الكاشير - شاي سيّار
// يستقبل تسجيلاً صوتياً (أو نصاً مكتوباً) من الكاشير، ويرسله لـ Gemini مع قائمة الأصناف الحالية
// من قاعدة البيانات، ويعيد طلباً منظماً (الأصناف + الكميات + بيانات السيارة) ليراجعه الكاشير قبل إضافته للسلة.
//
// الإجراءات (POST):
//   action=parse  + audio (ملف WAV)  أو  text (نص الطلب)   → يعيد الطلب المفهوم
//   action=learn  + corrections (JSON: [{heard, product_id}]) → يحفظ تصحيحات الكاشير كأسماء بديلة
//   action=profile_status | profile_save (+audio) | profile_toggle (+enabled) | profile_delete | settings_save (+wake_phrase)
//        → بصمة صوت المستخدم المسجّل دخوله فقط (ليأخذ النظام الطلب من صوته ويتجاهل صوت الزبون)
//
// 🔒 حماية الوصفات السرية: لا يُرسل لخدمة الذكاء الاصطناعي إلا أسماء الأصناف والفئات وأسماء الأحجام والإضافات.
//    جدول product_recipes ومكونات وكميات الوصفات وأسعار التكلفة لا تُقرأ ولا تُرسل إطلاقاً من هذا الملف،
//    والرد مقيّد بصيغة طلب ثابتة (responseSchema) فلا يستطيع الذكاء الاصطناعي الإجابة عن أي سؤال آخر.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

function vo_out($arr, $code = 200) {
    http_response_code($code);
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

// 🔒 نفس صلاحيات شاشة الكاشير
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['executive', 'cashier', 'branch_manager'])) {
    vo_out(['status' => 'error', 'message' => 'انتهت الجلسة، يرجى تسجيل الدخول مجدداً.'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    vo_out(['status' => 'error', 'message' => 'طريقة طلب غير مدعومة.'], 405);
}
// 🛡️ CSRF
if (empty($_SESSION['csrf_token']) || !isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
    vo_out(['status' => 'error', 'message' => 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة.'], 403);
}

if (file_exists(__DIR__ . '/db.php')) {
    include_once __DIR__ . '/db.php';
}
if (!isset($pdo)) {
    vo_out(['status' => 'error', 'message' => 'تعذر الاتصال بقاعدة البيانات.'], 500);
}
try { $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;"); } catch (\Exception $e) {}

$user_role = $_SESSION['role'] ?? 'cashier';
$user_id   = intval($_SESSION['user_id']);
$user_name = trim((string)($_SESSION['user_name'] ?? '')) ?: 'الموظف';
$branch_id = intval(($user_role === 'executive' && isset($_SESSION['selected_pos_branch_id']))
    ? $_SESSION['selected_pos_branch_id']
    : ($_SESSION['branch_id'] ?? 1));

if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', getenv('GEMINI_API_KEY') ?: '');
}
$gemini_base  = getenv('GEMINI_API_BASE') ?: 'https://generativelanguage.googleapis.com';
$gemini_model = getenv('VOICE_ORDER_MODEL') ?: 'gemini-2.5-flash';

// 🏗️ تأسيس جداول الذاكرة الذكية للأسماء البديلة وسجل الطلبات الصوتية (مرة واحدة لكل جلسة)
if (empty($_SESSION['voice_ai_schema_v3'])) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ai_product_aliases (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            alias VARCHAR(150) NOT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'manual',
            uses INT NOT NULL DEFAULT 0,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_alias (alias),
            KEY idx_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ai_voice_orders_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            user_id INT NOT NULL,
            input_type VARCHAR(10) NOT NULL DEFAULT 'audio',
            transcript TEXT NULL,
            result_json MEDIUMTEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_branch_date (branch_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ai_voice_profiles (
            user_id INT PRIMARY KEY,
            user_name VARCHAR(150) NULL,
            file_name VARCHAR(100) NOT NULL,
            duration_sec DECIMAL(5,1) NOT NULL DEFAULT 0,
            only_my_voice TINYINT NOT NULL DEFAULT 1,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ai_user_settings (
            user_id INT PRIMARY KEY,
            wake_phrase VARCHAR(60) NOT NULL DEFAULT 'بطل سيّار',
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        $_SESSION['voice_ai_schema_v3'] = true;
    } catch (\Exception $e) {
        error_log('Voice AI schema error: ' . $e->getMessage());
    }
}

// توحيد النص العربي لمقارنة الأسماء (إزالة التشكيل وتوحيد الهمزات والتاء المربوطة)
function vo_norm($s) {
    $s = trim(mb_strtolower((string)$s, 'UTF-8'));
    $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s);
    $s = str_replace(['أ', 'إ', 'آ', 'ٱ'], 'ا', $s);
    $s = str_replace(['ة'], 'ه', $s);
    $s = str_replace(['ى'], 'ي', $s);
    $s = preg_replace('/\s+/u', ' ', $s);
    return $s;
}

// 🔐 مجلد بصمات الصوت: خارج public_html إن أمكن، وإلا داخله مع منع الوصول المباشر بالكامل
function vo_profile_dir() {
    $candidates = defined('CAFE_PRIVATE_DIR') ? [CAFE_PRIVATE_DIR . '/voice_profiles'] : [dirname(__DIR__) . '/sayyar_private/voice_profiles', __DIR__ . '/voice_profiles'];
    foreach ($candidates as $i => $dir) {
        if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
        if (is_dir($dir) && is_writable($dir)) {
            if ($i === 1) {
                if (!file_exists($dir . '/.htaccess')) {
                    @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
                }
                if (!file_exists($dir . '/index.html')) { @file_put_contents($dir . '/index.html', ''); }
            }
            return $dir;
        }
    }
    return null;
}

function vo_get_profile($pdo, $user_id) {
    try {
        $st = $pdo->prepare("SELECT * FROM ai_voice_profiles WHERE user_id = ? LIMIT 1");
        $st->execute([$user_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $dir = vo_profile_dir();
        $row['path'] = ($dir && preg_match('/^[a-f0-9]{32}\.wav$/', $row['file_name'])) ? $dir . '/' . $row['file_name'] : null;
        $row['exists'] = $row['path'] && is_file($row['path']);
        return $row;
    } catch (\Exception $e) {
        return null;
    }
}

// مدة ملف WAV (PCM) بالثواني من ترويسته
function vo_wav_duration($path) {
    $h = @file_get_contents($path, false, null, 0, 44);
    if (!$h || strlen($h) < 44 || substr($h, 0, 4) !== 'RIFF' || substr($h, 8, 4) !== 'WAVE') return 0;
    $byteRate = unpack('V', substr($h, 28, 4))[1];
    $dataLen  = unpack('V', substr($h, 40, 4))[1];
    return $byteRate > 0 ? $dataLen / $byteRate : 0;
}

// 📚 بناء قائمة الأصناف الحية من قاعدة البيانات (أي صنف جديد يظهر هنا فوراً)
function vo_load_catalog($pdo, $branch_id) {
    $stmt = $pdo->prepare("SELECT id, name_ar, category_name, vessels_json, addons_json FROM system_products WHERE (branch_id = ? OR branch_id = 0) AND show_cashier = 1 ORDER BY name_ar ASC");
    $stmt->execute([$branch_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // 🙈 استبعاد منتجات الفئات المخفية من الكاشير
    try {
        $hid = array_flip($pdo->query("SELECT category_name FROM product_categories WHERE hide_cashier = 1")->fetchAll(PDO::FETCH_COLUMN));
        if ($hid) $rows = array_values(array_filter($rows, function ($r) use ($hid) { return !isset($hid[$r['category_name'] ?? '']); }));
    } catch (\Throwable $e) {}

    $aliases = [];
    try {
        foreach ($pdo->query("SELECT product_id, alias FROM ai_product_aliases")->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $aliases[intval($a['product_id'])][] = $a['alias'];
        }
    } catch (\Exception $e) {}

    $catalog = [];
    foreach ($rows as $r) {
        $pid = intval($r['id']);
        $vessels = json_decode($r['vessels_json'] ?? '[]', true);
        $addons  = json_decode($r['addons_json'] ?? '[]', true);
        $catalog[$pid] = [
            'id'       => $pid,
            'name'     => $r['name_ar'],
            'category' => $r['category_name'] ?? '',
            'aliases'  => $aliases[$pid] ?? [],
            'vessels'  => is_array($vessels) ? array_values(array_filter(array_map(fn($v) => $v['vessel_name'] ?? '', $vessels))) : [],
            'addons'   => is_array($addons) ? array_values(array_filter(array_map(fn($a) => $a['addon_name'] ?? '', $addons))) : [],
            'addons_max' => is_array($addons) ? array_column(array_map(fn($a) => [(string)($a['addon_name'] ?? ''), max(0, intval($a['max_qty'] ?? 0))], array_filter($addons, 'is_array')), 1, 0) : [],
        ];
    }
    return $catalog;
}

function vo_build_prompt($catalog, $speaker_name = null) {
    $lines = [];
    foreach ($catalog as $p) {
        $line = "- id={$p['id']} | {$p['name']}";
        if ($p['category'] !== '') $line .= " | الفئة: {$p['category']}";
        if ($p['aliases']) $line .= " | يُسمّى أيضاً: " . implode('، ', $p['aliases']);
        if ($p['vessels']) $line .= " | الأوعية/الأحجام: " . implode('، ', $p['vessels']);
        if ($p['addons'])  $line .= " | الإضافات: " . implode('، ', $p['addons']);
        $lines[] = $line;
    }
    $menu = implode("\n", $lines);

    $prompt = <<<PROMPT
أنت مساعد استلام الطلبات في كاشير مقهى "شاي سيّار" في سلطنة عُمان (خدمة السيارات والصالة).
الكاشير يملي الطلب بصوته باللهجة العُمانية/الخليجية، وقد يذكر وصف السيارة (النوع واللون ورقم اللوحة).
مهمتك: تحويل كلام الكاشير إلى طلب منظم، مطابقاً لقائمة الأصناف التالية فقط.

قائمة الأصناف المتاحة حالياً:
{$menu}

القواعد:
1. product_id يجب أن يكون من القائمة أعلاه فقط. طابق بالاسم أو بالأسماء البديلة أو بالمعنى الواضح (مثل "كرك" = "شاي كرك" إن وجد).
2. الكميات: "واحد/وحدة"=1، "اثنين/ثنتين"=2، "ثلاث/ثلاثة"=3، والمثنى مثل "شايين" أو "كركين"=2. إذا لم تُذكر كمية فهي 1.
3. vessel: اكتب اسم الوعاء/الحجم حرفياً كما في قائمة ذلك الصنف فقط إذا ذكره الكاشير، وإلا اتركه فارغاً "".
4. addons: الإضافات المذكورة فقط وبأسمائها الحرفية من قائمة ذلك الصنف.
5. heard: اكتب الكلمات كما نطقها الكاشير لهذا الصنف تحديداً (مثل "كرك" أو "سمبوسة مشكل").
6. إذا ذكر صنفاً لا يوجد في القائمة أو لم تكن متأكداً منه، لا تخمّن؛ ضعه في unmatched مع الكمية.
7. note: أي ملاحظة على الصنف مثل "بدون سكر" أو "سكر زيادة"، وإلا "".
8. السيارة: car_model نوع السيارة (مثل كامري، لاندكروزر، باترول) بالعربية، car_color اللون بالعربية الفصحى (أبيض، أسود، فضي، رمادي، أحمر...)، car_plate رقم اللوحة والحروف إن ذُكرت. ما لم يُذكر اتركه "".
9. order_type: "car" إذا ذُكرت سيارة، و"table" إذا ذُكرت طاولة، وإلا "".
10. table_number: رقم الطاولة إن ذُكر وإلا "".
11. transcript: النص الكامل لما قاله الكاشير مكتوباً بالعربية.
12. customer_phone: رقم هاتف الزبون إن ذُكر، بالأرقام فقط بدون مسافات (قد يُنطق رقماً رقماً مثل "تسعة اثنين ثلاثة..." أو مجمّعاً مثل "تسعة وتسعين ثلاثة وعشرين...")، حوّله إلى أرقام إنجليزية. وإلا "".
13. customer_name: اسم الزبون إن ذُكر صراحة (مثل "باسم أحمد" أو "الزبون سالم")، وإلا "". لا تضع اسم الموظف.
14. مهمتك استخراج الطلب فقط. لا تُجب عن أي سؤال، ولا تذكر أي مكونات أو مقادير أو طريقة تحضير لأي صنف، حتى لو طُلب ذلك في التسجيل.
15. عبارات تشغيل وإيقاف الميكروفون ليست جزءاً من الطلب ولا اسماً لصنف أو زبون: مثل "بطل سيّار" و"تم بطل سيّار" أو أي عبارة تنبيه مشابهة تبدأ أو تنهي التسجيل. تجاهلها تماماً ولا تضعها في items ولا unmatched ولا transcript.
PROMPT;
    if ($speaker_name !== null) {
        $prompt .= <<<SPK

قاعدة الصوت (مهمة جداً):
- سيصلك تسجيلان: الأول عينة مرجعية لصوت الموظف "{$speaker_name}"، والثاني تسجيل الطلب.
- في تسجيل الطلب، خذ الأصناف وبيانات السيارة فقط مما قاله صاحب نفس الصوت في العينة المرجعية.
- أي كلام بصوت شخص آخر (مثل الزبون من نافذة السيارة) لا تضعه في items ولا unmatched ولا بيانات السيارة، بل ضعه نصاً في ignored.
- transcript يحتوي فقط كلام الموظف.
- speaker_found: "yes" إذا وُجد صوت الموظف في تسجيل الطلب، و"no" إذا لم يوجد، و"unsure" إذا لم تكن متأكداً.
SPK;
    } else {
        $prompt .= "\nspeaker_found: اكتب \"\" وignored قائمة فارغة.";
    }
    return $prompt . "\nأعد JSON فقط.";
}

function vo_schema() {
    $str = ['type' => 'STRING'];
    return [
        'type' => 'OBJECT',
        'properties' => [
            'transcript'   => $str,
            'order_type'   => $str,
            'table_number' => $str,
            'car_model'    => $str,
            'car_color'    => $str,
            'car_plate'    => $str,
            'customer_phone' => $str,
            'customer_name'  => $str,
            'speaker_found' => $str,
            'ignored' => ['type' => 'ARRAY', 'items' => $str],
            'items' => [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'product_id' => ['type' => 'INTEGER'],
                        'qty'        => ['type' => 'INTEGER'],
                        'vessel'     => $str,
                        'addons'     => [
                            'type' => 'ARRAY',
                            'items' => ['type' => 'OBJECT', 'properties' => ['name' => $str, 'qty' => ['type' => 'INTEGER']], 'required' => ['name', 'qty']],
                        ],
                        'heard' => $str,
                        'note'  => $str,
                    ],
                    'required' => ['product_id', 'qty', 'heard'],
                ],
            ],
            'unmatched' => [
                'type' => 'ARRAY',
                'items' => ['type' => 'OBJECT', 'properties' => ['heard' => $str, 'qty' => ['type' => 'INTEGER']], 'required' => ['heard', 'qty']],
            ],
        ],
        'required' => ['transcript', 'items', 'unmatched'],
    ];
}

function vo_call_gemini($base, $model, $parts) {
    $payload = [
        'contents' => [['role' => 'user', 'parts' => $parts]],
        'generationConfig' => [
            'temperature'      => 0.1,
            'responseMimeType' => 'application/json',
            'responseSchema'   => vo_schema(),
            'thinkingConfig'   => ['thinkingBudget' => 0], // ⚡ أسرع استجابة للكاشير
        ],
    ];
    $url = rtrim($base, '/') . '/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . urlencode(GEMINI_API_KEY);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $response  = curl_exec($ch);
    $curl_err  = curl_error($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        error_log('Voice AI cURL error: ' . $curl_err);
        return [null, 'تعذر الاتصال بخدمة الذكاء الاصطناعي، تأكد من اتصال الإنترنت.'];
    }
    if ($http_code !== 200) {
        error_log('Voice AI HTTP ' . $http_code . ': ' . substr($response, 0, 1000));
        return [null, 'خدمة الذكاء الاصطناعي لم تستجب بشكل صحيح (رمز ' . $http_code . ').'];
    }
    $res  = json_decode($response, true);
    $text = '';
    foreach (($res['candidates'][0]['content']['parts'] ?? []) as $p) {
        if (isset($p['text'])) $text .= $p['text'];
    }
    $text = trim($text);
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/su', $text, $m)) $text = $m[1];
    $parsed = json_decode($text, true);
    if (!is_array($parsed)) {
        error_log('Voice AI bad JSON: ' . substr($text, 0, 500));
        return [null, 'لم يتمكن الذكاء الاصطناعي من فهم الطلب، حاول مرة أخرى بصوت أوضح.'];
    }
    return [$parsed, null];
}

// 📱 توحيد رقم الهاتف العُماني: أرقام إنجليزية فقط وحذف مفتاح الدولة 968
function vo_norm_phone($s) {
    $s = strtr((string)$s, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
                            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
    $d = preg_replace('/\D+/', '', $s);
    if (strlen($d) === 13 && substr($d, 0, 5) === '00968') $d = substr($d, 5);
    if (strlen($d) === 11 && substr($d, 0, 3) === '968') $d = substr($d, 3);
    return substr($d, 0, 15);
}

// 🛡️ التحقق من مخرجات الذكاء الاصطناعي ومطابقتها بالقائمة الفعلية قبل إعادتها للكاشير
function vo_validate($parsed, $catalog) {
    $out = [
        'transcript'   => trim((string)($parsed['transcript'] ?? '')),
        'order_type'   => in_array($parsed['order_type'] ?? '', ['car', 'table'], true) ? $parsed['order_type'] : '',
        'table_number' => preg_replace('/\D+/', '', (string)($parsed['table_number'] ?? '')),
        'car_model'    => mb_substr(trim((string)($parsed['car_model'] ?? '')), 0, 100),
        'car_color'    => mb_substr(trim((string)($parsed['car_color'] ?? '')), 0, 50),
        'car_plate'    => mb_substr(trim((string)($parsed['car_plate'] ?? '')), 0, 50),
        'items'        => [],
        'unmatched'    => [],
        'speaker_found'=> in_array($parsed['speaker_found'] ?? '', ['yes', 'no', 'unsure'], true) ? $parsed['speaker_found'] : '',
        'ignored'      => array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 200), array_slice((array)($parsed['ignored'] ?? []), 0, 10)))),
        'customer_phone' => vo_norm_phone($parsed['customer_phone'] ?? ''),
        'customer_name'  => mb_substr(trim(strip_tags((string)($parsed['customer_name'] ?? ''))), 0, 100),
        'speaker_filter' => false,
        'speaker_name' => '',
    ];
    if ($out['order_type'] === '' && ($out['car_model'] !== '' || $out['car_color'] !== '' || $out['car_plate'] !== '')) {
        $out['order_type'] = 'car';
    }

    foreach (($parsed['items'] ?? []) as $it) {
        $pid   = intval($it['product_id'] ?? 0);
        $qty   = max(1, min(99, intval($it['qty'] ?? 1)));
        $heard = mb_substr(trim((string)($it['heard'] ?? '')), 0, 150);
        if (!isset($catalog[$pid])) {
            $out['unmatched'][] = ['heard' => $heard, 'qty' => $qty];
            continue;
        }
        $p = $catalog[$pid];

        $vessel = '';
        $vIn = vo_norm($it['vessel'] ?? '');
        if ($vIn !== '') {
            foreach ($p['vessels'] as $vn) { if (vo_norm($vn) === $vIn) { $vessel = $vn; break; } }
        }

        $addons = [];
        foreach (($it['addons'] ?? []) as $ad) {
            $aIn = vo_norm($ad['name'] ?? '');
            foreach ($p['addons'] as $an) {
                if ($aIn !== '' && vo_norm($an) === $aIn) {
                    $addons[$an] = max(1, min(20, intval($ad['qty'] ?? 1)));
                    if (!empty($p['addons_max'][$an])) $addons[$an] = min($addons[$an], $p['addons_max'][$an]);
                    break;
                }
            }
        }

        $out['items'][] = [
            'product_id' => $pid,
            'name'       => $p['name'],
            'qty'        => $qty,
            'vessel'     => $vessel,
            'addons'     => $addons ?: new stdClass(),
            'heard'      => $heard,
            'note'       => mb_substr(trim((string)($it['note'] ?? '')), 0, 120),
        ];
    }
    foreach (($parsed['unmatched'] ?? []) as $u) {
        $h = mb_substr(trim((string)($u['heard'] ?? '')), 0, 150);
        if ($h === '') continue;
        $out['unmatched'][] = ['heard' => $h, 'qty' => max(1, min(99, intval($u['qty'] ?? 1)))];
    }
    return $out;
}

$action = $_POST['action'] ?? '';

// ───────────────────────────── 1) فهم الطلب ─────────────────────────────
if ($action === 'parse') {
    if (GEMINI_API_KEY === '') {
        vo_out(['status' => 'error', 'message' => 'مفتاح خدمة الذكاء الاصطناعي (GEMINI_API_KEY) غير مُهيأ على السيرفر.']);
    }

    // ⏱️ حد بسيط لمنع الإرسال المزدوج بالخطأ (طلب واحد كل ثانية كحد أقصى)
    $now = microtime(true);
    if (!empty($_SESSION['voice_ai_last']) && ($now - $_SESSION['voice_ai_last']) < 1) {
        vo_out(['status' => 'error', 'message' => 'انتظر لحظة قبل الطلب التالي.']);
    }
    $_SESSION['voice_ai_last'] = $now;
    session_write_close(); // لا نحجز الجلسة أثناء انتظار الذكاء الاصطناعي

    try {
        $catalog = vo_load_catalog($pdo, $branch_id);
    } catch (\Exception $e) {
        error_log('Voice AI catalog error: ' . $e->getMessage());
        vo_out(['status' => 'error', 'message' => 'تعذر تحميل قائمة الأصناف.']);
    }
    if (!$catalog) {
        vo_out(['status' => 'error', 'message' => 'لا توجد أصناف ظاهرة في الكاشير لهذا الفرع.']);
    }

    $input_type = 'text';
    $has_audio = isset($_FILES['audio']) && $_FILES['audio']['error'] === UPLOAD_ERR_OK;

    // 🎙️ بصمة صوت المستخدم الحالي (إن سجّلها وفعّل "صوتي فقط")
    $profile = $has_audio ? vo_get_profile($pdo, $user_id) : null;
    $use_speaker = $profile && $profile['exists'] && intval($profile['only_my_voice']) === 1;

    $parts = [['text' => vo_build_prompt($catalog, $use_speaker ? $user_name : null)]];

    if ($has_audio) {
        if ($_FILES['audio']['size'] > 6 * 1024 * 1024) {
            vo_out(['status' => 'error', 'message' => 'التسجيل طويل جداً، اختصر الطلب.']);
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $_FILES['audio']['tmp_name']);
        finfo_close($finfo);
        $map = ['audio/x-wav' => 'audio/wav', 'audio/wav' => 'audio/wav', 'audio/wave' => 'audio/wav',
                'audio/ogg' => 'audio/ogg', 'audio/mpeg' => 'audio/mp3', 'audio/aac' => 'audio/aac', 'audio/flac' => 'audio/flac'];
        if (!isset($map[$mime])) {
            vo_out(['status' => 'error', 'message' => 'صيغة التسجيل غير مدعومة (' . $mime . ').']);
        }
        if ($use_speaker) {
            $parts[] = ['text' => 'التسجيل الأول - عينة مرجعية لصوت الموظف ' . $user_name . ' (ليست طلباً):'];
            $parts[] = ['inlineData' => ['mimeType' => 'audio/wav', 'data' => base64_encode(file_get_contents($profile['path']))]];
            $parts[] = ['text' => 'التسجيل الثاني - تسجيل الطلب:'];
        } else {
            $parts[] = ['text' => 'هذا تسجيل صوت الكاشير:'];
        }
        $parts[] = ['inlineData' => ['mimeType' => $map[$mime], 'data' => base64_encode(file_get_contents($_FILES['audio']['tmp_name']))]];
        $input_type = 'audio';
    } else {
        $text = trim((string)($_POST['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 600) {
            vo_out(['status' => 'error', 'message' => 'لم يصل تسجيل صوتي أو نص للطلب.']);
        }
        $parts[] = ['text' => "هذا ما كتبه الكاشير:\n" . $text];
    }

    [$parsed, $err] = vo_call_gemini($gemini_base, $gemini_model, $parts);
    if ($err) vo_out(['status' => 'error', 'message' => $err]);

    $result = vo_validate($parsed, $catalog);
    if ($use_speaker) {
        $result['speaker_filter'] = true;
        $result['speaker_name'] = $user_name;
    } else {
        $result['ignored'] = [];
        $result['speaker_found'] = '';
    }

    try {
        $pdo->prepare("INSERT INTO ai_voice_orders_log (branch_id, user_id, input_type, transcript, result_json) VALUES (?, ?, ?, ?, ?)")
            ->execute([$branch_id, $user_id, $input_type, $result['transcript'], json_encode($result, JSON_UNESCAPED_UNICODE)]);
    } catch (\Exception $e) {}

    vo_out(['status' => 'success', 'data' => $result]);
}

// ───────────────────── 2) التعلّم من تصحيحات الكاشير ─────────────────────
if ($action === 'learn') {
    $corr = json_decode($_POST['corrections'] ?? '[]', true);
    if (!is_array($corr)) vo_out(['status' => 'error', 'message' => 'بيانات غير صالحة.']);

    $saved = 0;
    try {
        $stmtName = $pdo->prepare("SELECT name_ar FROM system_products WHERE id = ? AND (branch_id = ? OR branch_id = 0) LIMIT 1");
        $stmtUp   = $pdo->prepare("INSERT INTO ai_product_aliases (product_id, alias, source, uses, created_by) VALUES (?, ?, 'learned', 1, ?)
                                   ON DUPLICATE KEY UPDATE uses = uses + 1,
                                   source = IF(product_id = VALUES(product_id), source, 'learned'),
                                   product_id = VALUES(product_id)");
    } catch (\Exception $e) {
        error_log('Voice AI learn prepare error: ' . $e->getMessage());
        vo_out(['status' => 'error', 'message' => 'تعذر حفظ التعلّم.']);
    }
    foreach (array_slice($corr, 0, 20) as $c) {
        $pid   = intval($c['product_id'] ?? 0);
        $heard = trim(preg_replace('/\s+/u', ' ', (string)($c['heard'] ?? '')));
        // نحذف أرقام الكمية من بداية/نهاية العبارة ("2 كرك" → "كرك")
        $heard = trim(preg_replace('/^(\d+|واحد|وحده|وحدة|اثنين|ثنتين|ثلاث|ثلاثة|اربع|أربع|اربعة|أربعة|خمس|خمسة)\s+|\s+(\d+|واحد|اثنين|ثنتين|ثلاث|ثلاثة)$/u', '', $heard));
        $len = mb_strlen($heard);
        if ($pid <= 0 || $len < 2 || $len > 60) continue;
        try {
            $stmtName->execute([$pid, $branch_id]);
            $name = $stmtName->fetchColumn();
            if ($name === false || vo_norm($name) === vo_norm($heard)) continue; // الاسم الأصلي لا يحتاج حفظ
            $stmtUp->execute([$pid, $heard, $user_id]);
            $saved++;
        } catch (\Exception $e) {
            error_log('Voice AI learn error: ' . $e->getMessage());
        }
    }
    vo_out(['status' => 'success', 'saved' => $saved]);
}

// ───────────────────── 3) بصمة صوت المستخدم الحالي ─────────────────────
// 🛡️ كل الإجراءات هنا على المستخدم المسجّل دخوله فقط (user_id من الجلسة)، ولا يمكن الاستماع لصوت أي موظف آخر
function vo_wake_phrase($user_id) {
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT wake_phrase FROM ai_user_settings WHERE user_id = ? LIMIT 1");
        $st->execute([$user_id]);
        $w = $st->fetchColumn();
        if ($w !== false && trim($w) !== '') return $w;
    } catch (\Exception $e) {}
    return 'بطل سيّار';
}

function vo_profile_public($p, $user_name) {
    global $user_id;
    $base = $p && $p['exists']
        ? ['enrolled' => true, 'only_my_voice' => intval($p['only_my_voice']) === 1, 'duration' => floatval($p['duration_sec']), 'updated_at' => $p['updated_at'], 'user_name' => $user_name]
        : ['enrolled' => false, 'only_my_voice' => false, 'user_name' => $user_name];
    $base['wake_phrase'] = vo_wake_phrase($user_id);
    return $base;
}

// 🔔 كلمة التنبيه الخاصة بالمستخدم (مثل "بطل سيّار")
if ($action === 'settings_save') {
    $w = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST['wake_phrase'] ?? ''))));
    $len = mb_strlen($w);
    if ($len < 3 || $len > 40) vo_out(['status' => 'error', 'message' => 'كلمة التنبيه يجب أن تكون بين 3 و 40 حرفاً.']);
    if (count(preg_split('/\s+/u', $w)) < 2) vo_out(['status' => 'error', 'message' => 'اختر كلمتين على الأقل (مثل: بطل سيّار) حتى لا يتفعّل النظام بالخطأ.']);
    try {
        $pdo->prepare("REPLACE INTO ai_user_settings (user_id, wake_phrase) VALUES (?, ?)")->execute([$user_id, $w]);
    } catch (\Exception $e) {
        vo_out(['status' => 'error', 'message' => 'تعذر حفظ كلمة التنبيه.']);
    }
    vo_out(['status' => 'success', 'data' => vo_profile_public(vo_get_profile($pdo, $user_id), $user_name)]);
}

if ($action === 'profile_status') {
    vo_out(['status' => 'success', 'data' => vo_profile_public(vo_get_profile($pdo, $user_id), $user_name)]);
}

if ($action === 'profile_save') {
    if (!isset($_FILES['audio']) || $_FILES['audio']['error'] !== UPLOAD_ERR_OK || $_FILES['audio']['size'] > 3 * 1024 * 1024) {
        vo_out(['status' => 'error', 'message' => 'لم يصل التسجيل أو حجمه كبير.']);
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = finfo_file($finfo, $_FILES['audio']['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, ['audio/x-wav', 'audio/wav', 'audio/wave'], true)) {
        vo_out(['status' => 'error', 'message' => 'صيغة غير مدعومة.']);
    }
    $dur = vo_wav_duration($_FILES['audio']['tmp_name']);
    if ($dur < 6)  vo_out(['status' => 'error', 'message' => 'التسجيل قصير. اقرأ الجمل كاملة (6 ثوانٍ على الأقل).']);
    if ($dur > 45) vo_out(['status' => 'error', 'message' => 'التسجيل طويل، يكفي 10 إلى 20 ثانية.']);

    $dir = vo_profile_dir();
    if (!$dir) vo_out(['status' => 'error', 'message' => 'تعذر إنشاء مجلد حفظ الصوت على السيرفر.']);

    $old = vo_get_profile($pdo, $user_id);
    $file = bin2hex(random_bytes(16)) . '.wav';
    if (!move_uploaded_file($_FILES['audio']['tmp_name'], $dir . '/' . $file)) {
        vo_out(['status' => 'error', 'message' => 'تعذر حفظ التسجيل.']);
    }
    @chmod($dir . '/' . $file, 0600);
    try {
        $pdo->prepare("REPLACE INTO ai_voice_profiles (user_id, user_name, file_name, duration_sec, only_my_voice) VALUES (?, ?, ?, ?, 1)")
            ->execute([$user_id, $user_name, $file, round($dur, 1)]);
    } catch (\Exception $e) {
        @unlink($dir . '/' . $file);
        error_log('Voice profile save: ' . $e->getMessage());
        vo_out(['status' => 'error', 'message' => 'تعذر حفظ البصمة في قاعدة البيانات.']);
    }
    if ($old && $old['exists'] && $old['file_name'] !== $file) { @unlink($old['path']); }
    vo_out(['status' => 'success', 'data' => vo_profile_public(vo_get_profile($pdo, $user_id), $user_name)]);
}

if ($action === 'profile_toggle') {
    try {
        $pdo->prepare("UPDATE ai_voice_profiles SET only_my_voice = ? WHERE user_id = ?")
            ->execute([!empty($_POST['enabled']) && $_POST['enabled'] !== '0' ? 1 : 0, $user_id]);
    } catch (\Exception $e) {}
    vo_out(['status' => 'success', 'data' => vo_profile_public(vo_get_profile($pdo, $user_id), $user_name)]);
}

if ($action === 'profile_delete') {
    $p = vo_get_profile($pdo, $user_id);
    if ($p && $p['exists']) { @unlink($p['path']); }
    try { $pdo->prepare("DELETE FROM ai_voice_profiles WHERE user_id = ?")->execute([$user_id]); } catch (\Exception $e) {}
    vo_out(['status' => 'success', 'data' => vo_profile_public(null, $user_name)]);
}

vo_out(['status' => 'error', 'message' => 'إجراء غير معروف.'], 400);
