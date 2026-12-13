<?php
// login.php
session_start();

// إذا كان المستخدم مسجل دخوله مسبقاً، يتم توجيهه تلقائياً لشاشة الكاشير الرئيسية فوراً
function cafe_home_for(string $role): string { return $role === 'kitchen_staff' ? 'kitchen_prep.php' : 'pos.php'; }
if (isset($_SESSION['user_id'])) {
    header("Location: " . cafe_home_for((string)($_SESSION['role'] ?? '')));
    exit;
}

// استدعاء ملف الاتصال الأصلي والمعتمد بالنظام لتجنب خطأ الـ Access Denied
if (file_exists('db.php')) {
    include_once 'db.php';
}

// 🛡️ [تأسيس آمن] تجهيز جدول المستخدمين — بدون أي إعادة تعيين تلقائية لكلمات المرور
if (isset($pdo)) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL,
            full_name VARCHAR(100) NULL,
            role VARCHAR(40) NOT NULL DEFAULT 'cashier',
            job_title VARCHAR(100) NULL,
            branch_id INT NOT NULL DEFAULT 1,
            location VARCHAR(100) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // عمود "يجب تغيير كلمة المرور" (يُضاف مرة واحدة)
        $hasCol = $pdo->query("SHOW COLUMNS FROM users LIKE 'must_change_password'")->fetch();
        if (!$hasCol) {
            $pdo->exec("ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0");
        }
        // ربط حساب الدخول بالموظف + إيقاف الحساب
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'active'")->fetch()) $pdo->exec("ALTER TABLE users ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1");
        if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'employee_id'")->fetch()) $pdo->exec("ALTER TABLE users ADD COLUMN employee_id INT NULL");

        // سجل محاولات الدخول الفاشلة (حماية من التخمين)
        $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            ip VARCHAR(45) NOT NULL,
            username VARCHAR(50) NULL,
            attempted_at DATETIME NOT NULL,
            INDEX idx_ip_time (ip, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // حساب admin يُنشأ فقط عند أول تشغيل للنظام (جدول المستخدمين فارغ تماماً)،
        // بكلمة مرور مؤقتة مشفرة ويُجبر على تغييرها عند أول دخول
        $usersCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        if ($usersCount === 0) {
            $stmtSeed = $pdo->prepare("INSERT INTO users (username, password, full_name, role, branch_id, must_change_password) VALUES ('admin', ?, 'المدير التنفيذي العام', 'executive', 1, 1)");
            $stmtSeed->execute([password_hash('123456', PASSWORD_DEFAULT)]);
        }
    } catch (\PDOException $e) {
        error_log('Sayyar login bootstrap: ' . $e->getMessage());
    }
}

$error_message = '';
const LOGIN_MAX_FAILS = 8;      // عدد المحاولات الفاشلة المسموحة
const LOGIN_LOCK_MINUTES = 15;  // مدة الحظر المؤقت بالدقائق
const WEAK_PASSWORDS = ['123456', '1234567', '12345678', '123456789', '000000', '111111', 'admin', 'password', '654321'];

