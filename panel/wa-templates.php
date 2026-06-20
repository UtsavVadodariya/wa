<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();
wa_ensure_schema();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save') {
            $id       = (int) ($_POST['id'] ?? 0);
            $name     = trim($_POST['name'] ?? '');
            $type     = $_POST['type'] ?? 'text';
            $body     = trim($_POST['body'] ?? '');
            $mediaUrl = trim($_POST['media_url'] ?? '');
            if ($name === '') throw new Exception('Template name is required.');
            if (!in_array($type, ['text', 'image', 'video', 'audio', 'document'], true)) $type = 'text';
            if ($type === 'text' && $body === '') throw new Exception('Message text is required.');
            if ($type !== 'text' && $mediaUrl === '') throw new Exception('Media URL is required for media templates.');

            if ($id > 0) {
                db()->prepare('UPDATE wa_templates SET name=?, type=?, body=?, media_url=? WHERE id=?')
                    ->execute([$name, $type, $body ?: null, $mediaUrl ?: null, $id]);
                flash('success', 'Template updated.');
            } else {
                db()->prepare('INSERT INTO wa_templates (name, type, body, media_url, created_by) VALUES (?,?,?,?,?)')
                    ->execute([$name, $type, $body ?: null, $mediaUrl ?: null, (int) $me['id']]);
                flash('success', 'Template created.');
            }
        } elseif ($action === 'delete') {
            db()->prepare('DELETE FROM wa_templates WHERE id=?')->execute([(int) $_POST['id']]);
            flash('success', 'Template deleted.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('wa-templates.php');
}

$templates = db()->query('SELECT * FROM wa_templates ORDER BY name')->fetchAll();

$active = 'whatsapp';
$title  = 'WhatsApp · Templates';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0">WhatsApp Templates</h4>
    <span class="text-muted small">Reusable messages — use them in campaigns or when messaging a lead. Tip: <code>{name}</code> is replaced with the contact's name.</span>
  </div>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#tplModal" onclick="tplReset()">
    <i class="bi bi-plus-lg"></i> New Template
  </button>
</div>

<?php $waTab = 'templates'; include __DIR__ . '/includes/wa_nav.php'; ?>

<div class="card">
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr><th class="ps-3">Name</th><th>Type</th><th>Message</th><th>Media</th><th class="text-end pe-3">Actions</th></tr></thead>
      <tbody>
        <?php if (!$templates): ?>
          <tr><td colspan="5" class="text-center text-muted py-5">No templates yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($templates as $t): ?>
          <tr>
            <td class="ps-3 fw-medium"><?= e($t['name']) ?></td>
            <td><span class="badge bg-secondary-subtle text-body"><?= e($t['type']) ?></span></td>
            <td class="small text-muted" style="max-width:360px"><?= nl2br(e(mb_strimwidth((string) $t['body'], 0, 120, '…'))) ?: '—' ?></td>
            <td class="small text-muted"><?= $t['media_url'] ? '<i class="bi bi-paperclip"></i> yes' : '—' ?></td>
            <td class="text-end pe-3">
              <button class="btn btn-sm btn-outline-secondary"
                      data-tpl='<?= e(json_encode($t, JSON_UNESCAPED_UNICODE)) ?>'
                      onclick="tplEdit(this)"><i class="bi bi-pencil"></i></button>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $t['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" data-confirm="Delete template?"><i class="bi bi-trash"></i></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Template modal -->
<div class="modal fade" id="tplModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" id="tplId">
      <div class="modal-header"><h6 class="modal-title" id="tplTitle">New Template</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label small">Name</label>
          <input type="text" name="name" id="tplName" required class="form-control">
        </div>
        <div class="mb-3">
          <label class="form-label small">Type</label>
          <select name="type" id="tplType" class="form-select" onchange="tplTypeChange()">
            <option value="text">Text</option>
            <option value="image">Image</option>
            <option value="video">Video</option>
            <option value="audio">Audio</option>
            <option value="document">Document</option>
          </select>
        </div>
        <div class="mb-3" id="tplMediaWrap" style="display:none">
          <label class="form-label small">Media URL (public link)</label>
          <input type="url" name="media_url" id="tplMedia" class="form-control" placeholder="https://...">
        </div>
        <div class="mb-1">
          <label class="form-label small">Message / Caption</label>
          <textarea name="body" id="tplBody" rows="4" class="form-control" placeholder="Hi {name}, ..."></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Save</button>
      </div>
    </form>
  </div>
</div>

<?php $pageScripts = <<<'HTML'
<script>
function tplTypeChange() {
  var t = document.getElementById('tplType').value;
  document.getElementById('tplMediaWrap').style.display = (t === 'text') ? 'none' : 'block';
}
function tplReset() {
  document.getElementById('tplId').value = '';
  document.getElementById('tplName').value = '';
  document.getElementById('tplType').value = 'text';
  document.getElementById('tplMedia').value = '';
  document.getElementById('tplBody').value = '';
  document.getElementById('tplTitle').textContent = 'New Template';
  tplTypeChange();
}
function tplEdit(btn) {
  var t = JSON.parse(btn.getAttribute('data-tpl'));
  document.getElementById('tplId').value = t.id;
  document.getElementById('tplName').value = t.name || '';
  document.getElementById('tplType').value = t.type || 'text';
  document.getElementById('tplMedia').value = t.media_url || '';
  document.getElementById('tplBody').value = t.body || '';
  document.getElementById('tplTitle').textContent = 'Edit Template';
  tplTypeChange();
  new bootstrap.Modal('#tplModal').show();
}
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
