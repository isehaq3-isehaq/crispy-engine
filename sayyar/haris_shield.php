<?php
/**
 * haris_shield.php — درع «حارس» لحماية تطبيقات PHP أثناء التشغيل (الإصدار 2: مجلس الخبراء).
 *
 * يُضمَّن في أول سطر من كل صفحة (أو لكل الموقع عبر auto_prepend_file في .user.ini):
 *     require_once __DIR__ . '/haris_shield.php';
 *
 * الخبراء العاملون هنا (نفس منطق نسخة بايثون ونفس حزمة القواعد haris_rules/core.json):
 *   1. قواعد الهجمات العامة (OWASP CRS)     2. محلل حقن SQL بالترميز (libinjection)
 *   3. محلل XSS البنيوي                      4. بروتوكول HTTP
 *   5. صائد الروبوتات وأدوات المسح           6. حارس الدخول (تخمين كلمات المرور)
 *   7. استخبارات التهديدات (قوائم عناوين خطرة يحدّثها النظام)
 *  10. ما يتعلّمه محرك التطور الذاتي: learned_rules.json في مجلد البيانات يُحمَّل تلقائياً.
 *
 * عند رصد هجوم: صدّ 403 + تسجيل + إنذار ثم حظر + «سدّ افتراضي» دائم على الحقل المستهدف
 * + حفظ الحمولة في مكتبة الهجمات ليتدرب عليها الفريق الأحمر.
 *
 * الإعدادات (اختيارية، تُعرّف قبل التضمين):
 *   HARIS_MODE 'block'|'monitor' · HARIS_DATA_DIR · HARIS_THRESHOLD (5) · HARIS_BAN_AFTER (3)
 *   HARIS_BAN_SECONDS (3600، 0=دائم) · HARIS_RATE_LIMIT (120/دقيقة) · HARIS_IP_HEADER (مثل 'HTTP_CF_CONNECTING_IP')
 *   HARIS_SKIP_FIELDS (مصفوفة حقول لا تُفحص) · HARIS_LOGIN_PAGES (['login.php'])
 */

if (defined('HARIS_SHIELD_LOADED')) {
    return;
}
define('HARIS_SHIELD_LOADED', true);

final class HarisShield
{
    private const CATEGORY_AR = [
        'sqli' => 'حقن SQL', 'nosql' => 'حقن NoSQL', 'xss' => 'حقن سكربتات XSS', 'traversal' => 'اجتياز المسارات',
        'cmdi' => 'حقن أوامر النظام', 'ssrf' => 'SSRF', 'ssti' => 'حقن القوالب', 'php_obj' => 'حقن كائنات PHP',
        'xxe' => 'XXE', 'crlf' => 'حقن ترويسات', 'ldap' => 'حقن LDAP', 'prompt' => 'حقن تعليمات الذكاء الاصطناعي',
        'protocol' => 'مخالفة بروتوكول', 'scanner' => 'أداة مسح/روبوت', 'brute_force' => 'تخمين كلمات المرور',
        'threat_intel' => 'عنوان معروف بالخطورة', 'virtual_patch' => 'سدّ افتراضي', 'rate_limit' => 'تجاوز حد الطلبات',
    ];
    public const EXPERTS = [
        ['owasp_crs', 'قواعد الهجمات العامة', 'OWASP Core Rule Set', true],
        ['sql_engine', 'محلل حقن SQL', 'libinjection', true],
        ['xss_parser', 'محلل XSS البنيوي', 'DOMPurify / OWASP', true],
        ['http_protocol', 'خبير بروتوكول HTTP', 'PortSwigger Research', true],
        ['bot_hunter', 'صائد الروبوتات وأدوات المسح', 'إدارة الروبوتات (CDN/WAF)', true],
        ['auth_guard', 'حارس الدخول', 'NIST SP 800-63B / OWASP ASVS', true],
        ['threat_intel', 'استخبارات التهديدات', 'Spamhaus / FireHOL / abuse.ch', true],
        ['supply_chain', 'خبير سلسلة الإمداد', 'OSV.dev (في الماسح)', false],
        ['anomaly', 'خبير السلوك الشاذ', 'Positive Security Model (نسخة بايثون)', false],
        ['red_team', 'الفريق الأحمر + التطور الذاتي', 'MITRE CAPEC', true],
    ];
    public const FEEDS = [
        'spamhaus_drop' => 'https://www.spamhaus.org/drop/drop.txt',
        'firehol_level1' => 'https://iplists.firehol.org/files/firehol_level1.netset',
        'abuse_ch_feodo' => 'https://feodotracker.abuse.ch/downloads/ipblocklist.txt',
    ];

    private static ?array $core = null;
    private static array $rules = [];
    private static array $normalizers = [];
    private static ?string $dataDir = null;

