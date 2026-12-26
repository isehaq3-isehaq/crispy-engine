<?php
// inv_production_lib.php — 🍳 الإنتاج والتحضير ووصفات المنتجات (فوق بطاقات الأصناف)
// • تركيبة إنتاج: صنف ناتج في مخزن + مكونات من مخازنها. أنواعها: دفعة (سمبوسة/عجين/حشوة)، شاي (لكل لتر، يذهب لطاقة النادل)، خلطة سرية.
// • كل إنتاج لصنف له «مدة صلاحية» يُسجَّل دفعة؛ عند انتهاء الوقت يُستبعد المتبقي هالكاً تلقائياً، ولا تُضاف الدفعة الجديدة على المنتهية.
// • وصفة المنتج (منتج × وعاء): أصناف وكميات تُخصم من مخازن محددة عند البيع. البيع لا يتقيّد بالرصيد أبداً (يمكن أن يصبح سالباً).

require_once __DIR__ . '/inv_master_lib.php';

if (!function_exists('invp_ensure')) {
    if (!defined('INVP_SCHEMA')) define('INVP_SCHEMA', 3);

    function invp_kinds(): array {
        return [
            'tea'   => ['label' => 'شاي (يُحضّر باللتر)', 'short' => 'شاي',   'emoji' => '🫖', 'store' => 'waiter_station'],
            'batch' => ['label' => 'دفعة تحضير',          'short' => 'دفعة',  'emoji' => '🥟', 'store' => 'pre_made_chilled'],
            'blend' => ['label' => 'خلطة سرية',            'short' => 'خلطة',  'emoji' => '🔒', 'store' => 'kitchen_fluid'],
        ];
    }

    function invp_ensure(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $v = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'invp_schema'")->fetchColumn();
            if ((int)$v === INVP_SCHEMA) return;
        } catch (\Throwable $e) {}
        invm_ensure($pdo);
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_formulas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            kind VARCHAR(20) NOT NULL DEFAULT 'batch',
            output_item_id INT NOT NULL,
            output_store VARCHAR(50) NOT NULL DEFAULT 'pre_made_chilled',
            yield_qty DECIMAL(14,3) NOT NULL DEFAULT 1,
            uses_blend TINYINT(1) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            note VARCHAR(255) NOT NULL DEFAULT '',
            created_by INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL,
            KEY idx_kind (kind, is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_formula_lines (
            id INT AUTO_INCREMENT PRIMARY KEY,
            formula_id INT NOT NULL,
            item_id INT NOT NULL,
            qty DECIMAL(14,4) NOT NULL DEFAULT 0,
            from_store VARCHAR(50) NOT NULL DEFAULT 'kitchen_fluid',
            sort INT NOT NULL DEFAULT 0,
            KEY idx_formula (formula_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_productions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            formula_id INT NOT NULL DEFAULT 0,
            kind VARCHAR(20) NOT NULL DEFAULT 'batch',
            output_item_id INT NOT NULL,
            output_store VARCHAR(50) NOT NULL,
            output_qty DECIMAL(14,3) NOT NULL,
            unit VARCHAR(30) NOT NULL DEFAULT '',
            unit_cost DECIMAL(14,6) NOT NULL DEFAULT 0,
            total_cost DECIMAL(14,3) NOT NULL DEFAULT 0,
            blend_item_id INT NOT NULL DEFAULT 0,
            batch_id INT NOT NULL DEFAULT 0,
            voucher_no VARCHAR(40) NOT NULL DEFAULT '',
            note VARCHAR(255) NOT NULL DEFAULT '',
            created_by INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_branch (branch_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_production_lines (
            id INT AUTO_INCREMENT PRIMARY KEY,
            production_id INT NOT NULL,
            item_id INT NOT NULL,
            inv_id INT NOT NULL,
            store VARCHAR(50) NOT NULL,
            suggested_qty DECIMAL(14,4) NOT NULL DEFAULT 0,
            qty DECIMAL(14,4) NOT NULL DEFAULT 0,
            unit VARCHAR(30) NOT NULL DEFAULT '',
            unit_cost DECIMAL(14,6) NOT NULL DEFAULT 0,
            KEY idx_prod (production_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_batches (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            item_id INT NOT NULL,
            inv_id INT NOT NULL,
            store VARCHAR(50) NOT NULL,
            qty_initial DECIMAL(14,3) NOT NULL,
            qty_left DECIMAL(14,3) NOT NULL,
            unit VARCHAR(30) NOT NULL DEFAULT '',
            production_id INT NOT NULL DEFAULT 0,
            produced_at DATETIME NOT NULL,
            expires_at DATETIME NULL DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            closed_at DATETIME NULL DEFAULT NULL,
            waste_qty DECIMAL(14,3) NOT NULL DEFAULT 0,
            KEY idx_open (status, expires_at),
            KEY idx_inv (inv_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_product_recipes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            vessel_id INT NOT NULL DEFAULT 0,
            item_id INT NOT NULL,
            qty DECIMAL(14,4) NOT NULL DEFAULT 0,
            store VARCHAR(50) NOT NULL DEFAULT 'kitchen_fluid',
            sort INT NOT NULL DEFAULT 0,
            KEY idx_prod (product_id, vessel_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $cols = array_column($pdo->query("SHOW COLUMNS FROM inv_items")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        $add = [];
        if (!in_array('is_blend', $cols, true))    $add[] = "ADD COLUMN is_blend TINYINT(1) NOT NULL DEFAULT 0";
        if (!in_array('g_per_liter', $cols, true)) $add[] = "ADD COLUMN g_per_liter DECIMAL(10,3) NOT NULL DEFAULT 0";
        if (!in_array('shelf_hours', $cols, true)) $add[] = "ADD COLUMN shelf_hours DECIMAL(7,2) NOT NULL DEFAULT 0";
        if ($add) $pdo->exec("ALTER TABLE inv_items " . implode(', ', $add));
        invm_match_collation($pdo, ['inv_formulas', 'inv_formula_lines', 'inv_productions', 'inv_production_lines', 'inv_batches', 'inv_product_recipes']);
        invp_migrate_legacy_recipes($pdo);
        $pdo->prepare("REPLACE INTO system_settings (setting_key, setting_value) VALUES ('invp_schema', ?)")->execute([(string)INVP_SCHEMA]);
    }

    /** نقل وصفات المنتجات القديمة (مرتبطة بسطر مخزون) إلى الوصفات الجديدة (بطاقة + مخزن) مرة واحدة */
    function invp_migrate_legacy_recipes(PDO $pdo): void {
        try {
            if ((int)$pdo->query("SELECT COUNT(*) FROM inv_product_recipes")->fetchColumn() > 0) return;
            $rows = $pdo->query("SELECT r.menu_product_id, r.vessel_inventory_id, r.required_qty, i.master_id, i.inventory_type
                                 FROM product_recipes r JOIN inventory i ON i.id = r.inventory_item_id WHERE i.master_id IS NOT NULL ORDER BY r.id")->fetchAll(PDO::FETCH_ASSOC);
            $ins = $pdo->prepare("INSERT INTO inv_product_recipes (product_id, vessel_id, item_id, qty, store, sort) VALUES (?, ?, ?, ?, ?, ?)");
            $n = 0;
            foreach ($rows as $r) $ins->execute([(int)$r['menu_product_id'], (int)$r['vessel_inventory_id'], (int)$r['master_id'], (float)$r['required_qty'], $r['inventory_type'], $n++]);
        } catch (\Throwable $e) { error_log('invp legacy recipes: ' . $e->getMessage()); }
    }

    // ---------------- التركيبات ----------------

    function invp_formula(PDO $pdo, int $id): ?array {
        $s = $pdo->prepare("SELECT f.*, m.name_ar output_name, m.base_unit output_unit, m.shelf_hours, m.g_per_liter, m.is_blend FROM inv_formulas f JOIN inv_items m ON m.id = f.output_item_id WHERE f.id = ?");
        $s->execute([$id]);
        if (!($f = $s->fetch(PDO::FETCH_ASSOC))) return null;
        $l = $pdo->prepare("SELECT l.*, m.name_ar, m.base_unit, m.is_blend FROM inv_formula_lines l JOIN inv_items m ON m.id = l.item_id WHERE l.formula_id = ? ORDER BY l.sort, l.id");
        $l->execute([$id]);
        $f['lines'] = $l->fetchAll(PDO::FETCH_ASSOC);
        return $f;
    }

    function invp_formulas(PDO $pdo, bool $withSecret, bool $activeOnly = true): array {
        $sql = "SELECT f.*, m.name_ar output_name, m.base_unit output_unit, m.shelf_hours, (SELECT COUNT(*) FROM inv_formula_lines l WHERE l.formula_id = f.id) n_lines
                FROM inv_formulas f JOIN inv_items m ON m.id = f.output_item_id WHERE 1";
        if ($activeOnly) $sql .= " AND f.is_active = 1";
        if (!$withSecret) $sql .= " AND f.kind <> 'blend'";
        $sql .= " ORDER BY FIELD(f.kind, 'tea', 'batch', 'blend'), f.name";
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** كم وحدة من وحدة الصنف الناتج تساوي 1 لتر (للشاي). null إن لم تكن وحدة حجم */
    function invp_liter_factor(string $unit): ?float {
        return invm_unit_factor('لتر', $unit);
    }

    /** حفظ تركيبة (إنشاء/تعديل). $lines = [[item_id, qty, from_store], ...] */
    function invp_save_formula(PDO $pdo, int $id, array $d, array $lines, int $uid): int {
        $kinds = invp_kinds(); $stores = inv_store_types();
        $kind = isset($kinds[$d['kind'] ?? '']) ? $d['kind'] : 'batch';
        $out = (int)($d['output_item_id'] ?? 0);
        $m = $out ? invm_get($pdo, $out) : null;
        if (!$m) throw new RuntimeException('اختر الصنف الناتج.');
        $name = trim((string)($d['name'] ?? '')) ?: $m['name_ar'];
        $store = isset($stores[$d['output_store'] ?? '']) ? $d['output_store'] : $kinds[$kind]['store'];
        $yield = (float)($d['yield_qty'] ?? 0);
        if ($kind === 'tea') {
            $lf = invp_liter_factor($m['base_unit']);
            if ($lf === null) throw new RuntimeException('صنف الشاي الناتج يجب أن تكون وحدته «لتر» أو «ملي» (عدّلها من بطاقة الصنف).');
            $yield = $lf; // مكونات الشاي تُكتب لكل 1 لتر
        }
        if ($yield <= 0) throw new RuntimeException('أدخل الكمية الناتجة من التركيبة.');
        $clean = [];
        foreach ($lines as $ln) {
            $iid = (int)($ln[0] ?? 0); $q = (float)($ln[1] ?? 0); $st = (string)($ln[2] ?? '');
            if ($iid <= 0 || $q <= 0) continue;
            if ($iid === $out) throw new RuntimeException('لا يمكن أن يكون الصنف الناتج مكوّناً لنفسه.');
            $clean[] = [$iid, $q, isset($stores[$st]) ? $st : 'kitchen_fluid'];
        }
        $usesBlend = ($kind === 'tea' && !empty($d['uses_blend'])) ? 1 : 0;
        if (!$clean && !$usesBlend) throw new RuntimeException('أضف مكوّناً واحداً على الأقل.');
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            if ($id > 0) {
                $pdo->prepare("UPDATE inv_formulas SET name = ?, kind = ?, output_item_id = ?, output_store = ?, yield_qty = ?, uses_blend = ?, is_active = ?, note = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([mb_substr($name, 0, 150), $kind, $out, $store, $yield, $usesBlend, (int)!empty($d['is_active']), mb_substr((string)($d['note'] ?? ''), 0, 255), $id]);
                $pdo->prepare("DELETE FROM inv_formula_lines WHERE formula_id = ?")->execute([$id]);
            } else {
                $pdo->prepare("INSERT INTO inv_formulas (name, kind, output_item_id, output_store, yield_qty, uses_blend, is_active, note, created_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)")
                    ->execute([mb_substr($name, 0, 150), $kind, $out, $store, $yield, $usesBlend, mb_substr((string)($d['note'] ?? ''), 0, 255), $uid]);
                $id = (int)$pdo->lastInsertId();
            }
            $ins = $pdo->prepare("INSERT INTO inv_formula_lines (formula_id, item_id, qty, from_store, sort) VALUES (?, ?, ?, ?, ?)");
            foreach ($clean as $i => $c) $ins->execute([$id, $c[0], $c[1], $c[2], $i]);
            if ($kind === 'blend') {
                $pdo->prepare("UPDATE inv_items SET is_blend = 1 WHERE id = ?")->execute([$out]);
            }
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /** الخلطات المتاحة لاختيارها عند تحضير الشاي */
    function invp_blends(PDO $pdo): array {
        return $pdo->query("SELECT id, name_ar, base_unit, g_per_liter FROM inv_items WHERE is_blend = 1 AND is_active = 1 ORDER BY name_ar")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * الكميات المقترحة لإنتاج $outQty (بوحدة الصنف الناتج).
     * يعيد أسطراً: [item_id, name, unit, store, qty, is_blend_line]
     */
    function invp_suggest(PDO $pdo, array $f, float $outQty, int $blendId = 0): array {
        $scale = (float)$f['yield_qty'] > 0 ? $outQty / (float)$f['yield_qty'] : 0;
        $out = [];
        foreach ($f['lines'] as $l) {
            $out[] = ['item_id' => (int)$l['item_id'], 'name' => $l['name_ar'], 'unit' => $l['base_unit'], 'store' => $l['from_store'], 'qty' => round((float)$l['qty'] * $scale, 3), 'blend' => false];
        }
        if ($f['kind'] === 'tea' && (int)$f['uses_blend'] === 1 && $blendId > 0 && ($b = invm_get($pdo, $blendId)) && (int)($b['is_blend'] ?? 0) === 1) {
            $liters = $scale; // التركيبة لكل 1 لتر
            $gToUnit = invm_unit_factor('جرام', $b['base_unit']) ?? 1.0;
            array_unshift($out, ['item_id' => $blendId, 'name' => $b['name_ar'], 'unit' => $b['base_unit'], 'store' => 'kitchen_fluid',
                                 'qty' => round((float)$b['g_per_liter'] * $liters * $gToUnit, 3), 'blend' => true]);
        }
        return $out;
    }

    // ---------------- الإنتاج والدفعات ----------------

    /**
     * تنفيذ إنتاج. $actual = [item_id|store => qty] الكميات الفعلية (يعدّلها الموظف)، والمفقود منها يأخذ المقترح.
     * لا يُمنع الإنتاج بنقص الرصيد (قد يصبح سالباً ويُسوّى بالجرد)؛ يعاد تحذير بالأصناف التي نقصت.
     */
    function invp_produce(PDO $pdo, int $branch, int $formulaId, float $outQty, array $actual, int $blendId, int $uid, string $note = ''): array {
        $f = invp_formula($pdo, $formulaId);
        if (!$f || (int)$f['is_active'] !== 1) throw new RuntimeException('التركيبة غير موجودة أو موقوفة.');
        if ($outQty <= 0 || $outQty > 1000000) throw new RuntimeException('أدخل كمية صحيحة.');
        if ($f['kind'] === 'tea' && (int)$f['uses_blend'] === 1 && $blendId <= 0) throw new RuntimeException('اختر الخلطة.');
        $sug = invp_suggest($pdo, $f, $outQty, $blendId);
        invp_expire($pdo, $branch); // الدفعات المنتهية تُستبعد أولاً فلا تُضاف الجديدة عليها
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $voucher = inv_next_voucher_no($pdo, $branch, 'production');
            $lock = $pdo->prepare("SELECT * FROM inventory WHERE id = ? FOR UPDATE");
            $upd = $pdo->prepare("UPDATE inventory SET quantity = quantity - ? WHERE id = ?");
            $lines = []; $total = 0.0; $short = [];
            foreach ($sug as $s) {
                $key = $s['item_id'] . '|' . $s['store'];
                $q = array_key_exists($key, $actual) ? max(0, (float)$actual[$key]) : $s['qty'];
                $rid = invm_stock_row($pdo, $s['item_id'], $branch, $s['store']);
                $lock->execute([$rid]); $row = $lock->fetch(PDO::FETCH_ASSOC);
                $cost = (float)$row['avg_unit_cost'];
                if ($q > 0) {
                    if ((float)$row['quantity'] < $q - 0.0005) $short[] = $s['name'];
                    $upd->execute([$q, $rid]);
                    inv_consume_batches($pdo, $rid, $q);
                    inv_log_movement($pdo, [
                        'branch_id' => $branch, 'voucher_no' => $voucher, 'movement_type' => 'production',
                        'item_id' => $rid, 'item_name' => $row['item_name'], 'from_store' => $s['store'], 'to_store' => null,
                        'qty' => -$q, 'unit' => $row['unit'], 'unit_cost' => $cost, 'balance_after' => (float)$row['quantity'] - $q,
                        'reason' => 'production', 'note' => 'مكوّن «' . $f['name'] . '»', 'created_by' => $uid,
                    ]);
                }
                $total += $q * $cost;
                $lines[] = [$s['item_id'], $rid, $s['store'], $s['qty'], $q, $row['unit'], $cost];
            }
            // الصنف الناتج: يُضاف بتكلفة المكونات (متوسط مرجّح مع الرصيد الموجب)
            $orid = invm_stock_row($pdo, (int)$f['output_item_id'], $branch, $f['output_store']);
            $lock->execute([$orid]); $o = $lock->fetch(PDO::FETCH_ASSOC);
            $uc = $total / $outQty;
            $base = max(0, (float)$o['quantity']);
            $newCost = ($base + $outQty) > 0 ? ($base * (float)$o['avg_unit_cost'] + $outQty * $uc) / ($base + $outQty) : $uc;
            $pdo->prepare("UPDATE inventory SET quantity = quantity + ?, avg_unit_cost = ? WHERE id = ?")->execute([$outQty, $newCost, $orid]);
            inv_log_movement($pdo, [
                'branch_id' => $branch, 'voucher_no' => $voucher, 'movement_type' => 'production',
                'item_id' => $orid, 'item_name' => $o['item_name'], 'from_store' => null, 'to_store' => $f['output_store'],
                'qty' => $outQty, 'unit' => $o['unit'], 'unit_cost' => $uc, 'balance_after' => (float)$o['quantity'] + $outQty,
                'reason' => 'production', 'note' => 'إنتاج «' . $f['name'] . '»' . ($note !== '' ? ' — ' . $note : ''), 'created_by' => $uid,
            ]);
            $pdo->prepare("INSERT INTO inv_productions (branch_id, formula_id, kind, output_item_id, output_store, output_qty, unit, unit_cost, total_cost, blend_item_id, voucher_no, note, created_by)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$branch, $formulaId, $f['kind'], (int)$f['output_item_id'], $f['output_store'], $outQty, $o['unit'], $uc, $total, $blendId, $voucher, mb_substr($note, 0, 255), $uid]);
            $pid = (int)$pdo->lastInsertId();
            $li = $pdo->prepare("INSERT INTO inv_production_lines (production_id, item_id, inv_id, store, suggested_qty, qty, unit, unit_cost) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ($lines as $l) $li->execute(array_merge([$pid], $l));
            // دفعة بصلاحية (الشاي دائماً يُتابع كدفعات؛ وغيره إن حُددت له مدة صلاحية)
            $batchId = 0;
            $hours = (float)$f['shelf_hours'];
            if ($f['kind'] === 'tea' || $hours > 0) {
                $pdo->prepare("INSERT INTO inv_batches (branch_id, item_id, inv_id, store, qty_initial, qty_left, unit, production_id, produced_at, expires_at)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), " . ($hours > 0 ? "DATE_ADD(NOW(), INTERVAL " . (int)round($hours * 60) . " MINUTE)" : "NULL") . ")")
                    ->execute([$branch, (int)$f['output_item_id'], $orid, $f['output_store'], $outQty, $outQty, $o['unit'], $pid]);
                $batchId = (int)$pdo->lastInsertId();
                $pdo->prepare("UPDATE inv_productions SET batch_id = ? WHERE id = ?")->execute([$batchId, $pid]);
            }
            if ($own) $pdo->commit();
            return ['id' => $pid, 'voucher' => $voucher, 'short' => $short, 'unit_cost' => $uc, 'total' => $total, 'batch' => $batchId, 'formula' => $f];
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** أعمدة إلغاء التحضير (مرة واحدة لكل عميل) */
    function invp_void_ensure(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try { if ($pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'invp_void_schema'")->fetchColumn() === '1') return; } catch (\Throwable $e) {}
        invp_ensure($pdo);
        $cols = array_column($pdo->query("SHOW COLUMNS FROM inv_productions")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        $add = [];
        if (!in_array('void_status', $cols, true)) $add[] = "ADD COLUMN void_status VARCHAR(12) NOT NULL DEFAULT ''";
        if (!in_array('void_reason', $cols, true)) $add[] = "ADD COLUMN void_reason VARCHAR(255) NOT NULL DEFAULT ''";
        if (!in_array('void_by', $cols, true))     $add[] = "ADD COLUMN void_by INT NULL";
        if (!in_array('void_at', $cols, true))     $add[] = "ADD COLUMN void_at DATETIME NULL";
        if (!in_array('void_ratio', $cols, true))  $add[] = "ADD COLUMN void_ratio DECIMAL(7,4) NOT NULL DEFAULT 0";
        if ($add) $pdo->exec("ALTER TABLE inv_productions " . implode(', ', $add));
        $pdo->prepare("REPLACE INTO system_settings (setting_key, setting_value) VALUES ('invp_void_schema', '1')")->execute();
    }

    /**
     * إلغاء تحضير (للمدير): يُسحب المتبقي من الناتج، وتُعاد المكونات للمخزون بنسبة المتبقي.
     * ما بيع من الدفعة لا يُلغى (استُهلكت مكوناته فعلاً). الدفعة المنتهية أو المستبعدة لا تُلغى.
     * يعيد ['ratio' => نسبة الإلغاء، 'back' => المسحوب من الناتج، 'voucher' => السند]
     */
    function invp_void_production(PDO $pdo, int $branch, int $pid, string $reason, int $uid): array {
        invp_void_ensure($pdo);
        $reason = mb_substr(trim($reason), 0, 255);
        if ($reason === '') throw new RuntimeException('اكتب سبب إلغاء التحضير.');
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM inv_productions WHERE id = ? AND branch_id = ? FOR UPDATE");
            $st->execute([$pid, $branch]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if (!$p) throw new RuntimeException('التحضير غير موجود في هذا الفرع.');
            if ((string)$p['void_status'] !== '') throw new RuntimeException('هذا التحضير مُلغى مسبقاً.');
            $outQty = (float)$p['output_qty'];
            $back = $outQty; $ratio = 1.0; $batch = null;
            if ((int)$p['batch_id'] > 0) {
                $b = $pdo->prepare("SELECT * FROM inv_batches WHERE id = ? FOR UPDATE"); $b->execute([(int)$p['batch_id']]);
                $batch = $b->fetch(PDO::FETCH_ASSOC);
                if (!$batch || $batch['status'] !== 'open') throw new RuntimeException('الدفعة انتهت صلاحيتها أو استُبعدت، فلا يمكن إلغاء التحضير (سُجّل المتبقي هالكاً).');
                $back = max(0, min($outQty, (float)$batch['qty_left']));
                if ($back <= 0.0005) throw new RuntimeException('بيعت الدفعة كلها، فلا يوجد ما يُلغى.');
                $ratio = $outQty > 0 ? $back / $outQty : 0;
            }
            $voucher = inv_next_voucher_no($pdo, $branch, 'production');
            $lock = $pdo->prepare("SELECT * FROM inventory WHERE id = ? FOR UPDATE");
            $label = 'إلغاء تحضير ' . $p['voucher_no'] . ' — ' . $reason;
            // 1) سحب المتبقي من الصنف الناتج
            $lock->execute([(int)$p['output_item_id'] > 0 ? invm_stock_row($pdo, (int)$p['output_item_id'], $branch, $p['output_store']) : 0]);
            $o = $lock->fetch(PDO::FETCH_ASSOC);
            if ($o) {
                $pdo->prepare("UPDATE inventory SET quantity = quantity - ? WHERE id = ?")->execute([$back, (int)$o['id']]);
                inv_log_movement($pdo, [
                    'branch_id' => $branch, 'voucher_no' => $voucher, 'movement_type' => 'production',
                    'item_id' => (int)$o['id'], 'item_name' => $o['item_name'], 'from_store' => $p['output_store'], 'to_store' => null,
                    'qty' => -$back, 'unit' => $o['unit'], 'unit_cost' => (float)$p['unit_cost'], 'balance_after' => (float)$o['quantity'] - $back,
                    'reason' => 'production_void', 'note' => $label, 'created_by' => $uid,
                ]);
            }
            if ($batch) $pdo->prepare("UPDATE inv_batches SET qty_left = 0, status = 'voided', closed_at = NOW() WHERE id = ?")->execute([(int)$batch['id']]);
            // 2) إعادة المكونات بنسبة المتبقي
            $li = $pdo->prepare("SELECT * FROM inv_production_lines WHERE production_id = ? ORDER BY id"); $li->execute([$pid]);
            foreach ($li->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $q = round((float)$l['qty'] * $ratio, 4);
                if ($q <= 0) continue;
                $lock->execute([(int)$l['inv_id']]); $row = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$row) continue;
                $pdo->prepare("UPDATE inventory SET quantity = quantity + ? WHERE id = ?")->execute([$q, (int)$row['id']]);
                inv_log_movement($pdo, [
                    'branch_id' => $branch, 'voucher_no' => $voucher, 'movement_type' => 'production',
                    'item_id' => (int)$row['id'], 'item_name' => $row['item_name'], 'from_store' => null, 'to_store' => $l['store'],
                    'qty' => $q, 'unit' => $row['unit'], 'unit_cost' => (float)$l['unit_cost'], 'balance_after' => (float)$row['quantity'] + $q,
                    'reason' => 'production_void', 'note' => $label, 'created_by' => $uid,
                ]);
            }
            $pdo->prepare("UPDATE inv_productions SET void_status = 'voided', void_reason = ?, void_by = ?, void_at = NOW(), void_ratio = ? WHERE id = ?")->execute([$reason, $uid, $ratio, $pid]);
            if ($own) $pdo->commit();
            return ['ratio' => $ratio, 'back' => $back, 'voucher' => $voucher, 'unit' => $p['unit']];
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** استبعاد الدفعات المنتهية: يُخصم المتبقي هالكاً «منتهي الصلاحية». يعيد عدد الدفعات */
    function invp_expire(PDO $pdo, int $branch = 0): int {
        try {
            $sql = "SELECT id FROM inv_batches WHERE status = 'open' AND expires_at IS NOT NULL AND expires_at <= NOW()" . ($branch > 0 ? " AND branch_id = " . (int)$branch : '') . " LIMIT 50";
            $ids = $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable $e) { return 0; }
        if (!$ids) return 0;
        $n = 0;
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $bs = $pdo->prepare("SELECT * FROM inv_batches WHERE id = ? AND status = 'open' FOR UPDATE");
            $lock = $pdo->prepare("SELECT * FROM inventory WHERE id = ? FOR UPDATE");
            $vouchers = [];
            foreach ($ids as $bid) {
                $bs->execute([$bid]); if (!($b = $bs->fetch(PDO::FETCH_ASSOC))) continue;
                $left = max(0, (float)$b['qty_left']);
                if ($left > 0.0005) {
                    $lock->execute([(int)$b['inv_id']]);
                    if ($row = $lock->fetch(PDO::FETCH_ASSOC)) {
                        $br = (int)$b['branch_id'];
                        $vouchers[$br] = $vouchers[$br] ?? inv_next_voucher_no($pdo, $br, 'waste');
                        $pdo->prepare("UPDATE inventory SET quantity = quantity - ? WHERE id = ?")->execute([$left, $row['id']]);
                        inv_log_movement($pdo, [
                            'branch_id' => $br, 'voucher_no' => $vouchers[$br], 'movement_type' => 'waste',
                            'item_id' => $row['id'], 'item_name' => $row['item_name'], 'from_store' => $row['inventory_type'], 'to_store' => null,
                            'qty' => -$left, 'unit' => $row['unit'], 'unit_cost' => (float)$row['avg_unit_cost'], 'balance_after' => (float)$row['quantity'] - $left,
                            'reason' => 'expired', 'note' => 'انتهت صلاحية دفعة #' . (int)$b['id'] . ' (أُنتجت ' . date('H:i', strtotime($b['produced_at'])) . ')', 'created_by' => 0,
                        ]);
                    }
                }
                $pdo->prepare("UPDATE inv_batches SET status = 'expired', qty_left = 0, waste_qty = ?, closed_at = NOW() WHERE id = ?")->execute([$left, $bid]);
                $n++;
            }
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            error_log('invp_expire: ' . $e->getMessage());
            return 0;
        }
        return $n;
    }

    /** الدفعات المفتوحة في الفرع (للعرض) */
    function invp_open_batches(PDO $pdo, int $branch, string $store = ''): array {
        $sql = "SELECT b.*, m.name_ar, m.shelf_hours, TIMESTAMPDIFF(MINUTE, NOW(), b.expires_at) mins_left FROM inv_batches b JOIN inv_items m ON m.id = b.item_id
                WHERE b.branch_id = ? AND b.status = 'open'" . ($store !== '' ? " AND b.store = ?" : '') . " ORDER BY b.store, m.name_ar, b.produced_at";
        $s = $pdo->prepare($sql); $s->execute($store !== '' ? [$branch, $store] : [$branch]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---------------- وصفات المنتجات (البيع) ----------------

    /** أسطر وصفة منتج لوعاء معيّن */
    function invp_recipe(PDO $pdo, int $productId, int $vesselId): array {
        $s = $pdo->prepare("SELECT r.*, m.name_ar, m.base_unit FROM inv_product_recipes r JOIN inv_items m ON m.id = r.item_id WHERE r.product_id = ? AND r.vessel_id = ? ORDER BY r.sort, r.id");
        $s->execute([$productId, $vesselId]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    function invp_save_recipe(PDO $pdo, int $productId, int $vesselId, array $lines): void {
        $stores = inv_store_types();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM inv_product_recipes WHERE product_id = ? AND vessel_id = ?")->execute([$productId, $vesselId]);
            $ins = $pdo->prepare("INSERT INTO inv_product_recipes (product_id, vessel_id, item_id, qty, store, sort) VALUES (?, ?, ?, ?, ?, ?)");
            $i = 0;
            foreach ($lines as $ln) {
                $iid = (int)($ln[0] ?? 0); $q = (float)($ln[1] ?? 0); $st = (string)($ln[2] ?? '');
                if ($iid <= 0 || $q <= 0) continue;
                $ins->execute([$productId, $vesselId, $iid, $q, isset($stores[$st]) ? $st : 'kitchen_fluid', $i++]);
            }
            // الوصفة القديمة لنفس المنتج والوعاء تُلغى حتى لا يُخصم مرتين
            try { $pdo->prepare("DELETE FROM product_recipes WHERE menu_product_id = ? AND vessel_inventory_id = ?")->execute([$productId, $vesselId]); } catch (\Throwable $e) {}
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * ما يُخصم عند بيع منتج بوعاء: [سطر_مخزون => كمية لكل قطعة]، أو null إن لم تكن للمنتج وصفة جديدة لهذا الوعاء
     * (فيُستخدم النظام القديم). يُنشئ سطر المخزون إن لم يوجد (الرصيد قد يصبح سالباً).
     */
    function invp_sale_need(PDO $pdo, int $branch, int $productId, int $vesselId): ?array {
        static $cache = [];
        $k = $branch . ':' . $productId . ':' . $vesselId;
        if (array_key_exists($k, $cache)) return $cache[$k];
        $rec = invp_recipe($pdo, $productId, $vesselId);
        if (!$rec) return $cache[$k] = null;
        $out = [];
        foreach ($rec as $r) {
            $rid = invm_stock_row($pdo, (int)$r['item_id'], $branch, $r['store']);
            $out[$rid] = ($out[$rid] ?? 0) + (float)$r['qty'];
        }
        return $cache[$k] = $out;
    }

    /** تكلفة وصفة (للعرض): مجموع الكمية × تكلفة الصنف في مخزنه بالفرع */
    function invp_recipe_cost(PDO $pdo, int $branch, array $lines): float {
        $s = $pdo->prepare("SELECT avg_unit_cost FROM inventory WHERE master_id = ? AND branch_id = ? AND inventory_type = ? LIMIT 1");
        $any = $pdo->prepare("SELECT MAX(avg_unit_cost) FROM inventory WHERE master_id = ? AND branch_id = ?");
        $t = 0.0;
        foreach ($lines as $l) {
            $s->execute([(int)$l['item_id'], $branch, $l['store'] ?? $l['from_store'] ?? '']);
            $c = $s->fetchColumn();
            if ($c === false || (float)$c <= 0) { $any->execute([(int)$l['item_id'], $branch]); $c = $any->fetchColumn(); }
            $t += (float)$l['qty'] * (float)$c;
        }
        return $t;
    }
}

if (!function_exists('inv_consume_batches')) {
    /** خصم كمية من الدفعات المفتوحة لسطر مخزون (الأقدم أولاً) */
    function inv_consume_batches(PDO $pdo, int $invId, float $qty): void {
        if ($qty <= 0) return;
        try {
            $s = $pdo->prepare("SELECT id, qty_left FROM inv_batches WHERE inv_id = ? AND status = 'open' ORDER BY produced_at, id FOR UPDATE");
            $s->execute([$invId]);
            $u = $pdo->prepare("UPDATE inv_batches SET qty_left = ?, status = ?, closed_at = IF(? = 'finished', NOW(), NULL) WHERE id = ?");
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $b) {
                if ($qty <= 0.0005) break;
                $take = min($qty, (float)$b['qty_left']);
                $left = (float)$b['qty_left'] - $take;
                $st = $left <= 0.0005 ? 'finished' : 'open';
                $u->execute([max(0, $left), $st, $st, $b['id']]);
                $qty -= $take;
            }
        } catch (\Throwable $e) {}
    }
}
