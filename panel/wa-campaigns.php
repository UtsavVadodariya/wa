<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();
wa_ensure_schema();

/** Build the message payload for a campaign + target name ({name} replaced). */
function campaign_payload(array $camp, string $targetName): array {
    if (!empty($camp['template_id'])) {
        $st = db()->prepare('SELECT * FROM wa_templates WHERE id=?');
        $st->execute([$camp['template_id']]);
        $tpl = $st->fetch();
        if ($tpl) {
            $body = str_replace('{name}', $targetName, (string) $tpl['body']);
            if ($tpl['type'] === 'text') return ['type' => 'text', 'text' => $body];
            return ['type' => $tpl['type'], 'mediaUrl' => $tpl['media_url'], 'caption' => $body];
        }
    }
    $msg = str_replace('{name}', $targetName, (string) $camp['message']);
    if (!empty($camp['media_url'])) return ['type' => 'image', 'mediaUrl' => $camp['media_url'], 'caption' => $msg];
    return ['type' => 'text', 'text' => $msg];
}

// ---------- AJAX: chats+groups for the picker ----------
if (($_GET['ajax'] ?? '') === 'chats') {
    header('Content-Type: application/json');
    $sess = wa_session((int) ($_GET['session_id'] ?? 0));
    if (!$sess) { echo json_encode(['error' => 'no session']); exit; }
    echo json_encode(['chats' => wa_fetch_chats($sess), 'groups' => wa_fetch_groups($sess)]);
    exit;
}

