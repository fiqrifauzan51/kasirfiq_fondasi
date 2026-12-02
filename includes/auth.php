<?php
/* =============================================================
   KASIR.FIQ — AUTH & SESSION HELPERS (Versi hosting PHP 7.x)
   ============================================================= */

require_once __DIR__ . '/../config/database.php';

function start_session_safe()
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

function current_user()
{
    start_session_safe();
    return isset($_SESSION['user']) ? $_SESSION['user'] : null;
}

function require_login()
{
    start_session_safe();
    if (empty($_SESSION['user'])) {
        header('Location: login.php');
        exit;
    }
}

function require_role($roles)
{
    require_login();
    $roles = (array) $roles;
    if (!in_array($_SESSION['user']['role'], $roles, true)) {
        http_response_code(403);
        die('<div style="font-family:sans-serif;padding:40px;">
              <h2>403 — Akses Ditolak</h2>
              <p>Anda tidak memiliki izin untuk mengakses halaman ini.</p>
              <a href="dashboard.php">&larr; Kembali ke Dashboard</a>
            </div>');
    }
}

function require_cash_session_today()
{
    require_login();
    $user = current_user();

    // Admin tidak wajib isi modal awal
    if ($user['role'] !== 'kasir') {
        return;
    }

    $session = get_today_cash_session((int)$user['id']);

    if (!$session) {
        header('Location: modal-awal.php');
        exit;
    }

    $_SESSION['cash_session'] = $session;
}

function get_today_cash_session($userId)
{
    $pdo  = getDbConnection();
    $stmt = $pdo->prepare(
        "SELECT * FROM cash_sessions WHERE user_id = ? AND tanggal = CURDATE() AND status = 'open' LIMIT 1"
    );
    $stmt->execute(array($userId));
    $row = $stmt->fetch();
    return $row ? $row : null;
}
