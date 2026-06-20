<?php
/**
 * One-time installer — runs the schema.sql and creates the first admin user.
 * DELETE this file after successful setup on production.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$done = false;
$err  = '';

// If already installed (users table has rows), block re-run
try {
    $count = (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($count > 0 && !isset($_GET['force'])) {
        die('Panel already installed. Delete install.php from server. (Or visit ?force=1 to seed another admin.)');
    }
} catch (Throwable $e) {
    // schema not loaded yet — that's fine
    $count = 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $name  = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $pass  = (string) ($_POST['password'] ?? '');
    $partnerName = trim($_POST['partner_name'] ?? $name);

    if ($name === '' || $email === '' || strlen($pass) < 6) {
        $err = 'Sab fields zaroori hain. Password min 6 chars.';
    } else {
        try {
            // Run schema if tables not present
            if ($count === 0) {
                $sql = file_get_contents(__DIR__ . '/sql/schema.sql');
                db()->exec($sql);
            }

            // Create admin user
            $stmt = db()->prepare(
                'INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)'
            );
            $stmt->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT)]);
            $userId = (int) db()->lastInsertId();

            // Create partner record linked to this user
            db()->prepare('INSERT INTO partners (user_id, name) VALUES (?, ?)')
                ->execute([$userId, $partnerName]);

            $done = true;
        } catch (Throwable $e) {
            $err = 'Install error: ' . $e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><title>Install · EASYWAY Panel</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
</head><body class="bg-light">

<div class="container py-5" style="max-width:560px;">
<h3 class="mb-3">EASYWAY Panel · Installer</h3>

<?php if ($done): ?>
    <div class="alert alert-success">
      <strong>Done!</strong> Admin user create ho gaya.
      <hr>
      <ol class="mb-0">
        <li><strong>install.php file ko server se DELETE karo.</strong></li>
        <li><a href="<?= url('login.php') ?>">Login page</a> pe jaao.</li>
      </ol>
    </div>
<?php else: ?>
    <?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
    <div class="card"><div class="card-body">
      <p class="text-muted small">Ye script schema load karega aur pehla admin user banayega. Sirf ek baar chalao.</p>
      <form method="post">
        <?= csrf_field() ?>
        <div class="mb-3">
          <label class="form-label">Your Name</label>
          <input name="name" required class="form-control" value="<?= e($_POST['name'] ?? '') ?>">
        </div>
        <div class="mb-3">
          <label class="form-label">Email (used to login)</label>
          <input name="email" type="email" required class="form-control" value="<?= e($_POST['email'] ?? '') ?>">
        </div>
        <div class="mb-3">
          <label class="form-label">Password (min 6 chars)</label>
          <input name="password" type="password" required minlength="6" class="form-control">
        </div>
        <div class="mb-3">
          <label class="form-label">Partner name (capital tracking ke liye)</label>
          <input name="partner_name" class="form-control" placeholder="Same as your name if left blank">
        </div>
        <button class="btn btn-primary w-100">Install &amp; Create Admin</button>
      </form>
    </div></div>
<?php endif; ?>
</div>
</body></html>
