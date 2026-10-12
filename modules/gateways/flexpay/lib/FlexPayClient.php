<?php
/**
 * FlexPay API client (flexpay.cd) — mobile money + card (VPOS).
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
     * Transaction statuses returned by /check. Only 0 and 1 are documented;
     * production also returns 4 ("declined by the operator": insufficient
     * balance, wrong PIN, push not validated...).
     */
    const TX_SUCCESS = '0';
    const TX_FAILED_STATUSES = ['1', '4'];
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

        $defaultApi = $sandbox
            ? 'https://beta-backend.flexpay.cd/api/rest/v1'
            : 'https://backend.flexpay.cd/api/rest/v1';
        // Production status checks are served by a dedicated host (FlexPay onboarding, 2026).
        $defaultCheck = $sandbox
            ? 'https://beta-backend.flexpay.cd/api/rest/v1'
            : 'https://apicheck.flexpaie.com/api/rest/v1';
        // /v2/pay (doc 2022) answers "Votre token est vide" to JSON requests;
        // /v1.1/pay accepts JSON and returns {code, orderNumber, url} (verified in production).
        $defaultCard = $sandbox
            ? 'https://beta-cardpayment.flexpay.cd/v1.1/pay'
            : 'https://cardpayment.flexpay.cd/v1.1/pay';

        // Overridable so the module keeps working if FlexPay changes its URLs.
        $this->apiBase = rtrim(trim((string) ($config['api_base'] ?? '')) ?: $defaultApi, '/');
        $this->checkBase = rtrim(trim((string) ($config['check_base'] ?? '')) ?: $defaultCheck, '/');
        $this->cardUrl = trim((string) ($config['card_url'] ?? '')) ?: $defaultCard;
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
        // The card API expects the token in the JSON body as well as the header.
        $payload = [
            'authorization' => 'Bearer ' . $this->token,
            'merchant' => $this->merchant,
            'reference' => $p['reference'],
            'amount' => self::formatAmount($p['amount'], $p['currency']),
            'currency' => $p['currency'],
            'description' => $p['description'] ?? '',
            'callback_url' => $p['callback_url'],
            'approve_url' => $p['approve_url'],
            'cancel_url' => $p['cancel_url'],
            'decline_url' => $p['decline_url'],
            'home_url' => $p['home_url'],
        ];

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
        curl_close($ch);

        $decoded = is_string($body) ? json_decode($body, true) : null;

        $this->log($method . ' ' . $url, $this->mask($payload), [
            'http' => $httpCode,
            'curl_error' => $errno ? $error : null,
            'body' => is_array($decoded) ? $decoded : $body,
        ]);

        if ($errno) {
            throw new FlexPayException('Connexion à FlexPay impossible : ' . $error);
        }
        if (!is_array($decoded)) {
            throw new FlexPayException('Réponse FlexPay illisible (HTTP ' . $httpCode . ').');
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
