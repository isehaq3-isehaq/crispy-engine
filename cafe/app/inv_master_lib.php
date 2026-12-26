<?php
// inv_master_lib.php
// 🗂️ بطاقة الصنف الموحّدة (Item Master): صنف واحد مهما تعددت المخازن والفروع وأسماء الموردين.
// تُبنى فوق جدول inventory الحالي (سطر لكل فرع × مخزن) دون تغيير أرقام الأسطر التي تعتمد عليها
// المنتجات والوصفات والكاشير وفواتير الشراء.

require_once __DIR__ . '/inventory_lib.php';
require_once __DIR__ . '/purchase_unit_lib.php';

if (!function_exists('invm_ensure')) {

    /** الوحدات الأساسية المقترحة (وحدة الصرف التي يُحفظ بها الرصيد) */
    function invm_base_units(): array {
        return ['جرام', 'ملي', 'حبة', 'كيلو', 'لتر', 'علبة', 'كيس', 'كرتون', 'إبريق', 'طبق'];
    }

    /** تحويلات معروفة بين الوحدات: [من][إلى] = المعامل */
    function invm_unit_factor(string $from, string $to): ?float {
        if ($from === $to) return 1.0;
        $m = ['كيلو' => ['جرام' => 1000], 'جرام' => ['كيلو' => 0.001], 'لتر' => ['ملي' => 1000], 'ملي' => ['لتر' => 0.001]];
        return isset($m[$from][$to]) ? (float)$m[$from][$to] : null;
    }

    function invm_ensure(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        $done = true;
        inv_ensure_movements_table($pdo);
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name_ar VARCHAR(150) NOT NULL,
            name_en VARCHAR(150) NOT NULL DEFAULT '',
            base_unit VARCHAR(30) NOT NULL DEFAULT 'حبة',
            category VARCHAR(30) NOT NULL DEFAULT 'food',
            sub_category VARCHAR(50) NOT NULL DEFAULT '',
            min_limit DECIMAL(14,3) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            note VARCHAR(255) NOT NULL DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL,
            UNIQUE KEY uq_name (name_ar)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_item_units (
            id INT AUTO_INCREMENT PRIMARY KEY,
            item_id INT NOT NULL,
            unit_name VARCHAR(60) NOT NULL,
            factor DECIMAL(16,4) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_item_unit (item_id, unit_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_item_aliases (
            id INT AUTO_INCREMENT PRIMARY KEY,
            item_id INT NOT NULL,
            alias VARCHAR(190) NOT NULL,
            purchase_unit VARCHAR(60) NOT NULL DEFAULT 'قطعة',
            factor DECIMAL(16,4) NOT NULL DEFAULT 1,
            supplier VARCHAR(150) NOT NULL DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_alias (alias),
            KEY idx_item (item_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_merge_map (
            old_id INT PRIMARY KEY,
            new_id INT NOT NULL,
            factor DECIMAL(16,6) NOT NULL DEFAULT 1,
            merged_by INT NOT NULL DEFAULT 0,
            merged_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_counts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            store VARCHAR(50) NOT NULL,
            kind VARCHAR(20) NOT NULL DEFAULT 'periodic',
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            note VARCHAR(255) NOT NULL DEFAULT '',
            voucher_no VARCHAR(40) NOT NULL DEFAULT '',
            diff_value DECIMAL(14,3) NOT NULL DEFAULT 0,
            created_by INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            posted_by INT NOT NULL DEFAULT 0,
            posted_at DATETIME NULL DEFAULT NULL,
            KEY idx_branch (branch_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS inv_count_lines (
            id INT AUTO_INCREMENT PRIMARY KEY,
            count_id INT NOT NULL,
            inv_id INT NOT NULL,
            master_id INT NOT NULL DEFAULT 0,
            item_name VARCHAR(150) NOT NULL,
            unit VARCHAR(30) NOT NULL DEFAULT '',
            system_qty DECIMAL(14,3) NOT NULL DEFAULT 0,
            counted_qty DECIMAL(14,3) NULL DEFAULT NULL,
            unit_cost DECIMAL(14,6) NOT NULL DEFAULT 0,
            new_cost DECIMAL(14,6) NULL DEFAULT NULL,
            counted_by INT NOT NULL DEFAULT 0,
            UNIQUE KEY uq_line (count_id, inv_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $cols = array_column($pdo->query("SHOW COLUMNS FROM inventory")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        if (!in_array('master_id', $cols, true)) {
            $pdo->exec("ALTER TABLE inventory ADD COLUMN master_id INT NULL DEFAULT NULL, ADD KEY idx_master (master_id)");
        }
        invm_match_collation($pdo, ['inv_items', 'inv_item_units', 'inv_item_aliases', 'inv_merge_map', 'inv_counts', 'inv_count_lines']);
        invm_sync($pdo);
        invm_consolidate($pdo);
    }

    /** توحيد ترتيب النصوص (Collation) للجداول الجديدة مع جدول المخزون حتى تعمل المقارنات بالاسم */
    function invm_match_collation(PDO $pdo, array $tables): void {
        try {
            $coll = $pdo->query("SHOW TABLE STATUS LIKE 'inventory'")->fetch(PDO::FETCH_ASSOC)['Collation'] ?? '';
            if ($coll === '' || !preg_match('/^utf8mb4_[a-z0-9_]+$/', $coll)) return;
            foreach ($tables as $t) {
                if (!preg_match('/^[a-z_]+$/', $t)) continue;
                $c = $pdo->query("SHOW TABLE STATUS LIKE '$t'")->fetch(PDO::FETCH_ASSOC)['Collation'] ?? '';
                if ($c !== '' && $c !== $coll) $pdo->exec("ALTER TABLE `$t` CONVERT TO CHARACTER SET utf8mb4 COLLATE $coll");
            }
        } catch (\Throwable $e) { error_log('invm collation: ' . $e->getMessage()); }
    }

    /** ربط كل سطر مخزون بلا بطاقة ببطاقة بنفس الاسم (وتُنشأ البطاقة إن لم توجد) */
    function invm_sync(PDO $pdo): void {
        $pdo->exec("UPDATE inventory i JOIN inv_items m ON m.name_ar = i.item_name SET i.master_id = m.id WHERE i.master_id IS NULL");
        $rows = $pdo->query("SELECT item_name, MIN(unit) unit, MIN(main_category) cat, MIN(sub_category) sub FROM inventory WHERE master_id IS NULL AND item_name <> '' GROUP BY item_name")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;
        $ins = $pdo->prepare("INSERT IGNORE INTO inv_items (name_ar, base_unit, category, sub_category) VALUES (?, ?, ?, ?)");
        foreach ($rows as $r) {
            $ins->execute([mb_substr($r['item_name'], 0, 150), $r['unit'] ?: 'حبة', $r['cat'] ?: 'food', (string)($r['sub'] ?? '')]);
        }
        $pdo->exec("UPDATE inventory i JOIN inv_items m ON m.name_ar = i.item_name SET i.master_id = m.id WHERE i.master_id IS NULL");
    }

    function invm_get(PDO $pdo, int $id): ?array {
        $s = $pdo->prepare("SELECT * FROM inv_items WHERE id = ?"); $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    function invm_by_name(PDO $pdo, string $name): ?array {
        $s = $pdo->prepare("SELECT * FROM inv_items WHERE name_ar = ?"); $s->execute([trim($name)]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** إنشاء بطاقة صنف جديدة. يعيد رقمها أو يرمي استثناء برسالة عربية */
    function invm_create(PDO $pdo, array $d): int {
        $name = trim((string)($d['name_ar'] ?? ''));
        if ($name === '') throw new RuntimeException('اسم الصنف مطلوب.');
        if (invm_by_name($pdo, $name)) throw new RuntimeException('يوجد صنف بنفس الاسم: ' . $name);
        $pdo->prepare("INSERT INTO inv_items (name_ar, name_en, base_unit, category, sub_category, min_limit, note) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([mb_substr($name, 0, 150), mb_substr(trim((string)($d['name_en'] ?? '')), 0, 150), trim((string)($d['base_unit'] ?? 'حبة')) ?: 'حبة',
                       (string)($d['category'] ?? 'food'), (string)($d['sub_category'] ?? ''), max(0, (float)($d['min_limit'] ?? 0)), mb_substr((string)($d['note'] ?? ''), 0, 255)]);
        return (int)$pdo->lastInsertId();
    }

    /** تعديل بطاقة: يغيّر الاسم في كل أسطر المخزون التابعة لها. تغيير الوحدة يحوّل الأرصدة إن كان التحويل معروفاً */
    function invm_update(PDO $pdo, int $id, array $d, int $userId = 0): void {
        $cur = invm_get($pdo, $id);
        if (!$cur) throw new RuntimeException('الصنف غير موجود.');
        $name = trim((string)($d['name_ar'] ?? $cur['name_ar']));
        if ($name === '') throw new RuntimeException('اسم الصنف مطلوب.');
        $o = invm_by_name($pdo, $name);
        if ($o && (int)$o['id'] !== $id) throw new RuntimeException('يوجد صنف آخر بنفس الاسم، استخدم «دمج» بدلاً من ذلك.');
        $unit = trim((string)($d['base_unit'] ?? $cur['base_unit'])) ?: $cur['base_unit'];
        $f = 1.0;
        if ($unit !== $cur['base_unit']) {
            $f = invm_unit_factor($cur['base_unit'], $unit);
            if ($f === null) {
                $has = $pdo->prepare("SELECT COUNT(*) FROM inventory WHERE master_id = ? AND ABS(quantity) > 0.0005"); $has->execute([$id]);
                if ((int)$has->fetchColumn() > 0) throw new RuntimeException('لا يمكن تغيير الوحدة من «' . $cur['base_unit'] . '» إلى «' . $unit . '» والصنف له رصيد. صفّر الرصيد بالجرد أولاً أو اختر وحدة قابلة للتحويل (كيلو↔جرام، لتر↔ملي).');
                $f = 1.0;
            }
        }
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE inv_items SET name_ar = ?, name_en = ?, base_unit = ?, category = ?, sub_category = ?, min_limit = ?, note = ?, is_active = ?, updated_at = NOW() WHERE id = ?")
                ->execute([mb_substr($name, 0, 150), mb_substr(trim((string)($d['name_en'] ?? $cur['name_en'])), 0, 150), $unit, (string)($d['category'] ?? $cur['category']),
                           (string)($d['sub_category'] ?? $cur['sub_category']), max(0, (float)($d['min_limit'] ?? $cur['min_limit'])), mb_substr((string)($d['note'] ?? $cur['note']), 0, 255),
                           isset($d['is_active']) ? (int)!!$d['is_active'] : (int)$cur['is_active'], $id]);
            $rows = $pdo->prepare("SELECT id FROM inventory WHERE master_id = ?"); $rows->execute([$id]);
            $ids = $rows->fetchAll(PDO::FETCH_COLUMN);
            if (abs($f - 1) > 1e-9) {
                $pdo->prepare("UPDATE inventory SET quantity = quantity * ?, avg_unit_cost = avg_unit_cost / ?, min_limit = min_limit * ? WHERE master_id = ?")->execute([$f, $f, $f, $id]);
                foreach ($ids as $rid) invm_rewrite_refs($pdo, (int)$rid, (int)$rid, $f);
                $pdo->prepare("UPDATE inv_item_aliases SET factor = factor * ? WHERE item_id = ?")->execute([$f, $id]);
                $pdo->prepare("UPDATE inv_item_units SET factor = factor * ? WHERE item_id = ?")->execute([$f, $id]);
                invm_rewrite_master_refs($pdo, $id, $id, $f);
            }
            $pdo->prepare("UPDATE inventory SET item_name = ?, unit = ?, main_category = ? WHERE master_id = ?")->execute([mb_substr($name, 0, 150), $unit, (string)($d['category'] ?? $cur['category']), $id]);
            if ($name !== $cur['name_ar']) invm_add_alias($pdo, $id, $cur['name_ar'], '', $f, '', false);
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** إضافة/تحديث اسم مورد مرتبط بالصنف */
    function invm_add_alias(PDO $pdo, int $itemId, string $alias, string $purchaseUnit, float $factor, string $supplier = '', bool $overwrite = true): void {
        $alias = trim($alias);
        if ($alias === '' || $factor <= 0) return;
        $sql = "INSERT INTO inv_item_aliases (item_id, alias, purchase_unit, factor, supplier) VALUES (?, ?, ?, ?, ?)"
             . ($overwrite ? " ON DUPLICATE KEY UPDATE item_id = VALUES(item_id), purchase_unit = VALUES(purchase_unit), factor = VALUES(factor), supplier = IF(VALUES(supplier) <> '', VALUES(supplier), supplier)"
                           : " ON DUPLICATE KEY UPDATE alias = alias");
        $pdo->prepare($sql)->execute([$itemId, mb_substr($alias, 0, 190), mb_substr($purchaseUnit, 0, 60), $factor, mb_substr($supplier, 0, 150)]);
    }

    /** اسم الصنف كما ورد في فاتورة → [item, factor, purchase_unit, source] أو null */
    function invm_resolve(PDO $pdo, string $raw): ?array {
        $raw = trim($raw);
        if ($raw === '') return null;
        $s = $pdo->prepare("SELECT a.factor, a.purchase_unit, m.* FROM inv_item_aliases a JOIN inv_items m ON m.id = a.item_id WHERE a.alias = ?");
        $s->execute([$raw]);
        if ($r = $s->fetch(PDO::FETCH_ASSOC)) {
            $f = (float)$r['factor']; $pu = $r['purchase_unit'];
            unset($r['factor'], $r['purchase_unit']);
            return ['item' => $r, 'factor' => $f, 'purchase_unit' => $pu, 'source' => 'alias'];
        }
        if ($m = invm_by_name($pdo, $raw)) return ['item' => $m, 'factor' => 1.0, 'purchase_unit' => '', 'source' => 'name'];
        return null;
    }

    /**
     * صنف المخزن الذي يدخل فيه بند فاتورة شراء. $stockName: الصنف الذي اختاره المستخدم (فارغ = اسم مورد مرتبط أو نفس الاسم).
     * يعيد ['id','name','unit','factor'] بعد تحويل المعامل لوحدة الصنف، وينشئ البطاقة إن لم توجد.
     */
    function invm_purchase_target(PDO $pdo, string $raw, string $stockName, string $unit, float $factor, string $category = 'food'): array {
        $stockName = trim($stockName);
        $m = null;
        if ($stockName !== '') $m = invm_by_name($pdo, $stockName);
        else {
            $r = invm_resolve($pdo, $raw);
            if ($r) $m = $r['item'];
            else $stockName = trim($raw);
        }
        if ($m) {
            if ($unit !== $m['base_unit']) {
                $k = invm_unit_factor($unit, $m['base_unit']);
                if ($k === null) throw new RuntimeException('البند «' . $raw . '»: وحدة الصرف «' . $unit . '» لا تتوافق مع وحدة الصنف «' . $m['name_ar'] . '» (' . $m['base_unit'] . '). غيّر الوحدة أو اختر صنفاً آخر.');
                $factor *= $k;
            }
            return ['id' => (int)$m['id'], 'name' => $m['name_ar'], 'unit' => $m['base_unit'], 'factor' => $factor];
        }
        $id = invm_create($pdo, ['name_ar' => $stockName, 'base_unit' => $unit ?: 'حبة', 'category' => $category]);
        return ['id' => $id, 'name' => mb_substr($stockName, 0, 150), 'unit' => $unit ?: 'حبة', 'factor' => $factor];
    }

    /** اقتراح صنف المخزن لبند فاتورة: [name, source(alias|name|suggest|new), item|null, alias|null] */
    function invm_purchase_guess(PDO $pdo, string $raw): array {
        $r = invm_resolve($pdo, $raw);
        if ($r) return ['name' => $r['item']['name_ar'], 'source' => $r['source'], 'item' => $r['item'], 'alias' => $r['source'] === 'alias' ? $r : null];
        $cn = invm_clean_name($raw);
        if ($cn !== trim($raw) && ($cm = invm_by_name($pdo, $cn))) return ['name' => $cm['name_ar'], 'source' => 'name', 'item' => $cm, 'alias' => null];
        $sg = invm_suggest($pdo, $raw, 1);
        if ($sg && $sg[0]['score'] >= 0.8) return ['name' => $sg[0]['name'], 'source' => 'suggest', 'item' => invm_get($pdo, $sg[0]['id']), 'alias' => null];
        return ['name' => invm_clean_name($raw), 'source' => 'new', 'item' => null, 'alias' => null];
    }

    // ---------- مطابقة الأسماء المتشابهة ----------

    function invm_norm(string $s): string {
        $s = pu_norm_digits(mb_strtolower($s));
        $s = preg_replace('/\d+(?:\.\d+)?\s*[*x]\s*\d+(?:\.\d+)?/u', ' ', $s);
        $s = preg_replace('/\d+(?:\.\d+)?\s*(كيلو\s*جرام|كيلوجرام|كيلوغرام|كيلو|كجم|كغ|كج|ك|غرام|جرام|جم|غم|غ|لتر|ليتر|لت|ملل|ملي|مل|kg|gm|g|ml|ltr|l)(?![\p{L}])/u', ' ', $s);
        $s = preg_replace('/\b0*(\d+)\b/u', '$1', $s);
        $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي', 'ـ' => '']);
        $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s);
        $s = preg_replace('/\b\d{4,}\b/u', ' ', $s); // أكواد الأصناف (09928)
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    function invm_tokens(string $s): array {
        $out = [];
        foreach (explode(' ', invm_norm($s)) as $t) {
            if (mb_strlen($t) > 3 && mb_substr($t, 0, 2) === 'ال') $t = mb_substr($t, 2);
            if (mb_strlen($t) >= 2) $out[$t] = true;
        }
        return array_keys($out);
    }

    /** درجة التشابه 0..1 بين اسمين (بعد حذف الأحجام والأرقام) */
    function invm_similarity(string $a, string $b): float {
        $ta = invm_tokens($a); $tb = invm_tokens($b);
        if (!$ta || !$tb) return 0.0;
        $common = count(array_intersect($ta, $tb));
        if ($common === 0) return 0.0;
        return $common / max(1, min(count($ta), count($tb))) * (0.6 + 0.4 * $common / max(count($ta), count($tb)));
    }

    /** أقرب البطاقات لاسم وارد في فاتورة */
    function invm_suggest(PDO $pdo, string $raw, int $limit = 3): array {
        $c = [];
        foreach ($pdo->query("SELECT id, name_ar, base_unit FROM inv_items WHERE is_active = 1") as $m) {
            $sc = invm_similarity($raw, $m['name_ar']);
            if ($sc >= 0.5) $c[] = ['id' => (int)$m['id'], 'name' => $m['name_ar'], 'unit' => $m['base_unit'], 'score' => $sc];
        }
        foreach ($pdo->query("SELECT a.alias, m.id, m.name_ar, m.base_unit FROM inv_item_aliases a JOIN inv_items m ON m.id = a.item_id WHERE m.is_active = 1") as $a) {
            $sc = invm_similarity($raw, $a['alias']);
            if ($sc >= 0.5) $c[] = ['id' => (int)$a['id'], 'name' => $a['name_ar'], 'unit' => $a['base_unit'], 'score' => $sc];
        }
        usort($c, fn($x, $y) => $y['score'] <=> $x['score']);
        $out = [];
        foreach ($c as $r) { if (!isset($out[$r['id']])) $out[$r['id']] = $r; if (count($out) >= $limit) break; }
        return array_values($out);
    }

    /** اسم مقترح لبطاقة جديدة من اسم الفاتورة: يُحذف الحجم والرموز */
    function invm_clean_name(string $raw): string {
        $s = pu_norm_digits(trim($raw));
        $s = preg_replace('/\s*-\s*\d{3,}\s*$/u', '', $s);
        $s = preg_replace('/\d+(?:\.\d+)?\s*[*x×]\s*\d+(?:\.\d+)?\s*\p{L}*/u', ' ', $s);
        $s = preg_replace('/\d+(?:\.\d+)?\s*(كيلو\s*جرام|كيلوجرام|كيلوغرام|كيلو|كجم|كغ|كج|ك|غرام|جرام|جم|غم|غ|لتر|ليتر|لت|ملل|ملي|مل|kg|gm|g|ml|ltr|l)(?![\p{L}])/iu', ' ', $s);
        $s = trim(preg_replace('/\s+/u', ' ', $s), " -*");
        return $s !== '' ? $s : trim($raw);
    }

    /** مجموعات أصناف يُحتمل أنها مكررة (لشاشة التنظيف) */
    function invm_duplicate_groups(PDO $pdo): array {
        $items = $pdo->query("SELECT id, name_ar FROM inv_items WHERE is_active = 1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $parent = [];
        $find = function (int $x) use (&$parent, &$find): int { $p = $parent[$x] ?? $x; if ($p === $x) return $x; return $parent[$x] = $find($p); };
        $ignored = [];
        try {
            foreach ($pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'invm_not_dup'")->fetchAll(PDO::FETCH_COLUMN) as $v) {
                foreach ((array)json_decode((string)$v, true) as $pair) $ignored[(string)$pair] = true;
            }
        } catch (\Throwable $e) {}
        $n = count($items);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $items[$i]; $b = $items[$j];
                $key = min($a['id'], $b['id']) . '-' . max($a['id'], $b['id']);
                if (isset($ignored[$key])) continue;
                $na = invm_norm($a['name_ar']); $nb = invm_norm($b['name_ar']);
                $ta = invm_tokens($a['name_ar']); $tb = invm_tokens($b['name_ar']);
                $jac = ($ta && $tb) ? count(array_intersect($ta, $tb)) / count(array_unique(array_merge($ta, $tb))) : 0;
                if (($na !== '' && $na === $nb) || $jac >= 0.75) {
                    $ra = $find((int)$a['id']); $rb = $find((int)$b['id']); if ($ra !== $rb) $parent[$rb] = $ra;
                }
            }
        }
        $groups = [];
        foreach ($items as $it) $groups[$find((int)$it['id'])][] = (int)$it['id'];
        return array_values(array_filter($groups, fn($g) => count($g) > 1));
    }

    // ---------- الدمج ----------

    /** نقل كل الإشارات من سطر مخزون إلى آخر، وضرب الكميات المرجعية في المعامل */
    function invm_rewrite_refs(PDO $pdo, int $from, int $to, float $f): void {
        $same = ($from === $to);
        try {
            $pdo->prepare("UPDATE product_recipes SET inventory_item_id = ?, required_qty = required_qty * ? WHERE inventory_item_id = ?")->execute([$to, $f, $from]);
            if (!$same) $pdo->prepare("UPDATE product_recipes SET vessel_inventory_id = ? WHERE vessel_inventory_id = ?")->execute([$to, $from]);
        } catch (\Throwable $e) {}
        try {
            $pdo->prepare("UPDATE inventory_recipes SET child_inventory_id = ?, required_qty = required_qty * ? WHERE child_inventory_id = ?")->execute([$to, $f, $from]);
            if (!$same) $pdo->prepare("UPDATE inventory_recipes SET parent_inventory_id = ? WHERE parent_inventory_id = ?")->execute([$to, $from]);
        } catch (\Throwable $e) {}
        if (!$same) {
            try { $pdo->prepare("UPDATE purchase_items SET inv_item_id = ? WHERE inv_item_id = ?")->execute([$to, $from]); } catch (\Throwable $e) {}
            $pdo->prepare("UPDATE inventory_movements SET item_id = ? WHERE item_id = ?")->execute([$to, $from]);
            try { $pdo->prepare("UPDATE inv_product_recipes SET vessel_id = ? WHERE vessel_id = ?")->execute([$to, $from]); } catch (\Throwable $e) {}
        }
        try { $pdo->prepare("UPDATE inv_batches SET inv_id = ?, qty_initial = qty_initial * ?, qty_left = qty_left * ? WHERE inv_id = ?")->execute([$to, $f, $f, $from]); } catch (\Throwable $e) {}
        try {
            static $pcols = null;
            if ($pcols === null) $pcols = array_values(array_intersect(['vessels_json', 'addons_json', 'variants_json'], array_column($pdo->query("SHOW COLUMNS FROM system_products")->fetchAll(PDO::FETCH_ASSOC), 'Field')));
            if (!$pcols) return;
            $st = $pdo->query("SELECT id, " . implode(', ', $pcols) . " FROM system_products");
            $up = $pdo->prepare("UPDATE system_products SET " . implode(' = ?, ', $pcols) . " = ? WHERE id = ?");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $chg = false;
                $ves = json_decode((string)($p['vessels_json'] ?? ''), true); $add = json_decode((string)($p['addons_json'] ?? ''), true); $var = json_decode((string)($p['variants_json'] ?? ''), true);
                if (is_array($ves)) foreach ($ves as &$v) { if (is_array($v) && (int)($v['inventory_id'] ?? 0) === $from && !$same) { $v['inventory_id'] = $to; $chg = true; } } unset($v);
                if (is_array($add)) foreach ($add as &$a) {
                    if (is_array($a) && (int)($a['inventory_id'] ?? 0) === $from) { $a['inventory_id'] = $to; if (isset($a['stock_qty'])) $a['stock_qty'] = round((float)$a['stock_qty'] * $f, 4); $chg = true; }
                } unset($a);
                if (is_array($var)) foreach ($var as &$v) {
                    if (!is_array($v)) continue;
                    if ((int)($v['inventory_id'] ?? 0) === $from) {
                        $v['inventory_id'] = $to; $chg = true;
                        if (isset($v['qty']) && is_array($v['qty']) && abs($f - 1) > 1e-9) foreach ($v['qty'] as $k => $q) $v['qty'][$k] = round((float)$q * $f, 4);
                    }
                    if (!$same && isset($v['qty']) && is_array($v['qty']) && array_key_exists((string)$from, $v['qty'])) {
                        $v['qty'][(string)$to] = $v['qty'][(string)$from]; unset($v['qty'][(string)$from]); $chg = true;
                    }
                } unset($v);
                if ($chg) {
                    $vals = ['vessels_json' => $ves, 'addons_json' => $add, 'variants_json' => $var]; $args = [];
                    foreach ($pcols as $pc) $args[] = $vals[$pc] === null && ($p[$pc] ?? null) === null ? null : json_encode($vals[$pc], JSON_UNESCAPED_UNICODE);
                    $args[] = $p['id'];
                    $up->execute($args);
                }
            }
        } catch (\Throwable $e) { error_log('invm_rewrite_refs products: ' . $e->getMessage()); }
    }

    /** إشارات البطاقة نفسها (تركيبات الإنتاج، وصفات المنتجات، الدفعات): 1 من $from = $f من $to */
    function invm_rewrite_master_refs(PDO $pdo, int $from, int $to, float $f): void {
        $q = [
            "UPDATE inv_formula_lines SET item_id = ?, qty = qty * ? WHERE item_id = ?",
            "UPDATE inv_formulas SET output_item_id = ?, yield_qty = yield_qty * ? WHERE output_item_id = ?",
            "UPDATE inv_product_recipes SET item_id = ?, qty = qty * ? WHERE item_id = ?",
        ];
        foreach ($q as $sql) { try { $pdo->prepare($sql)->execute([$to, $f, $from]); } catch (\Throwable $e) {} }
        if ($from !== $to) {
            foreach (["UPDATE inv_batches SET item_id = ? WHERE item_id = ?", "UPDATE inv_productions SET output_item_id = ? WHERE output_item_id = ?",
                      "UPDATE inv_productions SET blend_item_id = ? WHERE blend_item_id = ?", "UPDATE inv_production_lines SET item_id = ? WHERE item_id = ?"] as $sql) {
                try { $pdo->prepare($sql)->execute([$to, $from]); } catch (\Throwable $e) {}
            }
        }
    }

    /**
     * دمج بطاقة $src في $dst: 1 وحدة من $src = $factor من وحدة $dst.
     * الأرصدة تُجمع في نفس الفرع والمخزن بالمتوسط المرجّح، وتنتقل كل الإشارات، ويبقى اسم $src كاسم مورد.
     */
    function invm_merge(PDO $pdo, int $src, int $dst, float $factor, int $userId = 0): array {
        if ($src === $dst) throw new RuntimeException('لا يمكن دمج الصنف في نفسه.');
        if ($factor <= 0) throw new RuntimeException('معامل الدمج غير صالح.');
        $S = invm_get($pdo, $src); $D = invm_get($pdo, $dst);
        if (!$S || !$D) throw new RuntimeException('الصنف غير موجود.');
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $rows = $pdo->prepare("SELECT * FROM inventory WHERE master_id = ? FOR UPDATE"); $rows->execute([$src]);
            $find = $pdo->prepare("SELECT * FROM inventory WHERE master_id = ? AND branch_id = ? AND inventory_type = ? ORDER BY id LIMIT 1 FOR UPDATE");
            $vouchers = []; $moved = 0;
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $q = (float)$r['quantity'] * $factor;
                $c = $factor > 0 ? (float)$r['avg_unit_cost'] / $factor : 0;
                $find->execute([$dst, $r['branch_id'], $r['inventory_type']]);
                $e = $find->fetch(PDO::FETCH_ASSOC);
                if ($e) {
                    invm_merge_rows($pdo, $r, $e, $factor, $userId, 'دمج «' . $S['name_ar'] . '» في «' . $D['name_ar'] . '»', $vouchers, $D);
                } else {
                    $pdo->prepare("UPDATE inventory SET master_id = ?, item_name = ?, unit = ?, quantity = ?, avg_unit_cost = ?, min_limit = min_limit * ?, main_category = ? WHERE id = ?")
                        ->execute([$dst, $D['name_ar'], $D['base_unit'], $q, $c, $factor, $D['category'], $r['id']]);
                    if (abs($factor - 1) > 1e-9) invm_rewrite_refs($pdo, (int)$r['id'], (int)$r['id'], $factor);
                }
                $moved++;
            }
            $pdo->prepare("UPDATE inv_item_aliases SET item_id = ?, factor = factor * ? WHERE item_id = ?")->execute([$dst, $factor, $src]);
            $pdo->prepare("INSERT IGNORE INTO inv_item_units (item_id, unit_name, factor) SELECT ?, unit_name, factor * ? FROM inv_item_units WHERE item_id = ?")->execute([$dst, $factor, $src]);
            $pdo->prepare("DELETE FROM inv_item_units WHERE item_id = ?")->execute([$src]);
            invm_rewrite_master_refs($pdo, $src, $dst, $factor);
            try { if ((int)($S['is_blend'] ?? 0) === 1) $pdo->prepare("UPDATE inv_items SET is_blend = 1, g_per_liter = IF(g_per_liter > 0, g_per_liter, ?) WHERE id = ?")->execute([(float)($S['g_per_liter'] ?? 0), $dst]); } catch (\Throwable $e) {}
            $pdo->prepare("DELETE FROM inv_items WHERE id = ?")->execute([$src]);
            invm_add_alias($pdo, $dst, $S['name_ar'], '', $factor, '', false); // اسم قديم: الصنف معروف والمعامل يُقترح من حجم الاسم عند الشراء
            if ((float)$D['min_limit'] <= 0 && (float)$S['min_limit'] > 0) $pdo->prepare("UPDATE inv_items SET min_limit = ? WHERE id = ?")->execute([(float)$S['min_limit'] * $factor, $dst]);
            if ($own) $pdo->commit();
            return ['rows' => $moved];
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** ضم سطر مخزون $r إلى سطر $e (نفس الفرع والمخزن): يُجمع الرصيد بالمتوسط المرجّح وتنتقل الإشارات ويُحذف $r */
    function invm_merge_rows(PDO $pdo, array $r, array $e, float $factor, int $userId, string $note, array &$vouchers, array $D): void {
        $q = (float)$r['quantity'] * $factor;
        $c = $factor > 0 ? (float)$r['avg_unit_cost'] / $factor : 0;
        $eq = (float)$e['quantity']; $ec = (float)$e['avg_unit_cost'];
        $nq = $eq + $q;
        if ($eq > 0 && $q > 0) $nc = ($eq * $ec + $q * $c) / $nq;
        elseif ($ec <= 0) $nc = $c;
        else $nc = $ec;
        $pdo->prepare("UPDATE inventory SET quantity = ?, avg_unit_cost = ?, min_limit = GREATEST(min_limit, ?) WHERE id = ?")->execute([$nq, $nc, (float)$r['min_limit'] * $factor, $e['id']]);
        invm_rewrite_refs($pdo, (int)$r['id'], (int)$e['id'], $factor);
        $pdo->prepare("INSERT INTO inv_merge_map (old_id, new_id, factor, merged_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE new_id = VALUES(new_id), factor = VALUES(factor)")->execute([$r['id'], $e['id'], $factor, $userId]);
        $pdo->prepare("UPDATE inv_merge_map SET new_id = ?, factor = factor * ? WHERE new_id = ?")->execute([$e['id'], $factor, $r['id']]);
        $pdo->prepare("DELETE FROM inventory WHERE id = ?")->execute([$r['id']]);
        if (abs($q) > 0.0005) {
            $bk = (int)$r['branch_id'];
            $vouchers[$bk] = $vouchers[$bk] ?? inv_next_voucher_no($pdo, $bk, 'manual_edit');
            inv_log_movement($pdo, ['branch_id' => $bk, 'voucher_no' => $vouchers[$bk], 'movement_type' => 'manual_edit', 'item_id' => (int)$e['id'],
                'item_name' => $D['name_ar'], 'from_store' => $r['inventory_type'], 'to_store' => $r['inventory_type'], 'qty' => $q, 'unit' => $D['base_unit'],
                'unit_cost' => $c, 'balance_after' => $nq, 'reason' => 'merge', 'note' => mb_substr($note, 0, 250), 'created_by' => $userId]);
        }
    }

    /** توحيد أسطر الصنف المكررة في نفس الفرع والمخزن (بنفس الوحدة) */
    function invm_consolidate(PDO $pdo, int $userId = 0): int {
        $dups = $pdo->query("SELECT master_id, branch_id, inventory_type, unit FROM inventory WHERE master_id IS NOT NULL GROUP BY master_id, branch_id, inventory_type, unit HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_ASSOC);
        if (!$dups) return 0;
        $n = 0;
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            foreach ($dups as $d) {
                $s = $pdo->prepare("SELECT * FROM inventory WHERE master_id = ? AND branch_id = ? AND inventory_type = ? AND unit = ? ORDER BY id FOR UPDATE");
                $s->execute([$d['master_id'], $d['branch_id'], $d['inventory_type'], $d['unit']]);
                $rows = $s->fetchAll(PDO::FETCH_ASSOC);
                $keep = array_shift($rows);
                $D = invm_get($pdo, (int)$d['master_id']) ?: ['name_ar' => $keep['item_name'], 'base_unit' => $keep['unit']];
                $vouchers = [];
                foreach ($rows as $r) {
                    invm_merge_rows($pdo, $r, $keep, 1.0, $userId, 'توحيد سطر مكرر للصنف «' . $keep['item_name'] . '»', $vouchers, $D);
                    $re = $pdo->prepare("SELECT * FROM inventory WHERE id = ?"); $re->execute([$keep['id']]); $keep = $re->fetch(PDO::FETCH_ASSOC);
                    $n++;
                }
            }
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            error_log('invm_consolidate: ' . $e->getMessage());
        }
        return $n;
    }

    /** سطر الصنف في مخزن معيّن (يُنشأ برصيد صفر إن لم يوجد) */
    function invm_stock_row(PDO $pdo, int $itemId, int $branch, string $store): int {
        $m = invm_get($pdo, $itemId);
        if (!$m) throw new RuntimeException('الصنف غير موجود.');
        $s = $pdo->prepare("SELECT id FROM inventory WHERE master_id = ? AND branch_id = ? AND inventory_type = ? ORDER BY id LIMIT 1"); $s->execute([$itemId, $branch, $store]);
        if ($id = $s->fetchColumn()) return (int)$id;
        $pdo->prepare("INSERT INTO inventory (branch_id, item_name, inventory_type, main_category, sub_category, quantity, unit, min_limit, avg_unit_cost, master_id) VALUES (?, ?, ?, ?, ?, 0, ?, 0, 0, ?)")
            ->execute([$branch, $m['name_ar'], $store, $m['category'], $m['sub_category'], $m['base_unit'], $itemId]);
        return (int)$pdo->lastInsertId();
    }

    /** أرصدة صنف: [branch][store] => row */
    function invm_balances(PDO $pdo, int $itemId): array {
        $s = $pdo->prepare("SELECT * FROM inventory WHERE master_id = ? ORDER BY branch_id, inventory_type"); $s->execute([$itemId]);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['branch_id']][$r['inventory_type']] = $r;
        return $out;
    }

    /** رقم من خانة إدخال (يقبل الأرقام العربية والفاصلة العشرية العربية) */
    function invm_num_in($v): float {
        $s = strtr(trim((string)$v), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', ',' => '']);
        return is_numeric($s) ? (float)$s : 0.0;
    }

    /** رقم لخانة إدخال (بدون فاصلة آلاف) */
    function invm_num(float $q): string {
        $s = rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.');
        return ($s === '' || $s === '-0') ? '0' : $s;
    }

    function invm_fmt(float $q): string {
        $s = number_format($q, 3, '.', ',');
        return rtrim(rtrim($s, '0'), '.') ?: '0';
    }
}
