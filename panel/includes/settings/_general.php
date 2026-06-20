<?php
// General settings: company name, currency, interest config

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    // Company name is fixed in code (company_name()) — not editable here.
    setting_set('currency_symbol',       trim($_POST['currency_symbol'] ?? '₹'));

    // Company details used on quotation/invoice prints
    foreach (['company_address', 'company_gstin', 'company_state', 'company_contact', 'company_contact2',
              'company_email', 'company_bank_details', 'company_header_img', 'invoice_color',
              'header_text_color', 'company_logo', 'company_signature'] as $k) {
        setting_set($k, trim($_POST[$k] ?? ''));
    }

    // Optional direct image uploads (override the URL fields above) — no Google Drive needed
    foreach (['company_logo' => 'logo_file', 'company_signature' => 'signature_file'] as $settingKey => $fileField) {
        if (!empty($_FILES[$fileField]['tmp_name']) && ($_FILES[$fileField]['error'] ?? 1) === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES[$fileField]['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)) {
                $dir = __DIR__ . '/../../assets/uploads';
                if (!is_dir($dir)) @mkdir($dir, 0775, true);
                $fname = $settingKey . '_' . time() . '.' . $ext;
                if (move_uploaded_file($_FILES[$fileField]['tmp_name'], $dir . '/' . $fname)) {
                    setting_set($settingKey, asset('uploads/' . $fname));
                }
            }
        }
    }

    setting_set('interest_enabled',      empty($_POST['interest_enabled']) ? '0' : '1');

    $rate = (float) ($_POST['interest_monthly_rate'] ?? 0);
    if ($rate < 0) $rate = 0;
    if ($rate > 100) $rate = 100;
    setting_set('interest_monthly_rate', number_format($rate, 4, '.', ''));

    flash('success', 'Settings saved.');
    redirect('settings.php?tab=general');
}
?>

<div class="row g-3">
  <div class="col-lg-8">
    <form method="post" class="card" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <div class="card-body">
        <h6 class="mb-3">Currency</h6>

        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label small">Currency Symbol</label>
            <input type="text" name="currency_symbol" required maxlength="5" class="form-control"
                   value="<?= e(setting('currency_symbol', '₹')) ?>">
          </div>
        </div>

        <hr class="my-4">
        <h6 class="mb-1">Quotation / Invoice details</h6>
        <p class="text-muted small">Shown in the header of printed quotations.</p>
        <div class="row g-3">
          <div class="col-md-8">
            <label class="form-label small">Address</label>
            <input type="text" name="company_address" class="form-control" value="<?= e(setting('company_address', '')) ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label small">State</label>
            <input type="text" name="company_state" class="form-control" value="<?= e(setting('company_state', '')) ?>" placeholder="e.g. Gujarat">
          </div>
          <div class="col-md-4">
            <label class="form-label small">Contact No. 1</label>
            <input type="text" name="company_contact" class="form-control" value="<?= e(setting('company_contact', '')) ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label small">Contact No. 2 (optional)</label>
            <input type="text" name="company_contact2" class="form-control" value="<?= e(setting('company_contact2', '')) ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label small">Email</label>
            <input type="text" name="company_email" class="form-control" value="<?= e(setting('company_email', '')) ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label small">GSTIN</label>
            <input type="text" name="company_gstin" class="form-control" value="<?= e(setting('company_gstin', '')) ?>">
          </div>
          <div class="col-md-8">
            <label class="form-label small">Bank details (shown on print)</label>
            <textarea name="company_bank_details" rows="2" class="form-control"><?= e(setting('company_bank_details', '')) ?></textarea>
          </div>
          <div class="col-md-4">
            <label class="form-label small">Header background colour</label>
            <input type="color" name="invoice_color" class="form-control form-control-color" value="<?= e(setting('invoice_color', '#cfcfcf')) ?>" title="Header band colour">
          </div>
          <div class="col-md-4">
            <label class="form-label small">Header text colour</label>
            <input type="color" name="header_text_color" class="form-control form-control-color" value="<?= e(setting('header_text_color', '#000000')) ?>" title="Company name & details text colour">
          </div>
          <div class="col-md-6">
            <label class="form-label small">Logo (upload — recommended)</label>
            <input type="file" name="logo_file" accept="image/*" class="form-control">
            <input type="url" name="company_logo" class="form-control mt-1" value="<?= e(setting('company_logo', '')) ?>" placeholder="…or paste a public image URL">
            <?php if (setting('company_logo')): ?><div class="form-text">Current: <img src="<?= e(setting('company_logo')) ?>" style="height:28px;vertical-align:middle;background:#1d2b3a;border-radius:4px"></div><?php endif; ?>
          </div>
          <div class="col-md-6">
            <label class="form-label small">Signature (upload — recommended)</label>
            <input type="file" name="signature_file" accept="image/*" class="form-control">
            <input type="url" name="company_signature" class="form-control mt-1" value="<?= e(setting('company_signature', '')) ?>" placeholder="…or paste a public image URL">
            <?php if (setting('company_signature')): ?><div class="form-text">Current: <img src="<?= e(setting('company_signature')) ?>" style="height:34px;vertical-align:middle"></div><?php endif; ?>
            <div class="form-text">⚠️ Google Drive share links don't work as images — upload the file here instead.</div>
          </div>
          <div class="col-12">
            <label class="form-label small">Header image URL (optional — replaces text header)</label>
            <input type="url" name="company_header_img" class="form-control" value="<?= e(setting('company_header_img', '')) ?>" placeholder="https://...">
          </div>
        </div>

        <hr class="my-4">
        <h6 class="mb-3">Partner Interest</h6>

        <div class="form-check form-switch mb-3">
          <input class="form-check-input" type="checkbox" role="switch"
                 id="interestSwitch" name="interest_enabled" value="1"
                 <?= setting('interest_enabled') == '1' ? 'checked' : '' ?>>
          <label class="form-check-label" for="interestSwitch">
            <strong>Auto-calculate interest</strong>
            <div class="text-muted small">When enabled, a cron job on the 1st of every month credits interest to each partner based on their previous-month closing balance.</div>
          </label>
        </div>

        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label small">Monthly Interest Rate (%)</label>
            <div class="input-group">
              <input type="number" name="interest_monthly_rate" step="0.01" min="0" max="100"
                     class="form-control"
                     value="<?= e(setting('interest_monthly_rate', '1.00')) ?>">
              <span class="input-group-text">%</span>
            </div>
            <div class="form-text">Example: 1% monthly = approx 12% annually (simple).</div>
          </div>
        </div>
      </div>
      <div class="card-footer text-end">
        <button class="btn btn-primary"><i class="bi bi-check2"></i> Save Settings</button>
      </div>
    </form>
  </div>

  <div class="col-lg-4">
    <div class="card bg-light border-0">
      <div class="card-body">
        <h6 class="mb-2"><i class="bi bi-info-circle"></i> How is interest calculated?</h6>
        <p class="small mb-2">Each partner's <strong>running balance</strong> = contributions − withdrawals + accrued interest.</p>
        <p class="small mb-2">At month-end (cron runs on the 1st of next month) — the rate is applied to each partner's closing balance and an <code>interest_credit</code> entry is added.</p>
        <p class="small mb-0">Example: balance ₹5,000 + rate 20% = ₹1,000 interest credit → new balance ₹6,000.</p>
      </div>
    </div>
  </div>
</div>
