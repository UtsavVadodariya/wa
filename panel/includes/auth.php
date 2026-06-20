<?php
/**
 * Auth helpers — session-based login/logout, guards.
 */

function auth_user(): ?array {
    if (empty($_SESSION['user_id'])) return null;
    static $cached = null;
    if ($cached !== null) return $cached;

    $stmt = db()->prepare('SELECT id, name, email, is_active FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int) $_SESSION['user_id']]);
    $row = $stmt->fetch();
    if (!$row || !$row['is_active']) {
        auth_logout();
        return null;
    }
    return $cached = $row;
}

function auth_check(): bool {
    return auth_user() !== null;
}

function auth_login(int $userId): void {
    session_regenerate_id(true);
    $_SESSION['user_id']     = $userId;
    $_SESSION['login_at']    = time();
    db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$userId]);
}

function auth_logout(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']);
    }
    session_destroy();
}

function require_auth(): void {
    if (!auth_check()) {
        $back = $_SERVER['REQUEST_URI'] ?? '';
        header('Location: ' . url('/login.php?back=' . urlencode($back)));
        exit;
    }
}

function require_guest(): void {
    if (auth_check()) {
        header('Location: ' . url('/dashboard.php'));
        exit;
    }
}
