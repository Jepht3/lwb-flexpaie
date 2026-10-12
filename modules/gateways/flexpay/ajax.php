<?php
/**
 * FlexPay for WHMCS — AJAX endpoint used by the payment widget.
 *
 * action=initiate : start a mobile money / card payment (signed invoice token required)
 * action=status   : poll a transaction (reference + per-transaction access token required)
 *
 * @category  Payment Gateway
 * @author    JNK
 */

require __DIR__ . '/../../../init.php';
require_once __DIR__ . '/lib/Gateway.php';

use FlexPayWhmcs\FlexPayException;
use FlexPayWhmcs\Gateway;
use WHMCS\Database\Capsule;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function flexpay_ajax_reply(array $data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

if (!Gateway::isActive()) {
    flexpay_ajax_reply(['ok' => false, 'message' => 'Passerelle FlexPay inactive.'], 503);
}

$action = (string) ($_REQUEST['action'] ?? '');

try {
    if ($action === 'initiate') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            flexpay_ajax_reply(['ok' => false, 'message' => 'Méthode non autorisée.'], 405);
        }

        $invoiceId = (int) ($_POST['invoice'] ?? 0);
        $expires = (int) ($_POST['expires'] ?? 0);
        $signature = (string) ($_POST['signature'] ?? '');
        $method = (string) ($_POST['method'] ?? '');

        if (!$invoiceId || !Gateway::verifySignature($invoiceId, $expires, $signature)) {
            flexpay_ajax_reply(['ok' => false, 'message' => 'Lien expiré. Rechargez la page.'], 403);
        }
        if (!in_array($method, ['mobile', 'card'], true)) {
            flexpay_ajax_reply(['ok' => false, 'message' => 'Moyen de paiement inconnu.'], 422);
        }

        // Basic anti-abuse: at most 8 attempts per invoice every 10 minutes.
        Gateway::ensureSchema();
        $recent = Capsule::table(Gateway::TABLE)
            ->where('invoice_id', $invoiceId)
            ->where('created_at', '>', date('Y-m-d H:i:s', time() - 600))
            ->count();
        if ($recent >= 8) {
            flexpay_ajax_reply(['ok' => false, 'message' => 'Trop de tentatives. Patientez quelques minutes.'], 429);
        }

        if (($_POST['source'] ?? '') === 'guest') {
            $returnUrl = Gateway::moduleUrl('pay.php') . '?' . http_build_query([
                'i' => $invoiceId, 'e' => $expires, 't' => $signature,
            ]);
        } else {
            $returnUrl = Gateway::systemUrl() . 'viewinvoice.php?id=' . $invoiceId;
        }

        $result = Gateway::initiate($invoiceId, $method, ['phone' => $_POST['phone'] ?? ''], $returnUrl);

        flexpay_ajax_reply([
            'ok' => true,
            'reference' => $result['tx']->reference,
            'access' => $result['tx']->access_token,
            'url' => $result['url'],
            'return_url' => $returnUrl,
            'message' => $method === 'mobile'
                ? 'Demande envoyée au +' . $result['tx']->phone . '. Confirmez le paiement sur votre téléphone avec votre code PIN.'
                : 'Formulaire de paiement sécurisé ouvert.',
        ]);
    }

    if ($action === 'status') {
        $tx = Gateway::findByReference((string) ($_REQUEST['reference'] ?? ''));
        if (!$tx || !hash_equals($tx->access_token, (string) ($_REQUEST['access'] ?? ''))) {
            flexpay_ajax_reply(['ok' => false, 'message' => 'Transaction introuvable.'], 404);
        }

        $status = Gateway::settle($tx, 4);
        $reason = (string) Capsule::table(Gateway::TABLE)->where('id', $tx->id)->value('message');
        $failed = 'Le paiement a échoué ou a été annulé.';
        if (preg_match('/declin|refus|insuffi/i', $reason)) {
            $failed = $tx->method === 'mobile'
                ? 'Paiement refusé par l\'opérateur : solde insuffisant, code PIN incorrect ou demande non validée. Vous pouvez réessayer.'
                : 'Paiement refusé par la banque. Vérifiez votre carte ou essayez un autre moyen de paiement.';
        }
        $messages = [
            'success' => 'Paiement confirmé. Merci !',
            'failed' => $failed,
            'expired' => 'La demande de paiement a expiré.',
            'review' => 'Paiement reçu, en cours de vérification par nos équipes.',
        ];

        flexpay_ajax_reply([
            'ok' => true,
            'status' => $status === 'processing' ? 'pending' : $status,
            'message' => $messages[$status] ?? 'En attente de confirmation…',
        ]);
    }

    flexpay_ajax_reply(['ok' => false, 'message' => 'Action inconnue.'], 400);
} catch (FlexPayException $e) {
    flexpay_ajax_reply(['ok' => false, 'message' => $e->getMessage()], 422);
} catch (\Throwable $e) {
    logActivity('FlexPay AJAX error: ' . $e->getMessage());
    flexpay_ajax_reply(['ok' => false, 'message' => 'Erreur interne. Réessayez plus tard.'], 500);
}
