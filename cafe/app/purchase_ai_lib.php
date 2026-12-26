<?php
// 🔮 قراءة فاتورة المشتريات بالذكاء الاصطناعي + حفظ صورتها في مجلد العميل الخاص (غير متاح من المتصفح)

if (!function_exists('pa_read_invoice')) {
    function pa_allowed_mimes(): array {
        return ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heif'];
    }

    function pa_dir(): string {
        $base = defined('CAFE_PRIVATE_DIR') ? CAFE_PRIVATE_DIR : (__DIR__ . '/../private_local');
        $d = rtrim($base, '/') . '/purchases';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        return $d;
    }

    /** التحقق من ملف مرفوع. يعيد [mime, null] أو [null, رسالة خطأ] */
    function pa_check_upload(array $f): array {
        if (($f['error'] ?? 1) !== 0 || empty($f['tmp_name'])) return [null, 'الرجاء اختيار صورة فاتورة واضحة.'];
        if (($f['size'] ?? 0) > 8 * 1024 * 1024) return [null, 'حجم الصورة كبير جداً، الحد الأقصى 8 ميجابايت.'];
        $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, $f['tmp_name']); finfo_close($fi);
        if (!isset(pa_allowed_mimes()[$mime])) return [null, 'صيغة الملف غير مدعومة، ارفع صورة JPG أو PNG أو WEBP.'];
        return [$mime, null];
    }

    /** حفظ صورة مؤقتة لفاتورة لم تُرحَّل بعد. يعيد الرمز (token) */
    function pa_store_temp(string $tmpPath, string $mime): ?string {
        $tok = bin2hex(random_bytes(16));
        $dst = pa_dir() . '/tmp_' . $tok . '.' . pa_allowed_mimes()[$mime];
        if (!@copy($tmpPath, $dst)) return null;
        // تنظيف الصور المؤقتة الأقدم من يومين
        foreach ((array)glob(pa_dir() . '/tmp_*') as $old) { if (is_file($old) && filemtime($old) < time() - 172800) @unlink($old); }
        return $tok;
    }

    function pa_temp_path(string $tok): ?string {
        if (!preg_match('/^[a-f0-9]{32}$/', $tok)) return null;
        foreach (pa_allowed_mimes() as $ext) { $p = pa_dir() . '/tmp_' . $tok . '.' . $ext; if (is_file($p)) return $p; }
        return null;
    }

    /** نقل/نسخ صورة لتصبح صورة الفاتورة رقم $id. يعيد المسار النسبي المحفوظ بقاعدة البيانات */
    function pa_attach(string $srcPath, int $id, bool $move): ?string {
        $ext = strtolower(pathinfo($srcPath, PATHINFO_EXTENSION)) ?: 'jpg';
        if (!in_array($ext, pa_allowed_mimes(), true)) {
            $fi = finfo_open(FILEINFO_MIME_TYPE); $ext = pa_allowed_mimes()[finfo_file($fi, $srcPath)] ?? 'jpg'; finfo_close($fi);
        }
        foreach ((array)glob(pa_dir() . '/inv_' . $id . '.*') as $old) @unlink($old);
        $rel = 'purchases/inv_' . $id . '.' . $ext;
        $dst = pa_dir() . '/inv_' . $id . '.' . $ext;
        $ok = $move ? @rename($srcPath, $dst) : @copy($srcPath, $dst);
        return $ok ? $rel : null;
    }

    function pa_invoice_path(?string $rel): ?string {
        if (!$rel || !preg_match('#^purchases/inv_\d+\.(jpg|png|webp|heic|heif)$#', $rel)) return null;
        $p = dirname(pa_dir()) . '/' . $rel;
        return is_file($p) ? $p : null;
    }

    /** قراءة الفاتورة عبر Gemini. يعيد ['ok'=>true,'data'=>[...]] أو ['ok'=>false,'msg'=>...] */
    function pa_read_invoice(string $path, string $mime = ''): array {
        $key = defined('GEMINI_API_KEY') ? GEMINI_API_KEY : (getenv('GEMINI_API_KEY') ?: '');
        if ($key === '') return ['ok' => false, 'msg' => 'مفتاح خدمة الذكاء الاصطناعي غير مُهيأ على السيرفر. يرجى مراجعة مسؤول النظام.'];
        if ($mime === '') { $fi = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($fi, $path); finfo_close($fi); }
        $prompt = "قم بتحليل فاتورة المشتريات العربية المرفقة واستخرج البيانات بدقة بصيغة JSON فقط بدون أي نصوص أو علامات ماركداون خارج الجيسون وبدون إضافة وسم الخصائص المرجعية. الهيكل المطلوب كالتالي:
            {
              \"supplier\": \"اسم المورد المكتوب الفعلي\",
              \"date\": \"تاريخ الفاتورة بصيغة YYYY-MM-DD (إذا لم تجده ضع تاريخ اليوم)\",
              \"total\": \"الإجمالي النهائي كرقّم مجرد\",
              \"items\": [
                 { \"name\": \"اسم المنتج المستخرج الفعلي\", \"qty\": \"الكمية كرقّم\", \"price\": \"السعر الإجمالي للمنتج\" }
              ]
            }
            مهم: اكتب اسم المنتج كاملاً كما هو مطبوع في الفاتورة، بما فيه الوزن أو الحجم أو عدد العبوات (مثل 500 جرام، 1 كيلو، 2*425 جرام، 17 لتر، 300 مل) ولا تحذفه.";
        $payload = ['contents' => [['parts' => [['text' => $prompt], ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode((string)file_get_contents($path))]]]]]];
        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . $key);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_TIMEOUT => 60]);
        $response = curl_exec($ch); $err = curl_error($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($response === false) { error_log('Gemini cURL Error: ' . $err); return ['ok' => false, 'msg' => 'تعذر الاتصال بخدمة الذكاء الاصطناعي، يرجى المحاولة لاحقاً.']; }
        if ($code !== 200) { error_log('Gemini API HTTP Error: ' . $code . ' - ' . substr((string)$response, 0, 500)); return ['ok' => false, 'msg' => 'فشل فحص الفاتورة عبر خدمة الذكاء الاصطناعي، يرجى المحاولة مجدداً.']; }
        $raw = (string)(json_decode($response, true)['candidates'][0]['content']['parts'][0]['text'] ?? '');
        $clean = trim($raw);
        if (preg_match('/^```(?:json)?(.*)```$/su', $clean, $m)) $clean = trim($m[1]);
        $parsed = json_decode($clean, true) ?: json_decode(trim($raw), true);
        if (!$parsed || empty($parsed['items']) || !is_array($parsed['items'])) {
            return ['ok' => false, 'msg' => 'نجح الاتصال بالذكاء الاصطناعي لكنه فشل في استخراج بنود فاتورة صالحة. حاول برفع صورة أوضح.'];
        }
        return ['ok' => true, 'data' => $parsed];
    }
}
