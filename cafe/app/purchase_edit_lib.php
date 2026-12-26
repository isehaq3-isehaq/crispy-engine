<?php
// ✏️ تعديل فاتورة مشتريات محفوظة: عكس أثرها القديم على المخزون والتكلفة ثم تطبيق البنود الجديدة، مع سجل تعديلات.
// يُستدعى من purchases.php. يحتاج inventory_lib.php.

if (!function_exists('pe_ensure')) {
    // أعمدة وجداول إضافية (خارج أي Transaction)
    function pe_ensure(PDO $pdo): void {
        static $done = false; if ($done) return; $done = true;
        $cols = function (string $t) use ($pdo): array {
            try { return array_column($pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC), 'Field'); } catch (\Throwable $e) { return []; }
        };
        $pc = $cols('purchases');
        if ($pc) {
            if (!in_array('branch_id', $pc, true)) {
                try {
                    $pdo->exec("ALTER TABLE purchases ADD COLUMN branch_id INT NOT NULL DEFAULT 1");
                    // الفواتير السابقة: الفرع من حركة التوريد المرتبطة بها
                    $pdo->exec("UPDATE purchases p SET branch_id = COALESCE((SELECT m.branch_id FROM inventory_movements m WHERE m.movement_type = 'purchase' AND m.note LIKE CONCAT('%#', p.id) ORDER BY m.id LIMIT 1), 1)");
                } catch (\Throwable $e) { error_log('pe_ensure branch: ' . $e->getMessage()); }
            }
            if (!in_array('voucher_no', $pc, true)) { try { $pdo->exec("ALTER TABLE purchases ADD COLUMN voucher_no VARCHAR(40) NULL"); } catch (\Throwable $e) {} }
            if (!in_array('edited_at', $pc, true)) { try { $pdo->exec("ALTER TABLE purchases ADD COLUMN edited_at DATETIME NULL, ADD COLUMN edited_by INT NULL"); } catch (\Throwable $e) {} }
        }
        $ic = $cols('purchase_items');
        if ($ic && !in_array('inv_item_id', $ic, true)) { try { $pdo->exec("ALTER TABLE purchase_items ADD COLUMN inv_item_id INT NULL"); } catch (\Throwable $e) {} }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_edits (
                id INT AUTO_INCREMENT PRIMARY KEY,
                purchase_id INT NOT NULL,
                edited_by INT NULL,
                editor_name VARCHAR(150) NULL,
                before_json MEDIUMTEXT,
                after_json MEDIUMTEXT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX (purchase_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) {}
        try { $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_payments (id INT AUTO_INCREMENT PRIMARY KEY, purchase_id INT NOT NULL, amount_paid DECIMAL(10,3) NOT NULL, paid_by INT NULL, payment_date DATETIME NULL, bank_account_id INT NULL, payment_source VARCHAR(30) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (\Throwable $e) {}
    }

    function pe_paid_amount(PDO $pdo, int $id): float {
        try { $s = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM purchase_payments WHERE purchase_id = ?"); $s->execute([$id]); return (float)$s->fetchColumn(); }
        catch (\Throwable $e) { return 0.0; }
    }

    // الفاتورة كاملة للعرض في نموذج التعديل
    function pe_load(PDO $pdo, int $id): ?array {
        $s = $pdo->prepare("SELECT * FROM purchases WHERE id = ?"); $s->execute([$id]);
        $h = $s->fetch(PDO::FETCH_ASSOC);
        if (!$h) return null;
        $s = $pdo->prepare("SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY id"); $s->execute([$id]);
        $h['items'] = $s->fetchAll(PDO::FETCH_ASSOC);
        $h['paid'] = pe_paid_amount($pdo, $id);
        // الإجمالي الأصلي: total_amount يحمل المتبقي بعد سداد الدين
        $h['original_total'] = round((float)$h['total_amount'] + $h['paid'], 3);
        return $h;
    }

    // ربط بنود الفاتورة القديمة بأصناف المخزون (للفواتير المحفوظة قبل حفظ inv_item_id)
    function pe_resolve_old_lines(PDO $pdo, array $inv, int $branch): array {
        $mov = [];
        $s = $pdo->prepare("SELECT branch_id, item_id, item_name, qty FROM inventory_movements WHERE movement_type = 'purchase' AND note LIKE ? AND qty > 0 ORDER BY id");
        $s->execute(['%#' . (int)$inv['id']]);
        $mov = $s->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($inv['items'] as $it) {
            $q = (float)$it['consumption_qty'];
            $itemId = (int)($it['inv_item_id'] ?? 0); $br = $branch;
            if ($itemId <= 0) {
                foreach ($mov as $k => $m) {
                    if ($m['item_name'] === $it['item_name'] && abs((float)$m['qty'] - $q) < 0.0005) { $itemId = (int)$m['item_id']; $br = (int)$m['branch_id']; unset($mov[$k]); break; }
                }
            }
            if ($itemId <= 0 && $q > 0) {
                $f = $pdo->prepare("SELECT id, branch_id FROM inventory WHERE branch_id = ? AND item_name = ? AND inventory_type = 'main_hub' LIMIT 1");
                $f->execute([$branch, $it['item_name']]);
                if ($r = $f->fetch(PDO::FETCH_ASSOC)) { $itemId = (int)$r['id']; $br = (int)$r['branch_id']; }
            }
            $out[] = $it + ['_item_id' => $itemId, '_branch' => $br];
        }
        return $out;
    }

    // عكس أثر بنود فاتورة على المخزون والمتوسط المرجّح (داخل Transaction). يعيد رقم سند العكس.
    function pe_reverse_lines(PDO $pdo, array $before, int $oldBranch, int $who, string $note): string {
        $revVoucher = inv_next_voucher_no($pdo, $oldBranch, 'purchase');
        foreach (pe_resolve_old_lines($pdo, $before, $oldBranch) as $old) {
            $q = (float)$old['consumption_qty'];
            if ($q <= 0 || $old['_item_id'] <= 0) continue;
            $r = $pdo->prepare("SELECT id, branch_id, quantity, avg_unit_cost, unit FROM inventory WHERE id = ? FOR UPDATE"); $r->execute([$old['_item_id']]);
            $row = $r->fetch(PDO::FETCH_ASSOC);
            if (!$row) continue;
            $c = ((float)$old['price'] > 0) ? (float)$old['price'] / $q : 0;
            $Q = (float)$row['quantity']; $A = (float)$row['avg_unit_cost'];
            $nQ = $Q - $q;
            $nA = $A;
            if ($c > 0 && $Q > 0 && $nQ > 0.0005) { $nA = (($Q * $A) - ($q * $c)) / $nQ; if ($nA < 0) $nA = $A; }
            $pdo->prepare("UPDATE inventory SET quantity = ?, avg_unit_cost = ? WHERE id = ?")->execute([$nQ, $nA, $row['id']]);
            inv_log_movement($pdo, [
                'branch_id' => (int)$row['branch_id'], 'voucher_no' => $revVoucher, 'movement_type' => 'purchase',
                'item_id' => (int)$row['id'], 'item_name' => $old['item_name'], 'from_store' => 'main_hub', 'to_store' => null,
                'qty' => -$q, 'unit' => $row['unit'], 'unit_cost' => $c, 'balance_after' => $nQ,
                'note' => mb_substr($note, 0, 250), 'created_by' => $who,
            ]);
        }
        return $revVoucher;
    }

    // 🗑️ حذف فاتورة مشتريات: يُعكس أثرها على المخزون ثم تُحذف، ويبقى سجلها في purchase_edits
    function pe_delete(PDO $pdo, int $id, int $userId, string $userName = ''): array {
        try {
            $pdo->beginTransaction();
            $s = $pdo->prepare("SELECT id FROM purchases WHERE id = ? FOR UPDATE"); $s->execute([$id]);
            if (!$s->fetch()) { $pdo->rollBack(); return ['ok' => false, 'msg' => 'الفاتورة غير موجودة.']; }
            $before = pe_load($pdo, $id);
            if ((float)$before['paid'] > 0.0005) {
                $pdo->rollBack();
                return ['ok' => false, 'msg' => 'لا يمكن حذف الفاتورة: سُجّلت عليها دفعات سداد بمبلغ ' . number_format((float)$before['paid'], 3) . '. يمكنك تعديلها بدلاً من ذلك.'];
            }
            $rev = pe_reverse_lines($pdo, $before, (int)($before['branch_id'] ?? 1), $userId, mb_substr('حذف فاتورة ' . $before['supplier_name'] . ' #' . $id, 0, 250));
            $pdo->prepare("DELETE FROM purchase_items WHERE purchase_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM purchases WHERE id = ?")->execute([$id]);
            $pdo->prepare("INSERT INTO purchase_edits (purchase_id, edited_by, editor_name, before_json, after_json) VALUES (?, ?, ?, ?, ?)")
                ->execute([$id, $userId ?: null, mb_substr($userName, 0, 150), json_encode($before, JSON_UNESCAPED_UNICODE), json_encode(['deleted' => true, 'reverse_voucher' => $rev], JSON_UNESCAPED_UNICODE)]);
            $pdo->commit();
            return ['ok' => true, 'msg' => 'تم حذف الفاتورة #' . $id . ' (' . $before['supplier_name'] . ') وخصم كمياتها من المخزن (سند ' . $rev . ') 🗑️'];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Purchase delete #' . $id . ': ' . $e->getMessage());
            return ['ok' => false, 'msg' => 'تعذّر حذف الفاتورة، لم يتغير شيء.'];
        }
    }

    /**
     * $data: supplier_name, invoice_date, payment_method, total_amount, branch_id,
     *        items: [[name, qty, purchase_unit, unit, factor, item_type, price], ...]
     * يعيد ['ok'=>bool, 'msg'=>string]
     */
    function pe_update(PDO $pdo, int $id, array $data, int $userId, string $userName = ''): array {
        $supplier = trim((string)($data['supplier_name'] ?? ''));
        $date = (string)($data['invoice_date'] ?? '');
        if ($supplier === '') return ['ok' => false, 'msg' => 'اسم المورد حقل إلزامي.'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return ['ok' => false, 'msg' => 'تاريخ الفاتورة غير صالح.'];
        $newTotal = round(max(0, (float)($data['total_amount'] ?? 0)), 3);
        $method = (string)($data['payment_method'] ?? 'نقدي');
        if (!in_array($method, ['نقدي', 'فيزا', 'حوالة/شيك', 'دائن', 'بنكي', 'نقدي/مسدد'], true)) $method = 'نقدي';
        $branch = max(1, (int)($data['branch_id'] ?? 1));

        $lines = [];
        foreach ((array)($data['items'] ?? []) as $it) {
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '') continue;
            $qty = max(0, (float)($it['qty'] ?? 0));
            $factor = (float)($it['factor'] ?? 1); if ($factor <= 0) $factor = 1;
            $pu = trim((string)($it['purchase_unit'] ?? 'قطعة')) ?: 'قطعة';
            $unit = trim((string)($it['unit'] ?? 'جرام')) ?: 'جرام';
            $type = ($it['item_type'] ?? '') === 'reusable' ? 'reusable' : 'consumable';
            $lines[] = ['name' => mb_substr($name, 0, 150), 'qty' => $qty, 'purchase_unit' => mb_substr($pu, 0, 30), 'unit' => mb_substr($unit, 0, 30),
                        'factor' => $factor, 'item_type' => $type, 'price' => round(max(0, (float)($it['price'] ?? 0)), 3)];
        }
        if (!$lines) return ['ok' => false, 'msg' => 'لا بد من بند واحد على الأقل في الفاتورة.'];

        try {
            $pdo->beginTransaction();
            $s = $pdo->prepare("SELECT * FROM purchases WHERE id = ? FOR UPDATE"); $s->execute([$id]);
            if (!$s->fetch()) { $pdo->rollBack(); return ['ok' => false, 'msg' => 'الفاتورة غير موجودة.']; }
            $before = pe_load($pdo, $id);
            $oldBranch = (int)($before['branch_id'] ?? 1);
            $paid = (float)$before['paid'];
            $who = intval($userId);
            $noteTag = mb_substr('تعديل فاتورة ' . $supplier . ' #' . $id, 0, 250);

            // 1) عكس أثر البنود القديمة على المخزون والمتوسط المرجّح
            $revVoucher = pe_reverse_lines($pdo, $before, $oldBranch, $who, 'عكس بنود قبل ' . $noteTag);
            $pdo->prepare("DELETE FROM purchase_items WHERE purchase_id = ?")->execute([$id]);

            // 2) تطبيق البنود الجديدة على مخزن فرع الاستلام
            $newVoucher = inv_next_voucher_no($pdo, $branch, 'purchase');
            if ($newVoucher === $revVoucher) {
                // الرقم يُحسب من السندات المسجلة اليوم؛ نضمن رقماً مختلفاً عن سند العكس
                $newVoucher = preg_replace_callback('/(\d{4})$/', fn($m) => str_pad((string)((int)$m[1] + 1), 4, '0', STR_PAD_LEFT), $revVoucher);
            }
            $insItem = $pdo->prepare("INSERT INTO purchase_items (purchase_id, item_name, purchased_qty, purchase_unit, consumption_qty, unit, item_type, price, inv_item_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $mem = $pdo->prepare("INSERT INTO ai_inventory_memory (raw_item_name, mapped_purchase_unit, mapped_unit, conversion_factor, mapped_type) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE mapped_purchase_unit = VALUES(mapped_purchase_unit), mapped_unit = VALUES(mapped_unit), conversion_factor = VALUES(conversion_factor), mapped_type = VALUES(mapped_type)");
            foreach ($lines as $ln) {
                $cq = $ln['qty'] * $ln['factor'];
                $itemId = null;
                if ($cq > 0) {
                    // 🗂️ صنف المخزن الموحّد (اسم مورد مرتبط ← صنف) مع تحويل المعامل لوحدته.
                    // إن اختلفت الوحدة بلا تحويل معروف والصنف بلا رصيد بعد العكس، تُعدَّل وحدة الصنف (مثل: جرام ← كيلو).
                    $catT = $ln['item_type'] === 'consumable' ? 'food' : 'packaging';
                    if (function_exists('invm_purchase_target')) {
                        try { $tgt = invm_purchase_target($pdo, $ln['name'], '', $ln['unit'], $ln['factor'], $catT); }
                        catch (\RuntimeException $ue) {
                            $rm = invm_resolve($pdo, $ln['name']);
                            if (!$rm) throw $ue;
                            invm_update($pdo, (int)$rm['item']['id'], ['base_unit' => $ln['unit']] + $rm['item'], $who);
                            $tgt = invm_purchase_target($pdo, $ln['name'], '', $ln['unit'], $ln['factor'], $catT);
                        }
                        $ln['stock_name'] = $tgt['name']; $ln['unit'] = $tgt['unit']; $ln['factor'] = $tgt['factor']; $cq = $ln['qty'] * $ln['factor'];
                    } else {
                        $ln['stock_name'] = $ln['name'];
                    }
                    $mainCat = $ln['item_type'] === 'consumable' ? 'food' : 'packaging';
                    $subCat = $ln['item_type'] === 'consumable' ? 'dry' : '';
                    $uc = $ln['price'] > 0 ? $ln['price'] / $cq : 0;
                    $recv = inv_receive_stock($pdo, $branch, $ln['stock_name'], 'main_hub', $cq, $ln['unit'], $uc, $mainCat, $subCat);
                    $itemId = $recv['id'];
                    inv_log_movement($pdo, [
                        'branch_id' => $branch, 'voucher_no' => $newVoucher, 'movement_type' => 'purchase',
                        'item_id' => $recv['id'], 'item_name' => $ln['stock_name'], 'from_store' => null, 'to_store' => 'main_hub',
                        'qty' => $cq, 'unit' => $ln['unit'], 'unit_cost' => $uc, 'balance_after' => $recv['balance'],
                        'note' => $noteTag, 'created_by' => $who,
                    ]);
                }
                $insItem->execute([$id, $ln['name'], $ln['qty'], $ln['purchase_unit'], $cq, $ln['unit'], $ln['item_type'], $ln['price'], $itemId]);
                $mem->execute([$ln['name'], $ln['purchase_unit'], $ln['unit'], $ln['factor'], $ln['item_type']]);
            }

            // 3) رأس الفاتورة: إذا سُدد جزء من دين آجل، يبقى آجلاً ويُحسب المتبقي من الإجمالي الجديد
            if ($paid > 0.0005) {
                $remaining = round($newTotal - $paid, 3);
                if ($remaining <= 0.0005) { $method = 'نقدي/مسدد'; $stored = 0.0; } else { $method = 'دائن'; $stored = $remaining; }
            } else {
                if ($method === 'نقدي/مسدد') $method = 'نقدي';
                $stored = $newTotal;
            }
            $pdo->prepare("UPDATE purchases SET supplier_name = ?, invoice_date = ?, total_amount = ?, payment_method = ?, branch_id = ?, voucher_no = ?, edited_at = NOW(), edited_by = ? WHERE id = ?")
                ->execute([$supplier, $date, $stored, $method, $branch, $newVoucher, $who ?: null, $id]);

            $after = pe_load($pdo, $id);
            $pdo->prepare("INSERT INTO purchase_edits (purchase_id, edited_by, editor_name, before_json, after_json) VALUES (?, ?, ?, ?, ?)")
                ->execute([$id, $who ?: null, mb_substr($userName, 0, 150), json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($after, JSON_UNESCAPED_UNICODE)]);
            $pdo->commit();
            return ['ok' => true, 'msg' => 'تم حفظ تعديل الفاتورة #' . $id . ' وتصحيح المخزون والتكلفة (سند ' . $newVoucher . ') ✅'];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Purchase edit #' . $id . ': ' . $e->getMessage());
            return ['ok' => false, 'msg' => 'تعذّر حفظ التعديل، لم يتغير شيء.'];
        }
    }
}
