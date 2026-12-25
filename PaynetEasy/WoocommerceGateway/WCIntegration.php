<?php
namespace PaynetEasy\WoocommerceGateway;

use PaynetEasy\PaynetEasyApi\Exception\PaynetException;
use PaynetEasy\PaynetEasyApi\PaymentData\BillingAddress;
use PaynetEasy\PaynetEasyApi\PaymentData\CreditCard;
use PaynetEasy\PaynetEasyApi\PaymentData\Customer;
use PaynetEasy\PaynetEasyApi\PaymentData\Payment;
use PaynetEasy\PaynetEasyApi\PaymentData\QueryConfig;
use PaynetEasy\PaynetEasyApi\Strategies\IntegrationInterface;
use PaynetEasy\PaynetEasyApi\Strategies\LoggerInterface;
use PaynetEasy\PaynetEasyApi\Strategies\PaymentStrategy;
use PaynetEasy\PaynetEasyApi\Strategies\Transaction;
use PaynetEasy\PaynetEasyApi\Transport\CallbackResponse;
use PaynetEasy\PaynetEasyApi\Transport\Response;
use PaynetEasy\PaynetEasyApi\Util\RegionFinder;
use PaynetEasy\PaynetEasyApi\Util\Validator;

/**
 * Class WCIntegration
 * @package PaynetEasy\WoocommerceGateway
 */
class WCIntegration                 implements IntegrationInterface
{
    const DATABASE_TABLE            = 'payneteasy_transactions';
    const TRANSACTION_ID            = 'payneteasy_transaction_id';

    /** Progress page parameters: the transaction it follows and its signature */
    const PROGRESS_TRANSACTION      = 'pne_tx';
    const PROGRESS_SIGNATURE        = 'pne_sig';

    /** Customer return URL parameters: the order and its return token */
    const RETURN_ORDER              = 'pne_order';
    const RETURN_TOKEN              = 'rt';

    /** Kinds of a request to a result address, found before the order is read or locked */
    const REQUEST_GATEWAY           = 'gateway';
    const REQUEST_OWNER             = 'owner';
    const REQUEST_OTHER             = 'other';

    /**
     * Milliseconds of the request window: the customer of an order asks the gateway at most
     * once in it, the same signed notification or return is processed at most once in it
     */
    const REQUEST_WINDOW_MS         = 3000;

    /** Option name prefix of the request windows (+ sha1 of the window key) */
    const REQUEST_WINDOW_OPTION     = 'payneteasy_win_';

    /** How many times the result of a refund is asked right after the request */
    const REFUND_STATUS_RETRIES     = 5;

    /**
     * Seconds to wait for the per-order lock (longer than one gateway request)
     */
    const LOCK_TIMEOUT              = 70;

    /**
     * Seconds the gateway callback, the signed customer return and the progress page
     * wait for the per-order lock: below a 60 s proxy timeout, so a busy order gets
     * the plugin's own answer, not a proxy error
     */
    const LOCK_WAIT_SHORT           = 25;

    /**
     * Texts shown to the customer
     */
    const TEXT_NOT_STARTED          = 'not_started';
    const TEXT_DECLINED             = 'declined';
    const TEXT_PROCESSING           = 'processing';
    const TEXT_UNKNOWN              = 'unknown';
    const TEXT_CHECK_DATA           = 'check_data';

    /** Order meta: the gateway refund total already recorded in the order */
    const REVERSAL_TOTAL_META       = '_paynet_reversal_total';

    /** Order meta: a chargeback of the payment is recorded in the order */
    const CHARGEBACK_META           = '_paynet_chargeback';

    /** Order meta prefix (+ transaction id): sales of the order number that do not match a sale without an answer */
    const UNMATCHED_SALE_META       = '_paynet_unmatched_sale_';

    /** Order meta prefix (+ transaction id): unmatched sales the merchant note was written for */
    const UNMATCHED_NOTED_META      = '_paynet_unmatched_noted_';

    /** @var bool A refund request of the shop is being processed */
    protected $refund_by_shop       = false;

    /** @var int Gateway refund total, in cents, that includes the refund being processed */
    protected $refund_expected      = null;

    /** @var bool The refund request got no answer: its result is asked from the gateway */
    protected $refund_no_answer     = false;

    /** @var bool The order has no earlier approved refund */
    protected $refund_first         = false;

    /** @var string Serial number of the answer to the refund request */
    protected $refund_serial        = '';

    /** @var bool The result of the last refund request is not known */
    protected $refund_unknown       = false;

    /** @var string|null Order of the customer return, set by classifyReturn() for the gateway and the owner */
    protected $return_order_id      = null;

    /** @var bool The progress page did not ask the gateway: the window of the order was taken */
    protected $order_window_taken   = false;

    /** @var int|null Answer of the callback already handled in this request (the hook may be registered twice) */
    protected static $callback_answer = null;
    
    protected $table                = '';
    
    protected $plugin_id;
    /**
     * @var array
     */
    protected $settings;
    /**
     * @var LoggerInterface
     */
    protected $logger;
    /**
     * @var PaymentStrategy
     */
    protected $payment_strategy;
    
    public function __construct($plugin_id, array $settings, LoggerInterface $logger)
    {
        global $wpdb;
        $this->table                = $wpdb->prefix.self::DATABASE_TABLE;
        
        $this->plugin_id            = $plugin_id;
        $this->settings             = $settings;
        $this->payment_strategy     = new PaymentStrategy($this);
        $this->logger               = $logger;
    }
    
    /**
     * The text shown to the customer: gateway answers and error details are never shown
     *
     * @param string $code  One of the TEXT_* constants
     *
     * @return string
     */
    public static function customerText($code)
    {
        switch ($code)
        {
            case self::TEXT_DECLINED:
                return __('The payment was declined. Please try again or choose another payment method.', 'paynet-easy-gateway');
            case self::TEXT_PROCESSING:
                return __('The payment is being processed. This page will refresh automatically; please do not pay for the order again.', 'paynet-easy-gateway');
            case self::TEXT_UNKNOWN:
                return __('The payment result is not known yet. Please do not pay for the order again: the shop will check the payment and contact you.', 'paynet-easy-gateway');
            case self::TEXT_CHECK_DATA:
                return __('Please check your phone number and address and try again.', 'paynet-easy-gateway');
            default:
                return __('The payment could not be started. Please try again later or choose another payment method.', 'paynet-easy-gateway');
        }
    }

    /**
     * Code of the customer text for a payment that was not started
     *
     * @param \Throwable $exception
     *
     * @return string
     */
    public static function startFailureText(\Throwable $exception)
    {
        // The request was not built: customer name, phone or address do not fit the gateway fields
        if($exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException
           && preg_match("/property path 'payment\\.(billingAddress\\.|customer\\.(firstName|lastName|email)')/", $exception->getMessage()))
        {
            return self::TEXT_CHECK_DATA;
        }

        return self::TEXT_NOT_STARTED;
    }

    /**
     * @param array $data
     *
     * @return array|bool
     *
     * @throws \PaynetEasy\PaynetEasyApi\Exception\ValidationException
     */
    public function validateData(array $data)
    {
        // Checking data only for sale (credit card inline form)
        if($this->defineIntegrationMethod() !== Transaction::METHOD_INLINE)
        {
            return true;
        }
    
        // Check fields
        $required                   =
        [
            //'billing_phone'       => __('Phone', 'paynet-easy-gateway'),
            'card_printed_name'     => __('Printed name', 'paynet-easy-gateway'),
            'credit_card_number'    => __('Card number', 'paynet-easy-gateway'),
            'expire_month'          => __('Expire month', 'paynet-easy-gateway'),
            'expire_year'           => __('Expire year', 'paynet-easy-gateway'),
            'cvv2'                  => __('Cvv', 'paynet-easy-gateway')
        ];
        
        $rules                      =
        [
            'credit_card_number'    => Validator::CREDIT_CARD_NUMBER,
            'expire_month'          => Validator::MONTH,
            'expire_year'           => Validator::YEAR,
            'cvv2'                  => Validator::CVV2,
        ];
        
        $errors                     = [];
    
        foreach ($required as $name => $title)
        {
            if(empty($data[$name]) || !is_scalar($data[$name]) || trim((string) $data[$name]) === '')
            {
                /* Translators: %s is field name */
                $errors[]           = sprintf( __( 'Required "%s" field', 'paynet-easy-gateway'), $title);
            }
        }
    
        foreach($rules as $name => $rule)
        {
            if(empty($data[$name]) || !is_scalar($data[$name]))
            {
                continue;
            }

            // The card number may be typed with spaces or dashes, the year with 4 digits
            $value                  = self::normalizeCardField($name, $data[$name]);

            if(!Validator::validateByRule($value, $rule, false))
            {
                /* Translators: %s is field name */
                $errors[]           = sprintf( __( 'The "%s" field is not valid', 'paynet-easy-gateway'), $required[$name]);
            }
        }
        
        return $errors;
    }

    /**
     * Card field value as it is sent to the gateway
     *
     * @param string $name
     * @param mixed  $value
     *
     * @return string
     */
    public static function normalizeCardField($name, $value)
    {
        $value                      = trim((string) $value);

        if($name === 'credit_card_number')
        {
            // Only spaces and dashes between the digits are removed
            return preg_match('/^[0-9][0-9 \-]*$/', $value) ? str_replace([' ', '-'], '', $value) : $value;
        }

        if($name === 'expire_year' && preg_match('/^[0-9]{4}$/', $value))
        {
            return substr($value, 2, 2);
        }

        return $value;
    }

    /**
     * @param string $order_id
     *
     * @return Transaction
     * @throws \Exception
     */
    public function startPayment($order_id)
    {
        $this->debug($order_id.': Start processing payment');
        
        // One payment start of the order at a time: a repeated start reuses the open sale
        $lock                       = $this->lockOrder($order_id);

        try
        {
            // The open sale of the order, if any, is used again by the strategy
            $open                   = $this->findTransactionByOrderId($order_id, [
                'transaction_type'  => Transaction::SALE,
                'state'             => [Transaction::STATE_NEW, Transaction::STATE_PROCESSING],
            ]);

            $this->payment_strategy->assignOrderId($order_id);
            $this->payment_strategy->execute();

            $transaction            = $this->payment_strategy->getTransaction();

            if($open !== null && $transaction !== null
               && (string) $open->getTransactionId() === (string) $transaction->getTransactionId())
            {
                $transaction        = $this->reopenPaymentForm($transaction);
            }
        }
        finally
        {
            $this->unlockOrder($lock);
        }
        
        // save transaction id into session
        WC()->session->set(self::TRANSACTION_ID, $transaction->getTransactionId());
        
        return $transaction;
    }
    
    /**
     * A repeated payment of an order with an open payment form: the customer
     * gets the same form while the gateway still waits for it and the order
     * amount is the same, otherwise a new form.
     *
     * @param Transaction $transaction  The open sale after its status was asked
     *
     * @return Transaction
     * @throws \Exception
     */
    protected function reopenPaymentForm(Transaction $transaction)
    {
        $finished                   = $transaction->getState() === Transaction::STATE_DONE
                                    && ($transaction->isDeclined() || $transaction->isError());

        // Direct payment: the earlier attempt is closed as declined, the card entered now is used
        if($transaction->getIntegrationMethod() === Transaction::METHOD_INLINE && $finished)
        {
            $this->debug($transaction->getOrderId().": New sale instead of transaction {$transaction->getTransactionId()}");

            $this->payment_strategy->assignTransaction($this->newTransaction($transaction->getOrderId()));
            $this->payment_strategy->execute();

            return $this->payment_strategy->getTransaction();
        }

        if($transaction->getIntegrationMethod() !== Transaction::METHOD_FORM || $transaction->isRedirect())
        {
            return $transaction;
        }

        if(!$finished && !$transaction->isProcessing())
        {
            return $transaction;
        }

        // The gateway did not say what happened to the open form: no second sale is sent,
        // the customer waits on the progress page
        if(!$finished && $transaction->getStatusResponse() === null)
        {
            return $transaction;
        }

        // The stored form is used only when the gateway has just reported the sale as processing
        if(!$finished)
        {
            $order                  = wc_get_order($transaction->getOrderId());
            $sale                   = $order ? $order->get_meta('_paynet_sale_'.$transaction->getTransactionId()) : null;

            if(is_array($sale) && isset($sale['amount'], $sale['currency'], $sale['form_url'])
               && is_string($sale['form_url']) && stripos($sale['form_url'], 'https://') === 0
               && strtoupper((string) $sale['currency']) === strtoupper($order->get_currency())
               && (int) round((float) $sale['amount'] * 100) === (int) round((float) $this->defineOrderTotal($order) * 100))
            {
                $this->debug($transaction->getOrderId().": The payment form of transaction {$transaction->getTransactionId()} is used again");

                return $transaction->setFormUrl($sale['form_url']);
            }
        }

        $this->debug($transaction->getOrderId().": New payment form instead of transaction {$transaction->getTransactionId()}");

        $this->payment_strategy->assignTransaction($this->newTransaction($transaction->getOrderId()));
        $this->payment_strategy->execute();

        return $this->payment_strategy->getTransaction();
    }

