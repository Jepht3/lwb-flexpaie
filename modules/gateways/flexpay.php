<?php
/**
 * FlexPay Payment Gateway for WHMCS
 *
 * Mobile Money (M-Pesa, Orange Money, Airtel Money, Afrimoney) and
 * card payments (Visa, Mastercard...) embedded directly in the invoice,
 * guest payment links, webhook confirmation and automatic reconciliation.
 *
 * Compatible WHMCS 8.x / 9.x — PHP 7.4 to 8.3.
 *
 * @category  Payment Gateway
 * @author    JNK
 * @version   1.0.6
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/flexpay/lib/Gateway.php';
require_once __DIR__ . '/flexpay/lib/Ui.php';

use FlexPayWhmcs\Gateway;
use FlexPayWhmcs\Ui;

function flexpay_MetaData()
{
    return [
        'DisplayName' => 'FlexPay (Mobile Money & Carte)',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

function flexpay_config()
{
    try {
        Gateway::ensureSchema();
    } catch (\Throwable $e) {
        // Table creation is retried on first use.
    }

    $systemUrl = rtrim((string) \WHMCS\Config\Setting::getValue('SystemURL'), '/');
    $callback = $systemUrl . '/modules/gateways/callback/flexpay.php';

    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'FlexPay (Mobile Money & Carte)',
        ],
        'UsageNotes' => [
            'Type' => 'System',
            'Value' => '<strong>FlexPay pour WHMCS v' . Gateway::VERSION . '</strong> — Catégorie : Payment Gateway — Développé par <strong>JNK</strong>.<br>'
                . 'Encaissez vos factures WHMCS en République Démocratique du Congo via FlexPay, sans quitter votre espace client : '
                . '<strong>Mobile Money</strong> (M-Pesa, Orange Money, Airtel Money, Afrimoney) par demande de validation sur le téléphone du client, '
                . 'et <strong>carte bancaire</strong> (Visa, Mastercard) via le formulaire sécurisé 3-D Secure de FlexPay affiché dans la page.<br>'
                . 'Fonctions : choix du moyen de paiement par le client · liens de paiement « invité » signés pour faire régler une facture sans connexion '
                . '(admin, e-mails via {$flexpay_pay_link}, partage client) · confirmation automatique par webhook avec contre-vérification auprès de l\'API FlexPay · '
                . 'réconciliation automatique par le cron · protection contre les doubles paiements et les montants altérés · historique des tentatives sur la facture admin · '
                . 'conversion de devise WHMCS (USD / CDF) · journalisation dans les logs de passerelle et de modules.',
        ],
        'merchantCode' => [
            'FriendlyName' => 'Code marchand',
            'Type' => 'text',
            'Size' => '30',
            'Description' => 'Code marchand fourni par FlexPay.',
        ],
        'apiToken' => [
            'FriendlyName' => 'Token API (Bearer)',
            'Type' => 'password',
            'Size' => '80',
            'Description' => 'Token d\'authentification FlexPay (sans le préfixe « Bearer »).',
        ],
        'environment' => [
            'FriendlyName' => 'Environnement',
            'Type' => 'dropdown',
            'Options' => [
                'live' => 'Production',
                'sandbox' => 'Sandbox (test)',
            ],
            'Default' => 'live',
        ],
        'enableMobile' => [
            'FriendlyName' => 'Mobile Money',
            'Type' => 'yesno',
            'Description' => 'Activer M-Pesa, Orange Money, Airtel Money, Afrimoney.',
        ],
        'enableCard' => [
            'FriendlyName' => 'Carte bancaire',
            'Type' => 'yesno',
            'Description' => 'Activer Visa, Mastercard et autres cartes.',
        ],
        'cardDisplay' => [
            'FriendlyName' => 'Affichage du formulaire carte',
            'Type' => 'dropdown',
            'Options' => [
                'popup' => 'Fenêtre sécurisée par-dessus la facture (recommandé)',
                'redirect' => 'Redirection vers la page FlexPay',
            ],
            'Default' => 'popup',
            'Description' => 'La page carte de FlexPay interdit l\'affichage intégré (X-Frame-Options) : '
                . 'elle s\'ouvre dans une fenêtre sécurisée et le client revient automatiquement sur sa facture.',
        ],
        'webhookKey' => [
            'FriendlyName' => 'Clé secrète webhook',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'Chaîne aléatoire ajoutée à l\'URL de callback (recommandé).<br>'
                . 'URL de callback : <code>' . htmlspecialchars($callback) . '?k=VOTRE_CLE</code>',
        ],
        'linkSecret' => [
            'FriendlyName' => 'Secret des liens invités',
            'Type' => 'password',
            'Size' => '60',
            'Description' => 'Sert à signer les liens de paiement sans connexion. Le modifier invalide tous les liens existants.',
        ],
        'linkValidityDays' => [
            'FriendlyName' => 'Validité des liens invités (jours)',
            'Type' => 'text',
            'Size' => '5',
            'Default' => '30',
        ],
        'allowClientShare' => [
            'FriendlyName' => 'Partage par le client',
            'Type' => 'yesno',
            'Description' => 'Le client peut copier un lien de paiement pour faire régler sa facture par un tiers.',
        ],
        'feePercent' => [
            'FriendlyName' => 'Frais FlexPay (%)',
            'Type' => 'text',
            'Size' => '5',
            'Default' => '0',
            'Description' => 'Optionnel : enregistré comme frais de transaction dans WHMCS.',
        ],
        'apiBaseUrl' => [
            'FriendlyName' => 'URL API (avancé)',
            'Type' => 'text',
            'Size' => '60',
            'Description' => 'Laisser vide. Par défaut : https://corporateapi.flexpay.cd/api/rest/v1 (les anciennes adresses backend.flexpay.cd sont ignorées)',
        ],
        'checkApiUrl' => [
            'FriendlyName' => 'URL API vérification (avancé)',
            'Type' => 'text',
            'Size' => '60',
            'Description' => 'Laisser vide. Par défaut : https://apicheck.flexpaie.com/api/rest/v1',
        ],
        'cardApiUrl' => [
            'FriendlyName' => 'URL API carte (avancé)',
            'Type' => 'text',
            'Size' => '60',
            'Description' => 'Laisser vide : les cartes passent par le même endpoint paymentService (type 2).',
        ],
    ];
}

function flexpay_config_validate(array $params)
{
    $errors = [];
    if (trim((string) ($params['merchantCode'] ?? '')) === '') {
        $errors[] = 'Le code marchand est obligatoire.';
    }
    if (trim((string) ($params['apiToken'] ?? '')) === '') {
        $errors[] = 'Le token API est obligatoire.';
    }
    if (($params['enableMobile'] ?? '') !== 'on' && ($params['enableCard'] ?? '') !== 'on') {
        $errors[] = 'Activez au moins un moyen de paiement (Mobile Money ou Carte).';
    }
    if ($errors) {
        $message = implode(' ', $errors);
        if (class_exists('\WHMCS\Exception\Module\InvalidConfiguration')) {
            throw new \WHMCS\Exception\Module\InvalidConfiguration($message);
        }
        throw new \Exception($message);
    }
}

/**
 * Payment entry on the invoice. The payment itself happens on the dedicated
 * page (pay.php): the invoice only shows a compact "Pay now" card.
 */
