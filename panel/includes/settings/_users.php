<?php
// Users CRUD — for login. (Partner record is managed in Partners tab.)

$me = auth_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $name  = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $pass  = (string) ($_POST['password'] ?? '');
            if ($name === '' || $email === '' || strlen($pass) < 6) {
                throw new Exception('All fields are required (password min 6 characters).');
            }
            db()->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)')
                ->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT)]);
            flash('success', 'User added.');

        } elseif ($action === 'update') {
            $id    = (int) $_POST['id'];
            $name  = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $pass  = (string) ($_POST['password'] ?? '');
            if ($name === '' || $email === '') throw new Exception('Name and email are required.');

            if ($pass !== '') {
                if (strlen($pass) < 6) throw new Exception('Password must be at least 6 characters.');
                db()->prepare('UPDATE users SET name=?, email=?, password_hash=? WHERE id=?')
                    ->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), $id]);
            } else {
                db()->prepare('UPDATE users SET name=?, email=? WHERE id=?')
                    ->execute([$name, $email, $id]);
            }
            flash('success', 'User updated.');

        } elseif ($action === 'toggle') {
            $id = (int) $_POST['id'];
            if ($id === (int) $me['id']) throw new Exception('You cannot disable your own account.');
            db()->prepare('UPDATE users SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
            flash('success', 'Status changed.');

        } elseif ($action === 'delete') {
            $id = (int) $_POST['id'];
            if ($id === (int) $me['id']) throw new Exception('You cannot delete your own account.');
            db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
            flash('success', 'User deleted.');
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') flash('danger', 'This email is already in use.');
        else flash('danger', 'DB error: ' . $e->getMessage());
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('settings.php?tab=users');
}

$users = db()->query('SELECT id, name, email, is_active, last_login_at, created_at FROM users ORDER BY id ASC')->fetchAll();
?>

<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Users</strong>
    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#userCreateModal">
      <i class="bi bi-plus-lg"></i> Add User
    </button>
  </div>
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3">Name</th><th>Email</th><th>Last Login</th><th>Status</th><th class="text-end pe-3">Actions</th>
      </tr></thead>
      <tbody>
        <?php foreach ($users as $u): ?>
          <tr>
            <td class="ps-3">
              <?= e($u['name']) ?>
              <?php if ($u['id'] == $me['id']): ?>
                <span class="badge bg-secondary ms-1">You</span>
              <?php endif; ?>
            </td>
            <td><?= e($u['email']) ?></td>
            <td><span class="text-muted small"><?= $u['last_login_at'] ? time_ago($u['last_login_at']) : 'Never' ?></span></td>
            <td>
              <?php if ($u['is_active']): ?>
                <span class="badge bg-success-subtle text-success">Active</span>
              <?php else: ?>
                <span class="badge bg-secondary-subtle text-secondary">Inactive</span>
              <?php endif; ?>
            </td>
            <td class="text-end pe-3">
              <button class="btn btn-sm btn-outline-secondary"
                      data-bs-toggle="modal" data-bs-target="#userEditModal-<?= $u['id'] ?>">
                <i class="bi bi-pencil"></i>
              </button>

              <?php if ($u['id'] != $me['id']): ?>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="toggle">
                  <input type="hidden" name="id" value="<?= $u['id'] ?>">
                  <button class="btn btn-sm btn-outline-warning" data-confirm="Toggle status?">
                    <i class="bi bi-power"></i>
                  </button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= $u['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger"
                          data-confirm="Delete this user? This is permanent.">
                    <i class="bi bi-trash"></i>
                  </button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Create modal -->
<div class="modal fade" id="userCreateModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header"><h6 class="modal-title">Add User</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="mb-3"><label class="form-label small">Name</label>
          <input name="name" required class="form-control"></div>
        <div class="mb-3"><label class="form-label small">Email</label>
          <input name="email" type="email" required class="form-control"></div>
        <div class="mb-3"><label class="form-label small">Password (min 6)</label>
          <input name="password" type="password" required minlength="6" class="form-control"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Create</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit modals (one per user) -->
<?php foreach ($users as $u): ?>
<div class="modal fade" id="userEditModal-<?= $u['id'] ?>" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="id" value="<?= $u['id'] ?>">
      <div class="modal-header"><h6 class="modal-title">Edit User</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="mb-3"><label class="form-label small">Name</label>
          <input name="name" required class="form-control" value="<?= e($u['name']) ?>"></div>
        <div class="mb-3"><label class="form-label small">Email</label>
          <input name="email" type="email" required class="form-control" value="<?= e($u['email']) ?>"></div>
        <div class="mb-3"><label class="form-label small">New Password (blank = keep current)</label>
          <input name="password" type="password" minlength="6" class="form-control" autocomplete="new-password"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Save</button>
      </div>
    </form>
  </div>
</div>
<?php endforeach; ?>