    /**
     * @return Transaction
     * @throws \Exception
     */
    public function processPayment()
    {
        // The transaction named by the signed reference of the progress page URL; the
        // session of the browser only when the URL names none
        $reference                  = $this->requestedProgressTransaction();

        if($reference === false)
        {
            return null;
        }

        $transaction_id             = $reference !== null ? $reference
                                    : (WC()->session ? WC()->session->get(self::TRANSACTION_ID) : null);
        
        // The progress page belongs to a payment started at checkout: without it
        // nothing is done (an anonymous request must not create transactions)
        if(empty($transaction_id))
        {
            return null;
        }

        // The transaction is read under the lock: the callback may be finishing it right now
        $transaction                = $this->findTransactionById($transaction_id);

        // The customer of the order asks the gateway at most once per window for the order:
        // within it the page shows the payment as it is, without a gateway request
        if($transaction->getState() === Transaction::STATE_PROCESSING
           && !$this->claimRequestWindow('o:'.$transaction->getOrderId()))
        {
            $this->order_window_taken = true;
            return $transaction;
        }

        try
        {
            $lock                   = $this->lockOrder($transaction->getOrderId(), self::LOCK_WAIT_SHORT);
        }
        catch (\Exception $exception)
        {
            // Another request is working on the order: show its current state, the progress page asks again
            $this->error($exception->getMessage());
            return $transaction;
        }

        try
        {
            $this->payment_strategy->assignTransaction($this->findTransactionById($transaction_id));

            $this->payment_strategy->execute();
        }
        catch (\Exception $exception)
        {
            // The payment was closed with an error by this request: it is shown as finished
            $transaction            = $this->findTransactionById($transaction_id);

            if($transaction->getState() === Transaction::STATE_DONE && ($transaction->isDeclined() || $transaction->isError()))
            {
                return $transaction;
            }

            throw $exception;
        }
        finally
        {
            $this->unlockOrder($lock);
        }

        return $this->payment_strategy->getTransaction();
    }

    /**
     * Order id of the callback or customer return of the current request
     * (by the paynet id of a known transaction, else as given in the request).
     *
     * @return string|null
     */
    protected function defineRequestOrderId()
    {
        $paynet_id                  = isset(self::requestData()['orderid']) && is_scalar(self::requestData()['orderid']) ? (string) self::requestData()['orderid'] : '';
        $order_id                   = isset(self::requestData()['client_orderid']) && is_scalar(self::requestData()['client_orderid']) ? (string) self::requestData()['client_orderid'] : '';

        if($paynet_id !== '')
        {
            try
            {
                $transaction        = $this->findTransactionByPaynetId(wp_unslash($paynet_id));
            }
            catch (\Exception $exception)
            {
                $transaction        = null;
            }

            if($transaction !== null && !empty($transaction->getOrderId()))
            {
                return (string) $transaction->getOrderId();
            }
        }

        return $order_id !== '' ? $order_id : null;
    }

    /**
     * Per-order lock: the customer return, the callback and the progress page
     * of one order are processed one after another.
     *
     * @param string|int|null $order_id
     * @param int             $wait      Seconds to wait for the lock
     *
     * @return string|null  Lock name for unlockOrder(), NULL when there is nothing to lock
     *
     * @throws \Exception  The lock was not obtained in time
     */
    protected function lockOrder($order_id, $wait = self::LOCK_TIMEOUT)
    {
        global $wpdb;

        if($order_id === null || $order_id === '')
        {
            return null;
        }

        // Lock names are server-wide and limited to 64 characters
        $lock                       = 'pne_'.md5(DB_NAME.$this->table.'|'.$order_id);

        if((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, max(1, (int) $wait))) !== '1')
        {
            throw new \Exception('The order is being processed by another request, try again later');
        }