// معالجة بيانات نموذج الدخول
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_login'])) {
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $client_ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    if ($username !== '' && $password !== '' && isset($pdo)) {
        try {
            // 🛡️ حظر مؤقت بعد محاولات فاشلة كثيرة من نفس الجهاز
            $stmtFails = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > (NOW() - INTERVAL " . LOGIN_LOCK_MINUTES . " MINUTE)");
            $stmtFails->execute([$client_ip]);
            if ((int)$stmtFails->fetchColumn() >= LOGIN_MAX_FAILS) {
                $error_message = '⏳ محاولات دخول خاطئة كثيرة. انتظر ' . LOGIN_LOCK_MINUTES . ' دقيقة ثم حاول مرة أخرى.';
            } else {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
                $stmt->execute([$username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                $stored = (string)($user['password'] ?? '');
                $is_hashed = $stored !== '' && password_get_info($stored)['algo'] !== null && password_get_info($stored)['algo'] !== 0;
                $ok_hash  = $user && $is_hashed && password_verify($password, $stored);
                // كلمات المرور القديمة المحفوظة كنص صريح تُقبل مرة واحدة ثم تُشفّر فوراً
                $ok_plain = $user && !$is_hashed && $stored !== '' && hash_equals($stored, $password);

                // حساب موقوف، أو موظف مسجّل كمستقيل
                $blocked = false;
                if ($user && ($ok_hash || $ok_plain)) {
                    $blocked = isset($user['active']) && (int)$user['active'] === 0;
                    if (!$blocked && !empty($user['employee_id'])) {
                        try { $es = $pdo->prepare("SELECT status FROM employees WHERE id = ?"); $es->execute([(int)$user['employee_id']]); $blocked = $es->fetchColumn() === 'resigned'; } catch (\PDOException $e) {}
                    }
                }
                if ($blocked) {
                    $error_message = '🔒 هذا الحساب موقوف. تواصل مع مدير المنشأة.';
                } elseif ($ok_hash || $ok_plain) {
                    $must_change = !empty($user['must_change_password'])
                        || $ok_plain                                   // كانت محفوظة كنص صريح (أو أُعيد تعيينها يدوياً)
                        || in_array($password, WEAK_PASSWORDS, true)   // كلمة مرور ضعيفة جداً
                        || strcasecmp($password, $username) === 0;

                    // تشفير/تحديث التشفير تلقائياً
                    if ($ok_plain || password_needs_rehash($stored, PASSWORD_DEFAULT) || $must_change !== !empty($user['must_change_password'])) {
                        $upd = $pdo->prepare("UPDATE users SET password = ?, must_change_password = ? WHERE id = ?");
                        $upd->execute([($ok_plain || password_needs_rehash($stored, PASSWORD_DEFAULT)) ? password_hash($password, PASSWORD_DEFAULT) : $stored, $must_change ? 1 : 0, $user['id']]);
                    }

                    $pdo->prepare("DELETE FROM login_attempts WHERE ip = ?")->execute([$client_ip]);

                    // منع سرقة الجلسة
                    session_regenerate_id(true);

                    $_SESSION['user_id']           = $user['id'];
                    $_SESSION['username']          = $user['username'];
                    $_SESSION['user_name']         = $user['full_name'] ?? $user['username'];
                    $_SESSION['role']              = $user['role'];
                    $_SESSION['job_title']         = $user['job_title'] ?? 'مستخدم النظام';
                    $_SESSION['branch_id']         = $user['branch_id'] ?? 1;
                    $_SESSION['employee_location'] = $user['location'] ?? '';
                    $_SESSION['must_change_password'] = $must_change;

                    header("Location: " . ($must_change ? "change_password.php" : cafe_home_for((string)$user['role'])));
                    exit;
                } else {
                    $pdo->prepare("INSERT INTO login_attempts (ip, username, attempted_at) VALUES (?, ?, NOW())")->execute([$client_ip, mb_substr($username, 0, 50)]);
                    $error_message = '🛑 اسم المستخدم أو كلمة المرور غير صحيحة! يرجى المحاولة مرة أخرى.';
                }
            }
        } catch (\PDOException $e) {
            error_log('Sayyar login error: ' . $e->getMessage());
            $error_message = 'تعذر تسجيل الدخول حالياً بسبب خطأ في الخادم. حاول بعد قليل.';
        }
    } else {
        $error_message = 'الرجاء تعبئة جميع الحقول المطلوبة لتسجيل الدخول بأمان.';
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>شاي سيّار - تسجيل الدخول الآمن للنظام</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --login-bg: #0E121A;
            --login-accent: #B82929;
            --login-panel: #FFFFFF;
            --login-text: #222222;
            --login-muted: #888888;
            --login-input-bg: #F9F6F0;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--login-bg); min-height: 100vh; display: flex; justify-content: center; align-items: center; padding: 20px; overflow-x: hidden; }
        
        .login-card-wrapper {
            background: var(--login-panel);
            width: 100%;
            max-width: 420px;
            border-radius: 24px;
            padding: 35px 30px;
            box-shadow: 0 15px 40px rgba(0,0,0,0.5);
            text-align: center;
            border-top: 5px solid var(--login-accent);
        }

        .login-brand-area { margin-bottom: 25px; }
        .login-brand-title { color: var(--login-accent); font-size: 28px; font-weight: 700; }
        .login-brand-subtitle { color: var(--login-muted); font-size: 13px; margin-top: 4px; }

        .login-form-group { display: flex; flex-direction: column; gap: 6px; text-align: right; margin-bottom: 18px; position: relative; }
        .login-form-group label { font-size: 13px; font-weight: 700; color: var(--login-text); }
        .input-icon-wrapper { relative; display: flex; align-items: center; }
        .input-icon-wrapper i { position: absolute; right: 14px; color: var(--login-accent); font-size: 16px; }
        .login-input-field { width: 100%; padding: 12px 40px 12px 14px; background-color: var(--login-input-bg); border: 1px solid #E2E8F0; border-radius: 12px; font-size: 14px; color: var(--login-text); outline: none; transition: all 0.3s; }
        .login-input-field:focus { border-color: var(--login-accent); background-color: #FFFFFF; box-shadow: 0 0 0 3px rgba(184, 41, 41, 0.1); }

        .btn-login-submit { width: 100%; padding: 14px; background-color: var(--login-accent); color: #FFFFFF; border: none; border-radius: 12px; font-size: 16px; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; box-shadow: 0 5px 15px rgba(184, 41, 41, 0.3); }

        .login-alert-danger { background-color: #FDE8E8; color: var(--login-accent); border: 1px solid #FBD5D5; padding: 12px; border-radius: 10px; font-size: 13px; font-weight: bold; margin-bottom: 20px; text-align: center; }
    </style>
</head>
<body>

<?php if (file_exists('global_loader.php')) { include 'global_loader.php'; } ?>

<div class="login-card-wrapper">
    <div class="login-brand-area">
        <?php if (file_exists('logo_cup.png')): ?>
            <img src="logo_cup.png" style="width:75px; height:75px; object-fit:contain; margin-bottom:10px;" alt="شاي سيار">
        <?php else: ?>
            <div style="margin-bottom: 10px;"><i class="bi bi-cup-hot-fill" style="color: var(--login-accent); font-size: 48px;"></i></div>
        <?php endif; ?>
        <h1 class="login-brand-title">شاي سيّار</h1>
        <p class="login-brand-subtitle">منصة الإدارة الشاملة ونقاط البيع السحابية للماتش والأصناف</p>
    </div>

    <?php if (!empty($error_message)): ?>
        <div class="login-alert-danger">
            <i class="bi bi-exclamation-octagon-fill"></i> <?php echo htmlspecialchars($error_message); ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="login.php" autocomplete="off">
        <div class="login-form-group">
            <label for="usernameField">اسم المستخدم للموظف</label>
            <div class="input-icon-wrapper">
                <i class="bi bi-person-badge-fill"></i>
                <input type="text" name="username" id="usernameField" class="login-input-field" placeholder="اكتب اسم المستخدم هنا..." required autofocus>
            </div>
        </div>

        <div class="login-form-group">
            <label for="passwordField">كلمة المرور الآمنة</label>
            <div class="input-icon-wrapper">
                <i class="bi bi-shield-lock-fill"></i>
                <input type="password" name="password" id="passwordField" class="login-input-field" placeholder="اكتب كلمة المرور..." required>
            </div>
        </div>

        <button type="submit" name="submit_login" class="btn-login-submit">
            <i class="bi bi-box-arrow-in-left"></i>
            <span>ولادة الجلسة ودخول النظام</span>
        </button>
    </form>
    <div style="text-align:center; margin-top:14px;"><a href="forgot_password.php" style="color:#B82929; font-weight:700; font-size:13px; text-decoration:none;">نسيت كلمة المرور؟</a></div>
</div>

</body>
</html>