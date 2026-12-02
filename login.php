<?php
require_once __DIR__ . '/includes/auth.php';
start_session_safe();

// Kalau sudah login, langsung lempar ke dashboard
if (!empty($_SESSION['user'])) {
    header('Location: dashboard.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("SELECT id, name, username, password, role, status FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, $row['password'])) {
            $error = 'Username atau password salah.';
        } elseif ((int)$row['status'] !== 1) {
            $error = 'Akun Anda nonaktif. Hubungi admin.';
        } else {
            // Sukses — regenerate session id untuk keamanan
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id'       => (int)$row['id'],
                'name'     => $row['name'],
                'username' => $row['username'],
                'role'     => $row['role'],
            ];

            if ($row['role'] === 'kasir' && !get_today_cash_session((int)$row['id'])) {
                header('Location: modal-awal.php');
            } else {
                header('Location: dashboard.php');
            }
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Masuk — KASIR.FIQ</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="auth-shell">
  <div class="auth-card">
    <div class="auth-brand">
      <div class="auth-brand-mark">K</div>
      <h1>KASIR.FIQ</h1>
      <span>Masuk ke sistem kasir</span>
    </div>

    <?php if ($error): ?>
      <div class="form-error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form method="POST" novalidate>
      <div class="form-group">
        <label for="username">Username</label>
        <input type="text" id="username" name="username" class="form-control" value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>" required autofocus>
      </div>
      <div class="form-group">
        <label for="password">Password</label>
        <input type="password" id="password" name="password" class="form-control" placeholder="••••••••" required>
      </div>
      <button type="submit" class="btn btn-primary btn-block">Masuk</button>
    </form>


  </div>
</div>

</body>
</html>
