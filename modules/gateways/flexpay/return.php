<?php
/**
 * FlexPay for WHMCS — landing page for card payments (approve / cancel / decline).
 * Runs inside the embedded iframe, a popup or as a full-page redirect.
 *
 * @category  Payment Gateway
 * @author    JNK
 */

require __DIR__ . '/../../../init.php';
require_once __DIR__ . '/lib/Gateway.php';
require_once __DIR__ . '/lib/Ui.php';

use FlexPayWhmcs\Gateway;
use FlexPayWhmcs\Ui;

header('Cache-Control: no-store');

$reference = (string) ($_GET['ref'] ?? '');
$result = in_array($_GET['r'] ?? '', ['approve', 'cancel', 'decline'], true) ? $_GET['r'] : 'cancel';

$tx = Gateway::findByReference($reference);
if (!$tx || !hash_equals($tx->access_token, (string) ($_GET['k'] ?? ''))) {
    http_response_code(404);
    exit('Transaction introuvable.');
}

// Never trust the redirect itself: verify with FlexPay.
$status = Gateway::settle($tx);
if ($status === 'processing') {
    $status = 'pending';
}

$titles = [
    'success' => 'Paiement confirmé',
    'pending' => $result === 'approve' ? 'Paiement en cours de confirmation' : 'Paiement non abouti',
    'failed' => 'Paiement refusé',
    'review' => 'Paiement en vérification',
];
$title = $titles[$status] ?? 'Paiement non abouti';
$returnUrl = $tx->return_url ?: Gateway::systemUrl();
$payload = json_encode([
    'flexpay' => 'return',
    'reference' => $tx->reference,
    'result' => $result,
    'status' => $status,
]);
?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= Ui::e($title) ?></title>
<style>
body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f6f7f9;color:#1d2433;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;padding:16px}
.box{background:#fff;border-radius:12px;padding:28px;max-width:420px;text-align:center;box-shadow:0 2px 12px rgba(0,0,0,.08)}
a{color:#0b63ce}
</style>
</head>
<body>
<div class="box">
  <h1 style="font-size:20px"><?= Ui::e($title) ?></h1>
  <p>Retour à la facture en cours…</p>
  <p><a href="<?= Ui::e($returnUrl) ?>" target="_top">Revenir à la facture</a></p>
</div>
<script>
(function () {
  var data = <?= $payload ?>;
  var origin = window.location.origin;
  try {
    if (window.parent && window.parent !== window) { window.parent.postMessage(data, origin); return; }
    if (window.opener && !window.opener.closed) { window.opener.postMessage(data, origin); window.close(); return; }
  } catch (e) {}
  window.location.replace(<?= json_encode($returnUrl) ?>);
})();
</script>
</body>
</html>
