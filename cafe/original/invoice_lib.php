<?php
// رابط الفاتورة الإلكترونية (QR في كل فاتورة): رمز HMAC لكل فاتورة حتى لا تُفتح فواتير الآخرين بتغيير الرقم
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'invoice_lib.php') { http_response_code(404); exit; }

function invoice_key(): string
{
    $k = function_exists('cafe_secret') ? cafe_secret('invoice_link_key') : '';
    if ($k === '' && function_exists('cafe_save_secret')) {
        $k = bin2hex(random_bytes(32));
        cafe_save_secret('invoice_link_key', $k);
        $k = cafe_secret('invoice_link_key') ?: $k;
    }
    return $k !== '' ? $k : hash('sha256', __FILE__ . (defined('CAFE_DB') ? json_encode(CAFE_DB) : ''));
}

function invoice_token(int $id): string
{
    return substr(hash_hmac('sha256', (defined('CAFE_TENANT') ? CAFE_TENANT : '') . '|invoice|' . $id, invoice_key()), 0, 20);
}

/** رابط نسبي من مجلد العميل: invoice.php?i=..&k=.. */
function invoice_rel_url(int $id): string
{
    return 'invoice.php?i=' . $id . '&k=' . invoice_token($id);
}
