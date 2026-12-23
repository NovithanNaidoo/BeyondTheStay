<?php
/**
 * The invoice document itself.
 *
 * Rendered in two places and therefore kept in one: invoice.php serves it
 * as a page, and render_invoice_html() buffers it for an email
 * attachment. Two copies of an invoice template is exactly how the
 * emailed version quietly stops matching the one on screen.
 *
 * Expects in scope:
 *   array $invoice      from get_invoice()
 *   bool  $standalone   true on the web page (shows the Back/Print bar),
 *                       false for an attachment
 *   string $backUrl     where Back goes, when $standalone
 *
 * Styles are inline and the markup is plain, because an email attachment
 * is opened by whatever the recipient happens to have.
 */

declare(strict_types=1);

$standalone = $standalone ?? false;
$backUrl    = $backUrl ?? '';
?>
<!DOCTYPE html>
<html lang="en-ZA">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($invoice['invoice_number']) ?> | BeyondTheStay</title>
<style>
  @page { size: A4; margin: 18mm 16mm; }
  * { box-sizing: border-box; }
  body {
    margin: 0; padding: 24px; background: #f5f3ec; color: #081510;
    font: 10.5pt/1.5 ui-sans-serif, system-ui, "Segoe UI", Roboto, Arial, sans-serif;
  }
  .sheet {
    position: relative; overflow: hidden;
    max-width: 820px; margin: 0 auto; background: #fff; padding: 40px;
    border-radius: 14px; box-shadow: 0 10px 40px rgb(4 35 25 / .10);
  }
  .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 24px; flex-wrap: wrap; }
  .brand { font-size: 18pt; font-weight: 700; letter-spacing: .04em; color: #0b3b2c; }
  .brand small { display: block; font-size: 7.5pt; letter-spacing: .18em; text-transform: uppercase; color: #58635d; font-weight: 600; }
  .meta { text-align: right; font-size: 9.5pt; }
  .meta .number { font-size: 14pt; font-weight: 700; color: #0b3b2c; }
  .pill { display: inline-block; padding: 3px 10px; border-radius: 999px;
          font-size: 8pt; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; }
  .pill-issued { background: #fff6dd; color: #6b5200; }
  .pill-paid   { background: #e3f1ec; color: #0b4d3a; }
  .pill-void   { background: #fae6e6; color: #7a2525; }
  hr { border: 0; border-top: 1px solid #d9dfda; margin: 28px 0; }
  .parties { display: flex; gap: 40px; flex-wrap: wrap; }
  .parties > div { flex: 1 1 200px; }
  h2 { font-size: 7.5pt; text-transform: uppercase; letter-spacing: .14em; color: #58635d; margin: 0 0 8px; }
  table { width: 100%; border-collapse: collapse; margin-top: 8px; }
  th, td { padding: 10px 0; text-align: left; border-bottom: 1px solid #d9dfda; }
  th { font-size: 7.5pt; text-transform: uppercase; letter-spacing: .1em; color: #58635d; }
  td.amount, th.amount { text-align: right; }
  tr.total td { border-bottom: 0; padding-top: 16px; font-size: 13pt; font-weight: 700; color: #0b3b2c; }
  .note { margin-top: 24px; padding: 14px 16px; background: #f5f3ec;
          border-left: 4px solid #005f46; border-radius: 8px; font-size: 9pt; color: #58635d; }
  .actions { max-width: 820px; margin: 0 auto 16px; display: flex; gap: 8px; justify-content: flex-end; }
  .actions a, .actions button {
    display: inline-flex; align-items: center; height: 36px; padding: 0 16px;
    border: 1px solid #d9dfda; border-radius: 999px; background: #fff;
    font: 700 9pt/1 inherit; color: #081510; text-decoration: none; cursor: pointer;
  }
  /* print-color-adjust, or a browser drops the background and a cancelled
     invoice prints looking perfectly valid. */
  .void-mark {
    position: absolute; inset: 0; display: flex; align-items: center; justify-content: center;
    font-size: 64pt; font-weight: 800; color: rgb(168 52 52 / .12);
    transform: rotate(-24deg); pointer-events: none; letter-spacing: .1em;
    -webkit-print-color-adjust: exact; print-color-adjust: exact;
  }
  @media print {
    body { background: #fff; padding: 0; }
    .sheet { box-shadow: none; border-radius: 0; padding: 0; max-width: none; }
    .actions { display: none; }
  }
</style>
</head>
<body>

<?php if ($standalone): ?>
<div class="actions">
  <?php if ($backUrl !== ''): ?><a href="<?= e($backUrl) ?>">Back</a><?php endif; ?>
  <button type="button" onclick="window.print()">Print or save as PDF</button>
</div>
<?php endif; ?>

<div class="sheet">
  <?php if ($invoice['status'] === 'void'): ?>
    <div class="void-mark">VOID</div>
  <?php endif; ?>

  <div class="top">
    <div class="brand">BeyondTheStay<small>Deposit protected</small></div>
    <div class="meta">
      <div class="number"><?= e($invoice['invoice_number']) ?></div>
      <div>Issued <?= e(date('d F Y', strtotime((string) $invoice['issued_at']))) ?></div>
      <div style="margin-top:6px">
        <span class="pill pill-<?= e($invoice['status']) ?>"><?= e($invoice['status']) ?></span>
      </div>
    </div>
  </div>

  <hr>

  <div class="parties">
    <div>
      <h2>Billed to</h2>
      <strong><?= e($invoice['billed_to_name']) ?></strong><br>
      <?= e($invoice['billed_to_email']) ?>
    </div>
    <div>
      <h2>Accommodation</h2>
      <strong><?= e($invoice['property_title']) ?></strong><br>
      <?= e($invoice['suburb']) ?>, <?= e($invoice['city']) ?><br>
      <?= e($invoice['province']) ?>
    </div>
    <div>
      <h2>Move-in date</h2>
      <strong><?= e(date('d F Y', strtotime((string) $invoice['move_in_date']))) ?></strong><br>
      Booking #<?= (int) $invoice['booking_id'] ?>
    </div>
  </div>

  <hr>

  <table>
    <thead>
      <tr><th>Description</th><th class="amount">Amount</th></tr>
    </thead>
    <tbody>
      <tr>
        <td>
          <strong>Security deposit</strong><br>
          <span style="color:#58635d; font-size:9pt">
            Held, not paid to the landlord, until you confirm you have moved in
          </span>
        </td>
        <td class="amount"><?= e(money($invoice['deposit_amount'])) ?></td>
      </tr>
      <tr>
        <td><strong>First month&rsquo;s rent</strong></td>
        <td class="amount"><?= e(money($invoice['rent_amount'])) ?></td>
      </tr>
      <tr>
        <td>Booking fee</td>
        <td class="amount">R 0</td>
      </tr>
      <tr class="total">
        <td>Total due</td>
        <td class="amount"><?= e(money($invoice['total_amount'])) ?></td>
      </tr>
    </tbody>
  </table>

  <div class="note">
    <strong>What happens to the deposit.</strong>
    <?= e(money($invoice['deposit_amount'])) ?> of this total is held rather than
    passed to the landlord. It is released once you have moved in and confirmed
    the accommodation matches its listing. If it does not, raise it before
    releasing &mdash; the money is still yours until you do.
  </div>

  <div class="note" style="border-left-color:#a83434">
    <strong>Demonstration document.</strong>
    BeyondTheStay is a portfolio project. This invoice is not a demand for
    payment, no accommodation is genuinely let through it, and any payment runs
    in a gateway&rsquo;s test mode.
  </div>
</div>

</body>
</html>
