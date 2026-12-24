<?php
// 🧩 «تشكيلة يختارها الزبون»: صنف (مثل سمبوسة مشكّلة) يمكن للزبون تحديد قطعه من أصناف المنتج الأخرى
// مثال: مشكّلة 5 حبات = جبن×2 + بيض جبن×3 — تُخصم القطع من مخزون كل صنف بدل مخزون المشكّلة

/** عدد قطع الصنف في الوعاء المختار (أو الكمية العامة 0) */
function vmix_count(array $variant, int $vesselId): float
{
    $q = (array)($variant['qty'] ?? []);
    return floatval($q[(string)$vesselId] ?? ($q['0'] ?? 0));
}

/**
 * يتحقق من التشكيلة المرسلة ويعيد ['mix' => [اسم => عدد], 'label' => ' (جبن×2، بيض×3)'] أو [] إن لم تكن صالحة
 * التشكيلة صالحة فقط إذا كان الصنف معلّماً «تشكيلة يختارها الزبون» ومجموع القطع = عدد قطع الصنف في الوعاء
 */
function vmix_clean($variants, string $varName, int $vesselId, $mixIn): array
{
    if ($varName === '' || !is_array($variants) || !is_array($mixIn) || !$mixIn) return [];
    $mixVar = null; $comps = [];
    foreach ($variants as $v) {
        if (!is_array($v) || empty($v['variant_name'])) continue;
        if ($v['variant_name'] === $varName) $mixVar = $v;
        elseif (empty($v['mix'])) $comps[$v['variant_name']] = $v;
    }
    if (!$mixVar || empty($mixVar['mix'])) return [];
    $n = (int)round(vmix_count($mixVar, $vesselId));
    if ($n <= 0) return [];
    $mix = []; $sum = 0;
    foreach ($mixIn as $name => $cnt) {
        $name = (string)$name; $cnt = (int)$cnt;
        if ($cnt <= 0 || !isset($comps[$name])) continue;
        $mix[$name] = $cnt; $sum += $cnt;
    }
    if (!$mix || $sum !== $n) return [];
    $parts = [];
    foreach ($mix as $name => $cnt) $parts[] = $name . '×' . $cnt;
    return ['mix' => $mix, 'label' => ' (' . implode('، ', $parts) . ')'];
}

/** ما يُخصم من المخزون لوحدة واحدة من التشكيلة: [inventory_id => كمية] */
function vmix_need($variants, string $varName, int $vesselId, array $mix): array
{
    $mixVar = null; $comps = [];
    foreach ((array)$variants as $v) {
        if (!is_array($v) || empty($v['variant_name'])) continue;
        if ($v['variant_name'] === $varName) $mixVar = $v; else $comps[$v['variant_name']] = $v;
    }
    if (!$mixVar) return [];
    $n = vmix_count($mixVar, $vesselId);
    $out = [];
    foreach ($mix as $name => $cnt) {
        if (!isset($comps[$name]) || intval($comps[$name]['inventory_id'] ?? 0) <= 0) continue;
        $cn = vmix_count($comps[$name], $vesselId);
        $perPiece = ($cn > 0 && $n > 0) ? $cn / $n : 1.0; // مثال: 5 حبات جبن في الطبق و5 مشكّلة ← حبة لكل قطعة
        $iid = intval($comps[$name]['inventory_id']);
        $out[$iid] = ($out[$iid] ?? 0) + $perPiece * (int)$cnt;
    }
    return $out;
}
