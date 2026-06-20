<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();
wa_ensure_schema();

// ---------- AJAX: live status + QR (proxied so the api_key stays server-side) ----------
if (($_GET['ajax'] ?? '') === 'status') {
    header('Content-Type: application/json');
    $id  = (int) ($_GET['id'] ?? 0);
    $row = wa_session($id);
    if (!$row) { echo json_encode(['error' => 'not found']); exit; }

    $res = wa_api('GET', "/sessions/{$row['session_key']}/status");
    if ($res['ok'] && is_array($res['data'])) {
        $d = $res['data'];
        $status = $d['status'] ?? $row['status'];
        $phone  = '';
        if (!empty($d['me'])) { $phone = preg_replace('/\D/', '', explode(':', explode('@', $d['me'])[0])[0]); }
        // Persist what the gateway reports
        if ($status === 'connected') {
            db()->prepare('UPDATE wa_sessions SET status=?, phone=?, qr=NULL WHERE id=?')
                ->execute(['connected', $phone ?: $row['phone'], $id]);
        } else {
            db()->prepare('UPDATE wa_sessions SET status=?, qr=? WHERE id=?')
                ->execute([$status, $d['qr'] ?? null, $id]);
        }
        echo json_encode(['status' => $status, 'qr' => $d['qr'] ?? null, 'phone' => $phone ?: $row['phone']]);
    } else {
        echo json_encode(['status' => $row['status'], 'qr' => $row['qr'], 'phone' => $row['phone'],
                          'gateway_error' => $res['error']]);
    }
    exit;
}

