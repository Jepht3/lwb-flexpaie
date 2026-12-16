<?php
/**
 * FlexPay API client (flexpay.cd) — mobile money + card (Payment Service, doc rev 2.1).
 *
 * Compatible PHP 7.4 → 8.3 (WHMCS 8.x / 9.x).
 *
 * @category  Payment Gateway
 * @author    JNK
 */

namespace FlexPayWhmcs;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class FlexPayException extends \Exception
{
}

class FlexPayClient
{
    const TYPE_MOBILE = '1';
    const TYPE_CARD = '2';

    /**
     * Transaction statuses returned by /check (FlexPay API doc rev 2.1):
     * 0 success · 1 failed · 2 pending · 3 to be refunded · 4 refunded
     * (production also uses 4 for "declined by the operator") · 5 cancelled
     * by the merchant. Everything except 0 and 2 means "do not deliver".
     */
    const TX_SUCCESS = '0';
    const TX_FAILED_STATUSES = ['1', '3', '4', '5'];
    const TX_PENDING_STATUSES = ['2'];
    const FAILURE_PATTERN = '/declin|fail|refus|rejet|reject|annul|cancel|expir|insuffi|échou|echou/i';

    /** @var string */
    private $merchant;
    /** @var string */
    private $token;
    /** @var string */
    private $apiBase;
    /** @var string */
    private $checkBase;
    /** @var string */
    private $cardUrl;
    /** @var bool */
    private $legacyCard = false;
    /** @var int */
    private $timeout;
    /** @var callable|null */
    private $logger;

    public function __construct(array $config, ?callable $logger = null)
    {
        $sandbox = !empty($config['sandbox']);

        $this->merchant = trim((string) ($config['merchant'] ?? ''));
        // Tokens copied from FlexPay's e-mail are often wrapped over several lines.
        $token = preg_replace('/^\s*Bearer\s+/i', '', (string) ($config['token'] ?? ''));
        $this->token = preg_replace('/\s+/', '', $token);
        $this->timeout = (int) ($config['timeout'] ?? 45);
        $this->logger = $logger;

        // New FlexPay "corporate" API (doc rev 2.1, 30/10/2026): mobile money AND
        // card both go through POST /paymentService (type 1 = mobile, 2 = card).
        // The former hosts (backend.flexpay.cd, cardpayment.flexpay.cd/v1.1/pay)
        // time out since December 2026.
        $defaultApi = $sandbox
            ? 'https://beta-backend.flexpay.cd/api/rest/v1'
            : 'https://corporateapi.flexpay.cd/api/rest/v1';
        // Status checks are served by a dedicated host.
        $defaultCheck = $sandbox
            ? 'https://beta-backend.flexpay.cd/api/rest/v1'
            : 'https://apicheck.flexpaie.com/api/rest/v1';

        // A URL saved in the gateway settings overrides the defaults, except the
        // retired hosts, which are ignored so that an old configuration cannot
        // keep the module on a dead endpoint.
        $apiOverride = trim((string) ($config['api_base'] ?? ''));
        if ($apiOverride !== '' && !$sandbox && self::isLegacyUrl($apiOverride)) {
            $apiOverride = '';
        }
        $cardOverride = trim((string) ($config['card_url'] ?? ''));
        if ($cardOverride !== '' && !$sandbox && self::isLegacyUrl($cardOverride)) {
            $cardOverride = '';
        }

        $this->apiBase = rtrim($apiOverride ?: $defaultApi, '/');
        $this->checkBase = rtrim(trim((string) ($config['check_base'] ?? '')) ?: $defaultCheck, '/');
        // Card payments use the same /paymentService endpoint (type = 2).
        $this->cardUrl = $cardOverride ?: ($sandbox
            ? 'https://beta-cardpayment.flexpay.cd/v1.1/pay'
            : $this->apiBase . '/paymentService');
        $this->legacyCard = $sandbox && strpos($this->cardUrl, '/v1.1/pay') !== false;
    }

    /**
     * Retired FlexPay hosts (timeouts since December 2026).
     */
    private static function isLegacyUrl($url)
    {
        return (bool) preg_match('#^https?://(backend\.flexpay\.cd|cardpayment\.flexpay\.cd)(/|$)#i', $url);
    }

    /**
     * Push a mobile money payment request to the customer's phone.
     *
     * @return array API response (code, message, orderNumber, ...)
     */
    public function mobilePayment(array $p)
    {
        $payload = [
            'merchant' => $this->merchant,
            'type' => self::TYPE_MOBILE,
            'phone' => $p['phone'],
            'reference' => $p['reference'],
            'amount' => self::formatAmount($p['amount'], $p['currency']),
            'currency' => $p['currency'],
            // callback_url per the current doc; callbackUrl kept for older deployments.
            'callback_url' => $p['callback_url'],
            'callbackUrl' => $p['callback_url'],
            'description' => $p['description'] ?? '',
        ];

        $response = $this->request('POST', $this->apiBase . '/paymentService', $payload);
        $this->assertAccepted($response);
        if (empty($response['orderNumber'])) {
            throw new FlexPayException('Réponse FlexPay invalide : orderNumber manquant.');
        }

        return $response;
    }