    // ==================================================================
    // التحميل: حزمة القواعد + ما تعلّمه النظام
    // ==================================================================
    public static function dataDir(): string
    {
        if (self::$dataDir !== null) {
            return self::$dataDir;
        }
        $candidates = [];
        if (defined('HARIS_DATA_DIR')) {
            $candidates[] = HARIS_DATA_DIR;
        }
        $candidates[] = dirname(__DIR__) . '/haris_data';   // خارج مجلد التطبيق
        $candidates[] = __DIR__ . '/haris_data';
        $candidates[] = sys_get_temp_dir() . '/haris_data';
        foreach ($candidates as $d) {
            if ((is_dir($d) || @mkdir($d, 0700, true)) && is_writable($d)) {
                if (!file_exists($d . '/.htaccess')) {
                    @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
                    @file_put_contents($d . '/index.html', '');
                }
                return self::$dataDir = $d;
            }
        }
        return self::$dataDir = sys_get_temp_dir();
    }

    public static function core(): array
    {
        if (self::$core === null) {
            $f = __DIR__ . '/haris_rules/core.json';
            self::$core = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
            if (!self::$core) {
                error_log('Haris: haris_rules/core.json مفقود أو تالف — الحماية بالقواعد معطلة');
                self::$core = ['rules' => [], 'normalizers' => ['url', 'html'], 'seal_chars' => [],
                               'scanner_user_agents' => [], 'probe_paths' => []];
            }
            $learned = [];
            $lf = self::dataDir() . '/learned_rules.json';
            if (is_file($lf)) {
                $learned = json_decode((string) @file_get_contents($lf), true) ?: [];
            }
            self::$normalizers = array_values(array_unique(array_merge(self::$core['normalizers'], $learned['normalizers'] ?? [])));
            $all = self::$core['rules'];
            foreach ($learned['rules'] ?? [] as $r) {
                if (($r['status'] ?? 'active') === 'active') {
                    $all[] = $r;
                }
            }
            self::$rules = [];
            foreach ($all as $r) {
                $rx = '~' . str_replace('~', '\~', $r['pattern']) . '~isu';
                if (@preg_match($rx, '') !== false) {
                    self::$rules[] = [$r, $rx];
                }
            }
        }
        return self::$core;
    }

    // ==================================================================
    // المُطبِّعات (مطابقة لنسخة بايثون)
    // ==================================================================
    public static function normalize(string $v): string
    {
        self::core();
        foreach (self::$normalizers as $n) {
            switch ($n) {
                case 'url':
                    for ($i = 0; $i < 3; $i++) { $p = $v; $v = urldecode($v); if ($v === $p) break; }
                    break;
                case 'html':
                    for ($i = 0; $i < 2; $i++) { $p = $v; $v = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'); if ($v === $p) break; }
                    break;
                case 'nfkc':
                    if (!mb_check_encoding($v, 'UTF-8')) { $v = mb_convert_encoding($v, 'UTF-8', 'UTF-8'); }
                    if (class_exists('Normalizer')) { $n2 = Normalizer::normalize($v, Normalizer::FORM_KC); if ($n2 !== false) $v = $n2; }
                    break;
                case 'sql_comments':
                    $v = preg_replace('#/\*.*?\*/#su', ' ', $v) ?? $v; break;
                case 'js_escapes':
                    $v = preg_replace_callback('/\\\\u\{?([0-9a-fA-F]{4,6})\}?|\\\\x([0-9a-fA-F]{2})|%u([0-9a-fA-F]{4})/',
                        fn($m) => mb_chr(hexdec($m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : $m[3])), 'UTF-8') ?: $m[0], $v) ?? $v;
                    break;
                case 'strip_controls':
                    $v = preg_replace('/[\x{200b}-\x{200f}\x{2060}\x{feff}\x{00ad}]/u', '', $v) ?? $v; break;
                case 'shell_quotes':
                    $v = preg_replace("/(?<=[A-Za-z])(''|\"\"|\\\\)(?=[A-Za-z])/", '', $v) ?? $v; break;
                case 'sql_char':
                    $v = preg_replace_callback('/\bchar\s*\(\s*(\d+(?:\s*,\s*\d+)*)\s*\)/i', function ($m) {
                        preg_match_all('/\d+/', $m[1], $d);
                        return "'" . implode('', array_map(fn($x) => mb_chr((int) $x, 'UTF-8') ?: '', $d[0])) . "'";
                    }, $v) ?? $v;
                    $v = preg_replace_callback('/\b0x([0-9a-f]{6,})\b/i', fn($m) => "'" . hex2bin(strlen($m[1]) % 2 ? '0' . $m[1] : $m[1]) . "'", $v) ?? $v;
                    break;
                case 'collapse_ws':
                    $v = preg_replace('/[\s\x0b\x0c]+/u', ' ', $v) ?? preg_replace('/[\s\x0b\x0c]+/', ' ', $v) ?? $v; break;
                case 'strip_backslash':
                    $v = preg_replace('/\\\\(?=[A-Za-z\/])/', '', $v) ?? $v; break;
                case 'string_concat':
                    $v = preg_replace('/([\'"])\s*(\+|\|\||\.)\s*\1/', '', $v) ?? $v; break;
                case 'path_dots':
                    $v = str_replace(['....//', '..../', '..;/'], '../', $v); break;
            }
        }
        return $v;
    }

