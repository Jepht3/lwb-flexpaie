<?php
/**
 * FlexPay for WHMCS — guest payment page.
 *
 * Anyone holding a signed link can view the invoice summary and pay it by
 * Mobile Money or card without logging in to the client area.
 * URL: /modules/gateways/flexpay/pay.php?i=INVOICE&e=EXPIRES&t=SIGNATURE
 *
 * @category  Payment Gateway
 * @author    JNK
 */

require __DIR__ . '/../../../init.php';
require_once __DIR__ . '/lib/Gateway.php';
require_once __DIR__ . '/lib/Ui.php';

use FlexPayWhmcs\FlexPayException;
use FlexPayWhmcs\Gateway;
use FlexPayWhmcs\Ui;

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');

$invoiceId = (int) ($_GET['i'] ?? 0);
$expires = (int) ($_GET['e'] ?? 0);
$signature = (string) ($_GET['t'] ?? '');

$companyName = (string) \WHMCS\Config\Setting::getValue('CompanyName');
$logoUrl = (string) \WHMCS\Config\Setting::getValue('LogoURL');

$error = null;
$ctx = null;

if (!Gateway::isActive()) {
    $error = 'Le paiement en ligne est momentanément indisponible.';
} elseif (!$invoiceId || !Gateway::verifySignature($invoiceId, $expires, $signature)) {
    $error = 'Ce lien de paiement est invalide ou a expiré. Demandez un nouveau lien à ' . $companyName . '.';
} else {
    try {
        $ctx = Gateway::invoiceContext($invoiceId);
    } catch (FlexPayException $e) {
        $error = $e->getMessage();
    }
}

