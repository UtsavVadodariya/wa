<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();
quote_ensure_schema();

$id      = (int) ($_GET['id'] ?? 0);
$leadId  = (int) ($_GET['lead_id'] ?? 0);
$isEdit  = $id > 0;

// ---------- POST ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? 'save';
    try {
        if ($action === 'delete') {
            $did = (int) $_POST['id'];
            $lk = db()->prepare('SELECT lead_id FROM quotations WHERE id=?'); $lk->execute([$did]); $back = (int) $lk->fetchColumn();
            db()->prepare('DELETE FROM quotation_items WHERE quotation_id=?')->execute([$did]);
            db()->prepare('DELETE FROM quotations WHERE id=?')->execute([$did]);
            flash('success', 'Quotation deleted.');
            redirect($back ? 'lead-view.php?id=' . $back : 'leads.php');
        }

        // Gather items
        $names = $_POST['item_product_name'] ?? [];
        $items = [];
        foreach ($names as $i => $pn) {
            $pn  = trim((string) $pn);
            $qty = (float) ($_POST['item_qty'][$i] ?? 0);
            if ($pn === '' && $qty == 0) continue;
            $items[] = [
                'product_name' => $pn,
                'product_code' => trim((string) ($_POST['item_code'][$i] ?? '')),
                'description'  => trim((string) ($_POST['item_desc'][$i] ?? '')),
                'hsn_code'     => trim((string) ($_POST['item_hsn'][$i] ?? '')),
                'qty'          => $qty,
                'unit'         => trim((string) ($_POST['item_unit'][$i] ?? '')),
                'rate'         => (float) ($_POST['item_rate'][$i] ?? 0),
                'discount_pct' => (float) ($_POST['item_disc'][$i] ?? 0),
                'gst_pct'      => (float) ($_POST['item_gst'][$i] ?? 0),
            ];
        }
        if (!$items) throw new Exception('Add at least one item.');

        $q = [
            'lead_id'          => $leadId ?: (int) ($_POST['lead_id'] ?? 0) ?: null,
            'doc_type'         => trim($_POST['doc_type'] ?? 'Quotation') ?: 'Quotation',
            'quote_date'       => trim($_POST['quote_date'] ?? '') ?: date('Y-m-d'),
            'cust_name'        => trim($_POST['cust_name'] ?? ''),
            'cust_company'     => trim($_POST['cust_company'] ?? ''),
            'cust_phone'       => trim($_POST['cust_phone'] ?? ''),
            'cust_email'       => trim($_POST['cust_email'] ?? ''),
            'cust_address'     => trim($_POST['cust_address'] ?? ''),
            'cust_gstin'       => trim($_POST['cust_gstin'] ?? ''),
            'cust_state'       => trim($_POST['cust_state'] ?? ''),
            'gst_enabled'      => empty($_POST['gst_enabled']) ? 0 : 1,
            'currency_symbol'  => setting('currency_symbol', '₹'),
            'packing_charge'   => (float) ($_POST['packing_charge'] ?? 0),
            'transport_charge' => (float) ($_POST['transport_charge'] ?? 0),
            'tcs_amt'          => (float) ($_POST['tcs_amt'] ?? 0),
            'round_off'        => (float) ($_POST['round_off'] ?? 0),
            'remarks'          => trim($_POST['remarks'] ?? ''),
            'note'             => trim($_POST['note'] ?? ''),
        ];
        $tot = quote_totals($items, $q);

        if ($isEdit) {
            db()->prepare('UPDATE quotations SET doc_type=?, quote_date=?, cust_name=?, cust_company=?, cust_phone=?, cust_email=?, cust_address=?, cust_gstin=?, cust_state=?, gst_enabled=?, currency_symbol=?, packing_charge=?, transport_charge=?, tcs_amt=?, round_off=?, taxable_amt=?, gst_amt=?, grand_total=?, remarks=?, note=? WHERE id=?')
                ->execute([$q['doc_type'], $q['quote_date'], $q['cust_name'], $q['cust_company'], $q['cust_phone'], $q['cust_email'], $q['cust_address'], $q['cust_gstin'], $q['cust_state'], $q['gst_enabled'], $q['currency_symbol'], $q['packing_charge'], $q['transport_charge'], $q['tcs_amt'], $q['round_off'], $tot['taxable'], $tot['gst'], $tot['grand'], $q['remarks'], $q['note'], $id]);
            db()->prepare('DELETE FROM quotation_items WHERE quotation_id=?')->execute([$id]);
            $qid = $id;
        } else {
            db()->prepare('INSERT INTO quotations (lead_id, doc_type, quote_number, quote_date, cust_name, cust_company, cust_phone, cust_email, cust_address, cust_gstin, cust_state, gst_enabled, currency_symbol, packing_charge, transport_charge, tcs_amt, round_off, taxable_amt, gst_amt, grand_total, remarks, note, created_by)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$q['lead_id'], $q['doc_type'], quote_next_number($q['doc_type']), $q['quote_date'], $q['cust_name'], $q['cust_company'], $q['cust_phone'], $q['cust_email'], $q['cust_address'], $q['cust_gstin'], $q['cust_state'], $q['gst_enabled'], $q['currency_symbol'], $q['packing_charge'], $q['transport_charge'], $q['tcs_amt'], $q['round_off'], $tot['taxable'], $tot['gst'], $tot['grand'], $q['remarks'], $q['note'], (int) $me['id']]);
            $qid = (int) db()->lastInsertId();
        }

        $ins = db()->prepare('INSERT INTO quotation_items (quotation_id, sort_order, product_name, product_code, description, hsn_code, qty, unit, rate, discount_pct, gst_pct, amount) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($items as $i => $it) {
            $ins->execute([$qid, $i, $it['product_name'], $it['product_code'], $it['description'], $it['hsn_code'], $it['qty'], $it['unit'], $it['rate'], $it['discount_pct'], $it['gst_pct'], quote_item_amount($it)]);
        }

        flash('success', 'Quotation saved.');
        redirect('quotation-form.php?id=' . $qid);
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
}

// ---------- Load for edit / prefill from lead ----------
$q = [
    'doc_type' => 'Quotation', 'quote_number' => '(auto)', 'quote_date' => date('Y-m-d'),
    'cust_name' => '', 'cust_company' => '', 'cust_phone' => '', 'cust_email' => '',
    'cust_address' => '', 'cust_gstin' => '', 'cust_state' => setting('company_state', ''),
    'gst_enabled' => 1, 'packing_charge' => '', 'transport_charge' => '', 'tcs_amt' => '',
    'round_off' => '', 'remarks' => '', 'note' => '', 'lead_id' => $leadId ?: null,
];
$items = [];

if ($isEdit) {
    $st = db()->prepare('SELECT * FROM quotations WHERE id=?'); $st->execute([$id]);
    $found = $st->fetch();
    if (!$found) { flash('danger', 'Quotation not found.'); redirect('leads.php'); }
    $q = array_merge($q, $found);
    $leadId = (int) $q['lead_id'];
    $it = db()->prepare('SELECT * FROM quotation_items WHERE quotation_id=? ORDER BY sort_order'); $it->execute([$id]);
    $items = $it->fetchAll();
} elseif ($leadId) {
    $st = db()->prepare('SELECT * FROM leads WHERE id=?'); $st->execute([$leadId]);
    $lead = $st->fetch();
    if ($lead) {
        $q['cust_name']    = $lead['name'];
        $q['cust_company'] = $lead['company'];
        $q['cust_phone']   = $lead['phone'];
        $q['cust_email']   = $lead['email'];
    }
}
if (!$items) $items = [['product_name' => '', 'product_code' => '', 'description' => '', 'hsn_code' => '', 'qty' => '', 'unit' => '', 'rate' => '', 'discount_pct' => '', 'gst_pct' => '']];

$cur = setting('currency_symbol', '₹');
$active = 'leads';
$title  = $isEdit ? 'Edit Quotation' : 'New Quotation';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0"><?= $isEdit ? 'Edit' : 'New' ?> Quotation</h4>
    <span class="text-muted small">No: <?= e($q['quote_number']) ?></span>
  </div>
  <div class="d-flex gap-2">
    <?php if ($isEdit): ?>
      <a href="<?= url('quotation-print.php?id=' . $id) ?>" target="_blank" class="btn btn-outline-secondary"><i class="bi bi-printer"></i> Print / PDF</a>
    <?php endif; ?>
    <a href="<?= url($leadId ? 'lead-view.php?id=' . $leadId : 'leads.php') ?>" class="btn btn-sm btn-light"><i class="bi bi-arrow-left"></i> Back</a>
  </div>
</div>

<form method="post" id="qForm">
  <?= csrf_field() ?>
  <input type="hidden" name="lead_id" value="<?= (int) $leadId ?>">

  <div class="card mb-3">
    <div class="card-body">
      <div class="row g-3">
        <div class="col-md-3">
          <label class="form-label small">Document type</label>
          <input type="text" name="doc_type" class="form-control" list="docTypes" value="<?= e($q['doc_type']) ?>">
          <datalist id="docTypes">
            <option value="Quotation"><option value="Invoice"><option value="Tax Invoice">
            <option value="Proforma Invoice"><option value="Sales Order"><option value="Purchase Order">
          </datalist>
        </div>
        <div class="col-md-3">
          <label class="form-label small">Date</label>
          <input type="date" name="quote_date" class="form-control" value="<?= e($q['quote_date']) ?>">
        </div>
        <div class="col-md-6 d-flex align-items-end">
          <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" id="gstEnabled" name="gst_enabled" value="1" <?= $q['gst_enabled'] ? 'checked' : '' ?> onchange="recalc()">
            <label class="form-check-label" for="gstEnabled"><strong>GST</strong> <span class="text-muted small">(on = show CGST/SGST/IGST + HSN)</span></label>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="card mb-3">
    <div class="card-header">Customer (Buyer)</div>
    <div class="card-body">
      <div class="row g-3">
        <div class="col-md-4"><label class="form-label small">Name</label><input type="text" name="cust_name" class="form-control" value="<?= e($q['cust_name']) ?>"></div>
        <div class="col-md-4"><label class="form-label small">Company</label><input type="text" name="cust_company" class="form-control" value="<?= e($q['cust_company']) ?>"></div>
        <div class="col-md-4"><label class="form-label small">Phone</label><input type="text" name="cust_phone" class="form-control" value="<?= e($q['cust_phone']) ?>"></div>
        <div class="col-md-4"><label class="form-label small">Email</label><input type="text" name="cust_email" class="form-control" value="<?= e($q['cust_email']) ?>"></div>
        <div class="col-md-4"><label class="form-label small">GSTIN</label><input type="text" name="cust_gstin" class="form-control" value="<?= e($q['cust_gstin']) ?>"></div>
        <div class="col-md-4"><label class="form-label small">State (for CGST/SGST vs IGST)</label><input type="text" name="cust_state" class="form-control" value="<?= e($q['cust_state']) ?>"></div>
        <div class="col-12"><label class="form-label small">Address</label><textarea name="cust_address" rows="2" class="form-control"><?= e($q['cust_address']) ?></textarea></div>
      </div>
    </div>
  </div>

  <div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
      <span>Items</span>
      <button type="button" class="btn btn-sm btn-light" onclick="addRow()"><i class="bi bi-plus-lg"></i> Add row</button>
    </div>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-0" id="itemsTable">
        <thead><tr>
          <th style="min-width:200px">Product / Description</th>
          <th class="gst-col" style="width:90px">HSN</th>
          <th style="width:80px">Qty</th>
          <th style="width:120px">Rate (<?= e($cur) ?>)</th>
          <th style="width:80px">Disc %</th>
          <th class="gst-col" style="width:80px">GST %</th>
          <th class="text-end" style="width:120px">Amount</th>
          <th style="width:36px"></th>
        </tr></thead>
        <tbody id="itemsBody">
          <?php foreach ($items as $it): ?>
          <tr class="item-row">
            <td>
              <input type="text" name="item_product_name[]" class="form-control form-control-sm mb-1" placeholder="Product name" value="<?= e($it['product_name']) ?>">
              <input type="text" name="item_code[]" class="form-control form-control-sm mb-1" placeholder="Code (optional)" value="<?= e($it['product_code']) ?>">
              <textarea name="item_desc[]" class="form-control form-control-sm" rows="1" placeholder="Description (optional)"><?= e($it['description']) ?></textarea>
            </td>
            <td class="gst-col"><input type="text" name="item_hsn[]" class="form-control form-control-sm" value="<?= e($it['hsn_code']) ?>"></td>
            <td><input type="number" step="0.01" name="item_qty[]" class="form-control form-control-sm i-qty" value="<?= e($it['qty']) ?>" oninput="recalc()"></td>
            <td><input type="number" step="0.01" name="item_rate[]" class="form-control form-control-sm i-rate" value="<?= e($it['rate']) ?>" oninput="recalc()"></td>
            <td><input type="number" step="0.01" name="item_disc[]" class="form-control form-control-sm i-disc" value="<?= e($it['discount_pct']) ?>" oninput="recalc()"></td>
            <td class="gst-col"><input type="number" step="0.01" name="item_gst[]" class="form-control form-control-sm i-gst" value="<?= e($it['gst_pct']) ?>" oninput="recalc()"></td>
            <td class="text-end i-amt">0.00</td>
            <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="delRow(this)"><i class="bi bi-x"></i></button></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="row g-3">
    <div class="col-lg-7">
      <div class="card mb-3">
        <div class="card-body">
          <div class="mb-2"><label class="form-label small">Remarks</label><input type="text" name="remarks" class="form-control" value="<?= e($q['remarks']) ?>"></div>
          <div class="mb-0"><label class="form-label small">Note</label><input type="text" name="note" class="form-control" value="<?= e($q['note']) ?>"></div>
        </div>
      </div>
    </div>
    <div class="col-lg-5">
      <div class="card mb-3">
        <div class="card-body">
          <div class="row g-2">
            <div class="col-6"><label class="form-label small">Packing charge</label><input type="number" step="0.01" name="packing_charge" class="form-control form-control-sm c-extra" value="<?= e($q['packing_charge']) ?>" oninput="recalc()"></div>
            <div class="col-6"><label class="form-label small">Transport charge</label><input type="number" step="0.01" name="transport_charge" class="form-control form-control-sm c-extra" value="<?= e($q['transport_charge']) ?>" oninput="recalc()"></div>
            <div class="col-6"><label class="form-label small">TCS</label><input type="number" step="0.01" name="tcs_amt" class="form-control form-control-sm c-extra" value="<?= e($q['tcs_amt']) ?>" oninput="recalc()"></div>
            <div class="col-6"><label class="form-label small">Round off</label><input type="number" step="0.01" name="round_off" class="form-control form-control-sm c-extra" value="<?= e($q['round_off']) ?>" oninput="recalc()"></div>
          </div>
          <hr>
          <div class="d-flex justify-content-between"><span>Taxable</span><strong><?= e($cur) ?> <span id="tTaxable">0.00</span></strong></div>
          <div class="d-flex justify-content-between gst-col"><span>GST</span><strong><?= e($cur) ?> <span id="tGst">0.00</span></strong></div>
          <div class="d-flex justify-content-between fs-5 mt-1"><span><strong>Grand Total</strong></span><strong><?= e($cur) ?> <span id="tGrand">0.00</span></strong></div>
        </div>
      </div>
    </div>
  </div>

  <div class="d-flex justify-content-between mb-4">
    <?php if ($isEdit): ?>
      <button type="submit" name="action" value="delete" class="btn btn-outline-danger" formnovalidate data-confirm="Delete this quotation?">Delete</button>
    <?php else: ?><span></span><?php endif; ?>
    <button type="submit" name="action" value="save" class="btn btn-primary"><i class="bi bi-check2"></i> Save Quotation</button>
  </div>
</form>

<template id="rowTpl">
  <tr class="item-row">
    <td>
      <input type="text" name="item_product_name[]" class="form-control form-control-sm mb-1" placeholder="Product name">
      <input type="text" name="item_code[]" class="form-control form-control-sm mb-1" placeholder="Code (optional)">
      <textarea name="item_desc[]" class="form-control form-control-sm" rows="1" placeholder="Description (optional)"></textarea>
    </td>
    <td class="gst-col"><input type="text" name="item_hsn[]" class="form-control form-control-sm"></td>
    <td><input type="number" step="0.01" name="item_qty[]" class="form-control form-control-sm i-qty" oninput="recalc()"></td>
    <td><input type="number" step="0.01" name="item_rate[]" class="form-control form-control-sm i-rate" oninput="recalc()"></td>
    <td><input type="number" step="0.01" name="item_disc[]" class="form-control form-control-sm i-disc" oninput="recalc()"></td>
    <td class="gst-col"><input type="number" step="0.01" name="item_gst[]" class="form-control form-control-sm i-gst" oninput="recalc()"></td>
    <td class="text-end i-amt">0.00</td>
    <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="delRow(this)"><i class="bi bi-x"></i></button></td>
  </tr>
</template>

<?php $pageScripts = <<<'HTML'
<script>
function addRow(){ var t=document.getElementById('rowTpl').content.cloneNode(true); document.getElementById('itemsBody').appendChild(t); recalc(); }
function delRow(b){ var rows=document.querySelectorAll('#itemsBody .item-row'); if(rows.length<=1){ return; } b.closest('tr').remove(); recalc(); }
function num(el){ var v=parseFloat(el && el.value); return isNaN(v)?0:v; }
function recalc(){
  var gstOn=document.getElementById('gstEnabled').checked;
  document.querySelectorAll('.gst-col').forEach(function(c){ c.style.display = gstOn?'':'none'; });
  var taxable=0, gst=0;
  document.querySelectorAll('#itemsBody .item-row').forEach(function(r){
    var qty=num(r.querySelector('.i-qty')), rate=num(r.querySelector('.i-rate')), disc=num(r.querySelector('.i-disc')), g=num(r.querySelector('.i-gst'));
    var amt=qty*rate*(1-disc/100); amt=Math.round(amt*100)/100;
    r.querySelector('.i-amt').textContent=amt.toFixed(2);
    taxable+=amt; if(gstOn) gst+=Math.round(amt*g/100*100)/100;
  });
  var extra=0; document.querySelectorAll('.c-extra').forEach(function(e){ extra+=num(e); });
  var grand=Math.round((taxable+gst+extra)*100)/100;
  document.getElementById('tTaxable').textContent=taxable.toFixed(2);
  document.getElementById('tGst').textContent=gst.toFixed(2);
  document.getElementById('tGrand').textContent=grand.toFixed(2);
}
recalc();
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
