<?php
/**
 * FlexPay for WHMCS — core business logic shared by the gateway,
 * the AJAX endpoint, the guest payment page, the webhook and the cron hook.
 *
 * @category  Payment Gateway
 * @author    JNK
 */

namespace FlexPayWhmcs;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/FlexPayClient.php';

class Gateway
{
    const MODULE = 'flexpay';
    const TABLE = 'mod_flexpay_transactions';
    const VERSION = '1.0.7';

    const SUPPORTED_CURRENCIES = ['USD', 'CDF'];

    /** Transactions not confirmed within this delay are expired by the cron. */
    const PENDING_TTL_HOURS = 48;

    /** @var array|null */
    private static $settings;

    // ------------------------------------------------------------------
    // Bootstrap / settings
    // ------------------------------------------------------------------

    public static function loadWhmcsFunctions()
    {
        $root = self::whmcsRoot();
        require_once $root . '/includes/gatewayfunctions.php';
        require_once $root . '/includes/invoicefunctions.php';
    }

    public static function whmcsRoot()
    {
        return defined('ROOTDIR') ? ROOTDIR : dirname(__DIR__, 4);
    }

    /**
     * Gateway settings as configured in Setup > Payments > Payment Gateways.
     */
    public static function settings()
    {
        if (self::$settings === null) {
            self::loadWhmcsFunctions();
            try {
                $vars = getGatewayVariables(self::MODULE);
            } catch (\Throwable $e) {
                $vars = [];
            }
            $vars = is_array($vars) ? $vars : [];
            // Only the merchant code and token are configured by hand; the rest is fixed.
            $vars['cardDisplay'] = 'redirect';
            $vars['allowClientShare'] = $vars['allowClientShare'] ?? 'on';
            self::$settings = $vars;
        }
        return self::$settings;
    }

    public static function isActive()
    {
        $s = self::settings();
        return !empty($s['type']);
    }

    public static function client()
    {
        $s = self::settings();
        return new FlexPayClient([
            'merchant' => $s['merchantCode'] ?? '',
            'token' => $s['apiToken'] ?? '',
            // Always production with the default FlexPay endpoints (see FlexPayClient).
            'sandbox' => false,
            'api_base' => '',
            'check_base' => '',
            'card_url' => '',
        ], function ($action, $request, $response) use ($s) {
            logModuleCall(self::MODULE, $action, $request, $response, '', [$s['apiToken'] ?? '']);
        });
    }

    public static function systemUrl()
    {
        $url = (string) \WHMCS\Config\Setting::getValue('SystemURL');
        return rtrim($url, '/') . '/';
    }

    public static function moduleUrl($file = '')
    {
        return self::systemUrl() . 'modules/gateways/flexpay/' . $file;
    }

    public static function webhookUrl()
    {
        $url = self::systemUrl() . 'modules/gateways/callback/flexpay.php';
        $key = self::webhookKey();
        return $key !== '' ? $url . '?k=' . rawurlencode($key) : $url;
    }

    public static function webhookKey()
    {
        $s = self::settings();
        $key = trim((string) ($s['webhookKey'] ?? ''));
        if ($key === '') {
            // Not configured by hand: derive a stable key from the WHMCS install.
            $key = substr(hash_hmac('sha256', 'flexpay-webhook', (string) ($GLOBALS['cc_encryption_hash'] ?? '')), 0, 32);
        }
        return $key;
    }

    public static function methodEnabled($method)
    {
        // Both payment methods are always available.
        return $method === 'mobile' || $method === 'card';
    }

    // ------------------------------------------------------------------
    // Storage
    // ------------------------------------------------------------------

