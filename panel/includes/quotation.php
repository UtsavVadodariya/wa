<?php
/**
 * Quotation / Invoice engine for leads.
 * Mirrors the print structure of the original OrderPrintView (GST invoice),
 * driven by panel data. GST is per-quotation (on/off switch).
 */

/** Create quotation tables if missing (idempotent). */
function quote_ensure_schema(): void {
    static $done = false;
    if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS quotations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        lead_id INT UNSIGNED NULL,
        doc_type VARCHAR(40) NOT NULL DEFAULT 'Quotation',
        quote_number VARCHAR(50) NOT NULL,
        quote_date DATE NOT NULL,
        cust_name VARCHAR(150) NULL, cust_company VARCHAR(150) NULL,
        cust_phone VARCHAR(50) NULL, cust_email VARCHAR(150) NULL,
        cust_address VARCHAR(500) NULL, cust_gstin VARCHAR(30) NULL, cust_state VARCHAR(80) NULL,
        gst_enabled TINYINT(1) NOT NULL DEFAULT 1,
        currency_symbol VARCHAR(8) NOT NULL DEFAULT '₹',
        packing_charge DECIMAL(14,2) NOT NULL DEFAULT 0,
        transport_charge DECIMAL(14,2) NOT NULL DEFAULT 0,
        tcs_amt DECIMAL(14,2) NOT NULL DEFAULT 0,
        round_off DECIMAL(14,2) NOT NULL DEFAULT 0,
        taxable_amt DECIMAL(14,2) NOT NULL DEFAULT 0,
        gst_amt DECIMAL(14,2) NOT NULL DEFAULT 0,
        grand_total DECIMAL(14,2) NOT NULL DEFAULT 0,
        remarks VARCHAR(1000) NULL, note VARCHAR(1000) NULL,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY idx_q_lead (lead_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    db()->exec("CREATE TABLE IF NOT EXISTS quotation_items (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        quotation_id INT UNSIGNED NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        product_name VARCHAR(255) NULL, product_code VARCHAR(100) NULL,
        description TEXT NULL, hsn_code VARCHAR(40) NULL,
        qty DECIMAL(14,2) NOT NULL DEFAULT 0, unit VARCHAR(40) NULL,
        rate DECIMAL(14,2) NOT NULL DEFAULT 0,
        discount_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        gst_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        PRIMARY KEY (id), KEY idx_qi_q (quotation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

/** Company details used in the print header (from settings). */
function quote_company(): array {
    return [
        'name'        => company_name(),
        'address'     => setting('company_address', ''),
        'gstin'       => setting('company_gstin', ''),
        'state'       => setting('company_state', ''),
        'contact'     => setting('company_contact', ''),
        'contact2'    => setting('company_contact2', ''),
        'email'       => setting('company_email', ''),
        'bank'        => setting('company_bank_details', ''),
        'header_img'  => setting('company_header_img', ''),
        'logo'        => setting('company_logo', '') ?: logo_url(),
        'signature'   => setting('company_signature', ''),
        'color'       => setting('invoice_color', '#cfcfcf'),
        'text_color'  => setting('header_text_color', '#000000'),
    ];
}

/** Next document number, prefixed by type, e.g. Q-2026-0007 / INV-2026-0007. */
function quote_next_number(string $docType = 'Quotation'): string {
    $map = [
        'Quotation' => 'Q', 'Proforma Invoice' => 'PI', 'Tax Invoice' => 'TI',
        'Invoice' => 'INV', 'Sales Order' => 'SO', 'Purchase Order' => 'PO',
    ];
    $prefix = $map[$docType] ?? 'DOC';
    $n = (int) db()->query('SELECT COUNT(*) FROM quotations')->fetchColumn() + 1;
    return $prefix . '-' . date('Y') . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

/** Compute one item's amount = qty * rate * (1 - disc%). */
function quote_item_amount(array $it): float {
    $q = (float) ($it['qty'] ?? 0);
    $r = (float) ($it['rate'] ?? 0);
    $d = (float) ($it['discount_pct'] ?? 0);
    return round($q * $r * (1 - $d / 100), 2);
}

/**
 * Totals for a quotation. $items = rows with qty/rate/discount_pct/gst_pct.
 * Returns taxable, gst, grand.
 */
function quote_totals(array $items, array $q): array {
    $taxable = 0.0; $gst = 0.0;
    $gstOn = !empty($q['gst_enabled']);
    foreach ($items as $it) {
        $amt = quote_item_amount($it);
        $taxable += $amt;
        if ($gstOn) $gst += round($amt * (float) ($it['gst_pct'] ?? 0) / 100, 2);
    }
    $packing   = (float) ($q['packing_charge'] ?? 0);
    $transport = (float) ($q['transport_charge'] ?? 0);
    $tcs       = (float) ($q['tcs_amt'] ?? 0);
    $round     = (float) ($q['round_off'] ?? 0);
    $grand = round($taxable + $gst + $packing + $transport + $tcs + $round, 2);
    return ['taxable' => round($taxable, 2), 'gst' => round($gst, 2), 'grand' => $grand];
}

/** True when buyer and company are in the same state (CGST/SGST) vs inter-state (IGST). */
function quote_is_same_state(array $q, array $company): bool {
    $a = strtolower(trim((string) ($q['cust_state'] ?? '')));
    $b = strtolower(trim((string) ($company['state'] ?? '')));
    if ($a === '' || $b === '') return true; // default to CGST/SGST
    return $a === $b;
}

/**
 * GST grouped by HSN + rate (for the HSN summary block).
 * Returns [ ['hsn'=>, 'rate'=>, 'taxable'=>, 'tax'=>], ... ].
 */
function quote_hsn_summary(array $items): array {
    $groups = [];
    foreach ($items as $it) {
        $hsn  = trim((string) ($it['hsn_code'] ?? '')) ?: 'Unknown';
        $rate = (float) ($it['gst_pct'] ?? 0);
        $key  = $hsn . '|' . $rate;
        if (!isset($groups[$key])) $groups[$key] = ['hsn' => $hsn, 'rate' => $rate, 'taxable' => 0.0];
        $groups[$key]['taxable'] += quote_item_amount($it);
    }
    foreach ($groups as &$g) $g['tax'] = round($g['taxable'] * $g['rate'] / 100, 2);
    return array_values($groups);
}

/** Indian-format amount → words, with currency. */
function inr_words(float $amount): string {
    $amount = round($amount, 2);
    $rupees = (int) floor($amount);
    $paise  = (int) round(($amount - $rupees) * 100);
    $w = ucwords(trim(_inr_num_to_words($rupees))) . ' Rupees';
    if ($paise > 0) $w .= ' and ' . ucwords(trim(_inr_num_to_words($paise))) . ' Paise';
    return $w . ' Only';
}

function _inr_num_to_words(int $n): string {
    if ($n === 0) return 'zero';
    $ones = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
             'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
    $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
    $two = function (int $x) use ($ones, $tens): string {
        if ($x < 20) return $ones[$x];
        return trim($tens[intdiv($x, 10)] . ' ' . $ones[$x % 10]);
    };
    $three = function (int $x) use ($ones, $two): string {
        $h = intdiv($x, 100); $r = $x % 100;
        $s = $h ? $ones[$h] . ' hundred' : '';
        if ($r) $s = trim($s . ' ' . $two($r));
        return $s;
    };
    $out = '';
    $crore = intdiv($n, 10000000); $n %= 10000000;
    $lakh  = intdiv($n, 100000);   $n %= 100000;
    $thou  = intdiv($n, 1000);     $n %= 1000;
    $hund  = $n;
    if ($crore) $out .= $two($crore) . ' crore ';
    if ($lakh)  $out .= $two($lakh) . ' lakh ';
    if ($thou)  $out .= $two($thou) . ' thousand ';
    if ($hund)  $out .= $three($hund);
    return trim($out);
}