        return $lock;
    }

    /**
     * @param string|null $lock
     */
    protected function unlockOrder($lock)
    {
        global $wpdb;

        if($lock !== null)
        {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
    
    /**
     * The gateway fields of the current request (callback or customer return)
     *
     * @return CallbackResponse|null
     */
    protected static function requestCallback()
    {
        try
        {
            return new CallbackResponse(self::requestData());
        }
        catch (\Throwable $exception)
        {
            return null;
        }
    }

    /**
     * TRUE if the request carries the gateway signature for the order it names:
     * sha1(status + orderid + client_orderid + control key), as the strategy checks it.
     * Nothing is read from the database.
     *
     * @return bool
     */
    public function isSignedGatewayRequest()
    {
        $callback                   = self::requestCallback();
        $key                        = (string) $this->getMerchantControl();

        if($callback === null || $key === '')
        {
            return false;
        }

        $status                     = (string) $callback->getStatus();
        $paynet_id                  = (string) $callback->getPaymentPaynetId();
        $order_id                   = (string) $callback->getPaymentClientId();
        $control                    = (string) $callback->getControlCode();

        if($status === '' || $paynet_id === '' || $order_id === '' || $control === '')
        {
            return false;
        }

        return hash_equals(sha1($status.$paynet_id.$order_id.$key), $control);
    }

    /**
     * Control code of the current request in lower case (the key of its request window)
     *
     * @return string
     */
    public function signedRequestControl()
    {
        $callback                   = self::requestCallback();

        return $callback === null ? '' : strtolower((string) $callback->getControlCode());
    }

    /**
     * Return token of the order: the first 32 hex digits of HMAC-SHA256("return:" + order id)
     * with the control key. Nothing is stored; a new control key makes old tokens invalid.
     *
     * @param string|int $order_id
     *
     * @return string  Empty when there is no order id or no control key
     */
    public function returnToken($order_id)
    {
        $order_id                   = is_scalar($order_id) ? trim((string) $order_id) : '';
        $key                        = (string) $this->getMerchantControl();

        if($order_id === '' || $key === '')
        {
            return '';
        }

        return substr(hash_hmac('sha256', 'return:'.$order_id, $key), 0, 32);
    }

    /**
     * Finds the kind of a customer return before the order is read or locked: a return signed
     * by the gateway; the customer of the order (a valid return token in the URL, or the session
     * of the browser shows the order); anyone else. For the first two the order is kept for
     * returnOrderId().
     *
     * @return string  One of REQUEST_*
     */
    public function classifyReturn()
    {
        $this->return_order_id      = null;

        if($this->isSignedGatewayRequest())
        {
            $this->return_order_id  = (string) self::requestCallback()->getPaymentClientId();

            return self::REQUEST_GATEWAY;
        }

        // The return URL made by this version names the order and carries its token
        $order_id                   = isset($_GET[self::RETURN_ORDER]) && is_scalar($_GET[self::RETURN_ORDER])
                                    ? trim((string) $_GET[self::RETURN_ORDER]) : '';
        $token                      = isset($_GET[self::RETURN_TOKEN]) && is_scalar($_GET[self::RETURN_TOKEN])
                                    ? strtolower(trim((string) $_GET[self::RETURN_TOKEN])) : '';

        if(preg_match('/^[1-9][0-9]{0,18}$/', $order_id) && preg_match('/^[0-9a-f]{32}$/', $token)
           && hash_equals($this->returnToken($order_id), $token))
        {
            $this->return_order_id  = $order_id;

            return self::REQUEST_OWNER;
        }

        // Orders started before the return token: the order of the session of the browser
        $callback                   = self::requestCallback();
        $order_id                   = $callback === null ? '' : trim((string) $callback->getPaymentClientId());

        if(preg_match('/^[1-9][0-9]{0,18}$/', $order_id) && $this->isOrderOfSession($order_id))
        {
            $this->return_order_id  = $order_id;

            return self::REQUEST_OWNER;
        }

        return self::REQUEST_OTHER;
    }

    /**
     * Order of the customer return found by classifyReturn()
     *
     * @return string|null
     */
    public function returnOrderId()
    {
        return $this->return_order_id;
    }

    /**
     * TRUE if the session of the browser belongs to the customer of the order: the payment
     * started in this session is of the order, or the logged in user is its customer
     *
     * @param string $order_id
     *
     * @return bool
     */
    protected function isOrderOfSession($order_id)
    {
        try
        {
            $transaction_id         = function_exists('WC') && WC()->session ? WC()->session->get(self::TRANSACTION_ID) : null;

            if(!empty($transaction_id))
            {
                $transaction        = $this->findTransactionById($transaction_id);

                if((string) $transaction->getOrderId() === (string) $order_id)
                {
                    return true;
                }
            }

            $user_id                = (int) get_current_user_id();

            if($user_id > 0)
            {
                $order              = wc_get_order($order_id);

                return $order && (int) $order->get_customer_id() === $user_id;
            }
        }
        catch (\Throwable $exception)
        {
            return false;
        }

        return false;
    }

    /**
     * The progress page of the newest sale of the order for its customer: the page asks the
     * gateway for the result itself (at most once per window) and leads to the order page
     *
     * @param string|null $order_id
     *
     * @return string|null  NULL when the order has no sale of this plugin
     */
    public function ownerResultUrl($order_id)
    {
        $order_id                   = is_scalar($order_id) ? trim((string) $order_id) : '';

        if(!preg_match('/^[1-9][0-9]{0,18}$/', $order_id))
        {
            return null;
        }

        try
        {
            $transaction            = $this->findTransactionByOrderId($order_id, [
                'transaction_type'  => Transaction::SALE,
                // A sale that was not sent is never shown: the progress page would send it
                'state'             => [Transaction::STATE_PROCESSING, Transaction::STATE_DONE],
            ]);

            if($transaction === null || $transaction->getTransactionId() === null)
            {
                return null;
            }

            $reference              = $this->progressReference($transaction->getTransactionId());

            return empty($reference) ? null : $this->getProcessPageUrl($transaction->getTransactionId(), [], $reference);
        }
        catch (\Throwable $exception)
        {
            return null;
        }
    }

    /**
     * Takes the request window of a key (an order for its customer, a signed notification or
     * return): FALSE when the key was taken less than REQUEST_WINDOW_MS ago. The window is a row
     * of the options table, changed by single statements (no named lock). When the table cannot
     * be used the request is not limited.
     *
     * @param string $key
     *
     * @return bool
     */
    public function claimRequestWindow($key)
    {
        global $wpdb;

        $name                       = self::REQUEST_WINDOW_OPTION.sha1($this->table.'|'.$key);
        $now                        = (int) floor(microtime(true) * 1000);
        $suppressed                 = $wpdb->suppress_errors(true);

        try
        {
            // An expired window (or one from a clock that went back) is taken by the update
            $updated                = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s"
                ." AND (CAST(option_value AS UNSIGNED) <= %d OR CAST(option_value AS UNSIGNED) > %d)",
                (string) $now, $name, $now - self::REQUEST_WINDOW_MS, $now));

            if($updated === false || $updated > 0)
            {
                return true;
            }

            // No window yet: the insert takes it; a window taken by another request stays
            $inserted               = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name, (string) $now));

            if($inserted === false)
            {
                return true;
            }

            if($inserted > 0)
            {
                // Old windows are removed now and then
                if(mt_rand(1, 100) === 1)
                {
                    $wpdb->query($wpdb->prepare(
                        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
                        $wpdb->esc_like(self::REQUEST_WINDOW_OPTION).'%', $now - 3600000));
                }

                return true;
            }

            return false;
        }
        catch (\Throwable $exception)
        {
            return true;
        }
        finally
        {
            $wpdb->suppress_errors($suppressed);
        }
    }

    /**
     * TRUE if the last processPayment() did not ask the gateway because the window of the
     * order was taken: the progress page asks again soon
     *
     * @return bool
     */
    public function isOrderWindowTaken()
    {
        return $this->order_window_taken;
    }

    /**
     * Handles the gateway notification once per request: when the hook is registered twice
     * (two gateway objects), the second call returns the first answer and changes nothing
     * (the HTTP status of the first one stays)
     *
     * @return int
     */
    public function processCallback()
    {
        if(self::$callback_answer !== null)
        {
            return self::$callback_answer;
        }

        // An exception leaves the answer to the caller: it is kept as its answer (-500)
        self::$callback_answer      = -500;
        self::$callback_answer      = $this->handleCallback();

        return self::$callback_answer;
    }

    /**
     * @return int
     */
    protected function handleCallback()
    {
        $this->debug('Detect callback link using');

        // Only a notification signed by the gateway is processed. Any other request gets the
        // same answer for any order number before the order is read: no lock, no gateway
        // request, no database write
        if($this->payment_strategy->getPaymentParameter() !== PaymentStrategy::ACTION_CALLBACK
           || !$this->isSignedGatewayRequest())
        {
            $this->debug('Callback without the gateway signature, not processed');
            status_header(400);
            return -3;
        }

        // The same notification is processed at most once per window: a repeat comes later
        if(!$this->claimRequestWindow('n:'.$this->signedRequestControl()))
        {
            $this->debug('The same callback was processed a moment ago, the gateway repeats it');
            status_header(503);
            header('Retry-After: '.(int) ceil(self::REQUEST_WINDOW_MS / 1000));
            return -8;
        }

        $this->payment_strategy->acceptGatewayActions();

        try
        {
            $lock                   = $this->lockOrder($this->defineRequestOrderId(), self::LOCK_WAIT_SHORT);
        }
        catch (\Exception $exception)
        {
            // Not processed: the gateway repeats the callback
            $this->error($exception->getMessage());
            status_header(503);
            header('Retry-After: 60');
            return -5;
        }

        try
        {
            try
            {
                $this->payment_strategy->execute();
            }
            finally
            {
                $this->unlockOrder($lock);
            }

            // Repeated or late callback for a finished transaction: nothing to record
            if($this->payment_strategy->isFinished())
            {
                return 0;
            }

            // Check if transaction and  exists response
            $response                   = $this->payment_strategy->getResponse();
            
            if(empty($response))
            {
                $this->notice('Detect empty callback');
                return -3;
            }
            
            if(empty($this->payment_strategy->getTransaction()))
            {
                $this->notice('Detect callback without transaction');
                return -4;
            }
            
            $status                     = $this->translateStatus($response->getStatus());
            $order_id                   = $this->payment_strategy->getTransaction()->getOrderId();
            $paynet_order_id            = $this->payment_strategy->getTransaction()->getResponse()->getPaymentPaynetId();
    
            // notice
            wc_get_order($order_id)->add_order_note
            (
                __('CALLBACK has been received with status', 'paynet-easy-gateway').
                ': '.$status.
                ' (paynet id = '.$paynet_order_id.')'
            );
        }
        catch (\Exception $exception)
        {
            // The status request that confirms the notification got no answer or an error
            // answer, or the confirmed payment id was not saved: not processed, the gateway
            // repeats the callback. Such exceptions come only after the signature is checked
            if($exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException
               && $exception->getPrevious() !== null)
            {
                $this->error($exception->getMessage());
                status_header(503);
                header('Retry-After: 60');
                return -6;
            }

            $transaction                = $this->payment_strategy->getTransaction();
            
            // A notification about a payment unknown to the shop changes nothing
            if($exception instanceof \PaynetEasy\PaynetEasyApi\Exception\TransactionNotFoundByPaynetId)
            {
                $this->notice($exception->getMessage());
                return -4;
            }

            // A callback signed by the gateway that could not be handled (the status
            // answer does not confirm it yet, the gateway answered with an error,
            // the database failed): only HTTP 200 stops the gateway, so it is answered
            // with an error and the gateway sends it again
            if($this->payment_strategy->isSignedCallbackFailure())
            {
                // The gateway answer that does not match the order (amount, currency, order
                // or payment id) or a callback amount that differs from the sale is final:
                // asking again does not change it. Only a status that is not approved yet
                // (or any other failure) is worth a repeated callback.
                $message            = $exception->getMessage();
                $prefix             = 'Payment status was not confirmed by the gateway: ';
                // The list of fields that did not match: the status among them means the gateway
                // did not answer with an approval (an error answer, a page of a proxy) yet
                $failed             = strpos($message, $prefix) === 0
                                      ? array_map('trim', explode(',', substr($message, strlen($prefix))))
                                      : [];
                $final              = $exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException
                                      && $exception->getPrevious() === null
                                      && !in_array('status', $failed, true);

                if(!$final)
                {
                    $this->error('Signed callback not processed, the gateway repeats it: '.$message);
                    status_header(503);
                    header('Retry-After: 60');
                    return -7;
                }

                $this->error('Signed callback does not match the order, not applied: '.$message);
                $order              = wc_get_order($this->defineRequestOrderId());
                $note               = __('CALLBACK error: ', 'paynet-easy-gateway').$message;
                $last               = empty($order) ? [] : wc_get_order_notes(['order_id' => $order->get_id(), 'limit' => 1]);

                // The same request may come many times: the note is written once
                if(!empty($order) && (empty($last) || strip_tags((string) $last[0]->content) !== strip_tags($note)))
                {
                    $order->add_order_note($note);
                }

                return -2;
            }

            // A request without the gateway signature or about an unknown payment: anyone
            // can send it, it is not an error of the shop
            if($transaction === null || empty($transaction->getOrderId()))
            {
                $this->notice($exception->getMessage());
                return -500;
            }

            $order                      = wc_get_order($transaction->getOrderId());

            if(empty($order))
            {
                return -501;
            }
            
            $order->add_order_note
            (
                __('CALLBACK error: ', 'paynet-easy-gateway').$exception->getMessage()
            );
            
            return -2;
        }
        
        return 0;
    }
    
    /**
     * @return Transaction
     * @throws \Exception
     */
    public function processRedirect()
    {
        $this->debug('Detect redirect link using');

        // Only a customer return from the gateway is processed here
        if($this->payment_strategy->getPaymentParameter() !== PaymentStrategy::ACTION_REDIRECT)
        {
            throw new \Exception('Redirect without a valid action');
        }

        // Only a return signed by the gateway is processed here (see classifyReturn()):
        // the order is never locked for a request without the signature
        if(!$this->isSignedGatewayRequest())
        {
            throw new \Exception('Redirect without the gateway signature');
        }

        $this->payment_strategy->acceptGatewayActions();

        // Not obtained in time: the exception goes to the caller, the result is not known from this request
        $lock                       = $this->lockOrder($this->defineRequestOrderId(), self::LOCK_WAIT_SHORT);

        try
        {
            try
            {
                $this->payment_strategy->execute();
            }
            finally
            {
                $this->unlockOrder($lock);
            }
    
            $response                   = $this->payment_strategy->getResponse();
            
            if(empty($response))
            {
                $this->notice('Detect empty redirect');
                throw new \Exception('Detect empty redirect without response');
            }
    
            if(empty($this->payment_strategy->getTransaction()))
            {
                $this->notice('Detect redirect without transaction');
                throw new \Exception('Detect redirect without transaction');
            }
            
            $status                     = $this->translateStatus($response->getStatus());
            $order_id                   = $this->payment_strategy->getTransaction()->getOrderId();

            $response                   = $this->payment_strategy->getTransaction()->getResponse();

            // empty response nothing to do
            if(empty($response))
            {
                return $this->payment_strategy->getTransaction();
            }

            $paynet_order_id            = $response->getPaymentPaynetId();
        
            // notice
            wc_get_order($order_id)->add_order_note
            (
                __('REDIRECT has been received with status', 'paynet-easy-gateway').
                ': '.$status.
                ' (paynet id = '.$paynet_order_id.')'
            );
        }
        catch (\Exception $exception)
        {
            $transaction                = $this->payment_strategy->getTransaction();
        
            if($transaction === null || empty($transaction->getOrderId()))
            {
                $this->error($exception->getMessage());
                throw $exception;
            }
        
            $order                      = wc_get_order($transaction->getOrderId());
        
            // A request without the gateway signature leaves no trace in the order
            if(empty($order) || $exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException)
            {
                throw $exception;
            }
        
            $order->add_order_note
            (
                __('CALLBACK error: ', 'paynet-easy-gateway').$exception->getMessage()
            );
        
            throw $exception;
        }
    
        return $this->payment_strategy->getTransaction();
    }
    
    /**
     * Start refund process
     *
     * @param   int       $order_id
     * @param   float     $amount
     * @param   string    $reason
     *
     * @return Transaction
     *
     * @throws \PaynetEasy\PaynetEasyApi\Exception\PaynetException
     * @throws \Exception
     */
    public function startRefund($order_id, $amount = null, $reason = '')
    {
        // One refund or payment of the order at a time
        $lock                       = $this->lockOrder($order_id);

        try
        {
            return $this->executeRefund($order_id, $amount, $reason);
        }
        finally
        {
            $this->unlockOrder($lock);
        }
    }

    /**
     * @param   int       $order_id
     * @param   float     $amount
     * @param   string    $reason
     *
     * @return Transaction
     *
     * @throws \Exception
     */
    protected function executeRefund($order_id, $amount = null, $reason = '')
    {
        // 1. Find sale transaction with status approved
        // Only an approved sale of the order with the gateway id: not a reversal or another operation
        $sale_transaction           = $this->findTransactionByOrderId($order_id, [
            'status'                => Transaction::STATUS_APPROVED,
            'transaction_type'      => Transaction::SALE,
        ]);
        
        if($sale_transaction === null || !$sale_transaction->getPayment() || (string) $sale_transaction->getPayment()->getPaynetId() === '' || (string) $sale_transaction->getPayment()->getPaynetId() === '0')
        {
            throw new PaynetException('I can not find a approved payment transaction to make a refund');
        }
        
        $this->payment_strategy->assignOrderId($order_id);
    
        // Create reversal transaction and define data
        $transaction                = $this->payment_strategy->createReversalTransaction();
        
        $order                      = wc_get_order($order_id);
        
        // Auto comment for empty reason
        if(empty($reason))
        {
            $reason                 = 'The user did not specify a comment';
        }
        
        $data                       =
        [
            'client_id'             => $transaction->getOrderId(),
            // Paynet order id
            'paynet_id'             => $sale_transaction->getPayment()->getPaynetId(),
            'comment'               => $reason,
            'amount'                => $amount ?? $this->defineOrderTotal($order),
            'currency'              => strtoupper($order->get_currency()),
            // A refund is requested for a paid payment (the return query checks it)
            'status'                => Payment::STATUS_CAPTURE
        ];
        
        $transaction->setPayment(new Payment($data));
        
        // The gateway refund total recorded in the order before this refund, and with it
        $amount_cents               = (int) round((float) $data['amount'] * 100);
        $pending_cents              = array_sum(array_column($this->findPendingRefunds($order), 'cents'));
        $before_cents               = $this->knownReversalCents($order, $pending_cents, $amount_cents);

        $this->refund_expected      = $before_cents + $amount_cents;
        $this->refund_first         = $this->findTransactionByOrderId($order_id, [
            'transaction_type'      => [Transaction::REVERSAL, Transaction::CHARGEBACK],
            'state'                 => Transaction::STATE_DONE,
            'status'                => Transaction::STATUS_APPROVED,
        ]) === null;
        $this->refund_serial        = '';
        $this->refund_no_answer     = false;
        $this->refund_unknown       = false;

        // WooCommerce records the refund and the order status itself when this request succeeds
        $this->refund_by_shop       = true;

        try
        {
            // Execute query
            $this->payment_strategy->execute();
            $transaction            = $this->payment_strategy->getTransaction();

            // The request left and got no answer: the result is asked from the gateway
            $this->refund_no_answer = $transaction !== null && $transaction->isProcessing() && $transaction->getResponse() === null;

            if($transaction !== null && $transaction->getResponse() !== null && isset($transaction->getResponse()['serial-number'])
               && is_scalar($transaction->getResponse()['serial-number']))
            {
                $this->refund_serial = trim((string) $transaction->getResponse()['serial-number']);
            }

            // The gateway has only accepted the request: ask a few times for the result
            for($attempt = 0; $attempt < self::REFUND_STATUS_RETRIES && $transaction !== null && $transaction->isProcessing(); $attempt++)
            {
                sleep(1);

                try
                {
                    $this->payment_strategy->execute();
                }
                catch (\Exception $exception)
                {
                    if(!$this->refund_no_answer)
                    {
                        throw $exception;
                    }

                    // The status answer says nothing about this refund
                    $this->error($order_id.': Refund status: '.$exception->getMessage());
                    break;
                }

                $transaction        = $this->payment_strategy->getTransaction();
            }
        }
        catch (\Error $error)
        {
            $transaction            = $this->payment_strategy->getTransaction();
            $this->error($order_id.': Refund error: '.$error->getMessage());

            // The gateway did not accept the request: the refund is not recorded
            if($transaction === null || $transaction->getResponse() === null || $transaction->isDeclined() || $transaction->isError())
            {
                throw new \Exception('Refund error', 0, $error);
            }

            // Accepted by the gateway: the result is asked again later
            $transaction->setStatus(Transaction::STATUS_PROCESSING);
            $transaction->setState(Transaction::STATE_PROCESSING);

            try
            {
                $this->saveTransaction($transaction);
            }
            catch (\Throwable $exception)
            {
                $this->error($order_id.': Refund transaction is not saved: '.$exception->getMessage());
            }
        }
        finally
        {
            $this->refund_by_shop   = false;
        }

        $approved                   = $transaction !== null && $transaction->getState() === Transaction::STATE_DONE && $transaction->isApproved();

        // No answer to the refund request and the gateway does not show the refund:
        // nothing is recorded, a later gateway notification records it by the refund total
        if($this->refund_no_answer && !$approved)
        {
            $this->refund_no_answer = false;
            $this->refund_unknown   = true;

            try
            {
                if($transaction !== null && $transaction->getState() !== Transaction::STATE_DONE)
                {
                    $transaction->setStatus(Transaction::STATUS_ERROR);
                    $transaction->setState(Transaction::STATE_DONE);
                    $this->saveTransaction($transaction);
                }

                $this->saveReversalTotal($order_id, $before_cents);

                wc_get_order($order_id)->add_order_note
                (
                    self::refundUnknownText().' ('.wc_format_decimal($data['amount'], 2).' '.$data['currency'].')'
                );
            }
            catch (\Throwable $exception)
            {
                $this->error($order_id.': Refund result is not known: '.$exception->getMessage());
            }

            throw new PaynetException('The result of the refund is not known');
        }

        $this->refund_no_answer     = false;

        if($approved)
        {
            $this->saveReversalTotal($order_id, $this->refund_expected);
        }

        if($transaction !== null && $transaction->isProcessing() && $order)
        {
            // Kept to undo the WooCommerce refund if the gateway declines it later
            if($transaction->getTransactionId() !== null)
            {
                $order->update_meta_data('_paynet_refund_'.$transaction->getTransactionId(),
                [
                    'amount'        => number_format((float) $data['amount'], 2, '.', ''),
                    'status'        => $order->get_status()
                ]);
                $order->save();
            }

            $order->add_order_note
            (
                __('The refund was accepted by the payment gateway, but its result is not known yet. Check it in the PaynetEasy account before refunding again.', 'paynet-easy-gateway')
            );
        }

        return $transaction;
    }
    
    /**
     * @param int $order_id
     * @param bool $is_define_data
     *
     * @return Transaction
     *
     * @throws \Exception
     */
    public function newTransaction($order_id = null, $is_define_data = true)
    {
        $transaction                = new Transaction($this);
        $transaction->setTransactionType(Transaction::SALE);
        $transaction->setOperation(Transaction::SALE);
        $transaction->setIntegrationMethod($this->defineIntegrationMethod($order_id));
        $transaction->setOrderId($order_id);
    
        $transaction->setQueryConfig($this->getQueryConfig($order_id));
        
        if($is_define_data)
        {
            $this->definePaymentData($transaction);
        }
        
        return $transaction;
    }
    
    /**
     * @param   Transaction     $transaction
     * @param   array           $result
     *
     * @return  Transaction
     *
     * @throws \Exception
     */
    protected function initTransaction(Transaction $transaction, array $result)
    {
        $transaction->setQueryConfig($this->getQueryConfig($result['order_id'] ?? null));
        
        $transaction->setTransactionId($result['transaction_id'] ?? null);
        $transaction->setOrderId($result['order_id'] ?? null);
        $transaction->setStatus($result['status']);
        $transaction->setState($result['state']);
        $transaction->setIntegrationMethod($result['integration_method']);
        $transaction->setTransactionType($result['transaction_type']);
        $transaction->setHtml($result['html'] ?? '');

        // Stored in the time zone of PHP, as saveTransaction() writes it
        $created                    = empty($result['date_create']) ? false : strtotime($result['date_create']);
        $transaction->setCreatedAt($created === false || $created <= 0 ? null : $created);
        
        // restore payment data
        if(!empty($result['paynet_order_id']))
        {
            $transaction->setPayment
            (
                new Payment(['client_id' => $result['order_id'], 'paynet_id' => $result['paynet_order_id']])
            );
        }
    
        // serialize errors
        $errors                     = $result['errors'];
    
        if(!empty($errors))
        {
            // Errors are stored as a JSON list of texts; older rows were serialized
            // objects: read them without creating any object
            $decoded                = json_decode($errors, true);

            if(!is_array($decoded))
            {
                $decoded            = @unserialize($errors, ['allowed_classes' => false]);
                $decoded            = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
            }

            if(!empty($decoded))
            {
                $transaction->setErrors(array_map('strval', $decoded));
            }
        }

        // restore callback data from JSON format and normalize
        $callbackData               = [];

        if(!empty($result['callback_data']))
        {
            $callbackData          = json_decode($result['callback_data'], true);

            if(!is_array($callbackData))
            {
                $callbackData       = [];
            }

            $result['callback_data'] = $callbackData;
        }

        $transaction->setCallbackData($callbackData);

        return $transaction;
    }
    
    /**
     * @param Transaction $transaction
     *
     * @throws \Exception
     */
    /**
     * Error text for storage: no field values (card data may be among them).
     *
     * @param \Throwable|string|mixed $error
     * @return string
     */
    public static function safeErrorText($error)
    {
        $text = $error instanceof \Throwable ? get_class($error).': '.$error->getMessage() : (is_scalar($error) ? (string) $error : '');
        $text = preg_replace("/Value '[^']*'/", "Value '***'", $text);
        $text = preg_replace('/\d{6,}/', '***', $text);

        return mb_substr($text, 0, 1000);
    }

    public function saveTransaction(Transaction $transaction)
    {
        global $wpdb;
    
        $data                       =
        [
            'transaction_id'        => $transaction->getTransactionId() ?? 0,
            'order_id'              => $transaction->getOrderId(),
            'mode'                  => $transaction->getQueryConfig()->getGatewayMode(),
            'operation'             => $transaction->getOperation(),
            'integration_method'    => $transaction->getIntegrationMethod(),
            'transaction_type'      => $transaction->getTransactionType(),
            'payment_method'        => $transaction->definePaymentMethod(),
            'state'                 => $transaction->getState(),
            'status'                => $transaction->getStatus(),
            'html'                  => '',
            'errors'                => ''
        ];
    
        $payment                    = $transaction->getPayment();
    
        if($payment instanceof Payment)
        {
            $data['paynet_order_id'] = $payment->getPaynetId() ?? 0;
        }
    
        $errors                     = $transaction->getErrors();
        
        if(is_array($errors) && count($errors) > 0)
        {
            // Only the error texts are kept: exception objects carry their stack
            // trace, which may hold card data or keys in the call arguments
            $data['errors']         = json_encode(array_map([self::class, 'safeErrorText'], array_values($errors)));
        }
    
        $response                   = $transaction->getResponse();
        
        // save html if exists
        if($response instanceof Response && $response->getNeededAction() === Response::NEEDED_SHOW_HTML)
        {
            $data['html']           = $response->getHtml();
        }

        // save response from server when done: payment details come only from
        // the gateway answers, data sent through the browser keeps the signed fields
        $status_response            = $transaction->getStatusResponse();

        if($status_response instanceof Response)
        {
            $data['callback_data']  = json_encode($status_response->getArrayCopy(), JSON_PRETTY_PRINT);
        }
        elseif($response instanceof CallbackResponse)
        {
            $data['callback_data']  = json_encode(array_intersect_key($response->getArrayCopy(),
                array_flip(['type', 'status', 'orderid', 'merchant_order', 'client_orderid'])), JSON_PRETTY_PRINT);
        }
        elseif($response instanceof Response)
        {
            $data['callback_data']  = json_encode($response->getArrayCopy(), JSON_PRETTY_PRINT);
        }

        if($transaction->getTransactionId() !== null)
        {
            $data['date_update']    = date('Y-m-d H:i:s');
        
            if(false === $wpdb->update($this->table, $data, ['transaction_id' => $transaction->getTransactionId()]))
            {
                throw new \Exception('Error while transaction create');
            }
        }
        else
        {
            $queryConfig            = $transaction->getQueryConfig();
            
            $data                   = array_merge($data,
            [
                'login'             => $queryConfig->getLogin(),
                'end_point'         => $queryConfig->getEndPoint(),
                'end_point_group'   => $queryConfig->getEndPointGroup(),
                'gateway_url'       => $queryConfig->getGatewayUrl()
            ]);
        
            $data['date_create']    = date('Y-m-d H:i:s');
        
            if(!$wpdb->insert($this->table, $data))
            {
                throw new \Exception('Error while transaction create');
            }
        
            $transaction->setTransactionId($wpdb->insert_id);
        }

        // Remember what this transaction asks the customer to pay: the sale request
        // is signed with this amount, so the gateway charges exactly it.
        if($payment instanceof Payment && !$transaction->isReversal() && $payment->getAmount() !== null && $payment->getAmount() !== '')
        {
            $order                  = wc_get_order($transaction->getOrderId());

            if($order && !$order->get_meta('_paynet_sale_'.$transaction->getTransactionId()))
            {
                $sale               =
                [
                    'amount'        => number_format((float) $payment->getAmount(), 2, '.', ''),
                    'currency'      => strtoupper((string) $payment->getCurrency())
                ];

                // The payment form of the sale: a repeated payment leads to it again
                if($response instanceof Response && !$response instanceof CallbackResponse
                   && $response->getNeededAction() === Response::NEEDED_REDIRECT && $response->hasRedirectUrl())
                {
                    $sale['form_url'] = (string) $response->getRedirectUrl();
                }

                $order->update_meta_data('_paynet_sale_'.$transaction->getTransactionId(), $sale);
                $order->save();
            }
        }
    }
    
    /**
     * @param Transaction $transaction
     *
     * @throws \Exception
     */
    public function definePaymentData(Transaction $transaction)
    {
        if($transaction->getTransactionId() !== null)
        {
            return;
        }
    
        $order                      = wc_get_order($transaction->getOrderId());
        
        // For empty order case
        if(empty($order))
        {
            $this->logger->debug('definePaymentData detect empty order with order_id = '.$transaction->getOrderId());
            return;
        }
        
        // Payment data for REVERSAL
        if($transaction->getTransactionType() === Transaction::REVERSAL)
        {
            return;
        }
        
        $customer_data              =
        [
            'first_name'            => self::cutText($order->get_billing_first_name() ?? $order->get_shipping_first_name(), 50),
            'last_name'             => self::cutText($order->get_billing_last_name() ?? $order->get_shipping_last_name(), 50),
            'email'                 => $order->get_billing_email() ?? $order->get_user()->user_email,
            'ip_address'            => $order->get_customer_ip_address(),
            'birthday'              => $order->get_user()->user_birthday ?? '',
            // additional data
            'customer_accept_language' => self::requestData()['customer_accept_language'] ?? '',
            'customer_user_agent'      => $order->get_customer_user_agent(),
            'customer_localtime'       => self::requestData()['customer_localtime'] ?? '',
            'customer_screen_size'     => self::requestData()['customer_screen_size'] ?? ''
        ];
    
        //$order->get_customer_user_agent();
    
        $country                    = $order->get_billing_country() ?? $order->get_shipping_country();
        $state                      = $order->get_billing_state() ?? $order->get_shipping_state();
    
        $address                    = $order->get_billing_address_1();
    
        if(!empty($order->get_billing_address_2()))
        {
            $address                .= ' '.$order->get_billing_address_2();
        }
    
        $billing_address            =
        [
            'country'               => $country,
            'city'                  => self::cutText($order->get_billing_city(), 50),
            'state'                 => RegionFinder::hasStates($country) ? $state : '',
            'first_line'            => self::cutText($address, 50),
            'zip_code'              => self::cutText($order->get_billing_postcode() ?? $order->get_shipping_postcode(), 10)
        ];
    
        $phone                      = self::normalizePhone($order->get_billing_phone());

        if($phone !== '')
        {
            $billing_address['phone'] = $phone;
        }
    
        $data                       =
        [
            'client_id'             => $transaction->getOrderId(),
            'description'           => $this->generateOrderDescription($order),
            'amount'                => $this->defineOrderTotal($order),
            'currency'              => strtoupper($order->get_currency()),
            'customer'              =>  new Customer($customer_data),
            'billing_address'       =>  new BillingAddress($billing_address)
        ];
    
        if($transaction->isInlineIntegration())
        {
            $data['credit_card']    = new CreditCard($this->defineCreditCard());
        }
    
        $transaction->setPayment(new Payment($data));
    }
    
    /**
     * Text cut to the length limit of the gateway field (in characters)
     *
     * @param mixed $text
     * @param int   $length
     *
     * @return string
     */
    protected static function cutText($text, $length)
    {
        $text                       = trim(is_scalar($text) ? (string) $text : '');

        return function_exists('mb_substr') ? trim(mb_substr($text, 0, $length, 'UTF-8')) : trim(substr($text, 0, $length));
    }

    /**
     * Phone as digits with an optional leading "+", empty when it does not fit the gateway field
     *
     * @param mixed $phone
     *
     * @return string
     */
    protected static function normalizePhone($phone)
    {
        $phone                      = trim(is_scalar($phone) ? (string) $phone : '');
        $plus                       = strpos($phone, '+') === 0 ? '+' : '';
        $phone                      = $plus.preg_replace('/[^0-9]/', '', $phone);

        return preg_match('/^\+?[0-9]{5,15}$/', $phone) && strlen($phone) >= 6 && strlen($phone) <= 15 ? $phone : '';
    }

    /**
     * Find transaction by paynet id
     *
     * @param string $paynetId
     * @param array $filters
     *
     * @return Transaction|null
     * @throws \Exception
     */
    public function findTransactionByPaynetId($paynetId, array $filters = [])
    {
        global $wpdb;
    
        // Only a positive integer: never the empty id 0 of a transaction without an answer
        $paynetId                   = is_scalar($paynetId) ? trim((string) $paynetId) : '';

        if(!preg_match('/^[1-9][0-9]{0,18}$/', $paynetId))
        {
            return null;
        }

        // Compared as an integer literal; the sale comes before its reversals
        $query                      = "SELECT * FROM {$this->table} WHERE paynet_order_id = {$paynetId} ORDER BY transaction_id ASC";
    
        $result                     = $wpdb->get_row($query, ARRAY_A);
    
        if(empty($result))
        {
            return null;
        }
        
        return $this->initTransaction(new Transaction($this), $result);
    }
    
    /**
     * @param string $transactionId
     *
     * @return Transaction
     * @throws \Exception
     */
    public function findTransactionById($transactionId)
    {
        global $wpdb;
    
        $transactionId              = is_scalar($transactionId) ? trim((string) $transactionId) : '';

        if(!preg_match('/^[1-9][0-9]{0,18}$/', $transactionId))
        {
            throw new \Exception('Transaction id is not found');
        }
    
        $query                      = "SELECT * FROM {$this->table} WHERE transaction_id = {$transactionId}";
        $result                     = $wpdb->get_row($query, ARRAY_A);
    
        if(empty($result))
        {
            throw new \Exception("Transaction id {$transactionId} is not found");
        }
        
        return $this->initTransaction(new Transaction($this), $result);
    }
    
    /**
     * Find transaction by order id
     *
     * @param string $orderId
     * @param array $filters
     *
     * @return Transaction|null
     * @throws \Exception
     */
    public function findTransactionByOrderId($orderId, array $filters = [])
    {
        global $wpdb;
        
        $orderId                    = esc_sql($orderId);
    
        if(empty($filters))
        {
            $filters                = ['state' => [Transaction::STATE_NEW, Transaction::STATE_PROCESSING]];
        }
        
        // The newest matching transaction of the order
        $query                      = "SELECT * FROM {$this->table} WHERE order_id = '{$orderId}' AND "
                                    .$this->filtersToSql($filters)
                                    ." ORDER BY transaction_id DESC";
        
        $result                     = $wpdb->get_row($query, ARRAY_A);
        
        if(empty($result))
        {
            return null;
        }
        
        return $this->initTransaction(new Transaction($this), $result);
    }
    
    public function onError(Transaction $transaction)
    {
        $order_id                   = $transaction->getOrderId();
        
        if(empty($order_id))
        {
            return;
        }
        
        $order                      = wc_get_order($order_id);
        
        if(empty($order))
        {
            return;
        }
        
        $transaction_id             = $transaction->getTransactionId();
        
        $paynet_id                  = '';
        
        if($transaction->getResponse() !== null)
        {
            $paynet_id              = $transaction->getResponse()->getPaymentPaynetId();
        }
    
        $errors                     = [];
    
        foreach ($transaction->getErrors() as $error)
        {
            if($error instanceof \Exception)
            {
                $errors[]           = $error->getMessage();
            }
            else if(is_string($error))
            {
                $errors[]           = $error;
            }
        }
    
        $errors                     = implode("\n", $errors);

        // A refund that was not made changes nothing in the order
        if($transaction->isReversal())
        {
            if(!$this->refund_no_answer)
            {
                $order->add_order_note
                (
                    __('The refund was not made', 'paynet-easy-gateway')
                    . " (transaction_id = $transaction_id):\n".self::safeErrorText($errors)
                );
            }

            return;
        }

        // A paid order is changed only by a reversal, never by an error.
        if($order->is_paid())
        {
            $order->add_order_note
            (
                __('Payment declined', 'paynet-easy-gateway')
                . " (transaction_id = $transaction_id, paynet_id = $paynet_id), order status not changed"
            );
            return;
        }
    
        $order->add_order_note
        (
            __('Payment declined', 'paynet-easy-gateway')
            . " (transaction_id = $transaction_id, paynet_id = $paynet_id) errors:\n$errors"
        );
        
        // Only an order that waits for this payment becomes failed: not after a refund
        // error, not for an older payment attempt, not in another status
        if(!$this->isWaitingForPayment($order, $transaction))
        {
            $order->add_order_note(__('Order status not changed', 'paynet-easy-gateway'));
            return;
        }

        $order->update_status('failed', __('Payment declined', 'paynet-easy-gateway'));
    }

    /**
     * TRUE if the order waits for the payment of this sale transaction
     *
     * @param \WC_Order   $order
     * @param Transaction $transaction
     *
     * @return bool
     */
    protected function isWaitingForPayment(\WC_Order $order, Transaction $transaction)
    {
        if($transaction->isReversal() || !$order->has_status(['pending', 'on-hold']))
        {
            return false;
        }

        // A transaction that has not been saved yet is the current attempt
        if($transaction->getTransactionId() === null)
        {
            return true;
        }

        try
        {
            $last                   = $this->findTransactionByOrderId($order->get_id(), ['transaction_type' => Transaction::SALE]);
        }
        catch (\Exception $exception)
        {
            return false;
        }

        return $last === null || (string) $last->getTransactionId() === (string) $transaction->getTransactionId();
    }
    
    public function onApprove(Transaction $transaction)
    {
        $order_id                   = $transaction->getOrderId();
    
        if(empty($order_id))
        {
            return;
        }
    
        $order                      = wc_get_order($order_id);
    
        if(empty($order))
        {
            return;
        }
    
        $transaction_id             = $transaction->getTransactionId();
        $paynet_id                  = $transaction->getResponse() !== null ? $transaction->getResponse()->getPaymentPaynetId() : '';

        // Complete the order once: the customer return and the callback both get here
        if($order->is_paid())
        {
            // Paid by another attempt, by another payment method or marked as paid by hand
            // (no transaction id): this approved payment is one too many
            if((string) $order->get_transaction_id() !== (string) $transaction_id
               || (string) $order->get_payment_method() !== (string) $this->plugin_id)
            {
                // One note per payment: the customer return and the callback both get here
                $payment_key        = substr(preg_replace('/[^0-9]/', '', (string) $paynet_id), 0, 20);
                $meta_key           = '_paynet_extra_payment_'.($payment_key !== '' ? $payment_key : 't'.$transaction_id);

                if(!$order->get_meta($meta_key))
                {
                    // Paid by another known payment or another payment method: this one is extra
                    // (an empty payment method says nothing: the cautious note below)
                    if((string) $order->get_transaction_id() !== ''
                       || ((string) $order->get_payment_method() !== ''
                           && (string) $order->get_payment_method() !== (string) $this->plugin_id))
                    {
                        $note_id    = $order->add_order_note
                        (
                            __('Payment approved', 'paynet-easy-gateway')
                            . " (transaction_id = $transaction_id, paynet id = $paynet_id), "
                            . __('but the order is already paid by another payment: check the PaynetEasy account and refund this payment there', 'paynet-easy-gateway')
                        );
                    }
                    else
                    {
                        // Marked as paid without a payment id: it may have been paid by this payment
                        $note_id    = $order->add_order_note
                        (
                            sprintf
                            (
                                /* Translators: %s is the payment id of the gateway */
                                __('The payment gateway approved payment %s, but the order is already marked as paid without a payment id. Check whether the order was paid by this payment or by another one; refund this payment only if it is a duplicate.', 'paynet-easy-gateway'),
                                $paynet_id
                            )
                            . " (transaction_id = $transaction_id)"
                        );
                    }

                    // Marked only when the note is stored: otherwise the next handling tries again
                    if(!empty($note_id))
                    {
                        $order->update_meta_data($meta_key, 1);
                        $order->save();
                    }
                }
            }

            return;
        }

        // A cancelled order is not opened again by a late payment
        if($order->has_status('cancelled'))
        {
            $order->add_order_note
            (
                __('Payment approved', 'paynet-easy-gateway')
                . " (paynet id = $paynet_id), "
                . __('but the order is cancelled: order status not changed, check the payment in the PaynetEasy account', 'paynet-easy-gateway')
            );
            return;
        }

        // The amount and currency approved by the gateway must be those of the order
        $status_response            = $transaction->getStatusResponse();

        if($status_response !== null)
        {
            $paid_amount            = isset($status_response['amount']) && is_scalar($status_response['amount']) ? trim((string) $status_response['amount']) : '';
            $paid_currency          = isset($status_response['currency']) && is_scalar($status_response['currency']) ? strtoupper(trim((string) $status_response['currency'])) : '';

            if(($paid_amount !== '' && (!is_numeric($paid_amount) || (int) round((float) $paid_amount * 100) !== (int) round((float) $order->get_total() * 100)))
               || ($paid_currency !== '' && $paid_currency !== strtoupper($order->get_currency())))
            {
                $order->add_order_note
                (
                    __('Payment approved', 'paynet-easy-gateway')
                    . " (paynet id = $paynet_id): ".esc_html($paid_amount).' '.esc_html($paid_currency).', '
                    . __('the paid amount does not match the order total', 'paynet-easy-gateway')
                    . ' ' . wc_format_decimal($order->get_total(), 2) . ' ' . $order->get_currency()
                );
                $order->update_status('on-hold');
                return;
            }
        }

        // The order counts as paid only for the amount and currency of the paid sale
        // (the order may have been changed after the payment form was created).
        $sale                       = $order->get_meta('_paynet_sale_'.$transaction_id);

        // The expected amount is not known: the order is not completed without a check
        if(!is_array($sale) || !isset($sale['amount'], $sale['currency']))
        {
            $order->add_order_note
            (
                __('Payment approved', 'paynet-easy-gateway')
                . " (paynet id = $paynet_id), "
                . __('but the amount of the sale is not known: check the payment in the PaynetEasy account before completing the order', 'paynet-easy-gateway')
            );
            $order->update_status('on-hold');
            return;
        }

        if(strtoupper((string) $sale['currency']) !== strtoupper($order->get_currency())
           || (int) round((float) $sale['amount'] * 100) !== (int) round((float) $order->get_total() * 100))
        {
            $order->add_order_note
            (
                __('Payment approved', 'paynet-easy-gateway')
                . " (paynet id = $paynet_id): {$sale['amount']} {$sale['currency']}, "
                . __('the paid amount does not match the order total', 'paynet-easy-gateway')
                . ' ' . wc_format_decimal($order->get_total(), 2) . ' ' . $order->get_currency()
            );
            $order->update_status('on-hold');
            return;
        }
    
        $order->add_order_note(__('Payment approved', 'paynet-easy-gateway')." (paynet id = $paynet_id)");
        $order->payment_complete($transaction_id);
    }
    
    public function onProcess(Transaction $transaction)
    {
        $order_id                   = $transaction->getOrderId();
    
        if(empty($order_id))
        {
            return;
        }
    
        $order                      = wc_get_order($order_id);
    
        if(empty($order) || $transaction->getResponse() === null)
        {
            return;
        }
        
        // The order stays pending until the gateway reports the result
        $action                     = $transaction->getResponse()->getNeededAction();

        $this->debug($order_id.': Payment processing: '.(empty($action) ? 'wait' : $action));
    }

    /**
     * @param Transaction $transaction
     */
    public function onUnknownResult(Transaction $transaction)
    {
        $order                      = empty($transaction->getOrderId()) ? null : wc_get_order($transaction->getOrderId());

        if(empty($order))
        {
            return;
        }

        $order->add_order_note
        (
            __('No answer from the payment gateway: the payment result is not known yet. Check it in the PaynetEasy account before taking another payment for this order.', 'paynet-easy-gateway')
            . ' (transaction_id = '.$transaction->getTransactionId().')'
        );
    }
    
    /**
     * @param Transaction $transaction
     */
    public function onUnknownResultExpired(Transaction $transaction)
    {
        $order                      = empty($transaction->getOrderId()) ? null : wc_get_order($transaction->getOrderId());

        if(empty($order))
        {
            return;
        }

        $order->add_order_note
        (
            __('The result of the earlier payment attempt was not received. Check the PaynetEasy account before the order is paid again.', 'paynet-easy-gateway')
            . ' (transaction_id = '.$transaction->getTransactionId().')'
        );
    }
    
    public function onException(\Exception $exception)
    {
        // The text for the customer is chosen by the entry point

        // Try get order
        $transaction                = $this->payment_strategy->getTransaction();
        
        if(empty($transaction))
        {
            return;
        }

        // The sale request did not leave or the gateway refused it without creating
        // a payment: this is not a decline, the order status is not changed
        if(!$transaction->isReversal() && $this->payment_strategy->isNotStarted())
        {
            $this->onNotStarted($transaction, $exception);
            return;
        }

        $this->onError($transaction);
    }

    /**
     * A sale that was not started: a private note for the merchant only
     *
     * @param Transaction $transaction
     * @param \Exception  $exception
     */
    protected function onNotStarted(Transaction $transaction, \Exception $exception)
    {
        $order                      = empty($transaction->getOrderId()) ? null : wc_get_order($transaction->getOrderId());

        if(empty($order))
        {
            return;
        }

        $transaction_id             = $transaction->getTransactionId();

        $order->add_order_note
        (
            __('The payment was not started: the request was not sent to the payment gateway or the gateway refused it. Order status not changed.', 'paynet-easy-gateway')
            . ($transaction_id !== null ? " (transaction_id = $transaction_id)" : '')
            . "\n" . self::safeErrorText($exception)
        );
    }
    
    /**
     * @param Transaction $transaction
     *
     * @throws \Exception
     */
    public function onReversal(Transaction $transaction)
    {
        $order_id                   = $transaction->getOrderId();
        
        $order                      = wc_get_order($order_id);
        
        if(empty($order))
        {
            $this->error("Transaction Reversal detected with wrong order id $order_id (transaction id = {$transaction->getTransactionId()})");
            $transaction->setErrors(new \Exception('Transaction Reversal detected with wrong order id'));
            $transaction->setState(Transaction::STATE_DONE);
            $transaction->setStatus(Transaction::STATUS_ERROR);
            $this->saveTransaction($transaction);
            return;
        }

        // A refund started in the shop is recorded by WooCommerce itself
        if($this->refund_by_shop)
        {
            return;
        }

        // The refunded total is taken from the status answer of the gateway:
        // a partial reversal does not refund the whole order
        $status_response            = $transaction->getStatusResponse();
        $reversal_amount            = $status_response !== null && isset($status_response['total-reversal-amount']) && is_scalar($status_response['total-reversal-amount'])
                                    ? trim((string) $status_response['total-reversal-amount']) : '';

        $label                      = $transaction->getTransactionType() === Transaction::CHARGEBACK
                                    ? __('Payment chargeback', 'paynet-easy-gateway') : __('Payment reversal', 'paynet-easy-gateway');

        if(!is_numeric($reversal_amount) || (float) $reversal_amount <= 0)
        {
            $order->add_order_note
            (
                $label . ': '
                . __('the refunded total is not known, order status not changed. Check the payment in the PaynetEasy account.', 'paynet-easy-gateway')
            );
            return;
        }

        if((int) round((float) $reversal_amount * 100) < (int) round((float) $order->get_total() * 100))
        {
            $order->add_order_note
            (
                $label . ': ' . wc_format_decimal($reversal_amount, 2)
            );
            return;
        }
    
        if(!$order->has_status('refunded'))
        {
            $order->update_status('refunded', $label);
        }
    }
    
    /**
     * Text for the merchant: the result of a refund is not known
     *
     * @return string
     */
    public static function refundUnknownText()
    {
        return __('The result of the refund is not known: the payment gateway did not answer. Check the PaynetEasy account before refunding again.', 'paynet-easy-gateway');
    }

    /**
     * TRUE if the result of the last refund request is not known
     *
     * @return bool
     */
    public function isRefundResultUnknown()
    {
        return $this->refund_unknown;
    }

    /**
     * @param Transaction $transaction
     *
     * @return string|null
     */
    public function getSaleAmount(Transaction $transaction)
    {
        $order                      = empty($transaction->getOrderId()) || $transaction->getTransactionId() === null
                                    ? null : wc_get_order($transaction->getOrderId());
        $sale                       = $order ? $order->get_meta('_paynet_sale_'.$transaction->getTransactionId()) : null;

        return is_array($sale) && isset($sale['amount']) && is_numeric($sale['amount']) ? (string) $sale['amount'] : null;
    }

    /**
     * Amount and currency the sale of the transaction was sent with, NULL when not known
     *
     * @param Transaction $transaction
     *
     * @return array|null  ['amount' => string, 'currency' => string]
     *
     * @throws \Exception  The order could not be read
     */
    public function getSaleTerms(Transaction $transaction)
    {
        $order                      = self::loadAttemptOrder($transaction);
        $sale                       = $order->get_meta('_paynet_sale_'.$transaction->getTransactionId());

        return is_array($sale) && isset($sale['amount'], $sale['currency']) && is_numeric($sale['amount'])
            && is_string($sale['currency']) && $sale['currency'] !== ''
            ? ['amount' => (string) $sale['amount'], 'currency' => $sale['currency']] : null;
    }

    /**
     * A direct sale without an answer was found in the gateway by the order number
     *
     * @param Transaction $transaction
     */
    public function onLostSaleFound(Transaction $transaction)
    {
        $order                      = empty($transaction->getOrderId()) ? null : wc_get_order($transaction->getOrderId());

        if(empty($order))
        {
            return;
        }

        $order->add_order_note
        (
            __('The card payment whose request got no answer was found in the PaynetEasy gateway and attached to the order.', 'paynet-easy-gateway')
            . ' (paynet id = '.$transaction->getPayment()->getPaynetId().', transaction_id = '.$transaction->getTransactionId().')'
        );
    }

    /**
     * Order meta of a sale without an answer: the paynet ids of the sales of this order number
     * that the gateway has and that do not match the sale sent
     *
     * @param Transaction $transaction
     *
     * @return string
     */
    protected static function unmatchedLostSaleKey(Transaction $transaction)
    {
        return self::UNMATCHED_SALE_META.$transaction->getTransactionId();
    }

    /**
     * TRUE if the gateway has a sale of the order number of this sale without an answer
     * that does not match it: the attempt is left to the merchant and is not closed by
     * the time limit
     *
     * @param Transaction $transaction
     *
     * @return bool
     */
    public function hasUnmatchedLostSale(Transaction $transaction)
    {
        return !empty(self::loadAttemptOrder($transaction)->get_meta(self::unmatchedLostSaleKey($transaction)));
    }

    /**
     * The gateway has a sale of the order number of a sale without an answer that does not
     * match it (another amount, currency, operation or time): it is not attached, the attempt
     * keeps waiting and the merchant gets one note per found payment
     *
     * @param Transaction $transaction
     * @param string      $paynet_id
     * @param array       $reasons      What did not match
     *
     * @throws \Exception  The order could not be read or the hold was not stored
     */
    public function onUnmatchedLostSale(Transaction $transaction, $paynet_id, array $reasons)
    {
        $order                      = self::loadAttemptOrder($transaction);
        $key                        = self::unmatchedLostSaleKey($transaction);
        $known                      = self::metaList($order->get_meta($key));
        $paynet_id                  = (string) $paynet_id;

        // The hold is stored first and on its own: it keeps the attempt open even if the note fails
        if(!in_array($paynet_id, $known, true))
        {
            $known[]                = $paynet_id;
            $order->update_meta_data($key, $known);
            $order->save();

            // The hold counts only when it is read back from the order
            $stored                 = wc_get_order($order->get_id());

            if(!$stored || !in_array($paynet_id, self::metaList($stored->get_meta($key)), true))
            {
                throw new \Exception("The hold of the unmatched payment {$paynet_id} was not stored");
            }
        }

        // The note is marked as written only when WooCommerce stored it: until then each
        // lookup tries it again
        // A failed note does not undo the hold: it is tried again at the next handling
        try
        {
            $noted_key              = self::UNMATCHED_NOTED_META.$transaction->getTransactionId();
            $noted                  = self::metaList($order->get_meta($noted_key));

            if(in_array($paynet_id, $noted, true))
            {
                return;
            }

            $note_id                = $order->add_order_note
            (
                __('The PaynetEasy gateway has a payment with the number of this order that could not be attached to the card payment whose request got no answer. The order is not paid again until you check it.', 'paynet-easy-gateway')
                . ' (paynet id = '.$paynet_id.', transaction_id = '.$transaction->getTransactionId()
                . ', '.__('reason', 'paynet-easy-gateway').': '.implode(', ', array_map('strval', $reasons)).')'
            );

            if(empty($note_id))
            {
                $this->error($transaction->getOrderId().": The note about the unmatched payment {$paynet_id} was not added, it is tried again");
                return;
            }

            $noted[]                = $paynet_id;
            $order->update_meta_data($noted_key, $noted);
            $order->save();
        }
        catch (\Throwable $exception)
        {
            $this->error($transaction->getOrderId().": The note about the unmatched payment {$paynet_id} failed (".get_class($exception).'), it is tried again');
        }
    }

    /**
     * The status answer that should confirm a signed callback is an approved operation after
     * the payment (cancel, void, refund, chargeback) of the payment of the transaction: it is
     * not a payment. One merchant note per payment, operation and status; the order is not changed
     *
     * @param string|int $order_id
     * @param string     $paynet_id
     * @param string     $type       The operation of the status answer
     * @param string     $status     The status of the status answer
     *
     * @throws \Exception  The note was not written: the notification has to come again
     */
    public function onNonPaymentApproval($order_id, $paynet_id, $type, $status)
    {
        $order                      = wc_get_order($order_id);

        if(!$order instanceof \WC_Order)
        {
            throw new \Exception('The order '.$order_id.' could not be read');
        }

        $type                       = substr(preg_replace('/[^a-z]/', '', strtolower((string) $type)), 0, 20);
        $status                     = substr(preg_replace('/[^a-z]/', '', strtolower((string) $status)), 0, 20);

        // One note per payment, operation and status
        $marker                     = '_paynet_nonpayment_'.substr(preg_replace('/[^0-9]/', '', (string) $paynet_id), 0, 20).'_'.$type.'_'.$status;

        if($order->get_meta($marker))
        {
            return;
        }

        $note_id                    = $order->add_order_note
        (
            /* Translators: %1$s is the operation (cancel, void, reversal, return, chargeback), %2$s is its status */
            sprintf(__('Callback not applied: the PaynetEasy gateway reports the operation "%1$s" with the status "%2$s" for this payment, it is not a payment. Order status not changed: check the payment in the PaynetEasy account.', 'paynet-easy-gateway'), $type, $status)
            . ' (paynet id = '.$paynet_id.')'
        );

        if(empty($note_id))
        {
            throw new \Exception('The note about the '.$type.' of payment '.$paynet_id.' was not added');
        }

        // Marked only when the note is stored
        $order->update_meta_data($marker, 1);
        $order->save();
    }

    /**
     * The gateway reports an approved reversal or chargeback of a payment with the number of
     * this order that the shop does not know: one merchant note, the order is not changed
     *
     * @param string|int $order_id
     * @param string     $paynet_id
     * @param string     $type       reversal or chargeback
     *
     * @throws \Exception  The note was not written: the notification has to come again
     */
    public function onUnattachedReversal($order_id, $paynet_id, $type)
    {
        $order                      = wc_get_order($order_id);

        if(!$order instanceof \WC_Order)
        {
            throw new \Exception('The order '.$order_id.' could not be read');
        }

        $marker                     = '_paynet_unattached_'.($type === Transaction::CHARGEBACK ? 'chargeback' : 'reversal').'_'
                                    .substr(preg_replace('/[^0-9]/', '', (string) $paynet_id), 0, 20);

        if($order->get_meta($marker))
        {
            return;
        }

        $note_id                    = $order->add_order_note
        (
            ($type === Transaction::CHARGEBACK ? __('Payment chargeback', 'paynet-easy-gateway') : __('Payment reversal', 'paynet-easy-gateway'))
            . ': '
            . __('the PaynetEasy gateway reports it for a payment with the number of this order that is not attached to the order. Order status not changed: check the payment in the PaynetEasy account.', 'paynet-easy-gateway')
            . ' (paynet id = '.$paynet_id.')'
        );

        if(empty($note_id))
        {
            throw new \Exception('The note about the '.$type.' of payment '.$paynet_id.' was not added');
        }

        // Marked only when the note is stored
        $order->update_meta_data($marker, 1);
        $order->save();
    }

    /**
     * TRUE if the paynet id is recorded as a sale of the order number that does not match
     * this sale without an answer
     *
     * @param Transaction $transaction
     * @param string      $paynet_id
     *
     * @return bool
     */
    public function isUnmatchedLostSale(Transaction $transaction, $paynet_id)
    {
        return in_array((string) $paynet_id, self::metaList(self::loadAttemptOrder($transaction)->get_meta(self::unmatchedLostSaleKey($transaction))), true);
    }

    /**
     * The order of a stored sale attempt
     *
     * @param Transaction $transaction
     *
     * @return \WC_Order
     *
     * @throws \Exception  The order could not be read: nothing about the attempt is known
     */
    protected static function loadAttemptOrder(Transaction $transaction)
    {
        $order                      = empty($transaction->getOrderId()) || $transaction->getTransactionId() === null
                                    ? null : wc_get_order($transaction->getOrderId());

        if(!$order instanceof \WC_Order)
        {
            throw new \Exception('The order of transaction '.$transaction->getTransactionId().' could not be read');
        }

        return $order;
    }

    /**
     * Direct sale attempts of the order without an answer: waiting ones and ones closed after
     * the time limit, newest first
     *
     * @param string|int $order_id
     *
     * @return Transaction[]
     *
     * @throws \Exception  The attempts could not be read
     */
    public function findSaleAttemptsWithoutAnswer($order_id)
    {
        $attempts                   = [];

        foreach($this->findInlineSalesWithoutId($order_id) as $row)
        {
            $transaction            = $this->initTransaction(new Transaction($this), $row);

            if($transaction->getState() === Transaction::STATE_PROCESSING
               || ($transaction->getState() === Transaction::STATE_DONE && $transaction->isError()
                   && in_array(PaymentStrategy::UNKNOWN_RESULT_EXPIRED, (array) $transaction->getErrors(), true)))
            {
                $attempts[]         = $transaction;
            }
        }

        return $attempts;
    }

    /**
     * The newest direct sale attempt of the order that may have been charged and has no
     * answer: one that waits for its result, or one held because the gateway has a sale
     * of the order number that does not match it
     *
     * @param string|int $order_id
     *
     * @return Transaction|null
     *
     * @throws \Exception  The attempts could not be read
     */
    public function findUnresolvedSaleAttempt($order_id)
    {
        $order                      = null;

        foreach($this->findInlineSalesWithoutId($order_id) as $row)
        {
            if($row['state'] === Transaction::STATE_PROCESSING)
            {
                return $this->initTransaction(new Transaction($this), $row);
            }

            if($order === null)
            {
                $order              = wc_get_order($order_id);

                if(!$order)
                {
                    return null;
                }
            }

            if(!empty(self::metaList($order->get_meta(self::UNMATCHED_SALE_META.$row['transaction_id']))))
            {
                return $this->initTransaction(new Transaction($this), $row);
            }
        }

        return null;
    }

    /**
     * Rows of the direct sales of the order without the gateway id, newest first
     *
     * @param string|int $order_id
     *
     * @return array
     *
     * @throws \Exception  The rows could not be read
     */
    protected function findInlineSalesWithoutId($order_id)
    {
        global $wpdb;

        $rows                       = $wpdb->get_results($wpdb->prepare
        (
            "SELECT * FROM {$this->table} WHERE order_id = %d AND transaction_type = 'sale' AND integration_method = 'inline'"
            ." AND paynet_order_id = 0 AND state IN ('processing', 'done') ORDER BY transaction_id DESC LIMIT 50",
            (int) $order_id
        ), ARRAY_A);

        if(!is_array($rows) || $wpdb->last_error !== '')
        {
            throw new \Exception('The payment attempts of the order could not be read');
        }

        return $rows;
    }

    /**
     * A list of ids stored in order meta
     *
     * @param mixed $value
     *
     * @return string[]
     */
    protected static function metaList($value)
    {
        return is_array($value) ? array_values(array_map('strval', array_filter($value, 'is_scalar'))) : [];
    }

    /**
     * Removes a direct sale attempt whose request certainly did not leave
     * (only a row still without the gateway id)
     *
     * @param Transaction $transaction
     *
     * @return bool  TRUE if the row is removed
     */
    public function removeTransaction(Transaction $transaction)
    {
        global $wpdb;

        $transaction_id             = $transaction->getTransactionId();

        if($transaction_id === null || !preg_match('/^[1-9][0-9]{0,18}$/', (string) $transaction_id))
        {
            return false;
        }

        $removed                    = $wpdb->delete($this->table,
        [
            'transaction_id'        => (string) $transaction_id,
            'transaction_type'      => Transaction::SALE,
            'paynet_order_id'       => 0,
        ]);

        if(empty($removed))
        {
            return false;
        }

        // The row is gone: a meta left behind is not used by anything else
        try
        {
            $order                  = empty($transaction->getOrderId()) ? null : wc_get_order($transaction->getOrderId());

            if($order)
            {
                $order->delete_meta_data('_paynet_sale_'.$transaction_id);
                $order->save();
            }
        }
        catch (\Throwable $exception)
        {
            $this->error($transaction->getOrderId().": The sale meta of removed transaction {$transaction_id} is not removed: ".$exception->getMessage());
        }

        return true;
    }

    /**
     * Refund total of the gateway status answer in cents, NULL when the answer does not carry it
     *
     * @param Response|array $response
     *
     * @return int|null
     */
    protected static function reversalTotalCents($response)
    {
        $total                      = isset($response['total-reversal-amount']) && is_scalar($response['total-reversal-amount'])
                                    ? trim((string) $response['total-reversal-amount']) : '';

        return is_numeric($total) && (float) $total >= 0 ? (int) round((float) $total * 100) : null;
    }

    /**
     * Refunds of the shop that still wait for their result, oldest first
     *
     * @param \WC_Order $order
     *
     * @return array  Items with the keys "transaction" and "cents" (the refund amount, 0 when not known)
     */
    protected function findPendingRefunds(\WC_Order $order)
    {
        global $wpdb;

        $rows                       = $wpdb->get_results($wpdb->prepare
        (
            "SELECT * FROM {$this->table} WHERE order_id = %d AND transaction_type IN ('reversal', 'chargeback')"
            ." AND state = 'processing' ORDER BY transaction_id ASC",
            $order->get_id()
        ), ARRAY_A);

        $pending                    = [];

        foreach((array) $rows as $row)
        {
            $data                   = $order->get_meta('_paynet_refund_'.$row['transaction_id']);

            $pending[]              =
            [
                'transaction'       => $this->initTransaction(new Transaction($this), $row),
                'cents'             => is_array($data) && isset($data['amount']) && is_numeric($data['amount'])
                                     ? (int) round((float) $data['amount'] * 100) : 0
            ];
        }

        return $pending;
    }

    /**
     * The gateway refund total, in cents, that is already recorded in the order
     *
     * @param \WC_Order $order
     * @param int       $pending_cents  Refunds of the order that wait for their result
     * @param int       $current_cents  The refund being made now
     *
     * @return int
     */
    protected function knownReversalCents(\WC_Order $order, $pending_cents = 0, $current_cents = 0)
    {
        $stored                     = $order->get_meta(self::REVERSAL_TOTAL_META);

        if(is_numeric($stored))
        {
            return (int) round((float) $stored * 100);
        }

        // Orders refunded before the total was stored: the total of the newest recorded refund
        $last                       = $this->findTransactionByOrderId($order->get_id(), [
            'transaction_type'      => [Transaction::REVERSAL, Transaction::CHARGEBACK],
            'state'                 => Transaction::STATE_DONE,
            'status'                => Transaction::STATUS_APPROVED,
        ]);

        if($last === null)
        {
            return 0;
        }

        $total                      = self::reversalTotalCents($last->getCallbackData());

        if($total !== null)
        {
            return $total;
        }

        return max(0, (int) round((float) $order->get_total_refunded() * 100) - (int) $pending_cents - (int) $current_cents);
    }

    /**
     * @param int|string $order_id
     * @param int        $cents
     */
    protected function saveReversalTotal($order_id, $cents)
    {
        $order                      = wc_get_order($order_id);

        if($order)
        {
            $order->update_meta_data(self::REVERSAL_TOTAL_META, number_format(max(0, (int) $cents) / 100, 2, '.', ''));
            $order->save();
        }
    }

    /**
     * A reversal or chargeback reported by the gateway is stored as a finished transaction
     *
     * @param Transaction $sale
     * @param string      $type
     * @param Response    $response
     *
     * @return Transaction
     */
    protected function newGatewayReversal(Transaction $sale, $type, Response $response)
    {
        $reversal                   = $this->newTransaction($sale->getOrderId(), false);
        $reversal->setTransactionType($type);
        $reversal->setOperation($type);
        $reversal->setPayment(new Payment(['client_id' => $sale->getOrderId(), 'paynet_id' => $sale->getPayment()->getPaynetId()]));
        $reversal->setResponse($response);
        $reversal->setStatus(Transaction::STATUS_APPROVED);
        $reversal->setState(Transaction::STATE_DONE);

        return $reversal;
    }

    /**
     * A refund of the shop that waited for its result gets it
     *
     * @param Transaction $reversal
     * @param Response    $response
     * @param bool        $approved
     */
    protected function finishPendingRefund(Transaction $reversal, Response $response, $approved)
    {
        $reversal->setResponse($response);
        $reversal->setStatus($approved ? Transaction::STATUS_APPROVED : Transaction::STATUS_DECLINED);
        $reversal->setState(Transaction::STATE_DONE);
        $this->saveTransaction($reversal);

        // Declined: the refund is removed from the order
        if(!$approved)
        {
            $this->debug($reversal->getOrderId().": Reversal declined by the gateway {$reversal->getTransactionId()}");
            $this->onReversalDeclined($reversal);
            return;
        }

        $this->debug($reversal->getOrderId().": Reversal confirmed by the gateway {$reversal->getTransactionId()}");

        $order                      = wc_get_order($reversal->getOrderId());
        $meta_key                   = '_paynet_refund_'.$reversal->getTransactionId();
        $refund_data                = $order ? $order->get_meta($meta_key) : null;

        if(!$order)
        {
            return;
        }

        $order->delete_meta_data($meta_key);
        $order->save();
        $order->add_order_note
        (
            __('The refund was approved by the payment gateway', 'paynet-easy-gateway')
            . (is_array($refund_data) && isset($refund_data['amount']) ? ': '.wc_format_decimal($refund_data['amount'], 2).' '.$order->get_currency() : '')
        );
    }

    /**
     * The status answer of the gateway reports a reversal or chargeback of the sale.
     * The refund total of the gateway decides what is new for the order: refunds of
     * the shop that waited for their result are finished, a reversal made outside
     * the shop is recorded as a refund of the order. A repeated notification finds
     * nothing new and changes nothing.
     *
     * @param Transaction $sale
     * @param Response    $response
     *
     * @throws \Exception
     */
    public function reconcileReversal(Transaction $sale, Response $response)
    {
        $order                      = empty($sale->getOrderId()) ? null : wc_get_order($sale->getOrderId());

        if(empty($order) || $sale->getPayment() === null)
        {
            return;
        }

        $order_id                   = $order->get_id();
        $type                       = isset($response['transaction-type']) ? strtolower(trim((string) $response['transaction-type'])) : '';
        $type                       = $type === Transaction::CHARGEBACK ? Transaction::CHARGEBACK : Transaction::REVERSAL;
        $total                      = self::reversalTotalCents($response);
        $pending                    = $this->findPendingRefunds($order);
        $new                        = $total === null ? null
                                    : $total - $this->knownReversalCents($order, array_sum(array_column($pending, 'cents')));

        // Waiting refunds of the shop that the gateway total now includes:
        // one refund of exactly the new amount, else the oldest ones that fit
        if($new !== null && $new > 0)
        {
            $exact                  = array_search($new, array_column($pending, 'cents'), true);

            foreach($pending as $key => $item)
            {
                if($item['cents'] > 0 && $item['cents'] <= $new && ($exact === false || $exact === $key))
                {
                    $this->finishPendingRefund($item['transaction'], $response, true);
                    $new           -= $item['cents'];
                    unset($pending[$key]);
                }
            }
        }

        $waiting                    = empty($pending) ? null : reset($pending)['transaction'];

        // The gateway declined a reversal: the oldest waiting refund of the shop is undone
        if(!$response->isApproved())
        {
            if($waiting !== null && $type === Transaction::REVERSAL)
            {
                $this->finishPendingRefund($waiting, $response, false);
            }

            if($total !== null)
            {
                $this->saveReversalTotal($order_id, $total - max(0, $new));
            }

            return;
        }

        // The gateway does not report the total: a waiting refund is finished,
        // a reversal made outside the shop is recorded once
        if($total === null && $type === Transaction::REVERSAL)
        {
            if($waiting !== null)
            {
                $this->finishPendingRefund($waiting, $response, true);

                // A stored total grows by the finished refund
                if(is_numeric($order->get_meta(self::REVERSAL_TOTAL_META)))
                {
                    $this->saveReversalTotal($order_id, $this->knownReversalCents($order) + reset($pending)['cents']);
                }

                return;
            }

            if($this->findTransactionByOrderId($order_id, [
                'transaction_type'  => Transaction::REVERSAL,
                'state'             => Transaction::STATE_DONE,
                'status'            => Transaction::STATUS_APPROVED,
            ]) !== null)
            {
                return;
            }
        }

        if($type === Transaction::CHARGEBACK)
        {
            // A chargeback is recorded once, and again only when the gateway total has grown
            if($order->get_meta(self::CHARGEBACK_META) && ($new === null || $new <= 0))
            {
                if($total !== null)
                {
                    $this->saveReversalTotal($order_id, $total);
                }

                return;
            }

            $order->update_meta_data(self::CHARGEBACK_META, (string) $sale->getPayment()->getPaynetId());

            if($total !== null)
            {
                $order->update_meta_data(self::REVERSAL_TOTAL_META, number_format($total / 100, 2, '.', ''));
            }

            $order->save();

            $reversal               = $this->newGatewayReversal($sale, $type, $response);

            try
            {
                $this->saveTransaction($reversal);
            }
            catch (\Exception $exception)
            {
                $this->error($order_id.': Chargeback transaction is not saved: '.$exception->getMessage());
            }

            $this->debug($order_id.': Chargeback confirmed by the gateway');
            $this->onReversal($reversal);
            return;
        }

        // The total is not known: recorded with a note only
        if($total === null)
        {
            $reversal               = $this->newGatewayReversal($sale, $type, $response);
            $this->saveTransaction($reversal);
            $this->onReversal($reversal);
            return;
        }

        // Nothing new: a repeated notification
        if($new <= 0)
        {
            $this->saveReversalTotal($order_id, $total);
            return;
        }

        $reversal                   = $this->newGatewayReversal($sale, $type, $response);
        $this->saveTransaction($reversal);
        $this->debug($order_id.": Reversal confirmed by the gateway {$reversal->getTransactionId()}");
        $this->recordGatewayRefund($order_id, $new, $total);
    }

    /**
     * A reversal made outside the shop becomes a refund of the order
     *
     * @param int $order_id
     * @param int $cents        The amount that is new for the order
     * @param int $total_cents  The refund total of the gateway
     */
    protected function recordGatewayRefund($order_id, $cents, $total_cents)
    {
        $order                      = wc_get_order($order_id);
        $remaining                  = (int) round(((float) $order->get_total() - (float) $order->get_total_refunded()) * 100);
        $amount                     = min($cents, $remaining);
        $refund                     = null;

        if($amount > 0)
        {
            // Recorded in the order only: no request is sent to the gateway
            $refund                 = wc_create_refund
            ([
                'order_id'          => $order_id,
                'amount'            => number_format($amount / 100, 2, '.', ''),
                'reason'            => __('Payment reversal', 'paynet-easy-gateway'),
                'refund_payment'    => false
            ]);
        }

        // Stored at once: a repeated notification does not create the refund again
        $this->saveReversalTotal($order_id, $total_cents);

        $order                      = wc_get_order($order_id);
        $note                       = __('Payment reversal', 'paynet-easy-gateway') . ': '
                                    . number_format($cents / 100, 2, '.', '') . ' ' . $order->get_currency();

        if($refund instanceof \WC_Order_Refund && $amount === $cents)
        {
            $order->add_order_note($note);
            return;
        }

        $order->add_order_note
        (
            $note . '. ' . __('The refund is not recorded in the order in full: check the refunds of the order.', 'paynet-easy-gateway')
        );

        // The whole order is refunded by the gateway
        if($total_cents >= (int) round((float) $order->get_total() * 100) && !$order->has_status('refunded'))
        {
            $order->update_status('refunded', __('Payment reversal', 'paynet-easy-gateway'));
        }
    }

    /**
     * @param Transaction $transaction
     * @param Response    $response
     *
     * @return bool
     */
    public function isReversalConfirmed(Transaction $transaction, Response $response)
    {
        $total                      = self::reversalTotalCents($response);

        // Only a refund request of the shop that is in progress can be confirmed
        if($this->refund_expected === null)
        {
            return false;
        }

        // After a request without an answer only the exact total shows this refund
        if($this->refund_no_answer)
        {
            return $total !== null && $total === $this->refund_expected;
        }

        if($total !== null)
        {
            return $total >= $this->refund_expected;
        }

        // The answer is about the request of this refund
        $serial                     = isset($response['by-request-sn']) && is_scalar($response['by-request-sn'])
                                    ? trim((string) $response['by-request-sn']) : '';

        if($serial !== '' && $this->refund_serial !== '')
        {
            return $serial === $this->refund_serial;
        }

        // Without the total: only the first refund of the order cannot be taken for an earlier one
        return $this->refund_first;
    }

    /**
     * A refund recorded in WooCommerce while its result was not known is declined
     * by the gateway: the refund is removed from the order.
     *
     * @param Transaction $transaction
     */
    public function onReversalDeclined(Transaction $transaction)
    {
        // A refund request of the shop: WooCommerce does not record a declined refund
        if($this->refund_by_shop || $transaction->getTransactionId() === null)
        {
            return;
        }

        $order                      = empty($transaction->getOrderId()) ? null : wc_get_order($transaction->getOrderId());

        if(empty($order))
        {
            return;
        }

        $meta_key                   = '_paynet_refund_'.$transaction->getTransactionId();
        $refund_data                = $order->get_meta($meta_key);

        // Only a refund recorded with an unknown result
        if(!is_array($refund_data) || !isset($refund_data['amount']))
        {
            return;
        }

        $cents                      = (int) round((float) $refund_data['amount'] * 100);
        $removed                    = false;

        // The newest refund of the declined amount (refunds are listed newest first)
        foreach($order->get_refunds() as $refund)
        {
            if((int) round((float) $refund->get_amount() * 100) === $cents)
            {
                $refund_id          = $refund->get_id();
                $refund->delete(true);
                do_action('woocommerce_refund_deleted', $refund_id, $order->get_id());
                $removed            = true;
                break;
            }
        }

        // The refunded totals of the order are read again
        if($removed && class_exists('WC_Cache_Helper') && method_exists('WC_Cache_Helper', 'invalidate_cache_group'))
        {
            \WC_Cache_Helper::invalidate_cache_group('orders');
        }

        $order                      = wc_get_order($order->get_id());
        $order->delete_meta_data($meta_key);

        if(!$removed)
        {
            $order->add_order_note
            (
                __('The refund was declined by the payment gateway', 'paynet-easy-gateway') . ': '
                . wc_format_decimal($refund_data['amount'], 2) . ' ' . $order->get_currency() . '. '
                . __('No matching refund found in the order: check the refunds of the order.', 'paynet-easy-gateway')
            );
            $order->save();
            return;
        }

        $order->add_order_note
        (
            __('The refund was declined by the payment gateway', 'paynet-easy-gateway') . ': '
            . wc_format_decimal($refund_data['amount'], 2) . ' ' . $order->get_currency() . '. '
            . __('The refund has been removed from the order.', 'paynet-easy-gateway')
        );

        // The order became refunded by this refund only: its previous status is restored
        if($order->has_status('refunded') && !empty($refund_data['status']) && $refund_data['status'] !== 'refunded'
           && (int) round((float) $order->get_total_refunded() * 100) < (int) round((float) $order->get_total() * 100))
        {
            $order->update_status($refund_data['status'], __('The refund was declined by the payment gateway', 'paynet-easy-gateway'));
            return;
        }

        $order->save();
    }

    public function notice($message)
    {
        return $this->logger->notice(self::maskLogText($message));
    }
    
    public function debug($message)
    {
        return $this->logger->debug(self::maskLogText($message));
    }
    
    public function error($message)
    {
        return $this->logger->error(self::maskLogText($message));
    }

    /**
     * Log text without card data: quoted field values and long digit runs are masked.
     *
     * @param mixed $message
     * @return string
     */
    /**
     * Request parameters of the URL and the form: cookies are not request data.
     *
     * @return array
     */
    public static function requestData()
    {
        return array_merge($_GET, $_POST);
    }

    public static function maskLogText($message)
    {
        $text = is_scalar($message) ? (string) $message : '';
        $text = preg_replace("/Value '[^']*'/", "Value '***'", $text);
        $text = preg_replace('/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/', '***', $text);

        return $text;
    }
    
    /**
     * Define credit card data
     *
     * @return array
     *
     * @throws \Exception
     */
    protected function defineCreditCard()
    {
        $properties                 =
        [
            'card_printed_name',
            'credit_card_number',
            'expire_month',
            'expire_year',
            'cvv2'
        ];
        
        $data                       = [];
        
        foreach ($properties as $property)
        {
            // Card data comes only with the checkout form (POST), never from the URL or cookies
            $value                  = isset($_POST[$property]) ? wp_unslash($_POST[$property]) : null;

            if(empty($value) || !is_scalar($value))
            {
                throw new \Exception('Error: '.$property.' is undefined');
            }
            
            $data[$property]        = self::normalizeCardField($property, $value);
        }
        
        return $data;
    }
    
    /**
     * @param \WC_Order $order
     *
     * @return string
     */
    protected function defineOrderTotal(\WC_Order $order)
    {
        $total                      = $order->get_total();
        
        $total                      = number_format($total, 2, '.', '');
        
        return $total;
    }
    
    /**
     * @param \WC_Order $order
     *
     * @return string
     * @throws \Exception
     */
    protected function generateOrderDescription(\WC_Order $order)
    {
        $order_items                = $order->get_items(['line_item', 'fee', 'shipping']);
        
        if(is_wp_error($order_items))
        {
            throw new \Exception('generateOrderDescription error');
        }
        
        $result                     = [];
        
        foreach($order_items as $item)
        {
            if($item instanceof \WC_Order_Item_Product)
            {
                $id                 = $item->get_variation_id();
                
                if(empty($id))
                {
                    $id             = $item->get_product_id();
                }
                
                // template for info
                // #item_id item_name (quantity): price
                $result[]               = "#$id {$item->get_name()} ({$item->get_quantity()}): {$item->get_total()}";
            }
            else if ($item instanceof \WC_Order_Item_Fee)
            {
                // template for info
                // type: name = amount
                $result[]               = "{$item->get_type()}: {$item->get_name()}, amount: {$item->get_amount()}, total: {$item->get_total()}, tax: {$item->get_total_tax()}";
            }
            else if ($item instanceof \WC_Order_Item_Coupon)
            {
                // template for info
                // type: name = amount
                $result[]               = "{$item->get_type()}: {$item->get_code()}, discount: {$item->get_discount()}, tax: {$item->get_discount_tax()}";
            }
        }
        
        $result                     = implode("\n", $result);
        
        return $result;
    }
    
    /**
     * @param \WC_Order $order
     *
     * @return string
     * @throws \Exception
     */
    protected function generateMerchantData(\WC_Order $order)
    {
        $order_items                = $order->get_items(['line_item', 'fee', 'shipping']);
        
        if(is_wp_error($order_items))
        {
            throw new \Exception('error');
        }
        
        $result                     = [];
        
        foreach($order_items as $item)
        {
            if($item instanceof \WC_Order_Item_Product)
            {
                $id                 = $item->get_variation_id();
                
                if(empty($id))
                {
                    $id             = $item->get_product_id();
                }
                
                $result[]               =
                    [
                        'type'          => $item->get_type(),
                        'id'            => $id,
                        'name'          => $item->get_name(),
                        'quantity'      => $item->get_quantity()
                    ];
            }
            else if ($item instanceof \WC_Order_Item_Fee)
            {
                $result[]               =
                    [
                        'type'              => $item->get_type(),
                        'name'              => $item->get_name(),
                        'amount'            => $item->get_amount(),
                        'total'             => $item->get_total(),
                        'tax'               => $item->get_total_tax()
                    ];
            }
            else if ($item instanceof \WC_Order_Item_Coupon)
            {
                $result[]               =
                    [
                        'type'              => $item->get_type(),
                        'name'              => $item->get_name(),
                        'code'              => $item->get_code(),
                        'amount'            => $item->get_discount(),
                        'tax'               => $item->get_discount_tax()
                    ];
            }
            else
            {
                $result[]               = "{$item->get_name()}: {$item->get_name()}";
                $result[]               =
                    [
                        'type'              => $item->get_type(),
                        'name'              => $item->get_name()
                    ];
            }
        }
        
        $result                     = json_encode($result, JSON_PRETTY_PRINT);
        
        return $result;
    }
    
    /**
     * Define a payment method: sale or form
     *
     * @param       string      $order_id
     * @return      string
     */
    public function defineIntegrationMethod($order_id = null)
    {
        if(!empty($this->settings['integration_method']))
        {
            return $this->settings['integration_method'];
        }
        
        // default payment method
        return 'sale';
    }
    
    /**
     * @param string|int|null $order_id  The order of the transaction: its customer return URL carries the return token
     *
     * @return QueryConfig
     */
    public function getQueryConfig($order_id = null)
    {
        /**
         * Merchant account endpoint, issued on connection
         */
        $end_point                  = $this->getEndPoint();
        $end_point_group            = $this->getEndPointGroup();
        
        $config                     =
            [
                /**
                 * Merchant login, issued on connection
                 */
                'login'                 => $this->getPaynetLogin(),
                /**
                 * Merchant key for signing requests, issued on connection
                 */
                'signing_key'           => $this->getMerchantControl(),
                /**
                 * URL the customer is redirected to after the request
                 */
                'redirect_url'          => $this->getRedirectUrl($order_id),
                /**
                 * URL the customer is redirected to after the request
                 */
                'callback_url'          => $this->getCallbackUrl(),
                /**
                 * Library mode: sandbox, production
                 */
                'gateway_mode'          => $this->getGatewayMode(),
                /**
                 * PaynetEasy gateway URL for the sandbox mode
                 */
                'gateway_url_sandbox'   => $this->settings['gateway_url_sandbox'] ?? null,
                /**
                 * PaynetEasy gateway URL for the production mode
                 */
                'gateway_url_production' => $this->settings['gateway_url'] ?? ''
            ];
        
        if(!empty($end_point_group))
        {
            $config['end_point_group']  = $end_point_group;
        }
        else
        {
            $config['end_point']        = $end_point;
        }
        
        return new QueryConfig($config);
    }
    
    /**
     * @return string
     */
    public function getEndPoint()
    {
        $result                     = $this->isSandboxMode() ?
            $this->settings['sandbox_end_point'] : $this->settings['end_point'];
        
        return $result ?? $this->settings['end_point'];
    }
    
    /**
     * @return string
     */
    public function getEndPointGroup()
    {
        $result                     = $this->isSandboxMode() ?
            $this->settings['sandbox_end_point_group'] : $this->settings['end_point_group'];
        
        return $result ?? $this->settings['end_point_group'];
    }
    
    /**
     * @return string
     */
    public function getPaynetLogin()
    {
        $result                     = $this->isSandboxMode() ?
                                    $this->settings['sandbox_login'] : $this->settings['login'];
        
        return $result ?? $this->settings['login'];
    }
    
    /**
     * @return string
     */
    public function getMerchantControl()
    {
        $result                     = $this->isSandboxMode() ?
                                    $this->settings['sandbox_merchant_control'] : $this->settings['merchant_control'];
        
        return $result ?? $this->settings['merchant_control'];
    }
    
    /**
     * Customer return URL. With the order it names the order and carries its return token:
     * the return of the customer is recognized without the session cookie and without the
     * gateway signature.
     *
     * @param string|int|null $order_id
     *
     * @return string
     */
    public function getRedirectUrl($order_id = null)
    {
        $params                     = ['wc-api' => $this->plugin_id.'_redirect', 't' => time()];
        $token                      = $this->returnToken($order_id);

        if($token !== '')
        {
            $params[self::RETURN_ORDER] = trim((string) $order_id);
            $params[self::RETURN_TOKEN] = $token;
        }
        
        $params                     = array_merge
        (
            $params,
            $this->payment_strategy->getPaymentUrlParameter(PaymentStrategy::ACTION_REDIRECT)
        );
        
        return add_query_arg($params, home_url('/'));
    }
    
    public function getCallbackUrl()
    {
        $params                     = ['wc-api' => $this->plugin_id.'_callback', 't' => time()];
    
        $params                     = array_merge
        (
            $params,
            $this->payment_strategy->getPaymentUrlParameter(PaymentStrategy::ACTION_CALLBACK)
        );
        
        return add_query_arg($params, home_url('/'));
    }
    
    /**
     * @param   string      $transaction_id
     * @param   array       $ex_params
     * @param   array|null  $reference      A prepared progressReference(), NULL to make it here
     * @return  string
     */
    public function getProcessPageUrl($transaction_id, array $ex_params = [], ?array $reference = null)
    {
        $ex_params[PAYNET_EASY_PAGE]    = 1;
        // time
        $ex_params['t']                 = time();
        
        $ex_params                      = array_merge
        (
            $ex_params,
            $this->payment_strategy->getPaymentUrlParameter(PaymentStrategy::ACTION_STATUS),
            // The page follows this transaction, not whatever the session holds
            $reference !== null ? $reference : $this->progressReference($transaction_id)
        );
        
        return add_query_arg($ex_params, home_url('/'));
    }

    /**
     * Signature of the progress page reference: bound to the transaction and to the key
     * of its order, which only the customer of the order (and the shop) knows
     *
     * @param string $transaction_id
     * @param string $order_key
     *
     * @return string
     */
    protected static function progressSignature($transaction_id, $order_key)
    {
        return hash_hmac('sha256', 'payneteasy-progress|'.$transaction_id.'|'.$order_key, wp_salt('auth'));
    }

    /**
     * Signed reference of the progress page to the transaction, empty when it cannot be made
     *
     * @param mixed $transaction_id
     *
     * @return array
     */
    public function progressReference($transaction_id)
    {
        $transaction_id             = is_scalar($transaction_id) ? trim((string) $transaction_id) : '';

        if(!preg_match('/^[1-9][0-9]{0,18}$/', $transaction_id))
        {
            return [];
        }

        try
        {
            $transaction            = $this->findTransactionById($transaction_id);
            $order                  = empty($transaction->getOrderId()) ? null : wc_get_order($transaction->getOrderId());
            $order_key              = $order ? (string) $order->get_order_key() : '';
        }
        catch (\Throwable $exception)
        {
            return [];
        }

        if($order_key === '')
        {
            return [];
        }

        return
        [
            self::PROGRESS_TRANSACTION  => $transaction_id,
            self::PROGRESS_SIGNATURE    => self::progressSignature($transaction_id, $order_key),
        ];
    }

    /**
     * The transaction named by the progress page URL
     *
     * @return string|null|false  The transaction id; NULL when the URL names none; FALSE when the reference is not valid
     */
    protected function requestedProgressTransaction()
    {
        $request                    = self::requestData();

        if(!isset($request[self::PROGRESS_TRANSACTION]) && !isset($request[self::PROGRESS_SIGNATURE]))
        {
            return null;
        }

        $transaction_id             = isset($request[self::PROGRESS_TRANSACTION]) && is_scalar($request[self::PROGRESS_TRANSACTION])
                                    ? trim((string) $request[self::PROGRESS_TRANSACTION]) : '';
        $signature                  = isset($request[self::PROGRESS_SIGNATURE]) && is_scalar($request[self::PROGRESS_SIGNATURE])
                                    ? strtolower(trim((string) $request[self::PROGRESS_SIGNATURE])) : '';

        if(!preg_match('/^[1-9][0-9]{0,18}$/', $transaction_id) || !preg_match('/^[0-9a-f]{64}$/', $signature))
        {
            return false;
        }

        try
        {
            $transaction            = $this->findTransactionById($transaction_id);
            $order                  = empty($transaction->getOrderId()) ? null : wc_get_order($transaction->getOrderId());
            $order_key              = $order ? (string) $order->get_order_key() : '';
        }
        catch (\Exception $exception)
        {
            return false;
        }

        if($order_key === '' || $transaction->isReversal()
           || !hash_equals(self::progressSignature($transaction_id, $order_key), $signature))
        {
            return false;
        }

        return $transaction_id;
    }
    
    public function isSandboxMode()
    {
        return !empty($this->settings['test_mode']) && $this->settings['test_mode'] === 'yes';
    }
    
    public function getGatewayMode()
    {
        return $this->isSandboxMode() ? QueryConfig::GATEWAY_MODE_SANDBOX : QueryConfig::GATEWAY_MODE_PRODUCTION;
    }
    
    /**
     * @param string $status
     *
     * @return string
     */
    public function translateStatus($status)
    {
        switch ($status)
        {
            case 'approved':        return __('approved', 'paynet-easy-gateway');
            case 'declined':        return __('declined', 'paynet-easy-gateway');
            case 'error':           return __('error', 'paynet-easy-gateway');
            case 'filtered':        return __('filtered', 'paynet-easy-gateway');
            case 'processing':      return __('processing', 'paynet-easy-gateway');
            case 'unknown':         return __('unknown', 'paynet-easy-gateway');
            
            default: return $status;
        }
    }
    
    /**
     * @param array $filters
     *
     * @return string
     */
    protected function filtersToSql(array $filters)
    {
        if(empty($filters))
        {
            return '';
        }
        
        $sql                        = [];
        
        foreach ($filters as $field => $filter)
        {
            if(is_array($filter))
            {
                $values             = [];
                
                foreach ($filter as $item)
                {
                    $values[]       = "'".esc_sql($item)."'";
                }
                
                if(count($values) > 0)
                {
                    $sql[]          = "`$field` IN (".implode(',', $values).")";
                }
            }
            else
            {
                $filter             = esc_sql($filter);
                $sql[]              = "`$field` = '$filter'";
            }
        }
        
        if(empty($sql))
        {
            return '';
        }
        
        return implode(' AND ', $sql);
    }
    
}