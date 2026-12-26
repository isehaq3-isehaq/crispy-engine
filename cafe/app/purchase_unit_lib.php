<?php
// 📏 استخراج حجم العبوة من اسم الصنف في فاتورة المورد لاقتراح وحدة الصرف ومعامل التحويل تلقائياً
// أمثلة: «500 جرام» → جرام × 500 ، «1 كيلو» → جرام × 1000 ، «2*425 جرام» → جرام × 850 ، «17 لتر» → ملي × 17000 ، «454غ» → جرام × 454

if (!function_exists('pu_size_from_name')) {
    function pu_norm_digits(string $s): string {
        $s = strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٫' => '.', '×' => '*']);
        return $s;
    }

    /** يعيد ['unit' => 'جرام'|'ملي', 'factor' => float, 'label' => string] أو null إذا لم يُذكر حجم */
    function pu_size_from_name(string $name): ?array {
        $s = pu_norm_digits($name);
        // الأطول أولاً حتى لا تُقرأ «كجم» على أنها «جم»
        $units = [
            'كيلوجرام' => ['جرام', 1000], 'كيلو غرام' => ['جرام', 1000], 'كيلوغرام' => ['جرام', 1000], 'كيلو' => ['جرام', 1000], 'كجم' => ['جرام', 1000], 'كغ' => ['جرام', 1000], 'kg' => ['جرام', 1000],
            'غرام' => ['جرام', 1], 'جرام' => ['جرام', 1], 'جم' => ['جرام', 1], 'غم' => ['جرام', 1], 'غ' => ['جرام', 1], 'gm' => ['جرام', 1], 'g' => ['جرام', 1],
            'لتر' => ['ملي', 1000], 'ليتر' => ['ملي', 1000], 'ltr' => ['ملي', 1000], 'l' => ['ملي', 1000],
            'ملل' => ['ملي', 1], 'ملي' => ['ملي', 1], 'مل' => ['ملي', 1], 'ml' => ['ملي', 1],
        ];
        $alt = implode('|', array_map(fn($u) => preg_quote($u, '/'), array_keys($units)));
        $num = '(\d+(?:[.,]\d+)?)';
        // الحرف بعد الوحدة يجب ألا يكون حرفاً عربياً/لاتينياً (حتى لا تُقرأ «غ» من «غسيل»)
        $end = '(?![\p{L}])';
        $best = null;
        // 1) عبوة مجمّعة: 2*425 جرام أو 425*2 جرام أو 2* 500جرام
        if (preg_match_all('/' . $num . '\s*\*\s*' . $num . '\s*(' . $alt . ')' . $end . '/iu', $s, $m, PREG_SET_ORDER)) {
            $x = end($m);
            $u = $units[mb_strtolower($x[3])] ?? null;
            if ($u) {
                $a = (float)str_replace(',', '.', $x[1]); $b = (float)str_replace(',', '.', $x[2]);
                $best = ['unit' => $u[0], 'factor' => $a * $b * $u[1], 'label' => $x[1] . '×' . $x[2] . ' ' . $x[3]];
            }
        }
        // 2) حجم مفرد: 500 جرام ، 2.5 كيلو ، 454غ ، 17 لتر
        if (!$best && preg_match_all('/' . $num . '\s*(' . $alt . ')' . $end . '/iu', $s, $m, PREG_SET_ORDER)) {
            $x = end($m);
            $u = $units[mb_strtolower($x[2])] ?? null;
            if ($u) $best = ['unit' => $u[0], 'factor' => (float)str_replace(',', '.', $x[1]) * $u[1], 'label' => $x[1] . ' ' . $x[2]];
        }
        if (!$best || $best['factor'] <= 0) return null;
        $best['factor'] = round($best['factor'], 3);
        return $best;
    }

    /**
     * اقتراح وحدة الشراء/الصرف والمعامل لبند فاتورة.
     * الأولوية: ما حفظه المدير سابقاً لهذا الصنف (إلا إذا كان مجرد القيم الافتراضية) ← الحجم المكتوب في الاسم.
     * إذا كان الصنف موجوداً بالمخزن بوحدة كيلو/لتر يُحوَّل المعامل لنفس وحدته.
     */
    function pu_suggest(?PDO $pdo, string $name, int $branch_id, ?array $mem): array {
        $out = ['purchase_unit' => 'قطعة', 'unit' => 'جرام', 'factor' => 1.0, 'type' => 'consumable', 'source' => '', 'label' => ''];
        $memIsDefault = true;
        if ($mem) {
            $out['purchase_unit'] = $mem['mapped_purchase_unit'] ?? 'قطعة';
            $out['unit'] = $mem['mapped_unit'] ?? 'جرام';
            $out['factor'] = (float)($mem['conversion_factor'] ?? 1);
            $out['type'] = $mem['mapped_type'] ?? 'consumable';
            $memIsDefault = (abs($out['factor'] - 1) < 0.0005 && $out['unit'] === 'جرام');
            if (!$memIsDefault) { $out['source'] = 'memory'; return $out; }
        }
        $sz = pu_size_from_name($name);
        if (!$sz) return $out;
        $unit = $sz['unit']; $factor = $sz['factor'];
        if ($pdo) {
            try {
                $st = $pdo->prepare("SELECT unit FROM inventory WHERE branch_id = ? AND item_name = ? AND inventory_type = 'main_hub' LIMIT 1");
                $st->execute([$branch_id, $name]);
                $invUnit = (string)$st->fetchColumn();
                if ($unit === 'جرام' && $invUnit === 'كيلو') { $unit = 'كيلو'; $factor /= 1000; }
                elseif ($unit === 'ملي' && $invUnit === 'لتر') { $unit = 'لتر'; $factor /= 1000; }
            } catch (\Throwable $e) {}
        }
        if (!in_array($out['purchase_unit'], ['قطعة', 'علبة', 'كيس'], true)) $out['purchase_unit'] = 'قطعة';
        $out['unit'] = $unit; $out['factor'] = round($factor, 3); $out['source'] = 'name'; $out['label'] = $sz['label'];
        return $out;
    }
}
