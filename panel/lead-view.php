<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) { flash('danger', 'Invalid lead.'); redirect('leads.php'); }

// Load lead with related names
$stmt = db()->prepare(
    'SELECT l.*,
            s.name AS status_name, s.color AS status_color,
            src.name AS source_name,
            u.name AS assignee_name,
            uc.name AS created_by_name
     FROM leads l
     LEFT JOIN lead_statuses s   ON s.id  = l.status_id
     LEFT JOIN lead_sources src  ON src.id = l.source_id
     LEFT JOIN users u           ON u.id  = l.assigned_to
     LEFT JOIN users uc          ON uc.id = l.created_by
     WHERE l.id = ?'
);
$stmt->execute([$id]);
$lead = $stmt->fetch();
if (!$lead) { flash('danger', 'Lead not found.'); redirect('leads.php'); }

// POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add_note') {
            $note = trim($_POST['note'] ?? '');
            if ($note === '') throw new Exception('Note is empty.');

            // Notes are not kept as a separate thread â they go straight into the
            // lead's Requirement, after one blank line.
            $existingReq = rtrim((string) ($lead['requirement'] ?? ''));
            $newReq = $existingReq === '' ? $note : $existingReq . "\n\n" . $note;
            db()->prepare('UPDATE leads SET requirement = ? WHERE id = ?')->execute([$newReq, $id]);
            $lead['requirement'] = $newReq; // keep in-memory copy in sync

            flash('success', 'Added to requirement.');

        } elseif ($action === 'change_status') {
            $newStatusId = $_POST['status_id'] === '' ? null : (int) $_POST['status_id'];
            if (lead_change_status($id, $newStatusId, (int) $me['id'])) {
                flash('success', 'Status changed.');
            } else {
                flash('info', 'Status is already set to this.');
            }

        } elseif ($action === 'add_followup') {
            $due  = trim($_POST['due_at'] ?? '');
            $note = trim($_POST['fu_note'] ?? '');
            if ($due === '') throw new Exception('Due date/time is required.');
            db()->prepare('INSERT INTO followups (lead_id, due_at, note, created_by) VALUES (?,?,?,?)')
                ->execute([$id, str_replace('T', ' ', $due) . ':00', $note ?: null, (int) $me['id']]);
            flash('success', 'Follow-up added.');

        } elseif ($action === 'toggle_followup') {
            $fid = (int) $_POST['followup_id'];
            db()->prepare(
                "UPDATE followups
                 SET is_done = 1 - is_done,
                     done_at = CASE WHEN is_done = 0 THEN NOW() ELSE NULL END
                 WHERE id = ? AND lead_id = ?"
            )->execute([$fid, $id]);
            flash('success', 'Follow-up status updated.');

        } elseif ($action === 'delete_followup') {
            $fid = (int) $_POST['followup_id'];
            db()->prepare('DELETE FROM followups WHERE id = ? AND lead_id = ?')
                ->execute([$fid, $id]);
            flash('success', 'Follow-up deleted.');

        } elseif ($action === 'reschedule_followup') {
            $fid = (int) $_POST['followup_id'];
            $due = trim($_POST['due_at'] ?? '');
            if ($due === '') throw new Exception('New due date/time is required.');
            db()->prepare('UPDATE followups SET due_at = ?, is_done = 0, done_at = NULL WHERE id = ? AND lead_id = ?')
                ->execute([str_replace('T', ' ', $due) . ':00', $fid, $id]);
            flash('success', 'Follow-up rescheduled.');

        } elseif ($action === 'wa_send') {
            if (!wa_enabled()) throw new Exception('WhatsApp gateway is not configured.');
            wa_ensure_schema();
            $sess = wa_session((int) ($_POST['session_id'] ?? 0));
            if (!$sess) throw new Exception('Choose a connected WhatsApp session.');
            if (empty($lead['phone'])) throw new Exception('This lead has no phone number.');

            $text     = trim($_POST['wa_text'] ?? '');
            $mediaUrl = trim($_POST['wa_media_url'] ?? '');

            if (!empty($_FILES['wa_file']['tmp_name']) && ($_FILES['wa_file']['error'] ?? 1) === UPLOAD_ERR_OK) {
                $mime = mime_content_type($_FILES['wa_file']['tmp_name']) ?: 'application/octet-stream';
                $kind = strpos($mime, 'image/') === 0 ? 'image'
                      : (strpos($mime, 'video/') === 0 ? 'video'
                      : (strpos($mime, 'audio/') === 0 ? 'audio' : 'document'));
                $msg = ['type' => $kind, 'base64' => base64_encode(file_get_contents($_FILES['wa_file']['tmp_name'])),
                        'mimetype' => $mime, 'caption' => $text, 'filename' => $_FILES['wa_file']['name']];
                if ($kind === 'audio') $msg['ptt'] = !empty($_POST['wa_ptt']);
            } elseif ($mediaUrl !== '') {
                $msg = ['type' => 'image', 'mediaUrl' => $mediaUrl, 'caption' => $text];
            } else {
                if ($text === '') throw new Exception('Type a message or attach media.');
                $msg = ['type' => 'text', 'text' => $text];
            }

            $res = wa_send_message($sess, $lead['phone'], $msg, $id, (int) $me['id']);
            if (!$res['ok']) throw new Exception('WhatsApp send failed: ' . $res['error']);
            flash('success', 'WhatsApp message sent.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('lead-view.php?id=' . $id);
}

// Status history
$history = db()->prepare(
    'SELECT h.*, sf.name AS from_name, sf.color AS from_color,
            st.name AS to_name,   st.color AS to_color,
            u.name AS changed_by_name
     FROM lead_status_history h
     LEFT JOIN lead_statuses sf ON sf.id = h.from_status_id
     LEFT JOIN lead_statuses st ON st.id = h.to_status_id
     LEFT JOIN users u          ON u.id  = h.changed_by
     WHERE h.lead_id = ? ORDER BY h.changed_at DESC'
);
$history->execute([$id]);
$history = $history->fetchAll();

// Followups
$followups = db()->prepare(
    'SELECT f.*, u.name AS creator_name
     FROM followups f LEFT JOIN users u ON u.id = f.created_by
     WHERE f.lead_id = ? ORDER BY f.is_done ASC, f.due_at ASC'
);
$followups->execute([$id]);
$followups = $followups->fetchAll();

$statuses = active_statuses();

// WhatsApp (only if a gateway is configured)
$waOn        = wa_enabled();
$waSessions  = [];
$waTemplates = [];
$waMsgs      = [];
if ($waOn) {
    wa_ensure_schema();
    $waSessions  = wa_connected_sessions();
    $waTemplates = db()->query('SELECT * FROM wa_templates ORDER BY name')->fetchAll();
    $wm = db()->prepare('SELECT * FROM wa_messages WHERE lead_id = ? ORDER BY id DESC LIMIT 20');
    $wm->execute([$id]);
    $waMsgs = $wm->fetchAll();
}

// Quotations for this lead
quote_ensure_schema();
$qStmt = db()->prepare('SELECT * FROM quotations WHERE lead_id = ? ORDER BY id DESC');
$qStmt->execute([$id]);
$quotes = $qStmt->fetchAll();

$active = 'leads';
$title  = $lead['name'];
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-start flex-wrap mb-3 gap-2">
  <div>
    <a href="<?= url('leads.php') ?>" class="text-decoration-none small text-muted">
      <i class="bi bi-arrow-left"></i> Back to Leads
    </a>
    <h4 class="mb-1 mt-1"><?= e($lead['name']) ?></h4>
    <div class="text-muted small">
      <?php if ($lead['company']): ?><?= e($lead['company']) ?> · <?php endif; ?>
      <i class="bi bi-calendar2-event"></i>
      Created <?= e(fmt_datetime($lead['created_at'])) ?> (<?= time_ago($lead['created_at']) ?>)
      <?php if ($lead['created_by_name']): ?> by <?= e($lead['created_by_name']) ?><?php endif; ?>
    </div>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= url('lead-form.php?id=' . $id) ?>" class="btn btn-sm btn-outline-secondary">
      <i class="bi bi-pencil"></i> Edit
    </a>
  </div>
</div>

<div class="row g-3">

  <!-- LEFT: Info + Notes -->
  <div class="col-lg-8">

    <!-- Lead info -->
    <div class="card mb-3">
      <div class="card-body">
        <div class="row g-3">
          <div class="col-md-6">
            <div class="text-muted small">Phone</div>
            <div><?php if ($lead['phone']): ?>
              <a href="tel:<?= e($lead['phone']) ?>"><?= e($lead['phone']) ?></a>
            <?php else: ?>—<?php endif; ?></div>
          </div>
          <div class="col-md-6">
            <div class="text-muted small">Email</div>
            <div><?php if ($lead['email']): ?>
              <a href="mailto:<?= e($lead['email']) ?>"><?= e($lead['email']) ?></a>
            <?php else: ?>—<?php endif; ?></div>
          </div>
          <div class="col-md-4">
            <div class="text-muted small">City</div>
            <div><?= e($lead['city'] ?: '—') ?></div>
          </div>
          <div class="col-md-4">
            <div class="text-muted small">Source</div>
            <div><?= e($lead['source_name'] ?: '—') ?></div>
          </div>
          <div class="col-md-4">
            <div class="text-muted small">Expected Value</div>
            <div><?= $lead['expected_value'] !== null ? money($lead['expected_value']) : '—' ?></div>
          </div>
          <?php if ($lead['requirement']): ?>
          <div class="col-12">
            <div class="text-muted small">Requirement</div>
            <div style="white-space:pre-wrap"><?= e($lead['requirement']) ?></div>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Quotations -->
    <div class="card mb-3">
      <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="bi bi-file-earmark-text"></i> Quotations</strong>
        <a href="<?= url('quotation-form.php?lead_id=' . $id) ?>" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> New Quotation</a>
      </div>
      <ul class="list-group list-group-flush">
        <?php if (!$quotes): ?>
          <li class="list-group-item text-muted small text-center py-3">No quotations yet.</li>
        <?php endif; ?>
        <?php foreach ($quotes as $qz): ?>
          <li class="list-group-item d-flex justify-content-between align-items-center">
            <div>
              <a href="<?= url('quotation-form.php?id=' . $qz['id']) ?>" class="fw-medium text-decoration-none"><?= e($qz['quote_number']) ?></a>
              <span class="text-muted small">· <?= e($qz['doc_type']) ?> · <?= e(fmt_date($qz['quote_date'])) ?><?= $qz['gst_enabled'] ? ' · GST' : '' ?></span>
            </div>
            <div class="d-flex align-items-center gap-2">
              <span class="fw-semibold"><?= money($qz['grand_total']) ?></span>
              <a href="<?= url('quotation-print.php?id=' . $qz['id']) ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="Print/PDF"><i class="bi bi-printer"></i></a>
              <a href="<?= url('quotation-form.php?id=' . $qz['id']) ?>" class="btn btn-sm btn-outline-secondary" title="Edit"><i class="bi bi-pencil"></i></a>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

    <?php if ($waOn): ?>
    <!-- WhatsApp: message this lead -->
    <div class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-whatsapp text-success"></i> WhatsApp</strong>
        <span class="text-muted small"><?= $lead['phone'] ? '— ' . e($lead['phone']) : '— no phone on this lead' ?></span></div>
      <div class="card-body">
        <?php if (!$waSessions): ?>
          <p class="text-muted small mb-0">No connected WhatsApp number. Connect one in <a href="<?= url('wa-sessions.php') ?>">WhatsApp → Sessions</a>.</p>
        <?php elseif (!$lead['phone']): ?>
          <p class="text-muted small mb-0">Add a phone number to this lead (Edit) to message on WhatsApp.</p>
        <?php else: ?>
          <form method="post" enctype="multipart/form-data" class="mb-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="wa_send">
            <div class="row g-2">
              <div class="col-md-6">
                <select name="session_id" class="form-select form-select-sm" required>
                  <?php foreach ($waSessions as $s): ?>
                    <option value="<?= $s['id'] ?>"><?= e($s['label']) ?> (<?= e($s['phone']) ?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-6">
                <select class="form-select form-select-sm" id="waTplPick" onchange="waApplyTpl()">
                  <option value="">— use a template —</option>
                  <?php foreach ($waTemplates as $t): ?>
                    <option value="<?= $t['id'] ?>"
                            data-body="<?= e((string) $t['body']) ?>"
                            data-media="<?= e((string) $t['media_url']) ?>"><?= e($t['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-12">
                <textarea name="wa_text" id="waText" rows="2" class="form-control form-control-sm" placeholder="Type a message…"></textarea>
              </div>
              <div class="col-md-7">
                <input type="file" name="wa_file" class="form-control form-control-sm" title="Attach image / audio / video / document">
              </div>
              <div class="col-md-5">
                <input type="url" name="wa_media_url" id="waMedia" class="form-control form-control-sm" placeholder="or media URL">
              </div>
              <div class="col-12 d-flex align-items-center gap-2">
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="wa_ptt" id="waPtt" value="1">
                  <label class="form-check-label small" for="waPtt">Send audio as voice note</label>
                </div>
                <button class="btn btn-sm btn-success ms-auto"><i class="bi bi-whatsapp"></i> Send</button>
              </div>
            </div>
          </form>

          <?php if ($waMsgs): ?>
            <div class="small text-muted mb-1">Recent</div>
            <div style="max-height:220px;overflow:auto">
              <?php foreach ($waMsgs as $m): ?>
                <div class="d-flex justify-content-between border-bottom py-1 small">
                  <div>
                    <span class="badge bg-<?= $m['direction'] === 'out' ? 'success' : 'secondary' ?>-subtle text-body"><?= $m['direction'] === 'out' ? '↑' : '↓' ?></span>
                    <?= e($m['body'] ?: ('[' . $m['type'] . ']')) ?>
                  </div>
                  <span class="text-muted" style="white-space:nowrap">
                    <?php if ($m['status'] === 'failed'): ?><span class="text-danger">failed</span> · <?php endif; ?>
                    <?= e(time_ago($m['created_at'])) ?>
                  </span>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- Add note → appended into Requirement above (no separate thread) -->
    <div class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-chat-left-text"></i> Add Note</strong>
        <span class="text-muted small">— added into Requirement above</span></div>
      <div class="card-body">
        <form method="post" class="mb-0">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="add_note">
          <textarea name="note" rows="2" class="form-control mb-2"
                    placeholder="Type a note... it will be added to the Requirement above" required></textarea>
          <button class="btn btn-sm btn-primary">
            <i class="bi bi-plus-lg"></i> Add to Requirement
          </button>
        </form>
      </div>
    </div>
  </div>

  <!-- RIGHT: Status, Followups, History -->
  <div class="col-lg-4">

    <!-- Status panel -->
    <div class="card mb-3">
      <div class="card-body">
        <div class="text-muted small">Current Status</div>
        <div class="mb-2"><?= status_badge($lead['status_id'] ? ['name' => $lead['status_name'], 'color' => $lead['status_color']] : null) ?></div>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="change_status">
          <div class="input-group input-group-sm">
            <select name="status_id" class="form-select">
              <option value="">— None —</option>
              <?php foreach ($statuses as $s): ?>
                <option value="<?= $s['id'] ?>" <?= $lead['status_id'] == $s['id'] ? 'selected' : '' ?>>
                  <?= e($s['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <button class="btn btn-primary">Change</button>
          </div>
        </form>

        <hr class="my-3">
        <div class="row g-2">
          <div class="col-6">
            <div class="text-muted small">Assigned</div>
            <div class="small"><?= e($lead['assignee_name'] ?: '—') ?></div>
          </div>
          <div class="col-6">
            <div class="text-muted small">Updated</div>
            <div class="small"><?= time_ago($lead['updated_at']) ?></div>
          </div>
        </div>
      </div>
    </div>

    <!-- Followups -->
    <div class="card mb-3">
      <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="bi bi-bell"></i> Follow-ups</strong>
        <button class="btn btn-sm btn-primary" data-bs-toggle="collapse" data-bs-target="#fuForm">
          <i class="bi bi-plus-lg"></i>
        </button>
      </div>

      <div id="fuForm" class="collapse">
        <div class="card-body border-bottom">
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_followup">
            <div class="mb-2">
              <label class="form-label small">Due date &amp; time</label>
              <input type="datetime-local" name="due_at" required class="form-control form-control-sm">
            </div>
            <div class="mb-2">
              <label class="form-label small">Note (optional)</label>
              <input type="text" name="fu_note" class="form-control form-control-sm" placeholder="What to do/say">
            </div>
            <button class="btn btn-sm btn-primary w-100">Add Follow-up</button>
          </form>
        </div>
      </div>

      <ul class="list-group list-group-flush">
        <?php if (!$followups): ?>
          <li class="list-group-item text-muted small text-center">No follow-ups.</li>
        <?php endif; ?>
        <?php foreach ($followups as $f): ?>
          <li class="list-group-item d-flex justify-content-between align-items-start gap-2 <?= $f['is_done'] ? 'text-muted text-decoration-line-through' : '' ?>">
            <div class="flex-grow-1 small">
              <div>
                <strong><?= fmt_datetime($f['due_at']) ?></strong>
                <?php
                  $overdue = !$f['is_done'] && strtotime($f['due_at']) < time();
                  if ($overdue): ?>
                    <span class="badge bg-danger ms-1">Overdue</span>
                <?php endif; ?>
              </div>
              <?php if ($f['note']): ?><div class="text-muted"><?= e($f['note']) ?></div><?php endif; ?>
            </div>
            <div class="d-flex gap-1">
              <button class="btn btn-sm btn-outline-info reschedule-btn"
                      data-fid="<?= $f['id'] ?>"
                      data-due="<?= e(date('Y-m-d\TH:i', strtotime($f['due_at']))) ?>"
                      title="Reschedule">
                <i class="bi bi-calendar2-event"></i>
              </button>
              <form method="post"><?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle_followup">
                <input type="hidden" name="followup_id" value="<?= $f['id'] ?>">
                <button class="btn btn-sm btn-outline-<?= $f['is_done'] ? 'secondary' : 'success' ?>" title="<?= $f['is_done'] ? 'Reopen' : 'Mark done' ?>">
                  <i class="bi bi-<?= $f['is_done'] ? 'arrow-counterclockwise' : 'check2' ?>"></i>
                </button>
              </form>
              <form method="post"><?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_followup">
                <input type="hidden" name="followup_id" value="<?= $f['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" data-confirm="Delete?">
                  <i class="bi bi-trash"></i>
                </button>
              </form>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

    <!-- Status history -->
    <div class="card">
      <div class="card-header"><strong><i class="bi bi-clock-history"></i> Status History</strong></div>
      <ul class="list-group list-group-flush">
        <?php if (!$history): ?>
          <li class="list-group-item text-muted small text-center">No changes yet.</li>
        <?php endif; ?>
        <?php foreach ($history as $h): ?>
          <li class="list-group-item small">
            <?php if ($h['from_status_id']): ?>
              <?= status_badge(['name' => $h['from_name'], 'color' => $h['from_color']]) ?>
              <i class="bi bi-arrow-right text-muted"></i>
            <?php endif; ?>
            <?= status_badge($h['to_status_id'] ? ['name' => $h['to_name'], 'color' => $h['to_color']] : null) ?>
            <div class="text-muted mt-1">
              <?= e($h['changed_by_name'] ?: 'system') ?> · <?= time_ago($h['changed_at']) ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

  </div>
</div>

<!-- Reschedule modal (shared, populated via JS) -->
<div class="modal fade" id="rescheduleModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reschedule_followup">
      <input type="hidden" name="followup_id" id="rsFid">
      <div class="modal-header">
        <h6 class="modal-title">Reschedule Follow-up</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label small">New due date &amp; time</label>
          <input type="datetime-local" name="due_at" id="rsDue" required class="form-control">
          <div class="form-text">Will be marked pending if it was done.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary"><i class="bi bi-check2"></i> Reschedule</button>
      </div>
    </form>
  </div>
</div>

<?php $pageScripts = <<<'HTML'
<script>
jQuery(function ($) {
    var rsModal = new bootstrap.Modal('#rescheduleModal');
    $(document).on('click', '.reschedule-btn', function () {
        var $b = $(this);
        $('#rsFid').val($b.data('fid'));
        $('#rsDue').val($b.data('due'));
        rsModal.show();
    });
});
// Fill the WhatsApp message box from a selected template
function waApplyTpl() {
    var sel = document.getElementById('waTplPick');
    if (!sel) return;
    var o = sel.options[sel.selectedIndex];
    if (!o || !o.value) return;
    document.getElementById('waText').value = o.getAttribute('data-body') || '';
    var media = o.getAttribute('data-media') || '';
    if (media) document.getElementById('waMedia').value = media;
}
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