function flexpay_link($params)
{
    $invoiceId = (int) $params['invoiceid'];
    $expires = time() + 86400;
    $signature = Gateway::sign($invoiceId, $expires);

    // On the order completion page WHMCS auto-submits the gateway form:
    // send the customer straight to the payment page.
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === 'cart.php') {
        return '<form method="get" action="' . Ui::e(Gateway::moduleUrl('pay.php')) . '">'
            . '<input type="hidden" name="i" value="' . $invoiceId . '">'
            . '<input type="hidden" name="e" value="' . $expires . '">'
            . '<input type="hidden" name="t" value="' . Ui::e($signature) . '">'
            . '<input type="hidden" name="b" value="1">'
            . '<button type="submit" class="btn btn-primary">' . Ui::e($params['langpaynow']) . '</button>'
            . '</form>';
    }

    $payUrl = Gateway::moduleUrl('pay.php') . '?' . http_build_query([
        'i' => $invoiceId,
        'e' => $expires,
        't' => $signature,
        'b' => 1,
    ]);
    $shareUrl = null;
    if (($params['allowClientShare'] ?? '') === 'on') {
        $shareUrl = Gateway::guestPayUrl($invoiceId);
    }

    return Ui::payCard([
        'pay_url' => $payUrl,
        'amount' => $params['amount'],
        'currency' => $params['currency'],
        'share_url' => $shareUrl,
    ]);
}
