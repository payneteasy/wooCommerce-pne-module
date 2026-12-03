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

    /** How many times the result of a refund is asked right after the request */
    const REFUND_STATUS_RETRIES     = 5;

    /**
     * Seconds to wait for the per-order lock (longer than one gateway request)
     */
    const LOCK_TIMEOUT              = 70;

    /** @var bool A refund request of the shop is being processed */
    protected $refund_by_shop       = false;
    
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
            $this->payment_strategy->assignOrderId($order_id);
            $this->payment_strategy->execute();
        }
        finally
        {
            $this->unlockOrder($lock);
        }
        
        $transaction                = $this->payment_strategy->getTransaction();
        // save transaction id into session
        WC()->session->set(self::TRANSACTION_ID, $transaction->getTransactionId());
        
        return $transaction;
    }
    
    /**
     * @return Transaction
     * @throws \Exception
     */
    public function processPayment()
    {
        // restore transaction id
        $transaction_id             = WC()->session ? WC()->session->get(self::TRANSACTION_ID) : null;
        
        // The progress page belongs to a payment started at checkout: without it
        // nothing is done (an anonymous request must not create transactions)
        if(empty($transaction_id))
        {
            return null;
        }

        // The transaction is read under the lock: the callback may be finishing it right now
        $transaction                = $this->findTransactionById($transaction_id);

        try
        {
            $lock                   = $this->lockOrder($transaction->getOrderId());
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
     *
     * @return string|null  Lock name for unlockOrder(), NULL when there is nothing to lock
     *
     * @throws \Exception  The lock was not obtained in time
     */
    protected function lockOrder($order_id)
    {
        global $wpdb;

        if($order_id === null || $order_id === '')
        {
            return null;
        }

        // Lock names are server-wide and limited to 64 characters
        $lock                       = 'pne_'.md5(DB_NAME.$this->table.'|'.$order_id);

        if((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT)) !== '1')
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
    
    public function processCallback()
    {
        $this->notice('Detect callback link using');

        // Only a gateway notification is processed here
        if($this->payment_strategy->getPaymentParameter() !== PaymentStrategy::ACTION_CALLBACK)
        {
            $this->notice('Callback without a valid action');
            return -3;
        }

        $this->payment_strategy->acceptGatewayActions();
        
        try
        {
            $lock                   = $this->lockOrder($this->defineRequestOrderId());
        }
        catch (\Exception $exception)
        {
            // Not processed: the gateway repeats the callback
            $this->error($exception->getMessage());
            status_header(503);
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
            $transaction                = $this->payment_strategy->getTransaction();
            
            // A notification about a payment unknown to the shop changes nothing
            if($exception instanceof \PaynetEasy\PaynetEasyApi\Exception\TransactionNotFoundByPaynetId)
            {
                $this->notice($exception->getMessage());
                return -4;
            }

            if($transaction === null || empty($transaction->getOrderId()))
            {
                $this->error($exception->getMessage());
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
        $this->notice('Detect redirect link using');

        // Only a customer return from the gateway is processed here
        if($this->payment_strategy->getPaymentParameter() !== PaymentStrategy::ACTION_REDIRECT)
        {
            throw new \Exception('Redirect without a valid action');
        }

        $this->payment_strategy->acceptGatewayActions();

        // Not obtained in time: the exception goes to the caller, the result is not known from this request
        $lock                       = $this->lockOrder($this->defineRequestOrderId());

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
            'currency'              => strtoupper($order->get_currency())
        ];
        
        $transaction->setPayment(new Payment($data));
        
        // WooCommerce records the refund and the order status itself when this request succeeds
        $this->refund_by_shop       = true;

        try
        {
            // Execute query
            $this->payment_strategy->execute();
            $transaction            = $this->payment_strategy->getTransaction();

            // The gateway has only accepted the request: ask a few times for the result
            for($attempt = 0; $attempt < self::REFUND_STATUS_RETRIES && $transaction !== null && $transaction->isProcessing(); $attempt++)
            {
                sleep(1);
                $this->payment_strategy->execute();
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
    
        $transaction->setQueryConfig($this->getQueryConfig());
        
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
        $transaction->setQueryConfig($this->getQueryConfig());
        
        $transaction->setTransactionId($result['transaction_id'] ?? null);
        $transaction->setOrderId($result['order_id'] ?? null);
        $transaction->setStatus($result['status']);
        $transaction->setState($result['state']);
        $transaction->setIntegrationMethod($result['integration_method']);
        $transaction->setTransactionType($result['transaction_type']);
        $transaction->setHtml($result['html'] ?? '');
        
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
                $order->update_meta_data('_paynet_sale_'.$transaction->getTransactionId(),
                [
                    'amount'        => number_format((float) $payment->getAmount(), 2, '.', ''),
                    'currency'      => strtoupper((string) $payment->getCurrency())
                ]);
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
    
        // Complete the order once: the customer return and the callback both get here
        if($order->is_paid())
        {
            return;
        }

        $transaction_id             = $transaction->getTransactionId();
        $paynet_id                  = $transaction->getResponse()->getPaymentPaynetId();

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
    
    public function onException(\Exception $exception)
    {
        // Notices exist only for a customer session (not for REST API or cron)
        if(function_exists('wc_add_notice') && function_exists('WC') && WC()->session)
        {
            wc_add_notice(__('Error during payment processing', 'paynet-easy-gateway'), 'error');
        }
        
        // Try get order
        $transaction                = $this->payment_strategy->getTransaction();
        
        if(empty($transaction))
        {
            return;
        }

        $this->onError($transaction);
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

        if(!is_numeric($reversal_amount) || (float) $reversal_amount <= 0)
        {
            $order->add_order_note
            (
                __('Payment reversal', 'paynet-easy-gateway') . ': '
                . __('the refunded total is not known, order status not changed. Check the payment in the PaynetEasy account.', 'paynet-easy-gateway')
            );
            return;
        }

        if((int) round((float) $reversal_amount * 100) < (int) round((float) $order->get_total() * 100))
        {
            $order->add_order_note
            (
                __('Payment reversal', 'paynet-easy-gateway') . ': ' . wc_format_decimal($reversal_amount, 2)
            );
            return;
        }
    
        if($transaction->getTransactionType() === Transaction::CHARGEBACK)
        {
            $order->update_status('refunded', __('Payment chargeback', 'paynet-easy-gateway'));
        }
        else
        {
            $order->update_status('refunded', __('Payment reversal', 'paynet-easy-gateway'));
        }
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
        return $this->logger->notice($message);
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
            if(empty($_POST[$property]) || !is_scalar($_POST[$property]))
            {
                throw new \Exception('Error: '.$property.' is undefined');
            }
            
            $data[$property]        = self::normalizeCardField($property, $_POST[$property]);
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
     * @return QueryConfig
     */
    public function getQueryConfig()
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
                'redirect_url'          => $this->getRedirectUrl(),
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
    
    public function getRedirectUrl()
    {
        $params                     = ['wc-api' => $this->plugin_id.'_redirect', 't' => time()];
        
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
     * @return  string
     */
    public function getProcessPageUrl($transaction_id, array $ex_params = [])
    {
        $ex_params[PAYNET_EASY_PAGE]    = 1;
        // time
        $ex_params['t']                 = time();
        
        $ex_params                      = array_merge
        (
            $ex_params,
            $this->payment_strategy->getPaymentUrlParameter(PaymentStrategy::ACTION_STATUS)
        );
        
        return add_query_arg($ex_params, home_url('/'));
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