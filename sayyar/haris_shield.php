<?php
/**
 * haris_shield.php — درع «حارس» لحماية تطبيقات PHP أثناء التشغيل.
 *
 * يُضمَّن في أول سطر من كل صفحة (أو عبر auto_prepend_file في php.ini / .user.ini):
 *     require_once __DIR__ . '/haris_shield.php';
 *
 * ما يفعله مع كل طلب:
 *   1) يرفض العناوين المحظورة.
 *   2) يحدّ عدد الطلبات لكل عنوان في الدقيقة.
 *   3) يفحص الرابط و GET و POST و Cookies وأسماء الملفات المرفوعة وبعض الترويسات
 *      بحثاً عن حقن SQL و XSS واجتياز المسارات وحقن الأوامر و SSRF وغيرها.
 *   4) عند رصد هجوم: يصدّ الطلب (403)، يسجّل الحادثة، يحسب إنذاراً للعنوان ويحظره بعد التكرار،
 *      وينشئ «سداً افتراضياً» دائماً على الحقل المستهدف في تلك الصفحة: أي قيمة لاحقة
 *      تحمل حروف تلك الفئة في نفس الحقل تُرفض حتى لو كانت مموّهة.
 *   5) يضيف ترويسات أمان للاستجابة.
 *
 * الإعدادات (اختيارية، تُعرّف قبل التضمين):
 *   HARIS_MODE            'block' (افتراضي) أو 'monitor' للرصد فقط
 *   HARIS_DATA_DIR        مجلد الحالة والسجلات (يُفضّل خارج مجلد الويب)
 *   HARIS_THRESHOLD       عتبة الحجب (5)
 *   HARIS_BAN_AFTER       عدد المحاولات قبل الحظر (3)
 *   HARIS_BAN_SECONDS     مدة الحظر بالثواني (3600، و 0 = دائم)
 *   HARIS_RATE_LIMIT      أقصى طلبات/دقيقة لكل عنوان (120)
 *   HARIS_IP_HEADER       ترويسة عنوان العميل خلف بروكسي موثوق مثل 'HTTP_CF_CONNECTING_IP'
 *   HARIS_SKIP_FIELDS     مصفوفة حقول لا تُفحص (مثل محتوى محرر نصوص غني)
 */

if (defined('HARIS_SHIELD_LOADED') || PHP_SAPI === 'cli') {
    return;
}
define('HARIS_SHIELD_LOADED', true);

final class HarisShield
{
    /** [الفئة، الوصف، النمط، الوزن] — مطابقة لتوقيعات نسخة بايثون */
    private const SIGNATURES = [
        ['sqli', 'UNION SELECT', '/\bunion\b[\s\/*()]+(all[\s\/*()]+)?select\b/iu', 6],
        ['sqli', 'شرط دائم الصحة', '/[\'"`)]\s*(or|and|\|\||&&)\s*[\'"`(]?\s*\w+\s*[\'"`)]?\s*(=|like|<|>)\s*[\'"`(]?\s*\w+/iu', 6],
        ['sqli', 'تعليق بعد اقتباس', '/[\'"`]\s*\)?\s*(--|#|\/\*)/u', 4],
        ['sqli', 'استعلام مكدّس', '/;\s*(drop|delete|insert|update|alter|create|truncate|exec)\b/iu', 6],
        ['sqli', 'حقن زمني', '/\b(sleep|benchmark|pg_sleep|waitfor\s+delay)\s*\(?/iu', 5],
        ['sqli', 'استطلاع قاعدة البيانات', '/\b(information_schema|sysobjects|pg_catalog|mysql\.user|sqlite_master)\b/iu', 5],
        ['sqli', 'قراءة/كتابة ملفات SQL', '/\b(load_file|into\s+(out|dump)file)\b/iu', 6],
        ['xss', 'وسم script', '/<\s*\/?\s*script\b/iu', 6],
        ['xss', 'javascript:', '/\b(javascript|vbscript)\s*:/iu', 5],
        ['xss', 'معالج حدث', '/<[^>]*\bon[a-z]{3,}\s*=/iu', 6],
        ['xss', 'وسوم خطرة', '/<\s*(iframe|object|embed|svg|math|base|meta|link|form)\b/iu', 4],
        ['xss', 'data:text/html', '/data\s*:\s*text\/html/iu', 5],
        ['xss', 'تعبيرات JS', '/\b(document\.cookie|document\.domain|window\.location|eval\s*\(|alert\s*\(|prompt\s*\(|String\.fromCharCode)/iu', 4],
        ['traversal', '../', '/(\.\.[\/\\\\])|([\/\\\\]\.\.$)|(^\.\.$)/u', 6],
        ['traversal', 'ملفات حساسة', '/(\/etc\/(passwd|shadow|hosts)|\/proc\/self|c:\\\\windows|boot\.ini|\.ssh\/|\.env\b|wp-config\.php|\.git\/)/iu', 6],
        ['traversal', 'بايت فارغ', '/\x00/', 6],
        ['traversal', 'غلاف PHP', '/\b(php|file|phar|zip|expect|glob|data):\/\//iu', 6],
        ['cmdi', 'فاصل أوامر', '/(;|\||&&)\s*(cat|ls|id|whoami|uname|wget|curl|bash|sh|nc|ncat|python\d?|perl|php|ruby|powershell|cmd|rm|chmod|chown|ping|nslookup)\b/iu', 6],
        ['cmdi', 'استبدال أوامر $( )', '/\$\([^)]*\)/u', 5],
        ['cmdi', 'استبدال أوامر ``', '/`[^`]+`/u', 4],
        ['cmdi', 'إعادة توجيه shell', '/(\/dev\/tcp\/|>\s*\/dev\/null|2>&1)/u', 5],
        ['ssrf', 'خادم بيانات وصفية', '/(169\.254\.169\.254|metadata\.google\.internal|100\.100\.100\.200)/iu', 6],
        ['ssrf', 'عنوان داخلي', '/\b(https?|gopher|dict|ftp):\/\/(localhost|127\.\d+\.\d+\.\d+|0\.0\.0\.0|\[::1?\]|10\.\d+\.\d+\.\d+|192\.168\.\d+\.\d+)/iu', 5],
        ['ssti', 'حقن قوالب / JNDI', '/(\{\{.*(__class__|__globals__|config|self|request).*\}\}|\$\{\s*jndi\s*:)/isu', 6],
        ['php_obj', 'حقن كائن PHP مُسلسَل', '/^[OC]:\d+:"[A-Za-z_\\\\]+":\d+:\{/u', 6],
    ];

