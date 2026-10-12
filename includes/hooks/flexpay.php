<?php
/**
 * FlexPay for WHMCS — hooks
 *
 *  - Automatic reconciliation of pending payments on every cron run
 *  - Guest payment link on the admin invoice page
 *  - {$flexpay_pay_link} merge field in invoice emails
 *
 * @category  Payment Gateway
 * @author    JNK
 */

use FlexPayWhmcs\Gateway;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$flexpayLib = ROOTDIR . '/modules/gateways/flexpay/lib/Gateway.php';
if (!file_exists($flexpayLib)) {
    return;
}
require_once $flexpayLib;

/**
 * Safety net: confirms payments whose webhook was lost.
 */
add_hook('AfterCronJob', 1, function () {
    try {
        if (!Gateway::isActive()) {
            return;
        }
        $count = Gateway::reconcilePending();
        if ($count > 0) {
            logActivity('FlexPay : ' . $count . ' paiement(s) confirmé(s) par la réconciliation automatique.');
        }
    } catch (\Throwable $e) {
        logActivity('FlexPay reconciliation error: ' . $e->getMessage());
    }
});

/**
 * Admin > Invoice: shareable payment link + recent FlexPay attempts.
 */
add_hook('AdminInvoicesControlsOutput', 1, function ($vars) {
    try {
        if (!Gateway::isActive()) {
            return '';
        }
        $invoiceId = (int) $vars['invoiceid'];
        $status = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status');

        $out = '<div style="margin:15px 0;padding:12px 15px;border:1px solid #ddd;border-radius:6px;background:#fafbfc;text-align:left">'
            . '<strong>FlexPay</strong>';

        if ($status === 'Unpaid') {
            $url = htmlspecialchars(Gateway::guestPayUrl($invoiceId), ENT_QUOTES, 'UTF-8');
            $out .= '<div style="margin-top:8px">Lien de paiement sans connexion (Mobile Money / Carte) :</div>'
                . '<div class="input-group" style="margin-top:6px;max-width:760px">'
                . '<input type="text" readonly class="form-control" id="flexpayPayLink" value="' . $url . '" onclick="this.select()">'
                . '<span class="input-group-btn"><button type="button" class="btn btn-default" '
                . 'onclick="var i=document.getElementById(\'flexpayPayLink\');i.select();document.execCommand(\'copy\');this.innerText=\'Copié\'">Copier</button>'
                . '<a class="btn btn-default" target="_blank" rel="noopener" href="' . $url . '">Ouvrir</a></span></div>';
        }

        Gateway::ensureSchema();
        $attempts = Capsule::table(Gateway::TABLE)
            ->where('invoice_id', $invoiceId)
            ->orderBy('id', 'desc')
            ->limit(5)
            ->get();
        if (count($attempts)) {
            $labels = [
                'initiated' => 'Initiée', 'pending' => 'En attente', 'processing' => 'Traitement',
                'success' => 'Payée', 'failed' => 'Échouée', 'expired' => 'Expirée', 'review' => 'À vérifier',
            ];
            $out .= '<table class="table table-condensed" style="margin:10px 0 0;font-size:12px">'
                . '<tr><th>Date</th><th>Moyen</th><th>Référence</th><th>N° commande</th><th>Montant</th><th>Statut</th></tr>';
            foreach ($attempts as $a) {
                $out .= '<tr><td>' . htmlspecialchars((string) $a->created_at) . '</td>'
                    . '<td>' . ($a->method === 'mobile' ? 'Mobile Money' . ($a->phone ? ' (+' . htmlspecialchars($a->phone) . ')' : '') : 'Carte')
                    . ($a->channel ? ' · ' . htmlspecialchars($a->channel) : '') . '</td>'
                    . '<td>' . htmlspecialchars($a->reference) . '</td>'
                    . '<td>' . htmlspecialchars((string) $a->order_number) . '</td>'
                    . '<td>' . htmlspecialchars($a->amount . ' ' . $a->currency) . '</td>'
                    . '<td>' . htmlspecialchars($labels[$a->status] ?? $a->status)
                    . ($a->status === 'review' && $a->message ? '<br><small>' . htmlspecialchars($a->message) . '</small>' : '')
                    . '</td></tr>';
            }
            $out .= '</table>';
        }

        return $out . '</div>';
    } catch (\Throwable $e) {
        return '';
    }
});

/**
 * Makes {$flexpay_pay_link} available in invoice email templates.
 */
add_hook('EmailPreSend', 1, function ($vars) {
    try {
        $invoiceId = (int) ($vars['relid'] ?? 0);
        if (!$invoiceId || !Gateway::isActive()) {
            return [];
        }
        $type = Capsule::table('tblemailtemplates')
            ->where('name', $vars['messagename'] ?? '')
            ->value('type');
        if ($type !== 'invoice') {
            return [];
        }
        return ['flexpay_pay_link' => Gateway::guestPayUrl($invoiceId)];
    } catch (\Throwable $e) {
        return [];
    }
});

add_hook('EmailTplMergeFields', 1, function ($vars) {
    if (($vars['type'] ?? '') === 'invoice') {
        return ['flexpay_pay_link' => 'Lien de paiement FlexPay (sans connexion)'];
    }
    return [];
});