    public static function ensureSchema()
    {
        $schema = Capsule::schema();
        if ($schema->hasTable(self::TABLE)) {
            return;
        }
        $schema->create(self::TABLE, function ($table) {
            $table->increments('id');
            $table->integer('invoice_id')->unsigned()->index();
            $table->string('reference', 64)->unique();
            $table->string('order_number', 100)->nullable()->index();
            $table->string('method', 16);
            $table->string('phone', 32)->nullable();
            $table->decimal('amount', 16, 2);
            $table->string('currency', 8);
            $table->decimal('invoice_amount', 16, 2);
            $table->string('status', 16)->default('initiated')->index();
            $table->string('channel', 32)->nullable();
            $table->string('access_token', 64);
            $table->text('return_url')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public static function findByReference($reference)
    {
        self::ensureSchema();
        return Capsule::table(self::TABLE)->where('reference', $reference)->first();
    }

    public static function findByOrderNumber($orderNumber)
    {
        self::ensureSchema();
        return Capsule::table(self::TABLE)->where('order_number', $orderNumber)->first();
    }

    private static function updateTx($id, array $data)
    {
        $data['updated_at'] = date('Y-m-d H:i:s');
        return Capsule::table(self::TABLE)->where('id', $id)->update($data);
    }

    // ------------------------------------------------------------------
    // Invoice context
    // ------------------------------------------------------------------

    /**
     * Everything needed to charge an invoice through FlexPay.
     *
     * @throws FlexPayException
     */
    public static function invoiceContext($invoiceId)
    {
        $invoiceId = (int) $invoiceId;
        $invoice = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);
        if (($invoice['result'] ?? '') !== 'success') {
            throw new FlexPayException('Facture introuvable.');
        }

        $userId = (int) $invoice['userid'];
        $clientCurrency = getCurrency($userId);
        $balance = round((float) $invoice['balance'], 2);

        $amount = $balance;
        $currencyCode = $clientCurrency['code'];

        // Honour "Convert To For Processing" from the gateway settings.
        $s = self::settings();
        $convertTo = (int) ($s['convertto'] ?? 0);
        if ($convertTo && $convertTo !== (int) $clientCurrency['id']) {
            $amount = round((float) convertCurrency($balance, $clientCurrency['id'], $convertTo), 2);
            $currencyCode = (string) Capsule::table('tblcurrencies')->where('id', $convertTo)->value('code');
        }

        // CDF is charged in whole francs: round up so the invoice is fully covered.
        if (strtoupper($currencyCode) === 'CDF') {
            $amount = ceil($amount);
        }

        $companyName = (string) \WHMCS\Config\Setting::getValue('CompanyName');

        return [
            'invoice_id' => $invoiceId,
            'invoice_num' => $invoice['invoicenum'] ?: $invoiceId,
            'user_id' => $userId,
            'status' => $invoice['status'],
            'date' => $invoice['date'],
            'duedate' => $invoice['duedate'],
            'total' => (float) $invoice['total'],
            'balance' => $balance,
            'invoice_currency' => $clientCurrency['code'],
            'invoice_prefix' => $clientCurrency['prefix'],
            'invoice_suffix' => $clientCurrency['suffix'],
            'amount' => $amount,
            'currency' => strtoupper($currencyCode),
            'items' => $invoice['items']['item'] ?? [],
            'description' => $companyName . ' - Facture #' . ($invoice['invoicenum'] ?: $invoiceId),
            'payable' => $invoice['status'] === 'Unpaid' && $balance > 0,
        ];
    }

    // ------------------------------------------------------------------
    // Signed links (guest payment + widget authorisation)
    // ------------------------------------------------------------------

    private static function secret()
    {
        $s = self::settings();
        $secret = trim((string) ($s['linkSecret'] ?? ''));
        if ($secret === '') {
            $secret = hash('sha256', 'flexpay-whmcs|' . ($GLOBALS['cc_encryption_hash'] ?? ''));
        }
        return $secret;
    }

    public static function sign($invoiceId, $expires)
    {
        return substr(hash_hmac('sha256', 'flexpay|' . (int) $invoiceId . '|' . (int) $expires, self::secret()), 0, 40);
    }

    public static function verifySignature($invoiceId, $expires, $signature)
    {
        if ((int) $expires < time()) {
            return false;
        }
        return hash_equals(self::sign($invoiceId, $expires), (string) $signature);
    }

    /**
     * Public link letting anyone pay an invoice without logging in.
     */
    public static function guestPayUrl($invoiceId, $days = null)
    {
        if ($days === null) {
            $s = self::settings();
            $days = max(1, (int) ($s['linkValidityDays'] ?? 5));
        }
        $expires = time() + ((int) $days * 86400);
        return self::moduleUrl('pay.php') . '?' . http_build_query([
            'i' => (int) $invoiceId,
            'e' => $expires,
            't' => self::sign($invoiceId, $expires),
        ]);
    }

    // ------------------------------------------------------------------
    // Payment initiation
    // ------------------------------------------------------------------

    /**
     * Normalise a DRC phone number to the 243XXXXXXXXX format expected by FlexPay.
     */
    public static function normalisePhone($phone)
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (strpos($digits, '00') === 0) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = '243' . substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $digits = '243' . $digits;
        }
        return preg_match('/^243\d{9}$/', $digits) ? $digits : null;
    }

