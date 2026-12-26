<?php
// inv_alert_lib.php
// 🔔 تنبيهات المخزون وطلبات التحضير بلغة كل موظف.
// - الحد الأدنى لكل صنف في كل مخزن (inventory.min_limit) يضبطه المدير التنفيذي أو مدير الفرع.
// - النزول تحت الحد ينبّه: مخازن التشغيل (المطبخ، النادل، الثلاجة، العرض) ← المداومين الآن + مدير الفرع؛
//   المخزن الرئيسي ومخزن الأوعية ← مدير الفرع والمدير التنفيذي (الشراء).
// - طلب تحضير (مثل 3 لتر كرك) من المدير إلى موظفي المطبخ المداومين، وإشعار للمدير عند التجهيز.
// - صلاحية دفعات الشاي: تنبيه قبل الانتهاء بـ 30 دقيقة، وعند الاستبعاد هالكاً.
// - القوالب مكتوبة بعدة لغات؛ اللغات الأخرى والملاحظات الحرة تُترجم بالذكاء الاصطناعي وتُحفظ.
// يعتمد على: staff_schedule_lib (ss_notify، المداومون) و inv_production_lib.

if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'inv_alert_lib.php') { http_response_code(404); exit; }
require_once __DIR__ . '/staff_schedule_lib.php';
require_once __DIR__ . '/inv_production_lib.php';

