<?php
/* =============================================================
   KASIR.FIQ — AUTH & SESSION HELPERS (Versi hosting PHP 7.x)
   ============================================================= */

require_once __DIR__ . '/supabase_data.php';

function start_session_safe()
{
    if (session_status() === PHP_SESSION_NONE) {
        if (getenv('VERCEL') === '1') {
            require_once __DIR__ . '/supabase_session_handler.php';

            if (!session_set_save_handler(new SupabaseSessionHandler(), true)) {
                throw new RuntimeException('Could not configure persistent Supabase sessions.');
            }

            $forwardedProtocol = isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
                ? strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]))
                : '';
            $secureCookie = (
                isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off'
            ) || $forwardedProtocol === 'https';

            session_name('KASIRFIQSESSID');
            session_set_cookie_params(array(
                'lifetime' => 0,
                'path' => '/',
                'secure' => $secureCookie,
                'httponly' => true,
                'samesite' => 'Lax',
            ));
            ini_set('session.use_strict_mode', '1');
        }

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
    $client = getSupabaseClient();
    return supabase_first($client, 'cash_sessions', array(
        'select' => '*',
        'user_id' => 'eq.' . (int)$userId,
        'tanggal' => 'eq.' . date('Y-m-d'),
        'status' => 'eq.open',
    ));
}
