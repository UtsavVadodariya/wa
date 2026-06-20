<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_guest();

$err = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $email = trim($_POST['email'] ?? '');
    $pass  = (string) ($_POST['password'] ?? '');

    if ($email === '' || $pass === '') {
        $err = 'Both email and password are required.';
    } else {
        $stmt = db()->prepare('SELECT id, password_hash, is_active FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $u = $stmt->fetch();

        if (!$u || !$u['is_active'] || !password_verify($pass, $u['password_hash'])) {
            $err = 'Email or password is incorrect.';
        } else {
            // Rehash if algorithm has been upgraded
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
            }
            auth_login((int) $u['id']);
            $back = $_GET['back'] ?? 'dashboard.php';
            // sanity: only allow same-host redirects
            if (!preg_match('#^/?[a-z0-9_\-./?=&%]+$#i', $back)) $back = 'dashboard.php';
            redirect(ltrim($back, '/'));
        }
    }
}
?>
<!doctype html><html lang="en" data-bs-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Login · <?= e(company_name()) ?></title>
<link rel="icon" type="image/svg+xml" href="<?= e(logo_url()) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
<link rel="stylesheet" href="<?= asset('css/style.css') ?>">
</head><body>
<div class="login-wrap">
  <div class="login-card">
    <div class="text-center mb-4">
      <img src="<?= e(logo_url()) ?>" alt="<?= e(company_name()) ?>" class="login-logo mb-3">
      <h4 class="mb-1 fw-semibold"><?= e(company_name()) ?></h4>
      <small class="text-muted">Lead &amp; Account Panel</small>
    </div>

    <div class="card">
      <div class="card-body p-4">
        <h5 class="mb-1 fw-semibold">Welcome back</h5>
        <p class="text-muted small mb-4">Sign in with your credentials</p>

        <?php if ($err): ?>
          <div class="alert alert-danger py-2 small mb-3"><i class="bi bi-exclamation-circle me-1"></i> <?= e($err) ?></div>
        <?php endif; ?>

        <form method="post" autocomplete="on">
          <?= csrf_field() ?>
          <div class="mb-3">
            <label class="form-label small">Email</label>
            <input type="email" name="email" required autofocus class="form-control" value="<?= e($email) ?>" placeholder="you@example.com">
          </div>
          <div class="mb-4">
            <label class="form-label small">Password</label>
            <input type="password" name="password" required class="form-control" placeholder="••••••••">
          </div>
          <button class="btn btn-primary w-100">
            <i class="bi bi-arrow-right-circle me-1"></i> Sign in
          </button>
        </form>
      </div>
    </div>
    <p class="text-center text-muted small mt-3 mb-0">&copy; <?= date('Y') ?> <?= e(company_name()) ?></p>
  </div>
</div>
</body></html>