// ---------- AJAX: process next pending target ----------
if (($_GET['ajax'] ?? '') === 'process') {
    header('Content-Type: application/json');
    $cid = (int) ($_GET['id'] ?? 0);
    $st = db()->prepare('SELECT * FROM wa_campaigns WHERE id=?');
    $st->execute([$cid]);
    $camp = $st->fetch();
    if (!$camp) { echo json_encode(['error' => 'not found']); exit; }

    $sess = wa_session((int) $camp['session_id']);
    $progress = function () use ($cid) {
        $r = db()->prepare("SELECT
              SUM(status='sent') AS sent, SUM(status='failed') AS failed,
              SUM(status='pending') AS pending, COUNT(*) AS total
            FROM wa_campaign_targets WHERE campaign_id=?");
        $r->execute([$cid]);
        return $r->fetch();
    };

    // next pending
    $t = db()->prepare("SELECT * FROM wa_campaign_targets WHERE campaign_id=? AND status='pending' ORDER BY id LIMIT 1");
    $t->execute([$cid]);
    $target = $t->fetch();

    if (!$target || !$sess) {
        db()->prepare("UPDATE wa_campaigns SET status='done' WHERE id=?")->execute([$cid]);
        $p = $progress();
        echo json_encode(['done' => true] + array_map('intval', $p));
        exit;
    }

    $res = wa_send_message($sess, $target['chat_jid'], campaign_payload($camp, (string) $target['name']), null, (int) $me['id']);
    if ($res['ok']) {
        db()->prepare("UPDATE wa_campaign_targets SET status='sent', sent_at=NOW() WHERE id=?")->execute([$target['id']]);
        db()->prepare("UPDATE wa_campaigns SET sent=sent+1 WHERE id=?")->execute([$cid]);
    } else {
        db()->prepare("UPDATE wa_campaign_targets SET status='failed', error=? WHERE id=?")
            ->execute([mb_substr((string) $res['error'], 0, 250), $target['id']]);
        db()->prepare("UPDATE wa_campaigns SET failed=failed+1 WHERE id=?")->execute([$cid]);
    }

    $p = $progress();
    $done = (int) $p['pending'] === 0;
    if ($done) db()->prepare("UPDATE wa_campaigns SET status='done' WHERE id=?")->execute([$cid]);
    echo json_encode(['done' => $done, 'last' => $res['ok'] ? 'sent' : ('failed: ' . $res['error'])] + array_map('intval', $p));
    exit;
}

// ---------- POST: create / delete ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'create') {
            $sess = wa_session((int) ($_POST['session_id'] ?? 0));
            if (!$sess) throw new Exception('Choose a connected WhatsApp session.');
            $name = trim($_POST['name'] ?? '');
            if ($name === '') throw new Exception('Campaign name is required.');

            $src        = $_POST['src'] ?? 'custom';
            $templateId = $src === 'template' && ctype_digit((string) ($_POST['template_id'] ?? '')) ? (int) $_POST['template_id'] : null;
            $message    = trim($_POST['message'] ?? '');
            $mediaUrl   = trim($_POST['media_url'] ?? '');
            if (!$templateId && $message === '' && $mediaUrl === '') throw new Exception('Enter a message, pick a template, or add media.');

            // Resolve targets
            $targetType = $_POST['target'] ?? 'selected';
            $targets = []; // [ [jid, name], ... ]
            if ($targetType === 'all_chats') {
                foreach (wa_fetch_chats($sess) as $c) if (empty($c['isGroup'])) $targets[] = [$c['id'], $c['name'] ?? ''];
            } elseif ($targetType === 'all_groups') {
                foreach (wa_fetch_groups($sess) as $g) $targets[] = [$g['id'], $g['name'] ?? ''];
            } else {
                $sel = json_decode($_POST['selected_json'] ?? '[]', true);
                if (is_array($sel)) foreach ($sel as $s) if (!empty($s['jid'])) $targets[] = [$s['jid'], $s['name'] ?? ''];
            }
            // de-dup
            $seen = []; $clean = [];
            foreach ($targets as $tg) { if (isset($seen[$tg[0]])) continue; $seen[$tg[0]] = 1; $clean[] = $tg; }
            if (!$clean) throw new Exception('No recipients found for this selection.');

            db()->prepare('INSERT INTO wa_campaigns (session_id, name, message, media_url, template_id, status, total, created_by)
                           VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$sess['id'], $name, $message ?: null, $mediaUrl ?: null, $templateId, 'running', count($clean), (int) $me['id']]);
            $cid = (int) db()->lastInsertId();

            $ins = db()->prepare('INSERT INTO wa_campaign_targets (campaign_id, chat_jid, name) VALUES (?,?,?)');
            foreach ($clean as $tg) $ins->execute([$cid, $tg[0], mb_substr((string) $tg[1], 0, 150)]);

            flash('success', 'Campaign created with ' . count($clean) . ' recipients. Press Start to begin sending.');
            redirect('wa-campaigns.php?id=' . $cid);

        } elseif ($action === 'delete') {
            $cid = (int) $_POST['id'];
            db()->prepare('DELETE FROM wa_campaign_targets WHERE campaign_id=?')->execute([$cid]);
            db()->prepare('DELETE FROM wa_campaigns WHERE id=?')->execute([$cid]);
            flash('success', 'Campaign deleted.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('wa-campaigns.php' . (isset($cid) && $action !== 'delete' ? '?id=' . $cid : ''));
}

$detailId = (int) ($_GET['id'] ?? 0);
$sessions = wa_connected_sessions();
$templates = db()->query('SELECT id, name, type FROM wa_templates ORDER BY name')->fetchAll();

$active = 'whatsapp';
$title  = 'WhatsApp · Campaigns';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0">WhatsApp Campaigns</h4>
    <span class="text-muted small">Send a message to many chats/groups — paced to reduce ban risk.</span>
  </div>
  <?php if ($sessions): ?>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#campModal"><i class="bi bi-plus-lg"></i> New Campaign</button>
  <?php endif; ?>
</div>

<?php $waTab = 'campaigns'; include __DIR__ . '/includes/wa_nav.php'; ?>

<?php if (!$sessions): ?>
  <div class="alert alert-warning">No connected WhatsApp session. Connect one in <a href="<?= url('wa-sessions.php') ?>">Sessions</a> first.</div>
<?php endif; ?>

<?php
// ---------- DETAIL VIEW ----------
if ($detailId):
    $st = db()->prepare('SELECT c.*, s.label AS session_label FROM wa_campaigns c LEFT JOIN wa_sessions s ON s.id=c.session_id WHERE c.id=?');
    $st->execute([$detailId]);
    $camp = $st->fetch();
    if (!$camp): ?>
      <div class="alert alert-danger">Campaign not found.</div>
    <?php else:
      $tg = db()->prepare('SELECT * FROM wa_campaign_targets WHERE campaign_id=? ORDER BY id');
      $tg->execute([$detailId]);
      $targets = $tg->fetchAll();
      $pendingCount = 0; foreach ($targets as $t) if ($t['status'] === 'pending') $pendingCount++;
    ?>
      <div class="card mb-3" data-campaign="<?= $detailId ?>">
        <div class="card-header d-flex justify-content-between align-items-center">
          <span><i class="bi bi-megaphone"></i> <?= e($camp['name']) ?> <span class="text-muted small">· via <?= e($camp['session_label']) ?></span></span>
          <a href="<?= url('wa-campaigns.php') ?>" class="btn btn-sm btn-light">All campaigns</a>
        </div>
        <div class="card-body">
          <div class="d-flex gap-3 flex-wrap mb-3">
            <div><span class="kpi-value" id="cTotal"><?= (int) $camp['total'] ?></span><div class="kpi-label">Total</div></div>
            <div><span class="kpi-value text-success" id="cSent"><?= (int) $camp['sent'] ?></span><div class="kpi-label">Sent</div></div>
            <div><span class="kpi-value text-danger" id="cFailed"><?= (int) $camp['failed'] ?></span><div class="kpi-label">Failed</div></div>
            <div><span class="kpi-value text-warning" id="cPending"><?= $pendingCount ?></span><div class="kpi-label">Pending</div></div>
          </div>
          <div class="progress mb-3" style="height:10px">
            <div class="progress-bar" id="cBar" style="width:<?= $camp['total'] ? round(($camp['sent'] + $camp['failed']) / $camp['total'] * 100) : 0 ?>%"></div>
          </div>
          <div class="d-flex gap-2 align-items-center">
            <button class="btn btn-success btn-sm" id="cStart"><i class="bi bi-play-fill"></i> Start</button>
            <button class="btn btn-light btn-sm" id="cStop" disabled><i class="bi bi-pause-fill"></i> Stop</button>
            <label class="small text-muted ms-2">Delay/msg
              <select id="cDelay" class="form-select form-select-sm d-inline-block" style="width:auto">
                <option value="3000">3s</option>
                <option value="5000" selected>5s</option>
                <option value="8000">8s</option>
                <option value="12000">12s</option>
              </select>
            </label>
            <span class="small text-muted" id="cMsg"></span>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-header">Recipients</div>
        <div class="table-responsive" style="max-height:420px;overflow:auto">
          <table class="table table-clean table-sm align-middle mb-0">
            <thead><tr><th class="ps-3">Name / JID</th><th>Status</th><th class="pe-3">Error</th></tr></thead>
            <tbody>
              <?php foreach ($targets as $t):
                $cls = ['sent' => 'success', 'failed' => 'danger', 'pending' => 'warning'][$t['status']] ?? 'secondary'; ?>
                <tr>
                  <td class="ps-3 small"><?= e($t['name'] ?: $t['chat_jid']) ?><div class="text-muted" style="font-size:.7rem"><?= e($t['chat_jid']) ?></div></td>
                  <td><span class="badge bg-<?= $cls ?>-subtle text-<?= $cls ?>"><?= e($t['status']) ?></span></td>
                  <td class="pe-3 small text-danger"><?= e($t['error'] ?: '') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <?php $pageScripts = <<<'HTML'
<script>
jQuery(function ($) {
  var running = false;
  function setBtns(on){ running=on; $('#cStart').prop('disabled',on); $('#cStop').prop('disabled',!on); }
  function step() {
    if (!running) return;
    $.getJSON('wa-campaigns.php?ajax=process&id=' + CAMPAIGN_ID, function (d) {
      if (d.error) { $('#cMsg').text(d.error); setBtns(false); return; }
      $('#cSent').text(d.sent); $('#cFailed').text(d.failed); $('#cPending').text(d.pending); $('#cTotal').text(d.total);
      var pct = d.total ? Math.round((d.sent + d.failed) / d.total * 100) : 0;
      $('#cBar').css('width', pct + '%');
      if (d.last) $('#cMsg').text(d.last);
      if (d.done) { setBtns(false); $('#cMsg').text('Done ✓ — reload to see all rows'); return; }
      setTimeout(step, parseInt($('#cDelay').val(), 10) || 5000);
    }).fail(function(){ $('#cMsg').text('Network error — paused'); setBtns(false); });
  }
  $('#cStart').on('click', function () { setBtns(true); step(); });
  $('#cStop').on('click', function () { setBtns(false); $('#cMsg').text('Paused'); });
});
</script>
HTML;
      $pageScripts = str_replace('CAMPAIGN_ID', (string) $detailId, $pageScripts);
    endif;

// ---------- LIST VIEW ----------
else:
  $camps = db()->query('SELECT c.*, s.label AS session_label FROM wa_campaigns c LEFT JOIN wa_sessions s ON s.id=c.session_id ORDER BY c.id DESC')->fetchAll();
?>
  <div class="card">
    <div class="table-responsive">
      <table class="table table-clean align-middle mb-0">
        <thead><tr><th class="ps-3">Campaign</th><th>Session</th><th>Progress</th><th>Status</th><th class="text-end pe-3">Actions</th></tr></thead>
        <tbody>
          <?php if (!$camps): ?>
            <tr><td colspan="5" class="text-center text-muted py-5">No campaigns yet.</td></tr>
          <?php endif; ?>
          <?php foreach ($camps as $c):
            $pct = $c['total'] ? round(($c['sent'] + $c['failed']) / $c['total'] * 100) : 0; ?>
            <tr>
              <td class="ps-3"><a href="<?= url('wa-campaigns.php?id=' . $c['id']) ?>" class="fw-medium text-decoration-none"><?= e($c['name']) ?></a></td>
              <td class="small"><?= e($c['session_label'] ?? '—') ?></td>
              <td style="min-width:160px">
                <div class="progress" style="height:8px"><div class="progress-bar" style="width:<?= $pct ?>%"></div></div>
                <span class="small text-muted"><?= (int) $c['sent'] ?>/<?= (int) $c['total'] ?> sent<?= $c['failed'] ? ', ' . (int) $c['failed'] . ' failed' : '' ?></span>
              </td>
              <td><span class="badge bg-secondary-subtle text-body"><?= e($c['status']) ?></span></td>
              <td class="text-end pe-3">
                <a href="<?= url('wa-campaigns.php?id=' . $c['id']) ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i></a>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= $c['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger" data-confirm="Delete campaign?"><i class="bi bi-trash"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<!-- Create modal -->
<div class="modal fade" id="campModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <input type="hidden" name="selected_json" id="selJson" value="[]">
      <div class="modal-header"><h6 class="modal-title">New Campaign</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label small">Send from</label>
            <select name="session_id" id="campSession" required class="form-select">
              <?php foreach ($sessions as $s): ?>
                <option value="<?= $s['id'] ?>"><?= e($s['label']) ?> (<?= e($s['phone']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label small">Campaign name</label>
            <input type="text" name="name" required class="form-control" placeholder="e.g. Diwali offer">
          </div>

          <div class="col-12">
            <label class="form-label small">Message source</label>
            <div class="btn-group w-100" role="group">
              <input type="radio" class="btn-check" name="src" id="srcCustom" value="custom" checked onchange="campSrc()">
              <label class="btn btn-outline-secondary" for="srcCustom">Custom message</label>
              <input type="radio" class="btn-check" name="src" id="srcTpl" value="template" onchange="campSrc()">
              <label class="btn btn-outline-secondary" for="srcTpl">Template</label>
            </div>
          </div>

          <div class="col-12" id="customWrap">
            <label class="form-label small">Message ( <code>{name}</code> = contact name )</label>
            <textarea name="message" rows="3" class="form-control" placeholder="Hi {name}, ..."></textarea>
            <label class="form-label small mt-2">Media URL (optional, public link — sent as image with the text as caption)</label>
            <input type="url" name="media_url" class="form-control" placeholder="https://...">
          </div>
          <div class="col-12 d-none" id="tplWrap">
            <label class="form-label small">Template</label>
            <select name="template_id" class="form-select">
              <option value="">— select —</option>
              <?php foreach ($templates as $t): ?>
                <option value="<?= $t['id'] ?>"><?= e($t['name']) ?> (<?= e($t['type']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-12">
            <label class="form-label small">Recipients</label>
            <select name="target" id="campTarget" class="form-select" onchange="campTarget()">
              <option value="all_chats">All personal chats</option>
              <option value="all_groups">All groups</option>
              <option value="selected" selected>Selected chats / groups</option>
            </select>
          </div>

          <div class="col-12 d-none" id="pickWrap">
            <div class="d-flex justify-content-between align-items-center mb-1">
              <span class="small text-muted">Pick recipients</span>
              <button type="button" class="btn btn-sm btn-light" onclick="campLoad()"><i class="bi bi-arrow-repeat"></i> Load chats &amp; groups</button>
            </div>
            <input type="text" class="form-control form-control-sm mb-2" id="pickSearch" placeholder="Search…" onkeyup="campFilter()">
            <div id="pickList" class="border rounded p-2" style="max-height:240px;overflow:auto">
              <div class="text-muted small">Click “Load chats &amp; groups”.</div>
            </div>
          </div>
        </div>

        <div class="alert alert-warning small mt-3 mb-0">
          <i class="bi bi-exclamation-triangle"></i> Bulk sending can get a number banned. Keep lists small, use a delay, and only message people who expect you.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Create campaign</button>
      </div>
    </form>
  </div>
</div>

<?php
// Append create-modal JS (keep any detail-view $pageScripts already set)
$pageScripts = ($pageScripts ?? '') . <<<'HTML'
<script>
function campSrc(){ var t=document.getElementById('srcTpl').checked;
  document.getElementById('tplWrap').classList.toggle('d-none',!t);
  document.getElementById('customWrap').classList.toggle('d-none',t); }
function campTarget(){ var v=document.getElementById('campTarget').value;
  document.getElementById('pickWrap').classList.toggle('d-none', v!=='selected'); }
function campLoad(){
  var sid=document.getElementById('campSession').value;
  var box=document.getElementById('pickList'); box.innerHTML='<div class="text-muted small">Loading…</div>';
  fetch('wa-campaigns.php?ajax=chats&session_id='+sid).then(r=>r.json()).then(function(d){
    if(d.error){ box.innerHTML='<div class="text-danger small">'+d.error+'</div>'; return; }
    var html='';
    (d.groups||[]).forEach(function(g){ html+=row(g.id, (g.name||g.id)+' · group ('+(g.size||0)+')'); });
    (d.chats||[]).filter(function(c){return !c.isGroup;}).forEach(function(c){ html+=row(c.id, c.name||c.id); });
    box.innerHTML = html || '<div class="text-muted small">No chats/groups found (open WhatsApp on the phone so it syncs).</div>';
  }).catch(function(){ box.innerHTML='<div class="text-danger small">Failed to load.</div>'; });
}
function row(jid,label){
  return '<div class="form-check pick-item"><input class="form-check-input pick-cb" type="checkbox" value="'+encodeURIComponent(jid)+'" data-name="'+escapeHtml(label)+'"><label class="form-check-label small">'+escapeHtml(label)+'</label></div>';
}
function escapeHtml(s){ return String(s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
function campFilter(){ var q=document.getElementById('pickSearch').value.toLowerCase();
  document.querySelectorAll('#pickList .pick-item').forEach(function(el){ el.style.display = el.textContent.toLowerCase().indexOf(q)>=0?'':'none'; }); }
// collect selection into hidden field on submit
document.addEventListener('submit', function(e){
  if(!e.target.querySelector('#selJson')) return;
  var arr=[]; document.querySelectorAll('#pickList .pick-cb:checked').forEach(function(cb){
    arr.push({jid:decodeURIComponent(cb.value), name:cb.getAttribute('data-name')||''}); });
  document.getElementById('selJson').value=JSON.stringify(arr);
});
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