    /**
     * @return array ['tx' => object, 'url' => ?string, 'message' => string]
     * @throws FlexPayException
     */
    public static function initiate($invoiceId, $method, array $input, $returnUrl)
    {
        self::ensureSchema();

        if (!self::methodEnabled($method)) {
            throw new FlexPayException('Ce moyen de paiement n\'est pas disponible.');
        }

        $ctx = self::invoiceContext($invoiceId);
        if (!$ctx['payable']) {
            throw new FlexPayException('Cette facture n\'est plus payable (statut : ' . $ctx['status'] . ').');
        }
        if (!in_array($ctx['currency'], self::SUPPORTED_CURRENCIES, true)) {
            throw new FlexPayException(
                'Devise ' . $ctx['currency'] . ' non supportée par FlexPay. '
                . 'Configurez « Convertir en » (USD ou CDF) dans la passerelle.'
            );
        }

        $phone = null;
        if ($method === 'mobile') {
            $phone = self::normalisePhone($input['phone'] ?? '');
            if (!$phone) {
                throw new FlexPayException('Numéro invalide. Format attendu : 243 8X XXX XXXX.');
            }
        }

        $reference = 'WH' . $ctx['invoice_id'] . 'T' . strtoupper(bin2hex(random_bytes(5)));
        $accessToken = bin2hex(random_bytes(20));
        $now = date('Y-m-d H:i:s');

        $id = Capsule::table(self::TABLE)->insertGetId([
            'invoice_id' => $ctx['invoice_id'],
            'reference' => $reference,
            'method' => $method,
            'phone' => $phone,
            'amount' => $ctx['amount'],
            'currency' => $ctx['currency'],
            'invoice_amount' => $ctx['balance'],
            'status' => 'initiated',
            'access_token' => $accessToken,
            'return_url' => $returnUrl,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $client = self::client();
        try {
            if ($method === 'mobile') {
                $response = $client->mobilePayment([
                    'phone' => $phone,
                    'reference' => $reference,
                    'amount' => $ctx['amount'],
                    'currency' => $ctx['currency'],
                    'callback_url' => self::webhookUrl(),
                    'description' => $ctx['description'],
                ]);
                $url = null;
            } else {
                $back = self::moduleUrl('return.php') . '?ref=' . rawurlencode($reference)
                    . '&k=' . $accessToken . '&r=';
                $response = $client->cardPayment([
                    'reference' => $reference,
                    'amount' => $ctx['amount'],
                    'currency' => $ctx['currency'],
                    'description' => $ctx['description'],
                    'callback_url' => self::webhookUrl(),
                    'approve_url' => $back . 'approve',
                    'cancel_url' => $back . 'cancel',
                    'decline_url' => $back . 'decline',
                    'home_url' => $returnUrl ?: self::systemUrl(),
                ]);
                $url = $response['url'];
            }
        } catch (FlexPayException $e) {
            self::updateTx($id, ['status' => 'failed', 'message' => $e->getMessage()]);
            throw $e;
        }

        self::updateTx($id, [
            'order_number' => $response['orderNumber'] ?? null,
            'status' => 'pending',
            'message' => $response['message'] ?? null,
        ]);

        return [
            'tx' => Capsule::table(self::TABLE)->where('id', $id)->first(),
            'url' => $url,
            'message' => $response['message'] ?? '',
        ];
    }

    // ------------------------------------------------------------------
    // Settlement — the ONLY place where an invoice gets marked as paid.
    // The status is always re-verified against FlexPay's /check endpoint,
    // callbacks are never trusted on their own.
    // ------------------------------------------------------------------

    /**
     * @return string Final or current status of the transaction.
     */
    public static function settle($tx, $minInterval = 0)
    {
        if (!$tx || in_array($tx->status, ['success', 'failed', 'expired', 'review'], true)) {
            return $tx ? $tx->status : 'unknown';
        }
        if (empty($tx->order_number)) {
            return $tx->status;
        }
        if ($minInterval > 0 && $tx->last_checked_at
            && (time() - strtotime($tx->last_checked_at)) < $minInterval) {
            return $tx->status;
        }

        self::loadWhmcsFunctions();

        try {
            $result = self::client()->check($tx->order_number);
        } catch (FlexPayException $e) {
            self::updateTx($tx->id, ['last_checked_at' => date('Y-m-d H:i:s')]);
            return $tx->status;
        }

        $remote = $result['transaction'];
        $update = ['last_checked_at' => date('Y-m-d H:i:s')];
        if (!empty($remote['channel'])) {
            $update['channel'] = substr((string) $remote['channel'], 0, 32);
        }
        self::updateTx($tx->id, $update);

        if ($result['state'] === 'failed') {
            self::updateTx($tx->id, ['status' => 'failed', 'message' => $result['raw']['message'] ?? null]);
            logTransaction(self::MODULE, ['reference' => $tx->reference] + $result['raw'], 'Failure');
            return 'failed';
        }
        if ($result['state'] !== 'success') {
            return 'pending';
        }

        // Guard against tampered amounts / currencies.
        $paidAmount = (float) ($remote['amount'] ?? 0);
        $paidCurrency = strtoupper((string) ($remote['currency'] ?? $tx->currency));
        if ($paidCurrency !== strtoupper($tx->currency) || $paidAmount + 0.01 < (float) $tx->amount) {
            self::updateTx($tx->id, [
                'status' => 'review',
                'message' => sprintf('Montant reçu %s %s ≠ attendu %s %s', $paidAmount, $paidCurrency, $tx->amount, $tx->currency),
            ]);
            logTransaction(self::MODULE, ['reference' => $tx->reference] + $result['raw'], 'Amount Mismatch');
            return 'review';
        }

        // Atomic claim: only one process (webhook, cron, polling) may book the payment.
        $claimed = Capsule::table(self::TABLE)
            ->where('id', $tx->id)
            ->whereIn('status', ['initiated', 'pending'])
            ->update(['status' => 'processing', 'updated_at' => date('Y-m-d H:i:s')]);
        if (!$claimed) {
            return (string) Capsule::table(self::TABLE)->where('id', $tx->id)->value('status');
        }

        $alreadyBooked = Capsule::table('tblaccounts')
            ->where('gateway', self::MODULE)
            ->where('transid', $tx->order_number)
            ->exists();

        if (!$alreadyBooked) {
            $s = self::settings();
            $fee = 0.0;
            $feePercent = (float) ($s['feePercent'] ?? 0);
            if ($feePercent > 0) {
                $fee = round((float) $tx->invoice_amount * $feePercent / 100, 2);
            }
            addInvoicePayment($tx->invoice_id, $tx->order_number, (float) $tx->invoice_amount, $fee, self::MODULE);
        }

        self::updateTx($tx->id, ['status' => 'success', 'message' => $result['raw']['message'] ?? 'OK']);
        logTransaction(self::MODULE, ['reference' => $tx->reference, 'invoice' => $tx->invoice_id] + $result['raw'], 'Success');

        return 'success';
    }

    /**
     * Reconcile pending transactions (called by the cron hook).
     */
    public static function reconcilePending($limit = 50)
    {
        self::ensureSchema();

        $expireBefore = date('Y-m-d H:i:s', time() - self::PENDING_TTL_HOURS * 3600);
        Capsule::table(self::TABLE)
            ->whereIn('status', ['initiated', 'pending'])
            ->where('created_at', '<', $expireBefore)
            ->update(['status' => 'expired', 'updated_at' => date('Y-m-d H:i:s')]);

        $checkBefore = date('Y-m-d H:i:s', time() - 60);
        $pending = Capsule::table(self::TABLE)
            ->where('status', 'pending')
            ->whereNotNull('order_number')
            ->where('created_at', '<', $checkBefore)
            ->orderBy('last_checked_at')
            ->limit($limit)
            ->get();

        $count = 0;
        foreach ($pending as $tx) {
            if (self::settle($tx, 120) === 'success') {
                $count++;
            }
        }
        return $count;
    }
}