    private const SEAL_CHARS = [
        'sqli' => "'\";`\\",
        'xss' => "<>\"'`",
        'traversal' => "/\\\0",
        'cmdi' => ";|&`\$<>\n",
        'ssrf' => ':/@',
        'ssti' => '{}$%',
        'php_obj' => '{}:"',
    ];

    private const CATEGORY_AR = [
        'sqli' => 'حقن SQL', 'xss' => 'حقن سكربتات XSS', 'traversal' => 'اجتياز المسارات',
        'cmdi' => 'حقن أوامر النظام', 'ssrf' => 'SSRF', 'ssti' => 'حقن القوالب',
        'php_obj' => 'حقن كائنات PHP', 'virtual_patch' => 'سدّ افتراضي',
    ];

    private string $dir;
    private string $mode;
    private int $threshold;

    public function __construct()
    {
        $this->mode = defined('HARIS_MODE') ? HARIS_MODE : 'block';
        $this->threshold = defined('HARIS_THRESHOLD') ? (int) HARIS_THRESHOLD : 5;
        $this->dir = $this->resolveDataDir();
    }

    private function resolveDataDir(): string
    {
        $candidates = [];
        if (defined('HARIS_DATA_DIR')) {
            $candidates[] = HARIS_DATA_DIR;
        }
        $candidates[] = dirname(__DIR__) . '/haris_data';  // خارج مجلد التطبيق
        $candidates[] = __DIR__ . '/haris_data';
        $candidates[] = sys_get_temp_dir() . '/haris_data';
        foreach ($candidates as $d) {
            if ((is_dir($d) || @mkdir($d, 0700, true)) && is_writable($d)) {
                if (!file_exists($d . '/.htaccess')) {
                    @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
                    @file_put_contents($d . '/index.html', '');
                }
                return $d;
            }
        }
        return sys_get_temp_dir();
    }