if (!function_exists('inva_ensure')) {
    if (!defined('INVA_SCHEMA')) define('INVA_SCHEMA', '1');
    if (!defined('INVA_EXPIRY_WARN_MIN')) define('INVA_EXPIRY_WARN_MIN', 30);

    function inva_ensure(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        $done = true;
        ss_ensure($pdo);
        invp_ensure($pdo);
        if (ss_setting_get($pdo, 'inva_schema') === INVA_SCHEMA) return;
        try { $pdo->exec("ALTER TABLE employees ADD COLUMN lang VARCHAR(5) NOT NULL DEFAULT 'ar'"); } catch (\Throwable $e) {}
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_alert_keys (
            k VARCHAR(60) NOT NULL PRIMARY KEY, v VARCHAR(12) NOT NULL DEFAULT '', at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_prep_requests (
            id INT AUTO_INCREMENT PRIMARY KEY, branch_id INT NOT NULL, formula_id INT NOT NULL,
            qty DECIMAL(12,3) NOT NULL DEFAULT 0, note VARCHAR(500) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'open', requested_by INT NOT NULL DEFAULT 0,
            done_by INT NULL, production_id INT NULL, created_at DATETIME NOT NULL, done_at DATETIME NULL,
            KEY ix_br (branch_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_tr_cache (
            h CHAR(32) NOT NULL, lang VARCHAR(5) NOT NULL, txt TEXT NOT NULL, PRIMARY KEY (h, lang)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (function_exists('invm_match_collation')) invm_match_collation($pdo, ['inv_alert_keys', 'inv_prep_requests', 'inv_tr_cache']);
        ss_setting_set($pdo, 'inva_schema', INVA_SCHEMA);
    }

    /* ═════════════ اللغات والقوالب ═════════════ */

    function inva_langs(): array {
        return ['ar' => 'العربية', 'en' => 'English', 'hi' => 'हिन्दी — Hindi', 'ur' => 'اردو — Urdu', 'bn' => 'বাংলা — Bengali',
            'ml' => 'മലയാളം — Malayalam', 'ta' => 'தமிழ் — Tamil', 'ne' => 'नेपाली — Nepali', 'tl' => 'Filipino', 'si' => 'සිංහල — Sinhala'];
    }
    function inva_lang_name_en(string $l): string {
        return ['ar' => 'Arabic', 'en' => 'English', 'hi' => 'Hindi', 'ur' => 'Urdu', 'bn' => 'Bengali', 'ml' => 'Malayalam', 'ta' => 'Tamil', 'ne' => 'Nepali', 'tl' => 'Filipino (Tagalog)', 'si' => 'Sinhala'][$l] ?? 'English';
    }

    /** القوالب المكتوبة يدوياً. المفاتيح: *_t عنوان، *_b نص */
    function inva_builtin_tpl(): array {
        return [
            'ar' => ['start_t' => '👨‍🍳 جاري تحضير: {item} {qty}', 'start_b' => 'بدأ {who} التحضير', 'canc_t' => '✖️ أُلغي طلب التحضير: {item} {qty}', 'canc_b' => 'ألغاه {who}',
                'low_t' => '⚠️ {item} قارب على النفاد', 'low_b' => '{store}: الباقي {qty} (الحد الأدنى {min})',
                'out_t' => '🔴 {item} نفد', 'out_b' => '{store}: الرصيد {qty}',
                'req_t' => '🫖 مطلوب تحضير: {item} {qty}', 'req_b' => 'طلب من {who}',
                'done_t' => '✅ جاهز: {item} {qty}', 'done_b' => 'حضّره {who}',
                'exp_t' => '⏱ {item} تنتهي صلاحيته خلال {min} دقيقة', 'exp_b' => '{store}: الباقي {qty}',
                'expd_t' => '🗑 انتهت صلاحية {item}', 'expd_b' => 'استُبعد الباقي {qty} هالكاً',
                'note' => 'ملاحظة: ', 'open' => 'فتح'],
            'en' => ['start_t' => '👨‍🍳 Preparing: {item} {qty}', 'start_b' => '{who} started preparing', 'canc_t' => '✖️ Prep request cancelled: {item} {qty}', 'canc_b' => 'Cancelled by {who}',
                'low_t' => '⚠️ {item} running low', 'low_b' => '{store}: {qty} left (minimum {min})',
                'out_t' => '🔴 {item} is out', 'out_b' => '{store}: balance {qty}',
                'req_t' => '🫖 Please prepare: {item} {qty}', 'req_b' => 'Requested by {who}',
                'done_t' => '✅ Ready: {item} {qty}', 'done_b' => 'Prepared by {who}',
                'exp_t' => '⏱ {item} expires in {min} min', 'exp_b' => '{store}: {qty} left',
                'expd_t' => '🗑 {item} expired', 'expd_b' => '{qty} discarded',
                'note' => 'Note: ', 'open' => 'Open'],
            'hi' => ['start_t' => '👨‍🍳 तैयार हो रहा है: {item} {qty}', 'start_b' => '{who} ने तैयारी शुरू की', 'canc_t' => '✖️ तैयारी अनुरोध रद्द: {item} {qty}', 'canc_b' => '{who} ने रद्द किया',
                'low_t' => '⚠️ {item} कम हो रहा है', 'low_b' => '{store}: {qty} बचा है (न्यूनतम {min})',
                'out_t' => '🔴 {item} खत्म हो गया', 'out_b' => '{store}: बैलेंस {qty}',
                'req_t' => '🫖 कृपया तैयार करें: {item} {qty}', 'req_b' => '{who} का अनुरोध',
                'done_t' => '✅ तैयार: {item} {qty}', 'done_b' => '{who} ने तैयार किया',
                'exp_t' => '⏱ {item} {min} मिनट में एक्सपायर होगा', 'exp_b' => '{store}: {qty} बचा है',
                'expd_t' => '🗑 {item} एक्सपायर हो गया', 'expd_b' => '{qty} फेंक दिया गया',
                'note' => 'नोट: ', 'open' => 'खोलें'],
            'ur' => ['start_t' => '👨‍🍳 تیار ہو رہا ہے: {item} {qty}', 'start_b' => '{who} نے تیاری شروع کی', 'canc_t' => '✖️ تیاری کی درخواست منسوخ: {item} {qty}', 'canc_b' => '{who} نے منسوخ کی',
                'low_t' => '⚠️ {item} کم ہو رہا ہے', 'low_b' => '{store}: {qty} باقی ہے (کم از کم {min})',
                'out_t' => '🔴 {item} ختم ہو گیا', 'out_b' => '{store}: بیلنس {qty}',
                'req_t' => '🫖 براہ کرم تیار کریں: {item} {qty}', 'req_b' => '{who} کی درخواست',
                'done_t' => '✅ تیار: {item} {qty}', 'done_b' => '{who} نے تیار کیا',
                'exp_t' => '⏱ {item} کی میعاد {min} منٹ میں ختم ہوگی', 'exp_b' => '{store}: {qty} باقی ہے',
                'expd_t' => '🗑 {item} کی میعاد ختم ہو گئی', 'expd_b' => '{qty} ضائع کر دیا گیا',
                'note' => 'نوٹ: ', 'open' => 'کھولیں'],
            'bn' => ['start_t' => '👨‍🍳 তৈরি হচ্ছে: {item} {qty}', 'start_b' => '{who} তৈরি শুরু করেছেন', 'canc_t' => '✖️ তৈরির অনুরোধ বাতিল: {item} {qty}', 'canc_b' => '{who} বাতিল করেছেন',
                'low_t' => '⚠️ {item} কমে যাচ্ছে', 'low_b' => '{store}: {qty} বাকি আছে (সর্বনিম্ন {min})',
                'out_t' => '🔴 {item} শেষ হয়ে গেছে', 'out_b' => '{store}: ব্যালেন্স {qty}',
                'req_t' => '🫖 অনুগ্রহ করে তৈরি করুন: {item} {qty}', 'req_b' => '{who} অনুরোধ করেছেন',
                'done_t' => '✅ তৈরি: {item} {qty}', 'done_b' => '{who} তৈরি করেছেন',
                'exp_t' => '⏱ {item} {min} মিনিটের মধ্যে মেয়াদ শেষ হবে', 'exp_b' => '{store}: {qty} বাকি আছে',
                'expd_t' => '🗑 {item} এর মেয়াদ শেষ', 'expd_b' => '{qty} ফেলে দেওয়া হয়েছে',
                'note' => 'নোট: ', 'open' => 'খুলুন'],
            'ml' => ['start_t' => '👨‍🍳 തയ്യാറാക്കുന്നു: {item} {qty}', 'start_b' => '{who} തയ്യാറാക്കൽ തുടങ്ങി', 'canc_t' => '✖️ തയ്യാറാക്കൽ അഭ്യർത്ഥന റദ്ദാക്കി: {item} {qty}', 'canc_b' => '{who} റദ്ദാക്കി',
                'low_t' => '⚠️ {item} കുറഞ്ഞുവരുന്നു', 'low_b' => '{store}: {qty} ബാക്കി (കുറഞ്ഞത് {min})',
                'out_t' => '🔴 {item} തീർന്നു', 'out_b' => '{store}: ബാലൻസ് {qty}',
                'req_t' => '🫖 ദയവായി തയ്യാറാക്കുക: {item} {qty}', 'req_b' => '{who} ആവശ്യപ്പെട്ടു',
                'done_t' => '✅ തയ്യാർ: {item} {qty}', 'done_b' => '{who} തയ്യാറാക്കി',
                'exp_t' => '⏱ {item} {min} മിനിറ്റിനുള്ളിൽ കാലാവധി തീരും', 'exp_b' => '{store}: {qty} ബാക്കി',
                'expd_t' => '🗑 {item} കാലാവധി കഴിഞ്ഞു', 'expd_b' => '{qty} ഉപേക്ഷിച്ചു',
                'note' => 'കുറിപ്പ്: ', 'open' => 'തുറക്കുക'],
        ];
    }

    /** قالب اللغة: المكتوب يدوياً، وإلا ترجمة القالب الإنجليزي بالذكاء الاصطناعي مرة واحدة وحفظه، وإلا الإنجليزي */
    function inva_tpl(PDO $pdo, string $lang): array {
        static $cache = [];
        $b = inva_builtin_tpl();
        if (isset($b[$lang])) return $b[$lang];
        if (!isset(inva_langs()[$lang])) return $b['en'];
        if (isset($cache[$lang])) return $cache[$lang];
        $saved = json_decode(ss_setting_get($pdo, 'inva_tpl_' . $lang), true);
        if (is_array($saved) && count(array_diff_key($b['en'], $saved)) === 0) return $cache[$lang] = $saved;
        $tr = inva_ai_json('Translate the JSON values from English to ' . inva_lang_name_en($lang) . ' for short workplace notifications in a cafe. Keep emojis and keep placeholders like {item} {qty} {store} {min} {who} exactly as they are. Return only the JSON object with the same keys.', $b['en']);
        if (is_array($tr) && count(array_diff_key($b['en'], $tr)) === 0) {
            foreach ($b['en'] as $k => $v) { preg_match_all('/\{\w+\}/', $v, $m); foreach ($m[0] as $ph) if (strpos((string)$tr[$k], $ph) === false) { $tr = null; break 2; } }
            if ($tr) { ss_setting_set($pdo, 'inva_tpl_' . $lang, json_encode($tr, JSON_UNESCAPED_UNICODE)); return $cache[$lang] = $tr; }
        }
        return $cache[$lang] = $b['en'];
    }

    function inva_store_name(string $store, string $lang): string {
        if ($lang === 'ar') return inv_store_types()[$store]['label'] ?? $store;
        return ['main_hub' => 'Main store', 'packaging_store' => 'Cups & packaging', 'kitchen_fluid' => 'Kitchen',
            'waiter_station' => 'Waiter station', 'pre_made_chilled' => 'Fridge', 'ready_unbaked' => 'Ready to sell'][$store] ?? $store;
    }

    function inva_qty(float $q, string $unit, string $lang): string {
        $ar = $lang === 'ar';
        if ($unit === 'ملي' && abs($q) >= 1000) return invm_fmt(round($q / 1000, 2)) . ($ar ? ' لتر' : ' L');
        if ($unit === 'جرام' && abs($q) >= 1000) return invm_fmt(round($q / 1000, 3)) . ($ar ? ' كيلو' : ' kg');
        if ($ar) return invm_fmt($q) . ' ' . $unit;
        $u = ['ملي' => 'ml', 'لتر' => 'L', 'جرام' => 'g', 'كيلو' => 'kg', 'حبة' => 'pcs', 'قطعة' => 'pcs', 'كرتون' => 'carton', 'كيس' => 'bag', 'علبة' => 'box', 'كوب' => 'cups'][$unit] ?? $unit;
        return invm_fmt($q) . ' ' . $u;
    }

    /** اسم الصنف: الإنجليزي من بطاقة الصنف لغير العربي، وإن لم يُكتب يُترجم آلياً (ويُحفظ) */
    function inva_item_name(PDO $pdo, array $vars, string $lang): string {
        $ar = (string)($vars['item_ar'] ?? '');
        if ($lang === 'ar') return $ar;
        $en = trim((string)($vars['item_en'] ?? ''));
        if ($en !== '') return $en;
        return inva_translate($pdo, $ar, 'en', true); // الاسم بالإنجليزي مفهوم لكل الجنسيات وأدق من النقل الحرفي
    }

    /** يبني [عنوان، نص] بلغة معيّنة. vars: item_ar, item_en, store, q, unit, min, who */
    function inva_msg(PDO $pdo, string $lang, string $key, array $vars, string $note = ''): array {
        $t = inva_tpl($pdo, $lang);
        $rep = [
            '{item}' => inva_item_name($pdo, $vars, $lang),
            '{store}' => isset($vars['store']) ? inva_store_name((string)$vars['store'], $lang) : '',
            '{qty}' => isset($vars['q']) ? inva_qty((float)$vars['q'], (string)($vars['unit'] ?? ''), $lang) : '',
            '{min}' => isset($vars['min_q']) ? inva_qty((float)$vars['min_q'], (string)($vars['unit'] ?? ''), $lang) : (string)($vars['min'] ?? ''),
            '{who}' => (string)($vars['who'] ?? ''),
        ];
        $title = trim(strtr($t[$key . '_t'] ?? $key, $rep));
        $body = trim(strtr($t[$key . '_b'] ?? '', $rep));
        if (trim($note) !== '') $body .= "\n" . ($t['note'] ?? '') . inva_translate($pdo, $note, $lang);
        return [$title, $body];
    }

    /* ═════════════ الذكاء الاصطناعي (ترجمة) ═════════════ */

    function inva_ai_key(): string { return defined('GEMINI_API_KEY') ? (string)GEMINI_API_KEY : (string)(getenv('GEMINI_API_KEY') ?: ''); }

    function inva_ai_text(string $prompt): ?string {
        $key = inva_ai_key();
        if ($key === '' || !function_exists('curl_init')) return null;
        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . $key);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['contents' => [['parts' => [['text' => $prompt]]]], 'generationConfig' => ['temperature' => 0.2, 'thinkingConfig' => ['thinkingBudget' => 0]]]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 6]);
        $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($res === false || $code !== 200) { error_log('inva ai http ' . $code); return null; }
        $t = trim((string)(json_decode((string)$res, true)['candidates'][0]['content']['parts'][0]['text'] ?? ''));
        return $t === '' ? null : $t;
    }

    function inva_ai_json(string $instr, array $data): ?array {
        $t = inva_ai_text($instr . "\n\n" . json_encode($data, JSON_UNESCAPED_UNICODE));
        if ($t === null) return null;
        if (preg_match('/\{.*\}/su', $t, $m)) $t = $m[0];
        $j = json_decode($t, true);
        return is_array($j) ? $j : null;
    }

    /** ترجمة نص حر (ملاحظة المدير) مع حفظ النتيجة؛ عند تعذر الترجمة يرجع النص الأصلي */
    function inva_translate(PDO $pdo, string $text, string $lang, bool $isName = false): string {
        $text = trim($text);
        if ($text === '' || $lang === 'ar' || !isset(inva_langs()[$lang])) return $text;
        $h = md5(($isName ? 'n:' : '') . $text);
        try {
            $st = $pdo->prepare('SELECT txt FROM inv_tr_cache WHERE h = ? AND lang = ?');
            $st->execute([$h, $lang]);
            $c = $st->fetchColumn();
            if ($c !== false) return (string)$c;
        } catch (\Throwable $e) {}
        $tr = $isName
            ? inva_ai_text('This is the name of a cafe product or ingredient in Arabic. Write its common English name as cafe staff in Oman would call it (e.g. Karak tea, Cheese samosa, Sugar). Reply with the name only.' . "\n\n" . $text)
            : inva_ai_text('Translate this short message from a cafe manager to a kitchen worker into ' . inva_lang_name_en($lang) . '. Keep numbers and units. Reply with the translation only, no quotes.' . "\n\n" . $text);
        if ($tr === null) return $text;
        $tr = mb_substr(trim($tr, " \"'\n"), 0, 1000);
        try { $pdo->prepare('INSERT IGNORE INTO inv_tr_cache (h, lang, txt) VALUES (?, ?, ?)')->execute([$h, $lang, $tr]); } catch (\Throwable $e) {}
        return $tr;
    }

    /* ═════════════ المستلمون ═════════════ */

    function inva_user_lang(PDO $pdo, int $uid): string {
        static $c = [];
        if (isset($c[$uid])) return $c[$uid];
        $lang = 'ar';
        try {
            $st = $pdo->prepare("SELECT e.lang FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.id = ?");
            $st->execute([$uid]);
            $l = $st->fetchColumn();
            if ($l === false) {
                $st = $pdo->prepare("SELECT e.lang FROM users u JOIN employees e ON TRIM(e.name) = TRIM(u.full_name) WHERE u.id = ? AND (u.employee_id IS NULL OR u.employee_id = 0) LIMIT 1");
                $st->execute([$uid]);
                $l = $st->fetchColumn();
            }
            if ($l && isset(inva_langs()[$l])) $lang = (string)$l;
        } catch (\Throwable $e) {}
        return $c[$uid] = $lang;
    }

    function inva_user_name(PDO $pdo, int $uid): string {
        try { $st = $pdo->prepare('SELECT COALESCE(NULLIF(TRIM(full_name), \'\'), username) FROM users WHERE id = ?'); $st->execute([$uid]); return (string)($st->fetchColumn() ?: ''); }
        catch (\Throwable $e) { return ''; }
    }

    /** group: shift = المداومون الآن، kitchen = مطبخ المداومين (وإلا كل المداومين وإلا موظفو المطبخ)، managers = مدير الفرع + التنفيذي، branch_mgr = مدير الفرع فقط */
    function inva_recipients(PDO $pdo, int $branch, string $group): array {
        $uids = [];
        try {
            if ($group === 'managers' || $group === 'branch_mgr') {
                $sql = $group === 'managers'
                    ? "SELECT id FROM users WHERE role = 'executive' OR (role = 'branch_manager' AND branch_id = ?)"
                    : "SELECT id FROM users WHERE role = 'branch_manager' AND branch_id = ?";
                $st = $pdo->prepare($sql); $st->execute([$branch]);
                return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            }
            $emps = ss_on_shift_employees($pdo, $branch);
            $all = ss_employees($pdo, $branch);
            if ($group === 'kitchen') {
                $k = array_values(array_filter($emps, fn($e) => in_array($all[$e]['role'] ?? '', ['kitchen_staff', 'kitchen'], true)));
                if ($k) $emps = $k;
                elseif (!$emps) $emps = array_keys(array_filter($all, fn($x) => in_array($x['role'], ['kitchen_staff', 'kitchen'], true)));
            }
            foreach ($emps as $eid) foreach (ss_users_for_employee($pdo, (int)$eid, $all[$eid]['name'] ?? '') as $u) $uids[$u] = 1;
            if ($group === 'kitchen' && !$uids) {
                $st = $pdo->prepare("SELECT id FROM users WHERE role = 'kitchen_staff' AND branch_id = ?"); $st->execute([$branch]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) $uids[(int)$u] = 1;
            }
        } catch (\Throwable $e) { error_log('inva_recipients: ' . $e->getMessage()); }
        return array_keys($uids);
    }

    /** يرسل لكل مستخدم بلغته. kind يحدد لون الإشعار في الشاشة */
    function inva_send(PDO $pdo, array $uids, int $branch, string $kind, string $key, array $vars, string $url, string $dedupBase, string $note = ''): int {
        $n = 0;
        foreach (array_unique(array_map('intval', $uids)) as $uid) {
            if ($uid <= 0) continue;
            $lang = inva_user_lang($pdo, $uid);
            [$t, $b] = inva_msg($pdo, $lang, $key, $vars, $note);
            if (ss_notify($pdo, $uid, $branch, $kind, $t, $b, $url, mb_substr($dedupBase . ':' . $uid, 0, 150))) $n++;
        }
        return $n;
    }

    function inva_key_get(PDO $pdo, string $k): ?array {
        $st = $pdo->prepare('SELECT v, at FROM inv_alert_keys WHERE k = ?'); $st->execute([$k]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    function inva_key_set(PDO $pdo, string $k, string $v): void {
        $pdo->prepare('INSERT INTO inv_alert_keys (k, v, at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE v = VALUES(v), at = VALUES(at)')->execute([$k, $v]);
    }

    /* ═════════════ فحص الحدود الدنيا ═════════════ */

    function inva_ops_stores(): array { return ['kitchen_fluid', 'waiter_station', 'pre_made_chilled', 'ready_unbaked']; }

    /** يفحص أرصدة الفرع مقابل الحد الأدنى لكل مخزن ويرسل تنبيهاً واحداً عند كل نزول (ويُعاد التنبيه عند النفاد) */
    function inva_scan(PDO $pdo, int $branch): int {
        $sent = 0;
        $st = $pdo->prepare("SELECT i.id, i.master_id, i.item_name, i.inventory_type, i.quantity, i.unit, i.min_limit, COALESCE(m.name_en, '') name_en, COALESCE(m.name_ar, i.item_name) name_ar
            FROM inventory i LEFT JOIN inv_items m ON m.id = i.master_id WHERE i.branch_id = ?");
        $st->execute([$branch]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $keys = [];
        foreach ($pdo->query("SELECT k, v FROM inv_alert_keys WHERE k LIKE 'row:%'") as $r) $keys[$r['k']] = $r['v'];
        foreach ($rows as $r) {
            $k = 'row:' . (int)$r['id'];
            $q = (float)$r['quantity']; $min = (float)$r['min_limit'];
            $state = $min > 0 ? ($q <= 0.0005 ? 'out' : ($q < $min ? 'low' : '')) : '';
            $prev = $keys[$k] ?? '';
            if ($state === '') { if ($prev !== '') $pdo->prepare('DELETE FROM inv_alert_keys WHERE k = ?')->execute([$k]); continue; }
            if ($prev === $state || ($prev === 'out' && $state === 'low')) continue;
            inva_key_set($pdo, $k, $state);
            $ops = in_array($r['inventory_type'], inva_ops_stores(), true);
            $uids = $ops ? array_merge(inva_recipients($pdo, $branch, 'shift'), inva_recipients($pdo, $branch, 'branch_mgr')) : inva_recipients($pdo, $branch, 'managers');
            $vars = ['item_ar' => $r['name_ar'], 'item_en' => $r['name_en'], 'store' => $r['inventory_type'], 'q' => $q, 'min_q' => $min, 'unit' => $r['unit']];
            $sent += inva_send($pdo, $uids, $branch, $state === 'out' ? 'inv_out' : 'inv_low', $state, $vars, $ops ? 'production.php' : 'inventory_items.php?id=' . (int)($r['master_id'] ?? 0), 'inv' . $state . ':' . $r['id'] . ':' . date('ymdHi'));
        }
        return $sent;
    }

    /* ═════════════ صلاحية الدفعات ═════════════ */

    function inva_check_batches(PDO $pdo, int $branch): int {
        $sent = 0;
        // قبل الانتهاء
        $st = $pdo->prepare("SELECT b.*, m.name_ar, m.name_en, m.base_unit FROM inv_batches b JOIN inv_items m ON m.id = b.item_id
            WHERE b.branch_id = ? AND b.status = 'open' AND b.expires_at IS NOT NULL AND b.qty_left > 0.0005
              AND b.expires_at > NOW() AND b.expires_at <= DATE_ADD(NOW(), INTERVAL " . (int)INVA_EXPIRY_WARN_MIN . " MINUTE)");
        $st->execute([$branch]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $k = 'bexp:' . (int)$b['id'];
            if (inva_key_get($pdo, $k)) continue;
            inva_key_set($pdo, $k, 'exp');
            $mins = max(1, (int)ceil((strtotime($b['expires_at']) - time()) / 60));
            $vars = ['item_ar' => $b['name_ar'], 'item_en' => $b['name_en'], 'store' => $b['store'], 'q' => (float)$b['qty_left'], 'unit' => $b['base_unit'], 'min' => $mins];
            $sent += inva_send($pdo, inva_recipients($pdo, $branch, 'shift'), $branch, 'inv_low', 'exp', $vars, 'production.php', 'invexp:' . $b['id']);
        }
        // بعد الاستبعاد هالكاً
        $st = $pdo->prepare("SELECT b.*, m.name_ar, m.name_en, m.base_unit FROM inv_batches b JOIN inv_items m ON m.id = b.item_id
            WHERE b.branch_id = ? AND b.status = 'expired' AND b.waste_qty > 0.0005 AND b.closed_at >= DATE_SUB(NOW(), INTERVAL 3 HOUR)");
        $st->execute([$branch]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $k = 'bexpd:' . (int)$b['id'];
            if (inva_key_get($pdo, $k)) continue;
            inva_key_set($pdo, $k, 'expd');
            $vars = ['item_ar' => $b['name_ar'], 'item_en' => $b['name_en'], 'store' => $b['store'], 'q' => (float)$b['waste_qty'], 'unit' => $b['base_unit']];
            $sent += inva_send($pdo, array_merge(inva_recipients($pdo, $branch, 'shift'), inva_recipients($pdo, $branch, 'branch_mgr')), $branch, 'inv_out', 'expd', $vars, 'production.php', 'invexpd:' . $b['id']);
        }
        return $sent;
    }

    /** الفحص الدوري: يُستدعى من شريط الإشعارات (كل دقيقة لأي صفحة مفتوحة) ومن الكاشير بعد البيع. محدود بمرة كل 45 ثانية */
    function inva_tick(PDO $pdo, bool $force = false): int {
        if (!$force) {
            $last = (int)ss_setting_get($pdo, 'inva_tick');
            if (time() - $last < 45) return 0;
        }
        ss_setting_set($pdo, 'inva_tick', (string)time());
        inva_ensure($pdo);
        invp_expire($pdo);
        $n = 0;
        $brs = [];
        try { $brs = $pdo->query('SELECT DISTINCT branch_id FROM inventory WHERE branch_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN); } catch (\Throwable $e) {}
        foreach ($brs as $br) {
            try { $n += inva_scan($pdo, (int)$br) + inva_check_batches($pdo, (int)$br); }
            catch (\Throwable $e) { error_log('inva_tick: ' . $e->getMessage()); }
        }
        // تنظيف مفاتيح الدفعات القديمة
        try { $pdo->exec("DELETE FROM inv_alert_keys WHERE k LIKE 'bexp%' AND at < DATE_SUB(NOW(), INTERVAL 3 DAY)"); } catch (\Throwable $e) {}
        return $n;
    }

    /** يشغّل الفحص بعد إرسال الصفحة للمستخدم (لا يتأخر البيع ولا الصفحة) */
    function inva_tick_later(PDO $pdo, bool $force = false): void {
        register_shutdown_function(function () use ($pdo, $force) {
            if (function_exists('litespeed_finish_request')) @litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            @set_time_limit(60);
            try { inva_tick($pdo, $force); } catch (\Throwable $e) { error_log('inva_tick_later: ' . $e->getMessage()); }
        });
    }

    /* ═════════════ طلبات التحضير ═════════════ */

    /** حالة «جاري التحضير»: من بدأ ومتى (مرة واحدة لكل عميل) */
    function inva_req_ensure(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        $done = true;
        if (ss_setting_get($pdo, 'inva_req_schema') === '1') return;
        $cols = array_column($pdo->query("SHOW COLUMNS FROM inv_prep_requests")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        $add = [];
        if (!in_array('started_by', $cols, true)) $add[] = "ADD COLUMN started_by INT NULL";
        if (!in_array('started_at', $cols, true)) $add[] = "ADD COLUMN started_at DATETIME NULL";
        if (!in_array('cancelled_by', $cols, true)) $add[] = "ADD COLUMN cancelled_by INT NULL";
        if ($add) $pdo->exec("ALTER TABLE inv_prep_requests " . implode(', ', $add));
        ss_setting_set($pdo, 'inva_req_schema', '1');
    }

    /** موظف المطبخ يبدأ التحضير: يصبح الطلب «جاري التحضير» ويُبلَّغ صاحب الطلب */
    function inva_request_start(PDO $pdo, int $rid, int $uid, int $branch): bool {
        inva_req_ensure($pdo);
        $u = $pdo->prepare("UPDATE inv_prep_requests SET status = 'preparing', started_by = ?, started_at = NOW() WHERE id = ? AND branch_id = ? AND status = 'open'");
        $u->execute([$uid, $rid, $branch]);
        if (!$u->rowCount()) return false;
        $r = inva_request_get($pdo, $rid);
        $f = $r ? invp_formula($pdo, (int)$r['formula_id']) : null;
        if ($f && (int)$r['requested_by'] !== $uid) {
            $vars = inva_request_vars($pdo, $f, (float)$r['qty']) + ['who' => inva_user_name($pdo, $uid)];
            try { inva_send($pdo, [(int)$r['requested_by']], $branch, 'prep', 'start', $vars, 'production.php', 'invreqs:' . $rid); } catch (\Throwable $e) { error_log('inva start notify: ' . $e->getMessage()); }
        }
        return true;
    }


    function inva_request_create(PDO $pdo, int $branch, int $formulaId, float $qty, string $note, int $uid): int {
        $f = invp_formula($pdo, $formulaId);
        if (!$f || (int)$f['is_active'] !== 1) throw new RuntimeException('التركيبة غير موجودة.');
        if ($qty <= 0) throw new RuntimeException('أدخل الكمية المطلوبة.');
        $note = mb_substr(trim($note), 0, 500);
        $pdo->prepare('INSERT INTO inv_prep_requests (branch_id, formula_id, qty, note, requested_by, created_at) VALUES (?, ?, ?, ?, ?, NOW())')
            ->execute([$branch, $formulaId, $qty, $note, $uid]);
        $rid = (int)$pdo->lastInsertId();
        $vars = inva_request_vars($pdo, $f, $qty) + ['who' => inva_user_name($pdo, $uid)];
        inva_send($pdo, inva_recipients($pdo, $branch, 'kitchen'), $branch, 'prep', 'req', $vars, 'production.php?tab=run&req=' . $rid, 'invreq:' . $rid, $note);
        return $rid;
    }

    /** الكمية بوحدة العرض: الشاي باللتر، وغيره بوحدة الصنف الناتج */
    function inva_request_vars(PDO $pdo, array $f, float $qty): array {
        $isTea = $f['kind'] === 'tea';
        $m = $pdo->prepare('SELECT name_ar, name_en FROM inv_items WHERE id = ?'); $m->execute([(int)$f['output_item_id']]);
        $it = $m->fetch(PDO::FETCH_ASSOC) ?: ['name_ar' => $f['name'], 'name_en' => ''];
        return ['item_ar' => $f['name'], 'item_en' => $it['name_en'], 'q' => $qty, 'unit' => $isTea ? 'لتر' : $f['output_unit']];
    }

    function inva_requests(PDO $pdo, int $branch, bool $openOnly = true, int $limit = 30): array {
        $st = $pdo->prepare("SELECT r.*, f.name formula_name, f.kind, COALESCE(m.base_unit, '') output_unit, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) req_name, COALESCE(NULLIF(TRIM(d.full_name), ''), d.username) done_name
            FROM inv_prep_requests r JOIN inv_formulas f ON f.id = r.formula_id LEFT JOIN inv_items m ON m.id = f.output_item_id LEFT JOIN users u ON u.id = r.requested_by LEFT JOIN users d ON d.id = r.done_by
            WHERE r.branch_id = ?" . ($openOnly ? " AND r.status IN ('open', 'preparing')" : '') . " ORDER BY r.status IN ('open', 'preparing') DESC, r.id DESC LIMIT " . (int)$limit);
        $st->execute([$branch]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    function inva_request_get(PDO $pdo, int $rid): ?array {
        $st = $pdo->prepare('SELECT * FROM inv_prep_requests WHERE id = ?'); $st->execute([$rid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** يُغلق الطلب بعد التحضير ويُبلغ صاحب الطلب */
    function inva_request_done(PDO $pdo, int $rid, int $uid, float $madeQty, ?int $productionId = null): void {
        $r = inva_request_get($pdo, $rid);
        if (!$r || !in_array($r['status'], ['open', 'preparing'], true)) return;
        $pdo->prepare("UPDATE inv_prep_requests SET status = 'done', done_by = ?, production_id = ?, done_at = NOW() WHERE id = ? AND status IN ('open', 'preparing')")->execute([$uid, $productionId, $rid]);
        $f = invp_formula($pdo, (int)$r['formula_id']);
        if (!$f) return;
        $vars = inva_request_vars($pdo, $f, $madeQty) + ['who' => inva_user_name($pdo, $uid)];
        inva_send($pdo, [(int)$r['requested_by']], (int)$r['branch_id'], 'prep_done', 'done', $vars, 'production.php', 'invreqd:' . $rid);
    }

    /** إلغاء طلب التحضير: للمدير أو لصاحب الطلب فقط. يُبلَّغ من بدأ تحضيره */
    function inva_request_cancel(PDO $pdo, int $rid, int $uid, bool $isMgr, int $branch): bool {
        inva_req_ensure($pdo);
        $r = inva_request_get($pdo, $rid);
        if (!$r || (int)$r['branch_id'] !== $branch || !in_array($r['status'], ['open', 'preparing'], true)) return false;
        if (!$isMgr && (int)$r['requested_by'] !== $uid) return false;
        $u = $pdo->prepare("UPDATE inv_prep_requests SET status = 'cancelled', cancelled_by = ?, done_at = NOW() WHERE id = ? AND status IN ('open', 'preparing')");
        $u->execute([$uid, $rid]);
        if (!$u->rowCount()) return false;
        if (!empty($r['started_by']) && (int)$r['started_by'] !== $uid && ($f = invp_formula($pdo, (int)$r['formula_id']))) {
            $vars = inva_request_vars($pdo, $f, (float)$r['qty']) + ['who' => inva_user_name($pdo, $uid)];
            try { inva_send($pdo, [(int)$r['started_by']], $branch, 'prep', 'canc', $vars, 'production.php', 'invreqc:' . $rid); } catch (\Throwable $e) { error_log('inva cancel notify: ' . $e->getMessage()); }
        }
        return true;
    }

    /** متوسط الصرف اليومي لصف مخزون خلال 14 يوماً (لاقتراح الحد الأدنى) */
    function inva_daily_use(PDO $pdo, int $branch): array {
        $out = [];
        try {
            $st = $pdo->prepare("SELECT item_id, SUM(ABS(qty)) / 14 d FROM inventory_movements
                WHERE branch_id = ? AND qty < 0 AND movement_type IN ('sale', 'consumption', 'production', 'transfer', 'waste') AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) GROUP BY item_id");
            $st->execute([$branch]);
            foreach ($st as $r) $out[(int)$r['item_id']] = (float)$r['d'];
        } catch (\Throwable $e) {}
        return $out;
    }
}
