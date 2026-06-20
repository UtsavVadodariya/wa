<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
quote_ensure_schema();

$id = (int) ($_GET['id'] ?? 0);
$st = db()->prepare('SELECT * FROM quotations WHERE id=?'); $st->execute([$id]);
$q  = $st->fetch();
if (!$q) { http_response_code(404); exit('Quotation not found.'); }

$it = db()->prepare('SELECT * FROM quotation_items WHERE quotation_id=? ORDER BY sort_order'); $it->execute([$id]);
$items = $it->fetchAll();

$co   = quote_company();
$gst  = (int) $q['gst_enabled'] === 1;
$cur  = $q['currency_symbol'] ?: '₹';
$tot  = quote_totals($items, $q);
$same = quote_is_same_state($q, $co);
$color = $co['color'] ?: '#cfcfcf';

// Discount column shows only if at least one item has a discount
$hasDiscount = false;
foreach ($items as $i) { if ((float) $i['discount_pct'] > 0) { $hasDiscount = true; break; } }

// column count for colspans: No, Product, [HSN], Qty, Rate, [Disc], [GST], Amount
$cols = 5 + ($gst ? 2 : 0) + ($hasDiscount ? 1 : 0);

$qty = 0; foreach ($items as $i) $qty += (float) $i['qty'];
function m($n, $cur) { return $cur . ' ' . number_format((float) $n, 2); }

$logo = $co['header_img'] ?: logo_url();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= e($q['doc_type']) ?> <?= e($q['quote_number']) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('css/quotation-print.css') ?>">
</head>
<body class="quote-print-body">

<div class="print-toolbar no-print">
  <a href="<?= url('quotation-form.php?id=' . $id) ?>" class="btn btn-back">← Back</a>
  <button class="btn btn-print" onclick="window.print()">🖨 Print / Save PDF</button>
</div>