    // ------------------------------------------------------------------
    // الحالة الدائمة (مع قفل ملفات لمنع التضارب بين الطلبات المتزامنة)
    // ------------------------------------------------------------------
    private function withState(callable $fn)
    {
        $file = $this->dir . '/haris_state.json';
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            return $fn(['bans' => [], 'strikes' => [], 'patches' => []])[1] ?? null;
        }
        flock($fh, LOCK_EX);
        $raw = stream_get_contents($fh);
        $state = json_decode($raw ?: '', true) ?: [];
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
        $file = $this->dir . '/haris_state.json';
        $s = is_file($file) ? (json_decode((string) @file_get_contents($file), true) ?: []) : [];
        return $s + ['bans' => [], 'strikes' => [], 'patches' => []];
    }

    private function log(array $event): void
    {
        $event = ['time' => date('Y-m-d H:i:s')] + $event;
        @file_put_contents($this->dir . '/haris_events.jsonl',
            json_encode($event, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }

    // ------------------------------------------------------------------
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

    private function rateLimited(string $ip): bool
    {
        $limit = defined('HARIS_RATE_LIMIT') ? (int) HARIS_RATE_LIMIT : 120;
        $rlDir = $this->dir . '/rl';
        if (!is_dir($rlDir)) {
            @mkdir($rlDir, 0700, true);
        }
        $file = $rlDir . '/' . md5($ip);
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            return false;
        }
        flock($fh, LOCK_EX);
        $now = time();
        $hits = array_filter(json_decode(stream_get_contents($fh) ?: '[]', true) ?: [], fn($t) => $now - $t < 60);
        $hits[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode(array_values($hits)));
        flock($fh, LOCK_UN);
        fclose($fh);
        return count($hits) > $limit;
    }

    public static function normalize(string $v): string
    {
        for ($i = 0; $i < 3; $i++) {
            $prev = $v;
            $v = html_entity_decode(urldecode($v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($v === $prev) {
                break;
            }
        }
        if (class_exists('Normalizer')) {
            $n = Normalizer::normalize($v, Normalizer::FORM_KC);
            if ($n !== false) {
                $v = $n;
            }
        }
        return preg_replace('#/\*.*?\*/#s', ' ', $v) ?? $v;
    }

    /** @return array<int, array{0:string,1:string,2:int,3:string}> */
    public static function inspect(string $value): array
    {
        if ($value === '') {
            return [];
        }
        $text = self::normalize($value);
        $hits = [];
        foreach (self::SIGNATURES as [$cat, $desc, $rx, $w]) {
            if (@preg_match($rx, $text, $m)) {
                $hits[] = [$cat, $desc, $w, mb_substr($m[0], 0, 80)];
            }
        }
        return $hits;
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
                            'sample' => mb_substr($value, 0, 120)]];
                    }
                }
            }
            $hits = self::inspect($value);
            if (!$hits) {
                continue;
            }
            $score = array_sum(array_column($hits, 2));
            if ($worst === null || $score > $worst['score']) {
                usort($hits, fn($a, $b) => $b[2] <=> $a[2]);
                $worst = ['location' => $loc, 'param' => $name, 'category' => $hits[0][0], 'score' => $score,
                    'signatures' => array_column($hits, 1), 'sample' => $hits[0][3]];
            }
        }
        return [$worst !== null && $worst['score'] >= $this->threshold, $worst];
    }

    // ------------------------------------------------------------------
    public function run(): void
    {
        $this->securityHeaders();
        $ip = $this->clientIp();
        $route = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
        $state = $this->readState();

        // 1) الحظر
        if (isset($state['bans'][$ip])) {
            $until = $state['bans'][$ip];
            if ($until === 0 || $until > time()) {
                $this->deny(403, 'تم حظر عنوانك مؤقتاً بسبب محاولات اختراق متكررة.');
            }
            $this->withState(function ($s) use ($ip) { unset($s['bans'][$ip]); return [$s, null, true]; });
        }

        // 2) حد الطلبات
        if ($this->rateLimited($ip)) {
            $this->log(['ip' => $ip, 'route' => $route, 'category' => 'rate_limit', 'action' => 'blocked']);
            $this->deny(429, 'طلبات كثيرة جداً، يرجى المحاولة بعد دقيقة.');
        }

        // 3) الفحص
        [$attack, $info] = $this->evaluate($route, $this->collect(), $state['patches']);
        if (!$attack) {
            return;
        }

        $incident = bin2hex(random_bytes(6));
        $event = ['incident' => $incident, 'ip' => $ip, 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            'route' => $route, 'user_id' => $_SESSION['user_id'] ?? null] + $info
            + ['category_ar' => self::CATEGORY_AR[$info['category']] ?? $info['category'],
               'action' => $this->mode === 'block' ? 'blocked' : 'monitored'];

        if ($this->mode === 'block') {
            $banAfter = defined('HARIS_BAN_AFTER') ? (int) HARIS_BAN_AFTER : 3;
            $banSeconds = defined('HARIS_BAN_SECONDS') ? (int) HARIS_BAN_SECONDS : 3600;
            $extra = $this->withState(function ($s) use ($ip, $route, $info, $banAfter, $banSeconds) {
                $out = [];
                // 4) إنشاء سد افتراضي على الحقل المستهدف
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
                            'category' => $info['category'], 'sealed_chars' => self::SEAL_CHARS[$info['category']] ?? '',
                            'created' => date('Y-m-d H:i:s'), 'trigger_sample' => mb_substr($info['sample'], 0, 120)];
                        $out['new_patch'] = $id;
                    }
                }
                // إنذار / حظر (الصد بسبب سد افتراضي فقط لا يُحتسب إنذاراً حتى لا يُحظر مستخدم شرعي كتب حرفاً مُسدّاً)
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
        if ($this->mode === 'block') {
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
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
            @ini_set('session.cookie_httponly', '1');
            @ini_set('session.cookie_samesite', 'Lax');
            @ini_set('session.use_strict_mode', '1');
            if ($https) {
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

(new HarisShield())->run();
