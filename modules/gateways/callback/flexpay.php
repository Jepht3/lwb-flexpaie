<?php
/**
 * FlexPay for WHMCS — webhook (callbackUrl / callback_url).
 *
 * FlexPay notifies this URL when a mobile money or card payment completes.
 * The payload is never trusted by itself: the transaction status is always
 * re-verified with FlexPay's /check API before the invoice is marked as paid.
 *
 * @category  Payment Gateway
 * @author    JNK
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../flexpay/lib/Gateway.php';

use FlexPayWhmcs\Gateway;

$gatewayModuleName = 'flexpay';
header('Content-Type: application/json; charset=utf-8');

try {
    // WHMCS 8.13+ throws when the gateway is not activated.
    $gatewayParams = getGatewayVariables($gatewayModuleName);
} catch (\Throwable $e) {
    $gatewayParams = [];
}

if (empty($gatewayParams['type'])) {
    http_response_code(503);
    exit(json_encode(['ok' => false, 'message' => 'Module not activated']));
}

$expectedKey = Gateway::webhookKey();
if ($expectedKey !== '' && !hash_equals($expectedKey, (string) ($_GET['k'] ?? ''))) {
    http_response_code(403);
    logTransaction($gatewayModuleName, ['ip' => $_SERVER['REMOTE_ADDR'] ?? ''], 'Invalid Webhook Key');
    exit(json_encode(['ok' => false, 'message' => 'Forbidden']));
}

$raw = file_get_contents('php://input');
$data = json_decode((string) $raw, true);
if (!is_array($data)) {
    $data = $_POST ?: [];
}
// Some FlexPay notifications wrap the transaction.
if (isset($data['transaction']) && is_array($data['transaction'])) {
    $data = $data['transaction'] + $data;
}

$orderNumber = trim((string) ($data['orderNumber'] ?? $data['order_number'] ?? ''));
$reference = trim((string) ($data['reference'] ?? ''));

$tx = null;
if ($orderNumber !== '') {
    $tx = Gateway::findByOrderNumber($orderNumber);
}
if (!$tx && $reference !== '') {
    $tx = Gateway::findByReference($reference);
}

if (!$tx) {
    logTransaction($gatewayModuleName, $data ?: ['raw' => $raw], 'Unknown Transaction');
    http_response_code(200);
    exit(json_encode(['ok' => false, 'message' => 'Unknown transaction']));
}

// Card sessions can receive their order number only through the callback.
if (empty($tx->order_number) && $orderNumber !== '') {
    \WHMCS\Database\Capsule::table(Gateway::TABLE)->where('id', $tx->id)
        ->update(['order_number' => $orderNumber, 'updated_at' => date('Y-m-d H:i:s')]);
    $tx = Gateway::findByReference($tx->reference);
}

$status = Gateway::settle($tx);

logTransaction($gatewayModuleName, ['webhook' => $data, 'result' => $status], 'Webhook ' . ucfirst($status));

http_response_code(200);
echo json_encode(['ok' => true, 'status' => $status]);