    /**
     * Create a card (Visa / Mastercard ...) checkout session.
     *
     * @return array API response (code, message, orderNumber, url)
     */
    public function cardPayment(array $p)
    {
        $payload = [
            'merchant' => $this->merchant,
            'type' => self::TYPE_CARD,
            'reference' => $p['reference'],
            'amount' => self::formatAmount($p['amount'], $p['currency']),
            'currency' => $p['currency'],
            'description' => $p['description'] ?? '',
            'callback_url' => $p['callback_url'],
            'approve_url' => $p['approve_url'],
            'cancel_url' => $p['cancel_url'],
            'decline_url' => $p['decline_url'],
        ];
        if ($this->legacyCard) {
            // Sandbox card API (/v1.1/pay) expects the token in the body as well.
            $payload['authorization'] = 'Bearer ' . $this->token;
            $payload['home_url'] = $p['home_url'];
        }

        $response = $this->request('POST', $this->cardUrl, $payload);
        $this->assertAccepted($response);
        if (empty($response['url'])) {
            throw new FlexPayException('Réponse FlexPay invalide : URL de paiement carte manquante.');
        }

        return $response;
    }

    /**
     * Authoritative status of a transaction.
     *
     * @return array ['state' => success|failed|pending, 'transaction' => array, 'raw' => array]
     */
    public function check($orderNumber)
    {
        $response = $this->request('GET', $this->checkBase . '/check/' . rawurlencode($orderNumber));

        $tx = isset($response['transaction']) && is_array($response['transaction'])
            ? $response['transaction']
            : [];

        if ((string) ($response['code'] ?? '') !== '0' || !$tx) {
            // Unknown yet on FlexPay's side → still pending.
            return ['state' => 'pending', 'transaction' => $tx, 'raw' => $response];
        }

        $status = (string) ($tx['status'] ?? '');
        $message = (string) ($response['message'] ?? '');
        if ($status === self::TX_SUCCESS) {
            $state = 'success';
        } elseif (in_array($status, self::TX_FAILED_STATUSES, true)) {
            $state = 'failed';
        } elseif (!in_array($status, self::TX_PENDING_STATUSES, true) && preg_match(self::FAILURE_PATTERN, $message)) {
            // Undocumented status whose message clearly states a failure.
            $state = 'failed';
        } else {
            $state = 'pending';
        }

        return ['state' => $state, 'transaction' => $tx, 'raw' => $response];
    }

    private function assertAccepted(array $response)
    {
        if ((string) ($response['code'] ?? '') !== '0') {
            $message = $response['message'] ?? 'Erreur inconnue';
            throw new FlexPayException('FlexPay a refusé la requête : ' . $message);
        }
    }

    /**
     * CDF has no subunit: FlexPay expects whole amounts ("1000"), USD keeps cents.
     */
    public static function formatAmount($amount, $currency = 'USD')
    {
        $decimals = strtoupper((string) $currency) === 'CDF' ? 0 : 2;
        return number_format((float) $amount, $decimals, '.', '');
    }

    private function request($method, $url, ?array $payload = null)
    {
        if ($this->merchant === '' || $this->token === '') {
            throw new FlexPayException('Module FlexPay non configuré (code marchand / token manquant).');
        }

        $ch = curl_init($url);
        $headers = [
            'Authorization: Bearer ' . $this->token,
            'Accept: application/json',
        ];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CUSTOMREQUEST => $method,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($decoded) && is_string($body)) {
            // Tolerate a UTF-8 BOM or stray output around the JSON document.
            $start = strpos($body, '{');
            $end = strrpos($body, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $decoded = json_decode(substr($body, $start, $end - $start + 1), true);
            }
        }

        $this->log($method . ' ' . $url, $this->mask($payload), [
            'http' => $httpCode,
            'curl_error' => $errno ? $error : null,
            'body' => is_array($decoded) ? $decoded : $body,
        ]);

        if ($errno) {
            throw new FlexPayException('Connexion à FlexPay impossible : ' . $error);
        }
        if (!is_array($decoded)) {
            $snippet = is_string($body) ? trim(preg_replace('/\s+/', ' ', strip_tags(substr($body, 0, 400)))) : '';
            throw new FlexPayException('Réponse FlexPay illisible (HTTP ' . $httpCode . ', ' . ($contentType ?: 'type inconnu') . ', ' . strlen((string) $body) . ' octets)' . ($snippet !== '' ? ' : ' . substr($snippet, 0, 200) : '') . '.');
        }

        return $decoded;
    }

    private function mask(?array $payload = null)
    {
        if (isset($payload['authorization'])) {
            $payload['authorization'] = 'Bearer ***';
        }
        return $payload;
    }

    private function log($action, $request, $response)
    {
        if ($this->logger) {
            call_user_func($this->logger, $action, $request, $response);
        }
    }
}