<div class="print-shell">
<div class="watermarked-page" style="<?= $co['header_img'] ? '' : '--logo-url:url(' . e($logo) . ');' ?>">
  <div class="content" id="content">
    <table>
      <thead>
        <?php if ($co['header_img']): ?>
          <tr><td colspan="<?= $cols ?>" class="text-center" style="padding:0">
            <img src="<?= e($co['header_img']) ?>" style="width:99.5%" alt="header"></td></tr>
        <?php else: ?>
          <tr><td colspan="<?= $cols ?>" style="padding:0;background:<?= e($color) ?>">
            <table style="width:100%;border:0;border-collapse:collapse;background:transparent">
              <tr>
                <?php if ($co['logo']): ?>
                  <td style="border:0;width:130px;vertical-align:middle;text-align:center;padding:6px">
                    <img src="<?= e($co['logo']) ?>" alt="logo" style="max-height:120px;max-width:120px;width:auto;height:auto;object-fit:contain">
                  </td>
                <?php endif; ?>
                <td style="border:0;vertical-align:middle;padding:6px 12px;color:<?= e($co['text_color']) ?>">
                  <div style="font-size:20px;font-weight:bold;text-transform:uppercase;line-height:1.2"><?= e($co['name']) ?></div>
                  <div style="font-size:12px;line-height:1.6">
                    <?php if ($co['address']): ?><b>Address :</b> <?= e($co['address']) ?><br><?php endif; ?>
                    <?php if ($co['contact'] || $co['contact2']): ?>
                      <b>Mo. :</b> <?= e($co['contact']) ?><?= $co['contact2'] ? ', ' . e($co['contact2']) : '' ?><br>
                    <?php endif; ?>
                    <?php if ($co['email']): ?><b>Email :</b> <?= e($co['email']) ?><br><?php endif; ?>
                    <?php if ($co['gstin']): ?><b>GSTIN :</b> <?= e($co['gstin']) ?><?php endif; ?>
                    <?php if ($co['gstin'] && $co['state']): ?> &nbsp; <?php endif; ?>
                    <?php if ($co['state']): ?><b>State :</b> <?= e($co['state']) ?><?php endif; ?>
                  </div>
                </td>
              </tr>
            </table>
          </td></tr>
        <?php endif; ?>
      </thead>
      <tbody>
        <!-- title -->
        <tr><td class="text-center" colspan="<?= $cols ?>" style="background:<?= e($color) ?>;color:<?= e($co['text_color']) ?>">
          <b><?= e($q['doc_type']) ?></b></td></tr>

        <!-- buyer + meta -->
        <tr><td colspan="<?= $cols ?>" style="padding:0">
          <table class="header-width" style="border:0">
            <tr>
              <td class="person_name" style="vertical-align:top;width:70mm;max-width:70mm;border-top:0;border-bottom:0;border-left:0">
                <b>TO / BUYER ,</b><br>
                <strong style="text-transform:uppercase">
                  <?= e($q['cust_company']) ?><?= $q['cust_name'] ? ' (' . e($q['cust_name']) . ')' : '' ?>
                </strong><br>
                <span style="font-weight:500">
                  <?php if ($q['cust_phone']): ?>Mo. <?= e($q['cust_phone']) ?> - <?php endif; ?>
                  <?= e($q['cust_email']) ?>
                </span><br>
                <?php if ($q['cust_address']): ?><b>Billing Address:</b><br><?= nl2br(e($q['cust_address'])) ?><br><?php endif; ?>
                <?php if ($gst && $q['cust_gstin']): ?><strong>GSTIN No. : <span style="font-weight:normal"><?= e($q['cust_gstin']) ?></span></strong><br><?php endif; ?>
                <?php if ($q['cust_state']): ?><strong>Supply To : <span style="font-weight:normal"><?= e($q['cust_state']) ?></span></strong><?php endif; ?>
              </td>
              <td style="vertical-align:top;width:63mm;border:0">
                <b><?= e($q['doc_type']) ?> No. : </b><?= e($q['quote_number']) ?><br>
                <b><?= e($q['doc_type']) ?> Date : </b><?= e(fmt_date($q['quote_date'])) ?>
                <hr style="margin:0">
              </td>
            </tr>
          </table>
        </td></tr>

        <!-- items header -->
        <tr class="text-center" style="background:<?= e($color) ?>;color:<?= e($co['text_color']) ?>">
          <th class="text-center">No.</th>
          <th class="text-center">Product Description</th>
          <?php if ($gst): ?><th class="text-center">HSN/SAC</th><?php endif; ?>
          <th class="text-center">Qty</th>
          <th class="text-center">Rate</th>
          <?php if ($hasDiscount): ?><th class="text-center">Dis(%)</th><?php endif; ?>
          <?php if ($gst): ?><th class="text-center">GST(%)</th><?php endif; ?>
          <th class="text-center">Amount</th>
        </tr>

        <!-- item rows -->
        <?php $n = 0; foreach ($items as $item): $n++; ?>
          <tr>
            <td class="text-center"><strong><?= $n ?></strong></td>
            <td style="word-break:break-word">
              <?= e($item['product_name']) ?><?= $item['product_code'] ? '-' . e($item['product_code']) : '' ?>
              <?php if ($item['description']): ?><br><?= nl2br(e($item['description'])) ?><?php endif; ?>
            </td>
            <?php if ($gst): ?><td class="text-right"><?= e($item['hsn_code']) ?></td><?php endif; ?>
            <td class="text-right"><?= rtrim(rtrim(number_format((float) $item['qty'], 2), '0'), '.') ?></td>
            <td class="text-right"><?= m($item['rate'], $cur) ?></td>
            <?php if ($hasDiscount): ?><td class="text-right"><?= (float) $item['discount_pct'] > 0 ? number_format((float) $item['discount_pct'], 2) : '' ?></td><?php endif; ?>
            <?php if ($gst): ?><td class="text-right"><?= number_format((float) $item['gst_pct'], 2) ?></td><?php endif; ?>
            <td class="text-right"><?= m($item['amount'], $cur) ?></td>
          </tr>
        <?php endforeach; ?>

        <!-- blank rows to fill the page (min 10) -->
        <?php for ($b = count($items); $b < 10; $b++): ?>
          <tr>
            <td class="text-center">&nbsp;</td><td></td>
            <?php if ($gst): ?><td></td><?php endif; ?>
            <td></td><td></td>
            <?php if ($hasDiscount): ?><td></td><?php endif; ?>
            <?php if ($gst): ?><td></td><?php endif; ?>
            <td></td>
          </tr>
        <?php endfor; ?>

        <!-- qty total -->
        <tr style="background:<?= e($color) ?>;color:<?= e($co['text_color']) ?>">
          <td class="text-right" colspan="<?= 2 + ($gst ? 1 : 0) ?>"><strong>Total</strong></td>
          <td class="text-right"><strong><?= rtrim(rtrim(number_format($qty, 2), '0'), '.') ?></strong></td>
          <td></td>
          <?php if ($hasDiscount): ?><td></td><?php endif; ?>
          <?php if ($gst): ?><td></td><?php endif; ?>
          <td></td>
        </tr>

        <!-- bank + totals (single table, bank cell spans all total rows) -->
        <?php
          // Build the totals rows
          $trows = [['Total', $tot['taxable'], false]];
          if ((float) $q['packing_charge'] > 0)   $trows[] = ['Packing charge', $q['packing_charge'], false];
          if ((float) $q['transport_charge'] > 0) $trows[] = ['Transport charge', $q['transport_charge'], false];
          if ($gst) $trows[] = ['Total Taxable Amount', $tot['taxable'], false];
          if ($gst && $tot['gst'] > 0) {
              if ($same) { $trows[] = ['CGST', $tot['gst'] / 2, false]; $trows[] = ['SGST', $tot['gst'] / 2, false]; }
              else       { $trows[] = ['IGST', $tot['gst'], false]; }
          }
          if ((float) $q['tcs_amt'] > 0)    $trows[] = ['TCS', $q['tcs_amt'], false];
          if ((float) $q['round_off'] != 0) $trows[] = ['Round Off', $q['round_off'], false];
          $trows[] = ['Grand Total', $tot['grand'], true];
          $rspan = count($trows);
        ?>
        <tr><td colspan="<?= $cols ?>" style="padding:0">
          <table style="width:100%;border-collapse:collapse;table-layout:fixed">
            <colgroup><col style="width:62%"><col><col style="width:20%"></colgroup>
            <?php foreach ($trows as $i => $r): ?>
              <tr>
                <?php if ($i === 0): ?>
                  <td rowspan="<?= $rspan ?>" style="vertical-align:top;border-left:0;border-bottom:0">
                    <?php if ($co['bank']): ?>
                      <div style="padding:2px 5px"><b><?= nl2br(e($co['bank'])) ?></b></div>
                      <hr style="border:none;border-top:1px solid #000;margin:0">
                    <?php endif; ?>
                    <div style="padding:2px 5px">
                      <b>Grand Total In Words</b> : <?= e(inr_words((float) $tot['grand'])) ?><br>
                      <?php if ($gst && $tot['gst'] > 0): ?><b>GST Total In Words</b> : <?= e(inr_words((float) $tot['gst'])) ?><br><?php endif; ?>
                      <?php if ($q['remarks']): ?><b>Remarks</b> : <?= e($q['remarks']) ?><?php endif; ?>
                    </div>
                  </td>
                <?php endif; ?>
                <td class="text-right" style="<?= $r[2] ? 'font-size:15px;' : '' ?><?= $i === $rspan - 1 ? 'border-bottom:0;' : '' ?>"><strong><?= e($r[0]) ?></strong></td>
                <td class="text-right" style="border-right:0;<?= $r[2] ? 'font-size:15px;' : '' ?><?= $i === $rspan - 1 ? 'border-bottom:0;' : '' ?>"><strong><?= m($r[1], $cur) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </table>
        </td></tr>

        <?php if ($q['note']): ?>
          <tr><td colspan="<?= $cols ?>"><b>Note : <?= e($q['note']) ?></b></td></tr>
        <?php endif; ?>

        <!-- HSN summary -->
        <?php if ($gst && $tot['gst'] > 0): $summary = quote_hsn_summary($items); ?>
          <tr><td colspan="<?= $cols ?>" style="padding:0;border:0">
            <table style="border-collapse:collapse;width:100%">
              <thead>
                <tr>
                  <td rowspan="2"><b>HSN/SAC</b></td>
                  <td rowspan="2" class="text-center"><b>Taxable Value</b></td>
                  <?php if ($same): ?>
                    <td colspan="2" class="text-center"><b>CGST</b></td>
                    <td colspan="2" class="text-center"><b>SGST</b></td>
                  <?php else: ?>
                    <td colspan="2" class="text-center"><b>IGST</b></td>
                  <?php endif; ?>
                  <td rowspan="2" class="text-center"><b>Total Tax Amount</b></td>
                </tr>
                <tr>
                  <td class="text-center"><b>Rate</b></td><td class="text-center"><b>Amount</b></td>
                  <?php if ($same): ?><td class="text-center"><b>Rate</b></td><td class="text-center"><b>Amount</b></td><?php endif; ?>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($summary as $g): $half = $g['rate'] / 2; ?>
                  <tr>
                    <td class="text-left"><?= e($g['hsn']) ?></td>
                    <td class="text-right"><?= m($g['taxable'], $cur) ?></td>
                    <?php if ($same): ?>
                      <td class="text-center"><?= rtrim(rtrim(number_format($half, 2), '0'), '.') ?>%</td>
                      <td class="text-right"><?= m($g['tax'] / 2, $cur) ?></td>
                      <td class="text-center"><?= rtrim(rtrim(number_format($half, 2), '0'), '.') ?>%</td>
                      <td class="text-right"><?= m($g['tax'] / 2, $cur) ?></td>
                    <?php else: ?>
                      <td class="text-center"><?= rtrim(rtrim(number_format($g['rate'], 2), '0'), '.') ?>%</td>
                      <td class="text-right"><?= m($g['tax'], $cur) ?></td>
                    <?php endif; ?>
                    <td class="text-right"><?= m($g['tax'], $cur) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </td></tr>
        <?php endif; ?>

        <!-- signature -->
        <tr><td colspan="<?= $cols ?>" style="padding:0">
          <table style="width:100%;table-layout:fixed;border:0;background:transparent">
            <tr>
              <td style="border:0;vertical-align:bottom;height:84px;padding:6px;width:50%">Receiver's Signature</td>
              <td style="border:0;vertical-align:bottom;text-align:center;height:84px;padding:6px;width:50%">
                <b>For <?= e($co['name']) ?></b>
                <?php if ($co['signature']): ?>
                  <br><img src="<?= e($co['signature']) ?>" alt="signature" style="height:48px;object-fit:contain">
                <?php else: ?>
                  <div style="height:40px"></div>
                <?php endif; ?>
                <div>Authorized Signatory</div>
              </td>
            </tr>
          </table>
        </td></tr>
      </tbody>
    </table>
  </div>
</div>
</div>
</body>
</html>