// PDF download (&pdf=1): same signed link, so the same access as the page itself.
if ($ctx && !empty($_GET['pdf'])) {
    require_once ROOTDIR . '/includes/invoicefunctions.php';
    try {
        $pdf = function_exists('pdfInvoice') ? pdfInvoice($invoiceId) : '';
    } catch (\Throwable $e) {
        $pdf = '';
        logActivity('FlexPay pay.php : PDF impossible pour la facture ' . $invoiceId . ' : ' . $e->getMessage());
    }
    if ($pdf !== '') {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="Facture-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $ctx['invoice_num']) . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }
    $error = 'Le PDF de cette facture n\'a pas pu être généré. Réessayez plus tard.';
}

$selfUrl = function (array $extra) use ($invoiceId, $expires, $signature) {
    return Gateway::moduleUrl('pay.php') . '?' . http_build_query(['i' => $invoiceId, 'e' => $expires, 't' => $signature] + $extra);
};
$backUrl = !empty($_GET['b'])
    ? Gateway::systemUrl() . 'viewinvoice.php?id=' . $invoiceId
    : Gateway::systemUrl() . 'clientarea.php?action=invoices';

// Amounts shown with the currency code only (e.g. "42,98 USD"), without the symbol.
$fmt = function ($amount) use (&$ctx) {
    return number_format((float) $amount, 2, ',', ' ') . ' ' . strtoupper((string) $ctx['invoice_currency']);
};
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= Ui::e($ctx ? 'Facture #' . $ctx['invoice_num'] : 'Paiement') ?> — <?= Ui::e($companyName) ?></title>
<style>
:root{--bg:#f4f6f9;--card:#fff;--text:#1d2433;--muted:#667085;--line:#e4e7ec;--ok:#12805c;--warn:#b54708}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;font-size:15px;line-height:1.5}
.wrap{max-width:980px;margin:0 auto;padding:24px 16px 48px}
header.top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:20px}
header.top img{max-height:48px;max-width:220px}
header.top .co{font-weight:700;font-size:18px}
.grid{display:grid;grid-template-columns:1.2fr 1fr;gap:20px;align-items:start}
@media (max-width:820px){.grid{grid-template-columns:1fr}}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:22px}
h1{font-size:20px;margin:0 0 4px}
.meta{color:var(--muted);font-size:14px;margin-bottom:16px}
.badge{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:600;background:#fef0c7;color:var(--warn)}
.badge.paid{background:#d1fadf;color:var(--ok)}
table{width:100%;border-collapse:collapse}
td{padding:10px 0;border-bottom:1px solid var(--line);vertical-align:top}
td.amt{text-align:right;white-space:nowrap;padding-left:12px}
tr.total td{border-bottom:0;font-weight:700;font-size:17px;padding-top:14px}
.center{text-align:center}
.paidbox{text-align:center;padding:24px 8px}
.paidbox .big{font-size:40px;color:var(--ok)}
.foot{color:var(--muted);font-size:12px;text-align:center;margin-top:24px}
.back{color:var(--text);font-size:14px;font-weight:600;text-decoration:none;padding:8px 12px;border:1px solid var(--line);border-radius:10px;background:#fff}
.back:hover{border-color:#c7ccd6}
.actions{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 16px}
.btn{display:inline-flex;align-items:center;gap:7px;height:40px;padding:0 14px;border:1px solid var(--line);border-radius:10px;background:#fff;color:var(--text);font:600 14px/1 inherit;font-family:inherit;text-decoration:none;cursor:pointer}
.btn:hover{border-color:#c7ccd6}
.btn svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round}
.actions .push{margin-left:auto}
@media (max-width:520px){.actions .btn{flex:1;justify-content:center}.actions .push{margin-left:0}}
@media print{
  body{background:#fff}
  .actions,.pay-col,.foot,header.top .meta,header.top .back{display:none!important}
  .grid{display:block}
  .card{border:0;padding:0}
}
</style>
</head>
<body>
<div class="wrap">
  <header class="top">
    <?php if ($logoUrl): ?>
      <img src="<?= Ui::e($logoUrl) ?>" alt="<?= Ui::e($companyName) ?>">
    <?php else: ?>
      <span class="co"><?= Ui::e($companyName) ?></span>
    <?php endif; ?>
    <span class="meta">Paiement sécurisé</span>
  </header>

<?php if ($error): ?>
  <div class="card center"><h1>Paiement impossible</h1><p><?= Ui::e($error) ?></p></div>
<?php else: ?>
  <nav class="actions" aria-label="Actions sur la facture">
    <a class="btn" href="<?= Ui::e($backUrl) ?>"><svg viewBox="0 0 24 24"><path d="M15 18l-6-6 6-6"/></svg><?= !empty($_GET['b']) ? 'Retour à la facture' : 'Mes factures' ?></a>
    <a class="btn push" href="<?= Ui::e($selfUrl(['pdf' => 1])) ?>"><svg viewBox="0 0 24 24"><path d="M12 3v12M7 10l5 5 5-5"/><path d="M5 21h14"/></svg>Télécharger le PDF</a>
    <button type="button" class="btn" onclick="window.print()"><svg viewBox="0 0 24 24"><path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6z"/></svg>Imprimer</button>
  </nav>
  <div class="grid">
    <div class="card">
      <h1>Facture #<?= Ui::e($ctx['invoice_num']) ?>
        <span class="badge<?= $ctx['status'] === 'Paid' ? ' paid' : '' ?>"><?= Ui::e($ctx['status'] === 'Paid' ? 'Payée' : ($ctx['status'] === 'Unpaid' ? 'Impayée' : $ctx['status'])) ?></span>
      </h1>
      <div class="meta">
        Émise le <?= Ui::e(date('d/m/Y', strtotime($ctx['date']))) ?>
        · Échéance <?= Ui::e(date('d/m/Y', strtotime($ctx['duedate']))) ?>
      </div>
      <table>
        <?php foreach ($ctx['items'] as $item): ?>
          <tr>
            <td><?= nl2br(Ui::e($item['description'])) ?></td>
            <td class="amt"><?= Ui::e($fmt($item['amount'])) ?></td>
          </tr>
        <?php endforeach; ?>
        <tr><td>Total</td><td class="amt"><?= Ui::e($fmt($ctx['total'])) ?></td></tr>
        <tr class="total"><td>Reste à payer</td><td class="amt"><?= Ui::e($fmt($ctx['balance'])) ?></td></tr>
      </table>
    </div>

    <div class="card pay-col">
      <?php if ($ctx['payable']): ?>
        <?= Ui::widget([
            'invoice_id' => $ctx['invoice_id'],
            'amount' => $ctx['amount'],
            'currency' => $ctx['currency'],
            'source' => 'guest',
            'expires' => $expires,
            'signature' => $signature,
        ]) ?>
      <?php else: ?>
        <div class="paidbox">
          <div class="big">✓</div>
          <h1><?= $ctx['status'] === 'Paid' ? 'Cette facture est réglée' : 'Cette facture n\'est pas payable' ?></h1>
          <p class="meta">Merci. Aucune action n'est nécessaire.</p>
        </div>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

  <p class="foot">
    <img src="<?= Ui::e(Gateway::moduleUrl('assets/flexpaie-logo.png')) ?>" alt="FlexPaie" height="32" style="vertical-align:middle;opacity:.9"><br>
    &copy; <?= date('Y') ?> <?= Ui::e($companyName) ?> — Paiements traités par FlexPaie
  </p>
</div>
</body>
</html>
