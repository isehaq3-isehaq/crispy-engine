<?php
// executive_dashboard.php
session_start();

// 🔒 التحقق الصارم من صلاحية المدير التنفيذي (executive) لحماية لوحة القيادة الكبرى
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'])) {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

if (file_exists('db.php')) {
    include_once 'db.php';
}
require_once __DIR__ . '/page_perm_lib.php';

$success_message = '';
$error_message = '';
$user_role = $_SESSION['role'] ?? 'executive';
$branch_id = $_SESSION['branch_id'] ?? 1;

// 🏗️ تأمين وتأسيس الجداول الرقابية وإعادة هيكلة الأعمدة لضمان عدم التعارض ودعم الخرائط
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS job_titles (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(100) NOT NULL UNIQUE,
            permissions TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS branches (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_name VARCHAR(100) NOT NULL UNIQUE,
            manager_phone VARCHAR(20),
            google_map_url TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🎯 معالجة أوتوماتيكية مأمونة لضمان وجود الأعمدة (بدون استخدام IF NOT EXISTS لضمان التوافق مع كافة إصدارات MySQL)
        try {
            $pdo->exec("ALTER TABLE branches CHANGE COLUMN name branch_name VARCHAR(100) NOT NULL;");
        } catch (\Exception $e) {
            try { $pdo->exec("ALTER TABLE branches ADD COLUMN branch_name VARCHAR(100) NOT NULL;"); } catch (\Exception $ex) {}
        }

        try { $pdo->exec("ALTER TABLE branches ADD COLUMN google_map_url TEXT NULL;"); } catch (\Exception $e) {}

        $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (
            setting_key VARCHAR(100) PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🎛️ إنشاء جدول رديف ومستقل لإدارة حالة ومواعيد عمل الفروع للطلبات الأونلاين
        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_online_statuses (
            branch_id INT PRIMARY KEY,
            is_active TINYINT(1) DEFAULT 1,
            auto_schedule TINYINT(1) DEFAULT 0,
            open_time TIME DEFAULT '06:00:00',
            close_time TIME DEFAULT '23:59:59'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        
        $pdo->exec("INSERT IGNORE INTO branch_online_statuses (branch_id) SELECT id FROM branches");

        // 🆕 [نوافذ زمنية متعددة] يدعم أكثر من فترة فتح/إغلاق باليوم الواحد لكل فرع (مثال: فترة صباحية + فترة مسائية مع إغلاق للظهيرة بينهما)
        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_online_schedule_windows (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            window_start TIME NOT NULL,
            window_end TIME NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🛡️ [ترحيل آمن] أي فرع لديه إعداد قديم (نافذة واحدة) ولم يُرحَّل بعد لجدول النوافذ المتعددة، يُرحَّل تلقائياً بدون فقدان أي بيانات
        $stmtMigrate = $pdo->query("SELECT branch_id, open_time, close_time FROM branch_online_statuses os 
                                    WHERE NOT EXISTS (SELECT 1 FROM branch_online_schedule_windows w WHERE w.branch_id = os.branch_id)");
        $legacyRows = $stmtMigrate->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($legacyRows)) {
            $stmtInsWindow = $pdo->prepare("INSERT INTO branch_online_schedule_windows (branch_id, window_start, window_end, sort_order) VALUES (?, ?, ?, 0)");
            foreach ($legacyRows as $lr) {
                $stmtInsWindow->execute([$lr['branch_id'], $lr['open_time'] ?? '06:00:00', $lr['close_time'] ?? '23:59:59']);
            }
        }

        // تأمين إعداد مفتاح التشغيل للطلبات الأونلاين العام
        $chkToggle = $pdo->query("SELECT COUNT(*) FROM system_settings WHERE setting_key = 'online_orders_active'")->fetchColumn();
        if ($chkToggle == 0) {
            $pdo->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('online_orders_active', '1')");
        }
    } catch (\Exception $e) {
        error_log("Database Schema Error: " . $e->getMessage());
    }
}

// 🛡️ معالجة عمليات POST مع فحص أمني لـ CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error_message = 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.';
    } else {
        
        // 1. ⚡ معالجة تبديل وتحديث حالة الأونلاين للفروع والجدولة الزمنية (تدعم عدة نوافذ زمنية باليوم الواحد)
        if (isset($_POST['action_update_online_settings'])) {
            $target_branch = intval($_POST['target_branch'] ?? 0);
            $is_active = intval($_POST['is_active'] ?? 1);
            $auto_schedule = intval($_POST['auto_schedule'] ?? 0);

            // 🆕 [نوافذ زمنية متعددة] استقبال مصفوفة من فترات (من - إلى)، مع تجاهل أي صف فارغ أو غير مكتمل
            $raw_starts = $_POST['window_start'] ?? [];
            $raw_ends   = $_POST['window_end'] ?? [];
            $clean_windows = [];
            for ($i = 0; $i < count($raw_starts); $i++) {
                $ws = trim($raw_starts[$i] ?? '');
                $we = trim($raw_ends[$i] ?? '');
                if (!empty($ws) && !empty($we)) {
                    $clean_windows[] = [$ws, $we];
                }
            }
            // احتياط: لو فُعِّلت الجدولة التلقائية بدون أي نافذة زمنية مُدخَلة، نستخدم نافذة افتراضية كاملة اليوم بدل حالة غير معرَّفة
            if ($auto_schedule && empty($clean_windows)) {
                $clean_windows[] = ['00:00', '23:59'];
            }

            try {
                if (isset($pdo)) {
                    $target_branch_ids = [];
                    if ($target_branch === 0) {
                        $stmtAllB = $pdo->query("SELECT id FROM branches");
                        $target_branch_ids = array_column($stmtAllB->fetchAll(PDO::FETCH_ASSOC), 'id');
                    } else {
                        $target_branch_ids = [$target_branch];
                    }

                    $pdo->beginTransaction();
                    foreach ($target_branch_ids as $bId) {
                        $stmt = $pdo->prepare("INSERT INTO branch_online_statuses (branch_id, is_active, auto_schedule) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE is_active = ?, auto_schedule = ?");
                        $stmt->execute([$bId, $is_active, $auto_schedule, $is_active, $auto_schedule]);

                        // 🆕 استبدال كل النوافذ الزمنية القديمة لهذا الفرع بالمجموعة الجديدة المُدخَلة بالكامل
                        $pdo->prepare("DELETE FROM branch_online_schedule_windows WHERE branch_id = ?")->execute([$bId]);
                        if (!empty($clean_windows)) {
                            $stmtInsW = $pdo->prepare("INSERT INTO branch_online_schedule_windows (branch_id, window_start, window_end, sort_order) VALUES (?, ?, ?, ?)");
                            foreach ($clean_windows as $idx => $win) {
                                $stmtInsW->execute([$bId, $win[0], $win[1], $idx]);
                            }
                        }
                    }
                    $pdo->commit();

                    $success_message = ($target_branch === 0)
                        ? '🎉 تم تطبيق إعدادات الطلبات الأونلاين والجدولة على كافة الفروع بنجاح!'
                        : '🎉 تم تحديث حالة الأونلاين والجدولة الزمنية للفرع المختار بنجاح!';
                }
            } catch (\Exception $e) {
                if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
                error_log("Online Settings Error: " . $e->getMessage());
                $error_message = 'حدث خطأ في النظام أثناء تحديث إعدادات الأونلاين.';
            }
        }

        // 2. 🛠️ معالجة إضافة وتعديل المسميات الوظيفية وصلاحياتها
        if (isset($_POST['add_job_title'])) {
            $job_title = trim($_POST['job_title'] ?? '');
            $permsIn = array_values(array_filter((array)($_POST['perms'] ?? []), 'is_string'));
            if ($user_role !== 'executive') {
                // 🔐 صلاحيات الصفحات يمنحها المدير التنفيذي فقط: نحافظ على ما هو محفوظ ونتجاهل المُرسل
                $permsIn = array_values(array_filter($permsIn, fn($x) => strncmp($x, 'page:', 5) !== 0 && strncmp($x, 'act:', 4) !== 0));
                try {
                    $stOld = $pdo->prepare("SELECT permissions FROM job_titles WHERE title = ?"); $stOld->execute([trim($_POST['job_title'] ?? '')]);
                    foreach ((array)json_decode((string)$stOld->fetchColumn(), true) as $x) if (is_string($x) && (strncmp($x, 'page:', 5) === 0 || strncmp($x, 'act:', 4) === 0)) $permsIn[] = $x;
                } catch (\Exception $e) {}
            } else {
                $permsIn = array_values(array_filter($permsIn, fn($x) => (strncmp($x, 'page:', 5) !== 0 || isset(CAFE_PAGE_PERMS[substr($x, 5)])) && (strncmp($x, 'act:', 4) !== 0 || isset(CAFE_ACTION_PERMS[substr($x, 4)]))));
            }
            $permissions = json_encode(array_values(array_unique($permsIn)), JSON_UNESCAPED_UNICODE);

            if (empty($job_title)) {
                $error_message = 'الرجاء كتابة المسمى الوظيفي أولاً.';
            } else {
                try {
                    if (isset($pdo)) {
                        $stmt = $pdo->prepare("INSERT INTO job_titles (title, permissions) VALUES (?, ?) ON DUPLICATE KEY UPDATE permissions = ?");
                        $stmt->execute([$job_title, $permissions, $permissions]);
                        $success_message = 'تم حفظ وتحديث المسمى الوظيفي وصلاحياته المربوطة بنجاح! 🎯';
                    }
                } catch (\PDOException $e) {
                    error_log("Job Title Error: " . $e->getMessage());
                    $error_message = 'حدث خطأ تشغيلي في النظام أثناء حفظ المسمى الوظيفي.';
                }
            }
        }

        // 2-ب. 👤 ربط حساب موظف بمسمى وظيفي (لتسري عليه صلاحيات الصفحات) — للمدير التنفيذي فقط
        if (isset($_POST['assign_job_title']) && $user_role === 'executive' && isset($pdo)) {
            $aUid = (int)($_POST['assign_user_id'] ?? 0);
            $aTitle = trim((string)($_POST['assign_title'] ?? ''));
            try {
                $okTitle = $pdo->prepare("SELECT COUNT(*) FROM job_titles WHERE title = ?"); $okTitle->execute([$aTitle]);
                if ($aUid > 0 && $aTitle !== '' && (int)$okTitle->fetchColumn() > 0) {
                    $pdo->prepare("UPDATE users SET job_title = ? WHERE id = ? AND role <> 'executive'")->execute([$aTitle, $aUid]);
                    $success_message = 'تم ربط الموظف بالمسمى «' . htmlspecialchars($aTitle) . '» وتسري صلاحياته فوراً ✅';
                } else {
                    $error_message = 'اختر موظفاً ومسمى وظيفياً محفوظاً.';
                }
            } catch (\PDOException $e) { error_log('Assign title: ' . $e->getMessage()); $error_message = 'تعذّر ربط الموظف بالمسمى.'; }
        }

        // 3. 🏢 معالجة إضافة وتعديل فروع المقهى ورابط موقع الخريطة
        if (isset($_POST['add_branch'])) {
            $branch_id_edit = intval($_POST['branch_id_edit'] ?? 0);
            $branch_name    = trim($_POST['branch_name'] ?? '');
            
            // تطبيع وتنظيف رقم الهاتف (الأرقام فقط)
            $manager_phone  = preg_replace('/[^0-9]/', '', $_POST['manager_phone'] ?? '');
            $google_map_url = trim($_POST['google_map_url'] ?? '');

            if (empty($branch_name) || empty($manager_phone)) {
                $error_message = 'الرجاء إدخال اسم الفرع ورقم جوال المدير المسؤول بصورة صحيحة.';
            } elseif (!empty($google_map_url) && !filter_var($google_map_url, FILTER_VALIDATE_URL)) {
                $error_message = 'الرابط المدخل لموقع خريطة جوجل غير صالح.';
            } else {
                try {
                    if (isset($pdo)) {
                        if ($branch_id_edit > 0) {
                            $stmt = $pdo->prepare("UPDATE branches SET branch_name = ?, manager_phone = ?, google_map_url = ? WHERE id = ?");
                            $stmt->execute([$branch_name, $manager_phone, $google_map_url, $branch_id_edit]);
                            $success_message = 'تم تحديث وحفظ بيانات الفرع والموقع الجغرافي بنجاح! 🔄🗺️';
                        } else {
                            $stmt = $pdo->prepare("INSERT INTO branches (branch_name, manager_phone, google_map_url) VALUES (?, ?, ?)");
                            $stmt->execute([$branch_name, $manager_phone, $google_map_url]);
                            $pdo->exec("INSERT IGNORE INTO branch_online_statuses (branch_id) SELECT id FROM branches");
                            $success_message = 'تم تأسيس الفرع الجديد لـ شاي سيّار وتثبيت موقع الخريطة بنجاح! 🏢✨';
                        }
                    }
                } catch (\PDOException $e) {
                    error_log("Branch Form Error: " . $e->getMessage());
                    $error_message = 'حدث خطأ في النظام أثناء حفظ بيانات الفرع.';
                }
            }
        }
    }
}

// 📊 جلب البيانات الرقابية والحالة الحية من قاعدة البيانات
$jobs = [];
$branches = [];
$branch_statuses = [];
$active_offers_summary = [];

if (isset($pdo)) {
    try {
        $stmt = $pdo->query("SELECT * FROM job_titles ORDER BY id DESC");
        if ($stmt) { $jobs = $stmt->fetchAll(PDO::FETCH_ASSOC); }
        $perm_users = [];
        if ($user_role === 'executive') {
            try { $perm_users = $pdo->query("SELECT id, username, full_name, role, job_title FROM users WHERE role <> 'executive' AND (active = 1 OR active IS NULL) ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC); } catch (\Exception $e) {}
        }
        
        $stmt2 = $pdo->query("SELECT * FROM branches ORDER BY id ASC");
        if ($stmt2) { $branches = $stmt2->fetchAll(PDO::FETCH_ASSOC); }

        $stmtBs = $pdo->query("SELECT b.id, b.branch_name, os.is_active, os.auto_schedule 
                               FROM branches b 
                               LEFT JOIN branch_online_statuses os ON b.id = os.branch_id 
                               ORDER BY b.id ASC");
        if ($stmtBs) { $branch_statuses = $stmtBs->fetchAll(PDO::FETCH_ASSOC); }

        // 🆕 [نوافذ زمنية متعددة] جلب كل النوافذ مجمَّعة حسب الفرع لعرضها بجدول الحالة
        $branch_schedule_windows = [];
        $stmtWindows = $pdo->query("SELECT * FROM branch_online_schedule_windows ORDER BY branch_id ASC, sort_order ASC");
        foreach ($stmtWindows->fetchAll(PDO::FETCH_ASSOC) as $w) {
            $branch_schedule_windows[$w['branch_id']][] = $w;
        }

        $stmtOffers = $pdo->query("SELECT o.*, COALESCE(b.branch_name, 'كافة الفروع') AS branch_name FROM system_offers o LEFT JOIN branches b ON o.branch_id = b.id WHERE o.status = 'active' ORDER BY o.id DESC");
        if ($stmtOffers) { $active_offers_summary = $stmtOffers->fetchAll(PDO::FETCH_ASSOC); }

    } catch (\Exception $e) {
        error_log("Dashboard Fetch Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>شاي سيّار - لوحة المدير التنفيذي الكبرى</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --bg-outer: #0E121A; --bg-main: #EFEBE3; --bg-card: #FFFFFF;
            --primary-red: #B82929; --success-green: #0F754C; --primary-orange: #D97706; --primary-blue: #1D4ED8;
            --text-dark: #222222; --text-muted: #666666; --border-color: #E2E8F0;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--bg-outer); min-height: 100vh; overflow-x: hidden; position: relative; transition: all 0.4s ease; }
        
        .main-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; overflow-x: hidden !important; }
        
        .sys-sidebar {
            position: fixed !important; top: 0; right: -240px !important; left: auto !important; bottom: 0; width: 240px; z-index: 99999 !important;
            transition: right 0.4s cubic-bezier(0.4, 0, 0.2, 1) !important; box-shadow: -5px 0 25px rgba(0,0,0,0.3);
        }
        body.sidebar-show .sys-sidebar { right: 0 !important; }

        .dashboard-container { 
            background-color: var(--bg-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0;
        }
        @media (min-width: 992px) { 
            body.sidebar-show .dashboard-container { right: 240px; width: calc(100% - 240px); } 
        }
        
        .header-zone { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        .header-title-wrapper { display: inline-flex; align-items: center; gap: 12px; }
        .logo-text { color: var(--primary-red); font-size: 24px; font-weight: 700; margin: 0; }
        
        .cup-toggle-btn { width: 44px !important; height: 44px !important; min-width: 44px !important; max-width: 44px !important; display: inline-flex !important; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); transition: all 0.3s; z-index: 100000; border: 1px solid rgba(184, 41, 41, 0.15); padding: 0; margin: 0; }
        .cup-toggle-btn:hover { background: rgba(184, 41, 41, 0.15); transform: scale(1.05); }
        .cup-toggle-btn img { width: 24px !important; height: 24px !important; object-fit: contain; }

        .admin-info { text-align: left; }
        .admin-info h3 { font-size: 14px; color: var(--text-dark); font-weight: 700; }
        .admin-info p { font-size: 11px; color: var(--primary-red); font-weight: bold; margin-top: 2px; }

        .section-card { background-color: var(--bg-card); border-radius: 16px; padding: 22px; box-shadow: 0 4px 15px rgba(0,0,0,0.04); margin-bottom: 25px; border: 1px solid var(--border-color); }
        .section-title { font-size: 14px; font-weight: 700; color: var(--primary-red); margin-bottom: 18px; display: flex; align-items: center; gap: 8px; border-bottom: 1px dashed #E2E8F0; padding-bottom: 8px; }

        .alert-box { padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; font-size: 13px; font-weight: bold; text-align: center; display: flex; align-items: center; justify-content: center; gap: 8px; }
        .alert-success { background-color: #D1FAE5; color: var(--success-green); border: 1px solid #A7F3D0; }
        .alert-error { background-color: #FEE2E2; color: var(--primary-red); border: 1px solid #FCA5A5; }

        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 15px; margin-bottom: 15px; }
        .form-group { display: flex; flex-direction: column; gap: 5px; width: 100%; }
        .form-group label { font-size: 13px; font-weight: 700; color: var(--text-dark); }
        .form-group input, .form-group select { width: 100%; padding: 11px; border: 1px solid #CBD5E0; border-radius: 8px; font-size: 13px; font-weight:bold; outline: none; background-color: white; color: var(--text-dark); }
        .form-group input:focus, .form-group select:focus { border-color: var(--primary-red); }

        .permissions-header { font-size: 13px; font-weight: 700; color: var(--text-dark); margin-top: 15px; margin-bottom: 10px; }
        .permissions-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 18px; }
        .perm-item { background: #FAF8F4; padding: 10px 12px; border-radius: 8px; display: flex; align-items: center; gap: 8px; cursor: pointer; border: 1px solid var(--border-color); user-select: none; transition: background 0.2s; }
        .perm-item:hover { background: #F1ECE4; }
        .perm-item input { width: 16px; height: 16px; accent-color: var(--primary-red); cursor: pointer; }
        .perm-item span { font-size: 13px; font-weight: bold; color: var(--text-dark); }
        
        .btn-submit { background-color: var(--primary-red); color: white; border: none; padding: 11px 22px; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: background 0.3s; }
        .btn-submit:hover { background-color: #962020; }

        .btn-edit-inline { background-color: var(--primary-orange); color: white; border: none; padding: 5px 12px; border-radius: 6px; font-size: 11px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; box-shadow: 0 2px 6px rgba(219, 122, 6, 0.15); transition: transform 0.2s; }
        .btn-edit-inline:hover { transform: scale(1.03); background-color: #C26206; }

        .table-responsive { width: 100%; overflow-x: auto; border: 1px solid var(--border-color); border-radius: 10px; margin-top: 15px; background: white; -webkit-overflow-scrolling: touch; }
        table { width: 100%; border-collapse: collapse; text-align: right; font-size: 13px; min-width: 700px; }
        th { background-color: #F1ECE4; color: var(--text-dark); padding: 14px 12px; font-weight: 700; border-bottom: 2px solid var(--border-color); }
        td { padding: 12px; border-bottom: 1px solid var(--border-color); color: var(--text-dark); vertical-align: middle; }
        tr:hover { background-color: #FAF8F4; }
        .pp-assign-list { display: flex; flex-direction: column; gap: 8px; }
        .pp-assign-row { display: grid; grid-template-columns: 1fr minmax(120px, 180px) auto; gap: 8px; align-items: center; background: #FAF8F4; border: 1px solid var(--border-color); border-radius: 8px; padding: 8px 10px; margin: 0; }
        .pp-assign-name { min-width: 0; display: flex; flex-direction: column; font-size: 13px; }
        .pp-assign-name small { color: var(--text-muted); font-size: 11px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pp-assign-row select { width: 100%; min-width: 0; padding: 7px; border: 1px solid #CBD5E0; border-radius: 6px; font-size: 12px; font-weight: bold; }
        @media (max-width: 480px) { .pp-assign-row { grid-template-columns: 1fr auto; } .pp-assign-name { grid-column: 1 / -1; } }
        .badge-perm { background: #E2E8F0; color: var(--text-dark); padding: 3px 7px; border-radius: 6px; font-size: 11px; margin-left: 4px; font-weight: bold; display: inline-block; border: 1px solid #CBD5E0; }
        .btn-map-link { background: #EFF6FF; color: var(--primary-blue); text-decoration: none; padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: bold; border: 1px solid #BFDBFE; display: inline-flex; align-items: center; gap: 4px; }
    </style>
</head>
<body>

<div class="main-wrapper" id="appWrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="dashboard-container">
        <div class="header-zone">
            <div class="header-title-wrapper">
                <div class="cup-toggle-btn" id="cupToggle" title="اضغط لإزاحة القائمة الجانبية">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="الشعار">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill"></i>
                    <?php endif; ?>
                </div>
                <h1 class="logo-text">شاي سيّار</h1>
            </div>
            <div class="admin-info">
                <h3>أهلاً بك، المستشار الإداري لـ <?php echo htmlspecialchars($_SESSION['user_name']); ?> 👋</h3>
                <p>لوحة التحكم والقيادة التنفيذية العليا</p>
            </div>
        </div>

        <?php if (!empty($success_message)): ?>
            <div class="alert-box alert-success"><i class="bi bi-check-circle-fill"></i> <?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>
        <?php if (!empty($error_message)): ?>
            <div class="alert-box alert-error"><i class="bi bi-exclamation-octagon-fill"></i> <?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <!-- 🎛️ قسم التحكم المباشر بالطلبات الأونلاين والجدولة -->
        <div class="section-card" style="border: 2px solid var(--primary-blue);">
            <h2 class="section-title"><i class="bi bi-globe2"></i> تحكم بوابة الطلبات الأونلاين (يدوي / مجدول)</h2>
            <form method="POST" action="executive_dashboard.php">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="action_update_online_settings" value="1">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>اختر الفرع المستهدف</label>
                        <select name="target_branch" required>
                            <option value="0">🌐 تطبيق الإعداد على كافة الفروع</option>
                            <?php foreach ($branches as $b): ?>
                                <option value="<?php echo $b['id']; ?>">📍 <?php echo htmlspecialchars($b['branch_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>حالة الاستقبال والتشغيل</label>
                        <select name="is_active">
                            <option value="1">🟢 مفعل (مفتوح لاستقبال الطلبات)</option>
                            <option value="0">🔴 متوقف (مغلق ومخفي عن الزبائن)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>الجدولة التلقائية بالوقت</label>
                        <select name="auto_schedule" id="autoScheduleSelect" onchange="toggleTimeFields(this.value)">
                            <option value="0">❌ تعطيل (الفرع يعتمد على الحالة اليدوية فقط)</option>
                            <option value="1">✅ تفعيل (تفتح وتغلق البوابة آلياً حسب الوقت)</option>
                        </select>
                    </div>
                </div>
                
                <div class="form-grid" id="timeFieldsZone" style="display:none; background:#F8FAFC; padding:15px; border-radius:8px; border:1px dashed #CBD5E1; grid-column: 1 / -1;">
                    <div style="grid-column: 1 / -1;">
                        <label style="font-weight:bold; display:block; margin-bottom:10px;"><i class="bi bi-clock-history"></i> النوافذ الزمنية للفتح (يمكن إضافة أكثر من فترة، مثلاً: فتح صباحي وآخر مسائي مع إغلاق للظهيرة بينهما)</label>
                        <div id="scheduleWindowsContainer"></div>
                        <button type="button" onclick="addScheduleWindowRow()" style="background:var(--primary-blue); color:white; border:none; padding:8px 16px; border-radius:6px; font-size:12px; font-weight:bold; cursor:pointer; margin-top:8px;">
                            <i class="bi bi-plus-circle-fill"></i> إضافة نافذة زمنية أخرى
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn-submit" style="margin-top:10px; background:var(--primary-blue);">
                    <i class="bi bi-check-circle-fill"></i> حفظ وتطبيق إعدادات الأونلاين
                </button>
            </form>

            <!-- 📋 جدول عرض الحالات الحالية والمجدولة للفروع -->
            <div class="table-responsive" style="margin-top:20px; box-shadow:none;">
                <table>
                    <thead style="background:#F1F5F9;">
                        <tr>
                            <th>الفرع</th>
                            <th>حالة بوابة الأونلاين</th>
                            <th>الجدولة الزمنية (Auto)</th>
                            <th>النوافذ الزمنية المجدولة</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($branch_statuses as $bs): ?>
                            <tr>
                                <td><strong>📍 <?php echo htmlspecialchars($bs['branch_name']); ?></strong></td>
                                <td>
                                    <?php if ($bs['is_active'] ?? 1): ?>
                                        <span style="color:var(--success-green); font-weight:bold;">🟢 مفعل (مفتوح)</span>
                                    <?php else: ?>
                                        <span style="color:var(--primary-red); font-weight:bold;">🔴 متوقف (مغلق)</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($bs['auto_schedule'] ?? 0): ?>
                                        <span style="background:#E0E7FF; color:#3730A3; padding:4px 8px; border-radius:6px; font-size:11px; font-weight:bold;">✅ مفعّلة تعمل للفرع</span>
                                    <?php else: ?>
                                        <span style="background:#FEE2E2; color:#991B1B; padding:4px 8px; border-radius:6px; font-size:11px; font-weight:bold;">❌ يدوية فقط</span>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size:12px; font-weight:bold; direction:ltr; text-align:right;">
                                    <?php if ($bs['auto_schedule'] ?? 0): 
                                        $winsForBranch = $branch_schedule_windows[$bs['id']] ?? [];
                                        if (empty($winsForBranch)) { echo '---'; }
                                        else {
                                            $winStrs = array_map(function($w) {
                                                return date('h:i A', strtotime($w['window_start'])) . ' - ' . date('h:i A', strtotime($w['window_end']));
                                            }, $winsForBranch);
                                            echo implode('<br>', $winStrs);
                                        }
                                    else: echo '---'; endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 🏷️ قسم العروض والتخفيضات النشطة -->
        <div class="section-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px; border-bottom:1px dashed #E2E8F0; padding-bottom:8px;">
                <h2 class="section-title" style="margin-bottom:0; border:none; padding:0;"><i class="bi bi-tags-fill"></i> العروض والتخفيضات المعتمدة حالياً بالفروع</h2>
                <a href="offers.php" style="background:var(--primary-red); color:white; text-decoration:none; padding:6px 14px; border-radius:8px; font-size:12px; font-weight:bold;"><i class="bi bi-gear-fill"></i> إدارة العروض الكاملة</a>
            </div>

            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>عنوان العرض والتخفيض</th>
                            <th>الفرع المخصص</th>
                            <th>نسبة الخصم</th>
                            <th>نطاق الصلاحية والوقت</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($active_offers_summary)): ?>
                            <tr><td colspan="4" style="text-align:center; color:var(--text-muted); padding:20px;">لا توجد عروض نشطة حالياً بالفروع.</td></tr>
                        <?php else: ?>
                            <?php foreach ($active_offers_summary as $off): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($off['offer_title']); ?></strong></td>
                                    <td><span style="color:var(--success-green); font-weight:bold;">📍 <?php echo htmlspecialchars($off['branch_name']); ?></span></td>
                                    <td><span style="color:var(--primary-red); font-weight:bold;"><?php echo number_format($off['discount_percentage'], 2); ?>%</span></td>
                                    <td style="font-size:11px;">
                                        من: <?php echo $off['start_datetime'] ? date('Y/m/d H:i', strtotime($off['start_datetime'])) : 'فوراً'; ?> <br>
                                        إلى: <?php echo $off['end_datetime'] ? date('Y/m/d H:i', strtotime($off['end_datetime'])) : 'مفتوح'; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="section-card">
            <h2 class="section-title"><i class="bi bi-person-gear"></i> إدارة المسميات الوظيفية وتحديد صلاحيات طواقم المقهى</h2>
            <form method="POST" action="executive_dashboard.php" id="jobTitleFormMaster">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <div class="form-grid">
                    <div class="form-group">
                        <label>المسمى الوظيفي المراد إدخاله أو تحديثه</label>
                        <input type="text" name="job_title" id="jobTitleInputFieldName" placeholder="مثال: كاشير، معد شاي، مشرف فرع" required>
                    </div>
                </div>

                <h3 class="permissions-header">🔒 حدد الصلاحيات الممنوحة لهذا المسمى بدقة:</h3>
                <div class="permissions-grid">
                    <label class="perm-item">
                        <input type="checkbox" name="perms[]" class="job-perm-checkbox-item" value="view_orders">
                        <span>رؤية الطلبات</span>
                    </label>
                    <label class="perm-item">
                        <input type="checkbox" name="perms[]" class="job-perm-checkbox-item" value="create_orders">
                        <span>إدراج المبيعات والـ POS</span>
                    </label>
                    <label class="perm-item">
                        <input type="checkbox" name="perms[]" class="job-perm-checkbox-item" value="manage_kitchen">
                        <span>التحكم في المطبخ والوردية</span>
                    </label>
                    <label class="perm-item">
                        <input type="checkbox" name="perms[]" class="job-perm-checkbox-item" value="manage_drinks">
                        <span>إدارة طاولة المشروبات</span>
                    </label>
                    <label class="perm-item">
                        <input type="checkbox" name="perms[]" class="job-perm-checkbox-item" value="view_reports">
                        <span>الاطلاع على التقارير المالية</span>
                    </label>
                </div>

                <?php if ($user_role === 'executive'): ?>
                <h3 class="permissions-header">📄 الصفحات المسموح بفتحها لهذا المسمى (مثل المحاسب أو الخازن):</h3>
                <p style="font-size:11px; color:var(--text-muted); margin:-4px 0 10px;">تضيف هذه الصفحات للموظف المربوط بالمسمى، وتظهر له في القائمة الجانبية. يرى الموظف بيانات فرعه فقط، ويبقى إصدار الإغلاق اليومي حصرياً لمدير الفرع والمدير التنفيذي.</p>
                <?php $pp_groups = []; foreach (CAFE_PAGE_PERMS as $pk => $pv) $pp_groups[$pv[3]][$pk] = $pv; ?>
                <?php foreach ($pp_groups as $gName => $gItems): ?>
                    <div style="font-size:12px; font-weight:800; color:var(--primary-red); margin:6px 0;">▸ <?php echo htmlspecialchars($gName); ?></div>
                    <div class="permissions-grid">
                        <?php foreach ($gItems as $pk => $pv): ?>
                        <label class="perm-item">
                            <input type="checkbox" name="perms[]" class="job-perm-checkbox-item" value="page:<?php echo $pk; ?>">
                            <span><i class="bi <?php echo $pv[2]; ?>"></i> <?php echo htmlspecialchars($pv[0]); ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                    <div style="font-size:12px; font-weight:800; color:var(--primary-red); margin:6px 0;">▸ صلاحيات تعديل خاصة</div>
                    <div class="permissions-grid">
                        <?php foreach (CAFE_ACTION_PERMS as $ak => $av): ?>
                        <label class="perm-item">
                            <input type="checkbox" name="perms[]" class="job-perm-checkbox-item" value="act:<?php echo $ak; ?>">
                            <span><i class="bi <?php echo strpos($ak, 'delete') !== false ? 'bi-trash3' : 'bi-pencil-square'; ?>"></i> <?php echo htmlspecialchars($av[0]); ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <button type="submit" name="add_job_title" id="jobSubmitFormBtn" class="btn-submit">
                    <span id="jobBtnTextSpanZone">حفظ المسمى التنظيمي والصلاحيات</span>
                    <i class="bi bi-shield-check"></i>
                </button>
            </form>

            <?php if (!empty($jobs)): ?>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>المسمى الوظيفي</th>
                                <th>الصلاحيات الحالية للسيرفر للفرع</th>
                                <th style="text-align: center; width: 120px;">الإجراء</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($jobs as $job): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($job['title']); ?></strong></td>
                                    <td>
                                        <?php 
                                        $perms_arr = json_decode($job['permissions'], true);
                                        if(!empty($perms_arr)) {
                                            $perm_labels_ar = ['view_orders' => 'رؤية الطلبات', 'create_orders' => 'المبيعات والـ POS', 'manage_kitchen' => 'المطبخ والوردية', 'manage_drinks' => 'طاولة المشروبات', 'view_reports' => 'التقارير المالية'];
                                            foreach($perms_arr as $p) {
                                                $lbl = $perm_labels_ar[$p] ?? ((strncmp((string)$p, 'page:', 5) === 0 && isset(CAFE_PAGE_PERMS[substr($p, 5)])) ? '📄 ' . CAFE_PAGE_PERMS[substr($p, 5)][0] : ((strncmp((string)$p, 'act:', 4) === 0 && isset(CAFE_ACTION_PERMS[substr($p, 4)])) ? (strpos((string)$p, 'delete') !== false ? '🗑️ ' : '✏️ ') . CAFE_ACTION_PERMS[substr($p, 4)][0] : $p));
                                                echo '<span class="badge-perm">' . htmlspecialchars($lbl) . '</span>';
                                            }
                                        } else {
                                            echo '<span style="color:var(--text-muted); font-style:italic;">لا توجد صلاحيات معتمدة</span>';
                                        }
                                        ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <button type="button" class="btn-edit-inline" 
                                                onclick="loadJobTitleDataToForm('<?php echo htmlspecialchars(addslashes($job['title'])); ?>', '<?php echo htmlspecialchars(addslashes($job['permissions'])); ?>')">
                                            <i class="bi bi-pencil-square"></i> تعديل
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($user_role === 'executive' && !empty($jobs) && !empty($perm_users)): ?>
            <h3 class="permissions-header" style="margin-top:22px;">👤 ربط حسابات الموظفين بالمسميات (تسري الصلاحيات فوراً):</h3>
            <div class="pp-assign-list">
                <?php $job_titles_list = array_column($jobs, 'title'); $role_ar = ['cashier' => 'كاشير', 'branch_manager' => 'مدير فرع', 'kitchen_staff' => 'مطبخ', 'kitchen' => 'مطبخ']; ?>
                <?php foreach ($perm_users as $pu): ?>
                <form method="POST" action="executive_dashboard.php" class="pp-assign-row">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="assign_user_id" value="<?php echo (int)$pu['id']; ?>">
                    <div class="pp-assign-name"><b><?php echo htmlspecialchars($pu['full_name'] ?: $pu['username']); ?></b><small><?php echo htmlspecialchars($pu['username']); ?> · <?php echo htmlspecialchars($role_ar[$pu['role']] ?? $pu['role']); ?></small></div>
                    <select name="assign_title">
                        <?php if (!in_array((string)$pu['job_title'], $job_titles_list, true)): ?><option value="" selected><?php echo htmlspecialchars($pu['job_title'] ?: '— بدون مسمى —'); ?> (غير مربوط)</option><?php endif; ?>
                        <?php foreach ($job_titles_list as $jt): ?><option value="<?php echo htmlspecialchars($jt); ?>" <?php echo ((string)$pu['job_title'] === $jt) ? 'selected' : ''; ?>><?php echo htmlspecialchars($jt); ?></option><?php endforeach; ?>
                    </select>
                    <button type="submit" name="assign_job_title" class="btn-edit-inline"><i class="bi bi-check2-circle"></i> ربط</button>
                </form>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- 🏢 [قسم هيكلة وتأسيس الفروع وتحديد مواقع الخرائط] -->
        <div class="section-card">
            <h2 class="section-title"><i class="bi bi-geo-alt"></i> هيكلة وتأسيس فروع مقهى شاي سيّار وتحديد مواقع خرائط جوجل</h2>
            <form method="POST" action="executive_dashboard.php" id="branchFormMasterZone">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="branch_id_edit" id="branchHiddenIDInput" value="0">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>اسم فرع المقهى</label>
                        <input type="text" name="branch_name" id="branchInputNameField" placeholder="مثال: فرع نزوى (فرق)، فرع مسقط، فرع إبرا" required>
                    </div>
                    <div class="form-group">
                        <label>رقم جوال مدير الفرع المسؤول</label>
                        <input type="text" name="manager_phone" id="branchInputPhoneField" placeholder="9xxxxxxx" required>
                    </div>
                </div>

                <!-- 🗺️ [حقل رابط موقع خرائط جوجل للفرع] -->
                <div class="form-group" style="margin-bottom:18px;">
                    <label style="color:var(--primary-blue);"><i class="bi bi-map-fill"></i> رابط موقع الفرع من خرائط جوجل (Google Maps Link)</label>
                    <input type="url" name="google_map_url" id="branchInputMapUrlField" placeholder="https://maps.google.com/?q=..." style="border-color:var(--primary-blue);">
                </div>

                <button type="submit" name="add_branch" id="branchSubmitFormBtn" class="btn-submit">
                    <span id="branchBtnTextSpanZone">تأسيس الفرع وتعيين الموقع الجغرافي</span>
                    <i class="bi bi-plus-circle"></i>
                </button>
            </form>

            <?php if (!empty($branches)): ?>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>اسم الفرع الحالي</th>
                                <th>رقم جوال المسؤول</th>
                                <th>موقع الفرع على الخريطة</th>
                                <th>تاريخ التأسيس والربط</th>
                                <th style="text-align: center; width: 120px;">الإجراء</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($branches as $b): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($b['branch_name'] ?? ''); ?></strong></td>
                                    <td><span dir="ltr"><?php echo htmlspecialchars($b['manager_phone'] ?? ''); ?></span></td>
                                    <td>
                                        <?php if (!empty($b['google_map_url'])): ?>
                                            <a href="<?php echo htmlspecialchars($b['google_map_url']); ?>" target="_blank" class="btn-map-link">
                                                <i class="bi bi-geo-alt-fill"></i> معاينة خريطة الفرع 🗺️
                                            </a>
                                        <?php else: ?>
                                            <span style="color:#94A3B8; font-size:11px;">لم يحدد رابط الخريطة</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-size:11px;"><?php echo htmlspecialchars($b['created_at'] ?? ''); ?></td>
                                    <td style="text-align: center;">
                                        <button type="button" class="btn-edit-inline" 
                                                onclick="loadBranchDataToForm('<?php echo $b['id']; ?>', '<?php echo htmlspecialchars(addslashes($b['branch_name'] ?? '')); ?>', '<?php echo htmlspecialchars(addslashes($b['manager_phone'] ?? '')); ?>', '<?php echo htmlspecialchars(addslashes($b['google_map_url'] ?? '')); ?>')">
                                            <i class="bi bi-pencil-square"></i> تعديل
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    const cupToggle = document.getElementById("cupToggle");
    if (cupToggle) {
        cupToggle.addEventListener("click", function(e) {
            e.stopPropagation();
            document.body.classList.toggle("sidebar-show");
        });
    }
});

// إظهار أو إخفاء حقول الساعات الخاصة بالجدولة التلقائية
function toggleTimeFields(val) {
    const zone = document.getElementById('timeFieldsZone');
    zone.style.display = (val === '1') ? 'grid' : 'none';
    if (val === '1' && document.getElementById('scheduleWindowsContainer').children.length === 0) {
        addScheduleWindowRow();
    }
}

// 🆕 [نوافذ زمنية متعددة] إضافة صف جديد لفترة (من - إلى)
let scheduleWindowRowCounter = 0;
function addScheduleWindowRow(startVal, endVal) {
    const container = document.getElementById('scheduleWindowsContainer');
    const rowId = scheduleWindowRowCounter++;
    const row = document.createElement('div');
    row.style.cssText = 'display:flex; gap:8px; align-items:center; margin-bottom:8px;';
    row.innerHTML = `
        <span style="font-size:11px; font-weight:bold; color:#666; min-width:20px;">${rowId + 1}.</span>
        <input type="time" name="window_start[]" value="${startVal || '06:00'}" style="flex:1; padding:8px; border:1px solid #CBD5E1; border-radius:6px;" required>
        <span style="font-size:12px; color:#666;">إلى</span>
        <input type="time" name="window_end[]" value="${endVal || '23:30'}" style="flex:1; padding:8px; border:1px solid #CBD5E1; border-radius:6px;" required>
        <button type="button" onclick="this.closest('div').remove()" style="background:none; border:none; color:var(--primary-red); font-size:18px; cursor:pointer; padding:0 6px;" title="حذف هذه النافزة الزمنية">&times;</button>
    `;
    container.appendChild(row);
}

function loadJobTitleDataToForm(title, permsJson) {
    document.getElementById('jobTitleInputFieldName').value = title;
    document.getElementById('jobBtnTextSpanZone').textContent = "حفظ وتحديث الصلاحيات للمسمى الأصلي";
    
    const checkboxes = document.querySelectorAll('.job-perm-checkbox-item');
    checkboxes.forEach(cb => cb.checked = false);
    
    try {
        const permsArray = JSON.parse(permsJson);
        if (Array.isArray(permsArray)) {
            permsArray.forEach(p => {
                const targetCb = document.querySelector(`.job-perm-checkbox-item[value="${p}"]`);
                if (targetCb) { targetCb.checked = true; }
            });
        }
    } catch (e) { console.log("خطأ تحليل الصلاحيات."); }
    
    document.getElementById('jobTitleFormMaster').scrollIntoView({ behavior: 'smooth' });
}

function loadBranchDataToForm(id, name, phone, mapUrl) {
    document.getElementById('branchHiddenIDInput').value = id;
    document.getElementById('branchInputNameField').value = name;
    document.getElementById('branchInputPhoneField').value = phone;
    document.getElementById('branchInputMapUrlField').value = mapUrl || '';
    document.getElementById('branchBtnTextSpanZone').textContent = "تحديث وحفظ تعديلات الفرع والموقع الحالي";
    
    document.getElementById('branchFormMasterZone').scrollIntoView({ behavior: 'smooth' });
}
</script>
</body>
</html>