// ---------- POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if (!wa_enabled()) throw new Exception('WhatsApp gateway is not configured in config.php.');

        if ($action === 'add') {
            $label = trim($_POST['label'] ?? '');
            if ($label === '') throw new Exception('Give this phone a label.');
            $key = 'ew_' . bin2hex(random_bytes(6));
            db()->prepare('INSERT INTO wa_sessions (session_key, label, status, created_by) VALUES (?,?,?,?)')
                ->execute([$key, $label, 'connecting', (int) $me['id']]);
            $res = wa_api('POST', '/sessions', ['id' => $key]);
            if (!$res['ok']) throw new Exception('Gateway: ' . $res['error']);
            flash('success', 'Session created — scan the QR with WhatsApp on that phone.');

        } elseif ($action === 'reconnect') {
            $row = wa_session((int) $_POST['id']);
            if (!$row) throw new Exception('Session not found.');
            $res = wa_api('POST', '/sessions', ['id' => $row['session_key']]);
            if (!$res['ok']) throw new Exception('Gateway: ' . $res['error']);
            db()->prepare('UPDATE wa_sessions SET status=? WHERE id=?')->execute(['connecting', $row['id']]);
            flash('success', 'Reconnecting…');

        } elseif ($action === 'delete') {
            $row = wa_session((int) $_POST['id']);
            if ($row) {
                wa_api('DELETE', "/sessions/{$row['session_key']}");
                db()->prepare('DELETE FROM wa_sessions WHERE id=?')->execute([$row['id']]);
            }
            flash('success', 'Session removed.');

        } elseif ($action === 'send_test') {
            $row = wa_session((int) $_POST['id']);
            if (!$row) throw new Exception('Session not found.');
            $to   = trim($_POST['to'] ?? '');
            $text = trim($_POST['text'] ?? '');
            if ($to === '' || $text === '') throw new Exception('Enter number and message.');
            $res = wa_api('POST', "/sessions/{$row['session_key']}/send", [
                'to' => wa_normalize_phone($to), 'type' => 'text', 'text' => $text,
            ]);
            if (!$res['ok']) throw new Exception('Send failed: ' . $res['error']);
            db()->prepare(
                'INSERT INTO wa_messages (session_id, direction, chat_jid, type, body, wa_message_id, created_by, created_at)
                 VALUES (?, "out", ?, "text", ?, ?, ?, NOW())'
            )->execute([$row['id'], wa_to_jid($to), $text, $res['data']['id'] ?? null, (int) $me['id']]);
            flash('success', 'Test message sent.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('wa-sessions.php');
}

$sessions = db()->query('SELECT * FROM wa_sessions ORDER BY id DESC')->fetchAll();

$active = 'whatsapp';
$title  = 'WhatsApp · Sessions';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0">WhatsApp Sessions</h4>
    <span class="text-muted small">Connect phones by scanning a QR — each phone is one session.</span>
  </div>
  <?php if (wa_enabled()): ?>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addModal">
      <i class="bi bi-plus-lg"></i> Connect a phone
    </button>
  <?php endif; ?>
</div>

<?php $waTab = 'sessions'; include __DIR__ . '/includes/wa_nav.php'; ?>

<?php if (!wa_enabled()): ?>
  <div class="alert alert-warning">
    <strong>Gateway not configured.</strong> Set <code>whatsapp.gateway_url</code> and
    <code>whatsapp.api_key</code> in <code>config.php</code> (and run the Node gateway on your VPS).
  </div>
<?php endif; ?>

<div class="row g-3">
  <?php if (!$sessions): ?>
    <div class="col-12"><div class="card"><div class="card-body text-center text-muted py-5">
      No phones connected yet.
    </div></div></div>
  <?php endif; ?>

  <?php foreach ($sessions as $s):
    $badge = ['connected' => 'success', 'qr' => 'info', 'connecting' => 'warning',
              'disconnected' => 'secondary', 'logged_out' => 'danger'][$s['status']] ?? 'secondary';
  ?>
    <div class="col-md-6 col-lg-4">
      <div class="card h-100" data-session="<?= $s['id'] ?>">
        <div class="card-body">
          <div class="d-flex justify-content-between align-items-start mb-2">
            <div>
              <h6 class="mb-0"><?= e($s['label']) ?></h6>
              <span class="text-muted small js-phone"><?= e($s['phone'] ?: '—') ?></span>
            </div>
            <span class="badge bg-<?= $badge ?>-subtle text-<?= $badge ?> js-status"><?= e($s['status']) ?></span>
          </div>

          <div class="js-qr text-center my-2" <?= $s['status'] === 'connected' ? 'style="display:none"' : '' ?>>
            <?php if ($s['qr']): ?>
              <img src="<?= e($s['qr']) ?>" alt="QR" style="width:200px;height:200px;border-radius:8px;background:#fff;padding:6px">
            <?php else: ?>
              <div class="text-muted small py-4">Waiting for QR… <div class="spinner-border spinner-border-sm mt-2"></div></div>
            <?php endif; ?>
            <div class="text-muted small mt-1">WhatsApp → Linked devices → Link a device</div>
          </div>

          <div class="js-connected <?= $s['status'] === 'connected' ? '' : 'd-none' ?>">
            <div class="alert alert-success small py-2 mb-2"><i class="bi bi-check-circle"></i> Connected</div>
            <form method="post" class="d-flex gap-1 mb-2">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="send_test">
              <input type="hidden" name="id" value="<?= $s['id'] ?>">
              <input type="text" name="to" class="form-control form-control-sm" placeholder="Test number" style="max-width:120px">
              <input type="text" name="text" class="form-control form-control-sm" placeholder="Message">
              <button class="btn btn-sm btn-success"><i class="bi bi-send"></i></button>
            </form>
          </div>
        </div>
        <div class="card-footer d-flex gap-2">
          <form method="post" class="d-inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reconnect">
            <input type="hidden" name="id" value="<?= $s['id'] ?>">
            <button class="btn btn-sm btn-light"><i class="bi bi-arrow-repeat"></i> Reconnect</button>
          </form>
          <form method="post" class="d-inline ms-auto">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= $s['id'] ?>">
            <button class="btn btn-sm btn-outline-danger" data-confirm="Remove this session? The phone will be unlinked.">
              <i class="bi bi-trash"></i>
            </button>
          </form>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<!-- Add modal -->
<div class="modal fade" id="addModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add">
      <div class="modal-header"><h6 class="modal-title">Connect a phone</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <label class="form-label small">Label (e.g. "Sales phone", "Drashty")</label>
        <input type="text" name="label" required class="form-control" placeholder="Which phone is this?">
        <div class="form-text mt-2">After saving, a QR appears on its card. On that phone open
          WhatsApp → <strong>Linked devices</strong> → <strong>Link a device</strong> and scan it.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Create &amp; show QR</button>
      </div>
    </form>
  </div>
</div>

<?php $pageScripts = <<<'HTML'
<script>
jQuery(function ($) {
  // Poll status/QR for any session that isn't connected yet.
  function poll($card) {
    var id = $card.data('session');
    $.getJSON('wa-sessions.php?ajax=status&id=' + id, function (d) {
      var badgeMap = {connected:'success', qr:'info', connecting:'warning', disconnected:'secondary', logged_out:'danger'};
      var cls = badgeMap[d.status] || 'secondary';
      $card.find('.js-status').attr('class', 'badge bg-' + cls + '-subtle text-' + cls + ' js-status').text(d.status);

      if (d.status === 'connected') {
        $card.find('.js-qr').hide();
        $card.find('.js-connected').removeClass('d-none');
        if (d.phone) $card.find('.js-phone').text(d.phone);
      } else {
        $card.find('.js-connected').addClass('d-none');
        $card.find('.js-qr').show();
        if (d.qr) {
          var $img = $card.find('.js-qr img');
          if (!$img.length) {
            $card.find('.js-qr').html('<img alt="QR" style="width:200px;height:200px;border-radius:8px;background:#fff;padding:6px">');
            $img = $card.find('.js-qr img');
          }
          $img.attr('src', d.qr);
        }
      }
    });
  }

  $('[data-session]').each(function () {
    var $card = $(this);
    if ($card.find('.js-status').text().trim() !== 'connected') {
      poll($card);
      setInterval(function () { poll($card); }, 4000);
    }
  });
});
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