    // ==================================================================
    // خبراء القيم: CRS + SQL + XSS
    // ==================================================================
    /** @return array<int, array{0:string,1:string,2:int,3:string,4:string}> [فئة، وصف، وزن، عيّنة، خبير] */
    public static function inspect(string $value): array
    {
        if ($value === '') {
            return [];
        }
        self::core();
        $norm = self::normalize($value);
        $variants = array_unique([self::utf8($value), self::utf8($norm)]);
        $hits = [];
        foreach (self::$rules as [$r, $rx]) {
            foreach ($variants as $t) {
                if (@preg_match($rx, $t, $m)) {
                    $hits[] = [$r['category'], $r['desc'], (int) $r['weight'], mb_substr($m[0], 0, 80), $r['expert'] ?? 'owasp_crs'];
                    break;
                }
            }
        }
        if ($h = self::sqlExpert($norm)) {
            $hits[] = $h;
        }
        foreach (self::xssExpert($norm) as $h) {
            $hits[] = $h;
        }
        return $hits;
    }

    public static function valueScore(string $value): int
    {
        return array_sum(array_column(self::inspect($value), 2));
    }

    private static function utf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }

    // ---- 2. محلل SQL بالترميز ----
    private const SQL_KEYWORDS = ['select','insert','update','delete','drop','from','where','having','group','order','by','exec','execute',
        'declare','alter','create','truncate','into','values','table','limit','offset','procedure','shutdown','grant','revoke','null','is',
        'not','between','case','when','then','else','end','true','false','like','rlike','regexp','sounds','in','exists'];
    private const SQL_FUNCS = ['sleep','benchmark','pg_sleep','load_file','extractvalue','updatexml','concat','concat_ws','group_concat','char',
        'chr','ascii','substring','substr','mid','version','database','user','current_user','system_user','if','ifnull','hex','unhex','md5',
        'length','count','randomblob','convert','cast','waitfor','json_extract','xp_cmdshell'];
    private const SQL_DANGER = ['sleep','benchmark','pg_sleep','load_file','extractvalue','updatexml','xp_cmdshell','randomblob'];
    private const SQL_BAD = [
        ['/^s\)*&\(*[s1v]\)*o\(*[s1v]/', 'شرط دائم الصحة بعد إغلاق النص', 6],
        ['/^s\)*&\(*1\)*(c|;|$)|^s\)*&\(*v\)*(c|;)/', 'OR بعد إغلاق النص ثم تعليق', 6],
        ['/^s\)*&\(*f\(/', 'دالة SQL بعد إغلاق النص', 6],
        ['/^s\)*U/', 'UNION بعد إغلاق النص', 6],
        ['/^s\)*;k/', 'استعلام مكدّس بعد إغلاق النص', 6],
        ['/^s\)*(o|&)?\(*k/', 'كلمة SQL بعد إغلاق النص', 5],
        ['/^s\)*c$/', 'إغلاق النص ثم تعليق', 3],
        ['/^1\)*&\(*1o1/', 'شرط رقمي دائم الصحة', 5],
        ['/^1\)*U/', 'UNION بعد رقم', 6],
        ['/^1\)*;k/', 'استعلام مكدّس بعد رقم', 6],
        ['/^[1s]\)*&\(*f\(/', 'دالة زمنية بعد رقم', 5],
        ['/Uk/', 'UNION SELECT', 6],
        ['/F\(/', 'دالة SQL خطرة', 5],
    ];

    public static function sqlFingerprint(string $text): string
    {
        $rx = '~(?P<c>--[^\n]*|#[^\n]*|/\*.*?(\*/|$))|(?P<s>\'(?:[^\'\\\\]|\\\\.|\'\')*\'?|"(?:[^"\\\\]|\\\\.)*"?|`[^`]*`?)'
            . '|(?P<n>0x[0-9a-f]+|\d+(\.\d+)?)|(?P<w>@{0,2}[a-z_][a-z0-9_$.]*)|(?P<op>\|\||&&|<=|>=|<>|!=|[=<>+\-*/%^\~!|&])'
            . '|(?P<p>[(),;])|(?P<ws>\s+)|(?P<x>.)~isu';
        if (!preg_match_all($rx, self::utf8($text), $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            return '';
        }
        $fp = '';
        foreach ($all as $m) {
            if (isset($m['ws']) || isset($m['x'])) continue;
            $tok = strtolower($m[0]);
            if (isset($m['c'])) $fp .= 'c';
            elseif (isset($m['s'])) $fp .= 's';
            elseif (isset($m['n'])) $fp .= '1';
            elseif (isset($m['w'])) {
                if ($tok === 'union') $fp .= 'U';
                elseif (in_array($tok, ['or', 'and', 'xor', 'div', 'mod'], true)) $fp .= '&';
                elseif (in_array($tok, self::SQL_DANGER, true)) $fp .= 'F';
                elseif (in_array($tok, self::SQL_FUNCS, true)) $fp .= 'f';
                elseif (in_array($tok, self::SQL_KEYWORDS, true)) $fp .= 'k';
                else $fp .= 'v';
            } elseif (isset($m['op'])) $fp .= ($tok === '||' || $tok === '&&') ? '&' : 'o';
            else $fp .= $tok;
            if (strlen($fp) >= 12) break;
        }
        return preg_replace('/[fF](?!\()/', 'v', $fp);
    }

    private static function sqlExpert(string $text): ?array
    {
        if (strlen($text) > 2000 || !preg_match('/[\'"`\d]|\b(union|select|or|and|sleep|benchmark)\b/i', $text)) {
            return null;
        }
        $contexts = [['raw', $text]];
        foreach (["'", '"'] as $q) {
            $i = strpos($text, $q);
            if ($i !== false) {
                $contexts[] = [$q, "'x'" . substr($text, $i + 1)];
            }
        }
        $best = null;
        foreach ($contexts as [$ctx, $t]) {
            $fp = self::sqlFingerprint($t);
            foreach (self::SQL_BAD as [$rx, $desc, $w]) {
                if ($ctx === 'raw' && strncmp($rx, '/^s', 3) === 0) continue;
                if (preg_match($rx, $fp) && ($best === null || $w > $best[2])) {
                    $best = ['sqli', "$desc [بصمة $fp]", $w, mb_substr($text, 0, 80), 'sql_engine'];
                }
            }
        }
        return $best;
    }

    // ---- 3. محلل XSS البنيوي ----
    private static function xssExpert(string $text): array
    {
        if (strpos($text, '<') === false) {
            return [];
        }
        $hits = [];
        $dangerTags = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'portal'];
        $urlAttrs = ['href', 'src', 'action', 'formaction', 'data', 'xlink:href', 'background', 'poster', 'lowsrc', 'dynsrc', 'codebase'];
        preg_match_all('~<([a-zA-Z][a-zA-Z0-9:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>?~su', self::utf8(mb_substr($text, 0, 5000)), $tags, PREG_SET_ORDER);
        foreach ($tags as $t) {
            $tag = strtolower($t[1]);
            if (in_array($tag, $dangerTags, true)) {
                $hits[] = ['xss', "وسم خطِر <$tag>", 6, "<$tag", 'xss_parser'];
            }
            preg_match_all('~(?:^|[\s/"\'])([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*(?:=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?~su', $t[2], $attrs, PREG_SET_ORDER);
            foreach ($attrs as $a) {
                $k = strtolower($a[1]);
                $v = isset($a[2]) ? trim($a[2], '"\'') : '';
                $compact = strtolower(preg_replace('/[\s\x00-\x1f]/', '', html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if (strncmp($k, 'on', 2) === 0 && strlen($k) > 2) {
                    $hits[] = ['xss', "سمة حدث $k في <$tag>", 6, "<$tag $k=", 'xss_parser'];
                } elseif (in_array($k, $urlAttrs, true) && preg_match('/^(javascript:|vbscript:|data:text\/html|data:image\/svg)/', $compact)) {
                    $hits[] = ['xss', "رابط سكربت في $k", 6, "$k=", 'xss_parser'];
                } elseif ($k === 'srcdoc') {
                    $hits[] = ['xss', 'سمة srcdoc', 5, 'srcdoc=', 'xss_parser'];
                } elseif ($tag === 'meta' && $k === 'http-equiv' && stripos($v, 'refresh') !== false) {
                    $hits[] = ['xss', 'إعادة توجيه meta refresh', 5, '<meta refresh', 'xss_parser'];
                } elseif ($k === 'style' && preg_match('/expression\(|javascript:|url\(\s*[\'"]?\s*javascript/', $compact)) {
                    $hits[] = ['xss', 'CSS خطِر في style', 5, 'style=', 'xss_parser'];
                }
            }
        }
        return array_slice($hits, 0, 3);
    }

    // ==================================================================
    // خبراء الطلب: بروتوكول، روبوتات، دخول، استخبارات
    // ==================================================================
    private function requestHits(string $ip, string $route): array
    {
        $core = self::core();
        $hits = [];
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        // 4. بروتوكول HTTP
        if (in_array($method, ['TRACE', 'TRACK', 'DEBUG', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'COPY', 'MOVE', 'LOCK', 'UNLOCK'], true)) {
            $hits[] = ['protocol', "طريقة HTTP غير مسموحة: $method", 6, $method, 'http_protocol'];
        }
        if (isset($_SERVER['HTTP_TRANSFER_ENCODING']) && isset($_SERVER['CONTENT_LENGTH']) && $_SERVER['CONTENT_LENGTH'] !== '') {
            $hits[] = ['protocol', 'تهريب طلبات: Content-Length مع Transfer-Encoding', 6, 'CL+TE', 'http_protocol'];
        }
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host !== '' && !preg_match('/^[A-Za-z0-9.\-:\[\]]{1,255}$/', $host)) {
            $hits[] = ['protocol', 'ترويسة Host مشبوهة', 5, mb_substr($host, 0, 40), 'http_protocol'];
        }
        if (isset($_SERVER['HTTP_X_ORIGINAL_URL']) || isset($_SERVER['HTTP_X_REWRITE_URL'])) {
            $hits[] = ['protocol', 'محاولة تجاوز المسار عبر X-Original-URL', 4, 'x-original-url', 'http_protocol'];
        }
        if (strlen($_SERVER['REQUEST_URI'] ?? '') > 4096) {
            $hits[] = ['protocol', 'رابط طويل جداً', 4, 'url>4096', 'http_protocol'];
        }
        // 5. صائد الروبوتات
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        foreach ($core['scanner_user_agents'] as $s) {
            if ($s !== '' && stripos($ua, $s) !== false) {
                $hits[] = ['scanner', "أداة مسح هجومية: $s", 6, mb_substr($ua, 0, 60), 'bot_hunter'];
                break;
            }
        }
        $path = strtolower((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
        foreach ($core['probe_paths'] as $p) {
            if (strpos($path, strtolower($p)) !== false) {
                $hits[] = ['scanner', "استطلاع مسار حساس $p", 6, mb_substr($path, 0, 60), 'bot_hunter'];
                break;
            }
        }
        if (trim($ua) === '') {
            $hits[] = ['scanner', 'طلب بلا User-Agent', 1, '', 'bot_hunter'];
        }
        // 6. حارس الدخول
        $loginPages = defined('HARIS_LOGIN_PAGES') ? (array) HARIS_LOGIN_PAGES : ['login.php'];
        if ($method === 'POST' && in_array($route, $loginPages, true)) {
            $n = $this->windowCount('login', $ip, 300);
            if ($n > 10) {
                $hits[] = ['brute_force', "$n محاولة دخول خلال 5 دقائق", 6, $route, 'auth_guard'];
            }
        }
        // 7. استخبارات التهديدات
        if (self::intelLookup($ip)) {
            $hits[] = ['threat_intel', 'العنوان مدرج في قوائم التهديدات العالمية', 6, $ip, 'threat_intel'];
        }
        return $hits;
    }

    private function windowCount(string $kind, string $ip, int $window): int
    {
        $dir = self::dataDir() . '/rl';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $fh = @fopen($dir . '/' . $kind . '_' . md5($ip), 'c+');
        if (!$fh) {
            return 0;
        }
        flock($fh, LOCK_EX);
        $now = time();
        $hits = array_values(array_filter(json_decode(stream_get_contents($fh) ?: '[]', true) ?: [], fn($t) => $now - $t < $window));
        $hits[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($hits));
        flock($fh, LOCK_UN);
        fclose($fh);
        return count($hits);
    }

    // ---- 7. استخبارات التهديدات (مع ذاكرة مؤقتة PHP لسرعة البحث) ----
    public static function intelLookup(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        $src = self::dataDir() . '/intel_ips.json';
        if (!is_file($src)) {
            return false;
        }
        $cache = self::dataDir() . '/intel_cache.php';
        $data = null;
        if (is_file($cache) && filemtime($cache) >= filemtime($src)) {
            $data = @include $cache;
        }
        if (!is_array($data)) {
            $v4 = $v6 = [];
            foreach ((json_decode((string) file_get_contents($src), true)['networks'] ?? []) as $cidr) {
                [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
                if (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $bits = (int) ($bits ?? 32);
                    $start = ip2long($net) & ($bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF);
                    $v4[] = [$start, $start + (1 << (32 - $bits)) - 1];
                } elseif (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $bits = (int) ($bits ?? 128);
                    $bin = inet_pton($net);
                    $lo = $hi = '';
                    for ($i = 0; $i < 16; $i++) {
                        $keep = max(0, min(8, $bits - 8 * $i));
                        $mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
                        $lo .= chr(ord($bin[$i]) & $mask);
                        $hi .= chr((ord($bin[$i]) & $mask) | (~$mask & 0xFF));
                    }
                    $v6[] = [bin2hex($lo), bin2hex($hi)];
                }
            }
            sort($v4);
            sort($v6);
            $data = ['v4' => $v4, 'v6' => $v6];
            @file_put_contents($cache, '<?php return ' . var_export($data, true) . ';', LOCK_EX);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $x = ip2long($ip);
            $list = $data['v4'];
        } else {
            $x = bin2hex(inet_pton($ip));
            $list = $data['v6'];
        }
        $lo = 0;
        $hi = count($list) - 1;
        while ($lo <= $hi) {   // بحث ثنائي
            $mid = intdiv($lo + $hi, 2);
            if ($list[$mid][0] <= $x) {
                if ($x <= $list[$mid][1]) {
                    return true;
                }
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        return false;
    }

    /** تحديث قوائم العناوين الخطرة من المصادر العالمية (يُستدعى من لوحة الإدارة أو cron). */
    public static function updateIntel(): array
    {
        $nets = [];
        $summary = [];
        foreach (self::FEEDS as $name => $url) {
            $ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'haris-security/2.0']]);
            $body = @file_get_contents($url, false, $ctx);
            if ($body === false) {
                $summary[$name] = 'error';
                continue;
            }
            $count = 0;
            foreach (preg_split('/\r?\n/', $body) as $line) {
                $line = trim(preg_split('/[;#]/', $line, 2)[0]);
                $net = explode(' ', $line)[0];
                [$addr, $bits] = array_pad(explode('/', $net, 2), 2, null);
                if (!filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) continue;
                if ($bits !== null && (int) $bits < 8) continue;
                $nets[$net] = true;
                $count++;
            }
            $summary[$name] = $count;
        }
        $file = self::dataDir() . '/intel_ips.json';
        if (!$nets) {
            return ['updated' => false, 'sources' => $summary];
        }
        file_put_contents($file, json_encode(['updated' => date('Y-m-d H:i:s'), 'sources' => $summary,
            'count' => count($nets), 'networks' => array_keys($nets)]), LOCK_EX);
        return ['updated' => true, 'sources' => $summary, 'count' => count($nets)];
    }

    // ==================================================================
    // الحالة الدائمة والسجلات
    // ==================================================================
    private function withState(callable $fn)
    {
        $fh = @fopen(self::dataDir() . '/haris_state.json', 'c+');
        if (!$fh) {
            return null;
        }
        flock($fh, LOCK_EX);
        $state = json_decode(stream_get_contents($fh) ?: '', true) ?: [];
        $state += ['bans' => [], 'strikes' => [], 'patches' => []];
        [$newState, $result, $dirty] = $fn($state) + [null, null, false];
        if ($dirty) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($newState, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            fflush($fh);
        }
        flock($fh, LOCK_UN);
        fclose($fh);
        return $result;
    }

    private function readState(): array
    {
        $f = self::dataDir() . '/haris_state.json';
        $s = is_file($f) ? (json_decode((string) @file_get_contents($f), true) ?: []) : [];
        return $s + ['bans' => [], 'strikes' => [], 'patches' => []];
    }

    private function log(array $event): void
    {
        @file_put_contents(self::dataDir() . '/haris_events.jsonl',
            json_encode(['time' => date('Y-m-d H:i:s')] + $event, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }

    private function addToCorpus(string $category, string $payload): void
    {
        if ($payload === '' || strlen($payload) > 1000) {
            return;
        }
        $f = self::dataDir() . '/attack_corpus.jsonl';
        if (is_file($f) && filesize($f) > 1500000) {
            $lines = array_slice(file($f, FILE_IGNORE_NEW_LINES), -2500);
            file_put_contents($f, implode("\n", $lines) . "\n", LOCK_EX);
        }
        @file_put_contents($f, json_encode(['time' => date('Y-m-d H:i:s'), 'category' => $category,
            'payload' => $payload, 'source' => 'php'], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }

    private function clientIp(): string
    {
        if (defined('HARIS_IP_HEADER') && !empty($_SERVER[HARIS_IP_HEADER])) {
            $parts = array_map('trim', explode(',', $_SERVER[HARIS_IP_HEADER]));
            $ip = end($parts);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    private function collect(): array
    {
        $skip = defined('HARIS_SKIP_FIELDS') ? (array) HARIS_SKIP_FIELDS : [];
        $items = [['path', '__path__', rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH))]];
        $walk = function ($loc, $arr, $prefix = '') use (&$walk, &$items, $skip) {
            foreach ($arr as $k => $v) {
                $name = $prefix === '' ? (string) $k : $prefix . '[]';
                if (in_array($name, $skip, true)) {
                    continue;
                }
                $items[] = [$loc, $name . '#key', (string) $k];
                if (is_array($v)) {
                    $walk($loc, $v, $name);
                } else {
                    $items[] = [$loc, $name, (string) $v];
                }
            }
        };
        $walk('query', $_GET);
        $walk('body', $_POST);
        $walk('cookie', $_COOKIE);
        foreach ($_FILES as $field => $f) {
            foreach ((array) ($f['name'] ?? []) as $n) {
                $items[] = ['body', $field . '#filename', (string) $n];
            }
        }
        foreach (['HTTP_USER_AGENT', 'HTTP_REFERER', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_ORIGINAL_URL'] as $h) {
            if (!empty($_SERVER[$h])) {
                $items[] = ['header', $h, (string) $_SERVER[$h]];
            }
        }
        return $items;
    }

    private function evaluate(string $route, array $items, array $patches): array
    {
        $core = self::core();
        $worst = null;
        foreach ($items as [$loc, $name, $value]) {
            if (in_array($loc, ['query', 'body', 'cookie'], true)) {
                foreach ($patches as $p) {
                    if ($p['route'] !== $route || $p['param'] !== $name) {
                        continue;
                    }
                    $norm = self::normalize($value);
                    $sealed = '';
                    foreach (preg_split('//u', $p['sealed_chars'], -1, PREG_SPLIT_NO_EMPTY) as $c) {
                        if (strpos($norm, $c) !== false) {
                            $sealed .= $c;
                        }
                    }
                    $catHits = array_filter(self::inspect($value), fn($h) => $h[0] === $p['category']);
                    if ($sealed !== '' || $catHits) {
                        return [true, ['location' => $loc, 'param' => $name, 'category' => 'virtual_patch',
                            'patched_category' => $p['category'], 'patch_id' => $p['id'], 'score' => 99,
                            'experts' => ['virtual_patch'], 'sample' => mb_substr($value, 0, 120), 'payload' => mb_substr($value, 0, 1000)]];
                    }
                }
            }
            $hits = self::inspect($value);
            if ($loc === 'header') {
                // الترويسات (مثل Referer) تحمل عناوين الموقع نفسه طبيعياً؛ قواعد SSRF لا تنطبق عليها
                $hits = array_values(array_filter($hits, fn($h) => $h[0] !== 'ssrf'));
            }
            if (!$hits) {
                continue;
            }
            $score = array_sum(array_column($hits, 2));
            if ($worst === null || $score > $worst['score']) {
                usort($hits, fn($a, $b) => $b[2] <=> $a[2]);
                $worst = ['location' => $loc, 'param' => $name, 'category' => $hits[0][0], 'score' => $score,
                    'signatures' => array_column($hits, 1), 'experts' => array_values(array_unique(array_column($hits, 4))),
                    'sample' => $hits[0][3], 'payload' => mb_substr($value, 0, 1000)];
            }
        }
        $threshold = defined('HARIS_THRESHOLD') ? (int) HARIS_THRESHOLD : 5;
        return [$worst !== null && $worst['score'] >= $threshold, $worst];
    }

    // ==================================================================
    public function run(): void
    {
        $this->securityHeaders();
        $mode = defined('HARIS_MODE') ? HARIS_MODE : 'block';
        $threshold = defined('HARIS_THRESHOLD') ? (int) HARIS_THRESHOLD : 5;
        $banSeconds = defined('HARIS_BAN_SECONDS') ? (int) HARIS_BAN_SECONDS : 3600;
        $ip = $this->clientIp();
        $route = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
        $state = $this->readState();

        // الحظر
        if (isset($state['bans'][$ip])) {
            $until = $state['bans'][$ip];
            if ($until === 0 || $until > time()) {
                $this->deny(403, 'تم حظر عنوانك مؤقتاً بسبب محاولات اختراق متكررة.');
            }
            $this->withState(function ($s) use ($ip) { unset($s['bans'][$ip]); return [$s, null, true]; });
        }

        // حد الطلبات
        $limit = defined('HARIS_RATE_LIMIT') ? (int) HARIS_RATE_LIMIT : 120;
        if ($this->windowCount('rate', $ip, 60) > $limit) {
            $this->log(['ip' => $ip, 'route' => $route, 'category' => 'rate_limit', 'action' => 'blocked']);
            $this->deny(429, 'طلبات كثيرة جداً، يرجى المحاولة بعد دقيقة.');
        }

        // مجلس الخبراء
        $reqHits = $this->requestHits($ip, $route);
        $reqScore = array_sum(array_column($reqHits, 2));
        [$attack, $info] = $this->evaluate($route, $this->collect(), $state['patches']);
        if (!$attack && $reqScore >= $threshold) {
            usort($reqHits, fn($a, $b) => $b[2] <=> $a[2]);
            $attack = true;
            $info = ['location' => 'request', 'param' => '', 'category' => $reqHits[0][0], 'score' => $reqScore,
                'signatures' => array_column($reqHits, 1), 'experts' => array_values(array_unique(array_column($reqHits, 4))),
                'sample' => $reqHits[0][3], 'payload' => ''];
        }

        if (!$attack) {
            // شبه مشبوه: يُسجّل ليتعلّم منه محرك التطور
            if ($info !== null && $info['score'] >= 2 && in_array($info['location'], ['query', 'body', 'cookie'], true)) {
                $this->log(['ip' => $ip, 'route' => $route, 'action' => 'suspicious', 'category' => $info['category'],
                    'param' => $info['param'], 'score' => $info['score'], 'experts' => $info['experts'] ?? [],
                    'sample' => mb_substr($info['payload'], 0, 500)]);
            }
            return;
        }

        $payload = $info['payload'];
        unset($info['payload']);
        $incident = bin2hex(random_bytes(6));
        $event = ['incident' => $incident, 'ip' => $ip, 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            'route' => $route, 'user_id' => $_SESSION['user_id'] ?? null] + $info
            + ['category_ar' => self::CATEGORY_AR[$info['category']] ?? $info['category'],
               'action' => $mode === 'block' ? 'blocked' : 'monitored'];
        if ($info['category'] !== 'virtual_patch') {
            $this->addToCorpus($info['category'], $payload);
        }

        if ($mode === 'block') {
            $banAfter = defined('HARIS_BAN_AFTER') ? (int) HARIS_BAN_AFTER : 3;
            $extra = $this->withState(function ($s) use ($ip, $route, $info, $banAfter, $banSeconds) {
                $out = [];
                if ($info['category'] !== 'virtual_patch' && in_array($info['location'], ['query', 'body', 'cookie'], true)
                    && substr($info['param'], -4) !== '#key') {
                    $exists = false;
                    foreach ($s['patches'] as $p) {
                        if ($p['route'] === $route && $p['param'] === $info['param'] && $p['category'] === $info['category']) {
                            $exists = true;
                            break;
                        }
                    }
                    if (!$exists) {
                        $id = bin2hex(random_bytes(4));
                        $s['patches'][] = ['id' => $id, 'route' => $route, 'param' => $info['param'],
                            'category' => $info['category'], 'sealed_chars' => self::core()['seal_chars'][$info['category']] ?? '',
                            'created' => date('Y-m-d H:i:s'), 'trigger_sample' => mb_substr($info['sample'], 0, 120)];
                        $out['new_patch'] = $id;
                    }
                }
                if ($info['location'] === 'request' && in_array($info['category'], ['threat_intel', 'scanner', 'brute_force'], true)) {
                    // عنوان خطِر أو أداة مسح أو تخمين: حظر فوري
                    $s['bans'][$ip] = $banSeconds <= 0 ? 0 : time() + $banSeconds;
                    $out['ip_banned'] = true;
                    return [$s, $out, true];
                }
                // الصد بسبب سد افتراضي فقط لا يُحتسب إنذاراً حتى لا يُحظر مستخدم شرعي كتب حرفاً مُسدّاً
                if ($info['category'] === 'virtual_patch') {
                    return [$s, $out, !empty($out)];
                }
                $n = ($s['strikes'][$ip] ?? 0) + 1;
                $s['strikes'][$ip] = $n;
                if ($n >= $banAfter) {
                    $s['bans'][$ip] = $banSeconds <= 0 ? 0 : time() + $banSeconds;
                    $s['strikes'][$ip] = 0;
                    $out['ip_banned'] = true;
                }
                return [$s, $out, true];
            });
            $event += (array) $extra;
        }
        $this->log($event);
        if ($mode === 'block') {
            $this->deny(403, 'تم صدّ الطلب بواسطة حارس لاحتوائه على نمط هجوم.', $incident);
        }
    }

    private function securityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header_remove('X-Powered-By');
        if (session_status() === PHP_SESSION_NONE) {
            @ini_set('session.cookie_httponly', '1');
            @ini_set('session.cookie_samesite', 'Lax');
            @ini_set('session.use_strict_mode', '1');
            if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
                @ini_set('session.cookie_secure', '1');
            }
        }
    }

    private function deny(int $code, string $msg, ?string $incident = null): void
    {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
        }
        $ref = $incident ? '<p style="color:#888;font-size:13px">رقم الحادثة: ' . htmlspecialchars($incident) . '</p>' : '';
        echo '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>حارس</title></head>'
            . '<body style="font-family:Tahoma,sans-serif;text-align:center;padding:60px;background:#f7f7f7">'
            . '<div style="display:inline-block;background:#fff;padding:30px 40px;border-radius:12px;box-shadow:0 2px 12px #0001">'
            . '<h1 style="color:#b71c1c">🛡️ تم إيقاف الطلب</h1><p>' . htmlspecialchars($msg) . '</p>' . $ref
            . '</div></body></html>';
        exit;
    }
}

if (PHP_SAPI !== 'cli') {
    (new HarisShield())->run();
}
