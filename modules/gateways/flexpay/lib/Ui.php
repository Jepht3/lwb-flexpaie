<?php
/**
 * FlexPay for WHMCS — embedded payment widget (Mobile Money / Card).
 *
 * @category  Payment Gateway
 * @author    JNK
 */

namespace FlexPayWhmcs;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Ui
{
    public static function e($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    public static function money($amount, $currency)
    {
        $decimals = strtoupper($currency) === 'CDF' ? 0 : 2;
        return number_format((float) $amount, $decimals, ',', ' ') . ' ' . strtoupper($currency);
    }

    public static function assets()
    {
        $v = Gateway::VERSION;
        return '<link rel="stylesheet" href="' . self::e(Gateway::moduleUrl('assets/flexpay.css?v=' . $v)) . '">'
            . '<script src="' . self::e(Gateway::moduleUrl('assets/flexpay.js?v=' . $v)) . '" defer></script>';
    }

    /**
     * @param array $o invoice_id, amount, currency, source (client|guest),
     *                 expires, signature, share_url (optional), phone (optional)
     */
    public static function widget(array $o)
    {
        $mobile = Gateway::methodEnabled('mobile');
        $card = Gateway::methodEnabled('card');
        if (!$mobile && !$card) {
            return '';
        }

        $s = Gateway::settings();
        // FlexPay's checkout sends X-Frame-Options: SAMEORIGIN, so iframes are refused.
        $cardMode = ($s['cardDisplay'] ?? '') === 'redirect' ? 'redirect' : 'popup';
        $amount = self::money($o['amount'], $o['currency']);
        $e = [__CLASS__, 'e'];

        $html = self::assets();
        $html .= '<div class="fpw" data-endpoint="' . $e(Gateway::moduleUrl('ajax.php')) . '"'
            . ' data-invoice="' . (int) $o['invoice_id'] . '"'
            . ' data-expires="' . (int) $o['expires'] . '"'
            . ' data-signature="' . $e($o['signature']) . '"'
            . ' data-source="' . $e($o['source']) . '"'
            . ' data-card-mode="' . $e($cardMode) . '">';

        $html .= '<div class="fpw-head"><span class="fpw-lock" aria-hidden="true"></span>'
            . 'Paiement sécurisé <strong>' . $e($amount) . '</strong></div>';

        if ($mobile && $card) {
            $html .= '<div class="fpw-tabs" role="tablist">'
                . '<button type="button" role="tab" class="fpw-tab is-active" data-tab="mobile" aria-selected="true">'
                . '<span class="fpw-ico fpw-ico-phone" aria-hidden="true"></span>Mobile Money</button>'
                . '<button type="button" role="tab" class="fpw-tab" data-tab="card" aria-selected="false">'
                . '<span class="fpw-ico fpw-ico-card" aria-hidden="true"></span>Carte bancaire</button>'
                . '</div>';
        }

        if ($mobile) {
            $html .= '<div class="fpw-panel" data-panel="mobile" role="tabpanel">'
                . '<div class="fpw-brands">'
                . self::brand('mpesa', 'M-Pesa')
                . self::brand('orange', 'Orange Money')
                . self::brand('airtel', 'Airtel Money')
                . self::brand('afrimoney', 'Afrimoney')
                . '</div>'
                . '<label class="fpw-label" for="fpw-phone-' . (int) $o['invoice_id'] . '">Numéro Mobile Money</label>'
                . '<div class="fpw-phone"><span class="fpw-prefix">+243</span>'
                . '<input type="tel" inputmode="numeric" autocomplete="tel" class="fpw-input" name="phone"'
                . ' id="fpw-phone-' . (int) $o['invoice_id'] . '" placeholder="8X XXX XXXX" maxlength="16"'
                . ' value="' . $e($o['phone'] ?? '') . '"></div>'
                . '<p class="fpw-hint">Vous recevrez une demande de confirmation sur votre téléphone. Validez-la avec votre code PIN.</p>'
                . '<button type="button" class="fpw-btn" data-pay="mobile">Payer ' . $e($amount) . '</button>'
                . '</div>';
        }

        if ($card) {
            $html .= '<div class="fpw-panel" data-panel="card" role="tabpanel"' . ($mobile ? ' hidden' : '') . '>'
                . '<div class="fpw-brands">'
                . self::brand('visa', 'Visa')
                . self::brand('mastercard', 'Mastercard')
                . '</div>'
                . '<p class="fpw-hint">Saisissez vos informations de carte dans la fenêtre sécurisée FlexPay (3-D Secure) ; vous reviendrez automatiquement sur cette page. '
                . 'Vos données de carte ne transitent jamais par notre serveur.</p>'
                . '<button type="button" class="fpw-btn" data-pay="card">Payer ' . $e($amount) . ' par carte</button>'
                . '</div>';
        }

        $html .= '<div class="fpw-status" hidden aria-live="polite">'
            . '<span class="fpw-spinner" aria-hidden="true"></span><div class="fpw-status-text"></div>'
            . '<button type="button" class="fpw-link fpw-retry" hidden>Réessayer / changer de moyen de paiement</button>'
            . '</div>';

        $html .= '<div class="fpw-modal" hidden role="dialog" aria-modal="true" aria-label="Paiement par carte">'
            . '<div class="fpw-modal-box">'
            . '<div class="fpw-modal-bar"><span><span class="fpw-lock" aria-hidden="true"></span>Paiement par carte sécurisé</span>'
            . '<button type="button" class="fpw-close" aria-label="Fermer">&times;</button></div>'
            . '<iframe class="fpw-frame" title="Paiement par carte" allow="payment" referrerpolicy="origin"></iframe>'
            . '<div class="fpw-modal-foot">Le formulaire ne s\'affiche pas ? '
            . '<a href="#" class="fpw-popup-link" target="_blank" rel="noopener">Ouvrir dans une fenêtre sécurisée</a></div>'
            . '</div></div>';

        if (!empty($o['share_url'])) {
            $html .= '<details class="fpw-share"><summary>Faire payer cette facture par quelqu\'un d\'autre</summary>'
                . '<p class="fpw-hint">Envoyez ce lien : la personne pourra régler la facture sans se connecter.</p>'
                . '<div class="fpw-copy"><input type="text" readonly class="fpw-input" value="' . $e($o['share_url']) . '">'
                . '<button type="button" class="fpw-btn fpw-btn-sm" data-copy>Copier</button></div>'
                . '</details>';
        }

        $html .= '<div class="fpw-foot"><span>Paiement sécurisé par</span>'
            . '<img src="' . $e(Gateway::moduleUrl('assets/flexpaie-logo.png')) . '" alt="FlexPaie" class="fpw-logo" width="72" height="46">'
            . '</div></div>';

        return $html;
    }

    /**
     * Compact "Pay now" card shown on the invoice: the payment itself happens
     * on the dedicated page (pay.php), which is lighter than the full widget.
     *
     * @param array $o pay_url, amount, currency, share_url (optional)
     */
    public static function payCard(array $o)
    {
        $brands = '';
        if (Gateway::methodEnabled('mobile')) {
            $brands .= self::brand('mpesa', 'M-Pesa') . self::brand('orange', 'Orange Money')
                . self::brand('airtel', 'Airtel Money') . self::brand('afrimoney', 'Afrimoney');
        }
        if (Gateway::methodEnabled('card')) {
            $brands .= self::brand('visa', 'Visa') . self::brand('mastercard', 'Mastercard');
        }
        $html = '<style>'
            . '.fpc{border:1px solid #e4e7ec;border-radius:12px;padding:16px;background:#fff;text-align:left;font-size:14px;color:#1d2433}'
            . '.fpc-head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px;color:#667085;font-size:13px}'
            . '.fpc-head b{color:#1d2433;font-size:16px;white-space:nowrap}'
            . '.fpc-brands{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:14px}'
            . '.fpc .fpw-brand{display:inline-flex;align-items:center;justify-content:center;height:30px;min-width:42px;padding:3px 6px;border:1px solid #e4e7ec;border-radius:7px;background:#fff}'
            . '.fpc .fpw-brand img{max-height:22px;max-width:56px;width:auto;height:auto}'
            . '.fpc .fpc-btn{display:block!important;width:100%;padding:13px 16px;border-radius:10px;background:#030673;color:#fff!important;font-weight:700;font-size:15px;text-align:center;text-decoration:none!important}'
            . '.fpc-btn:hover{background:#020452}'
            . '.fpc-note{margin:10px 0 0;color:#667085;font-size:12.5px;text-align:center}'
            . '.fpc .fpc-share{display:block;width:100%;margin:8px 0 0!important;padding:4px 0!important;border:0!important;border-radius:0!important;background:none!important;box-shadow:none!important;min-height:0!important;color:#030673!important;font-size:12.5px!important;font-weight:600!important;line-height:1.4!important;text-align:center;text-decoration:underline;text-underline-offset:2px;cursor:pointer}'
            . '</style>'
            . '<div class="fpc">'
            . '<div class="fpc-head"><span>&#128274; Paiement sécurisé</span><b>' . self::e(self::money($o['amount'], $o['currency'])) . '</b></div>'
            . ($brands !== '' ? '<div class="fpc-brands">' . $brands . '</div>' : '')
            . '<a class="fpc-btn" href="' . self::e($o['pay_url']) . '">Payer maintenant</a>'
            . '<p class="fpc-note">Mobile Money ou carte bancaire, sur notre page de paiement sécurisée.</p>';
        if (!empty($o['share_url'])) {
            $html .= '<button type="button" class="fpc-share" data-url="' . self::e($o['share_url']) . '"'
                . ' onclick="var b=this;navigator.clipboard&&navigator.clipboard.writeText(b.getAttribute(\'data-url\')).then(function(){b.textContent=\'Lien copié\';});">'
                . 'Copier le lien pour faire payer un tiers</button>';
        }
        return $html . '</div>';
    }

    /**
     * Payment brand logo (assets/brands/{key}.png).
     */
    private static function brand($key, $label)
    {
        return '<span class="fpw-brand" title="' . self::e($label) . '">'
            . '<img src="' . self::e(Gateway::moduleUrl('assets/brands/' . $key . '.png?v=' . Gateway::VERSION)) . '"'
            . ' alt="' . self::e($label) . '" loading="lazy"></span>';
    }
}
