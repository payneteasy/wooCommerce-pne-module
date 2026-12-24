<?php
namespace PaynetEasy\PaynetEasyApi\Strategies;

use PaynetEasy\PaynetEasyApi\PaymentData\Payment;
use PaynetEasy\PaynetEasyApi\Exception\PaynetException;
use PaynetEasy\PaynetEasyApi\Exception\RequestException;
use PaynetEasy\PaynetEasyApi\Exception\ResponseException;
use PaynetEasy\PaynetEasyApi\Exception\ValidationException;
use PaynetEasy\PaynetEasyApi\Exception\StatusNotConfirmedException;
use PaynetEasy\PaynetEasyApi\Exception\PaynetIdUndefined;
use PaynetEasy\PaynetEasyApi\Exception\TransactionHasWrongState;
use PaynetEasy\PaynetEasyApi\Exception\TransactionNotFoundByPaynetId;
use PaynetEasy\PaynetEasyApi\PaymentProcessor;
use PaynetEasy\PaynetEasyApi\Transport\CallbackResponse;
use PaynetEasy\PaynetEasyApi\Transport\Response;

/**
 * Class PaymentStrategy
 * @package PaynetEasy\PaynetEasyApi\Strategies
 */
class PaymentStrategy
{
    /**
     * TRUE if the transaction already had its result before this request
     *
     * @var bool
     */
    protected $isFinished = false;

    /**
     * Update current status
     */
    const ACTION_STATUS             = 'status';
    /**
     * Redirect from Paynet
     */
    const ACTION_REDIRECT           = 'redirect';
    /**
     * Callback from Paynet
     */
    const ACTION_CALLBACK           = 'callback';
    /**
     * Action parameter
     */
    const PAYNET_PARAMETER          = 'action';
    /**
     * Seconds a direct sale without an answer waits for the callback
     */
    const UNKNOWN_RESULT_LIFETIME   = 1800;
    /**
     * Error text of a sale closed after that time
     */
    const UNKNOWN_RESULT_EXPIRED    = 'The result of the sale was not received in time';
    
    /**
     * @var string
     */
    protected $action;
    /**
     * @var Transaction
     */
    protected $transaction;
    /**
     * @var CallbackResponse
     */
    protected $callback;
    /**
     * @var string
     */
    protected $orderId;
    /**
     * @var Response
     */
    protected $response;
    
    /**
     * @var IntegrationInterface
     */
    protected $integration;

    /**
     * TRUE only for the gateway callback and the customer return entry points:
     * other pages ignore the callback and redirect actions of the request
     *
     * @var bool
     */
    protected $gatewayActions = false;

    /**
     * TRUE while the status of a started transaction is asked
     *
     * @var bool
     */
    protected $statusQuery = false;

    /**
     * TRUE if the last execute() failed while handling a callback signed by the gateway
     *
     * @var bool
     */
    protected $signedCallbackFailure = false;

    /**
     * The last gateway answer seen by the payment processor
     *
     * @var Response|null
     */
    protected $lastResponse;

    /**
     * Id of the direct sale attempt stored before its request was sent, NULL when none
     *
     * @var int|string|null
     */
    protected $storedAttemptId;

    /**
     * TRUE if the stored attempt was removed because its request certainly did not leave
     *
     * @var bool
     */
    protected $attemptRemoved = false;

    /**
     * TRUE if the last execute() failed to start a sale: the request did not leave,
     * or the gateway refused it without creating a payment
     *
     * @var bool
     */
    protected $notStarted = false;

    /**
     * Ids of the attempts for which the lookup by the order number found a sale that does
     * not match, in this request (also when the mark could not be stored)
     *
     * @var array
     */
    protected $unmatchedLostSales = [];

    /**
     * HTTP answers that refuse the request before the gateway processes it:
     * the payment was certainly not started
     */
    const HTTP_REFUSAL_CODES        = [301, 307, 308, 401, 403, 404, 405, 411, 413, 414, 429];

    public function __construct(?IntegrationInterface $integration = null)
    {
        if($integration !== null)
        {
            $this->assignIntegration($integration);
        }
    }
    
    public function assignIntegration(IntegrationInterface $integration)
    {
        $this->integration          = $integration;
        
        return $this;
    }
    
    public function assignTransaction(Transaction $transaction)
    {
        $this->transaction          = $transaction;
        
        return $this;
    }
    
    public function assignOrderId($orderId)
    {
        $this->orderId              = $orderId;
        
        return $this;
    }
    
    public function getTransaction()
    {
        return $this->transaction;
    }
    
    /**
     * Allows the callback and redirect actions of the request: only the gateway
     * callback and the customer return entry points call it.
     *
     * @param bool $allow
     *
     * @return $this
     */
    public function acceptGatewayActions($allow = true)
    {
        $this->gatewayActions       = (bool) $allow;
        return $this;
    }

    public function getPaymentUrlParameter($action)
    {
        return [self::PAYNET_PARAMETER => $action];
    }
    
    public function getPaymentParameter()
    {
        $request                    = \PaynetEasy\WoocommerceGateway\WCIntegration::requestData();

        if(empty($request[self::PAYNET_PARAMETER]) || !is_scalar($request[self::PAYNET_PARAMETER]))
        {
            return null;
        }
        
        return (string) $request[self::PAYNET_PARAMETER];
    }
    
    /**
     * TRUE if the last execute() failed on a callback signed by the gateway for the
     * order of the transaction: the callback was not handled and has to come again
     *
     * @return bool
     */
    public function isSignedCallbackFailure()
    {
        return $this->signedCallbackFailure;
    }

    /**
     * TRUE if the transaction already had its result before this request
     *
     * @return bool
     */
    public function isFinished()
    {
        return $this->isFinished;
    }

    /**
     * TRUE if the last execute() failed to start a sale: the request did not leave or
     * got no gateway answer that names a payment (nothing was charged by this request
     * unless it is kept as a sale without an answer)
     *
     * @return bool
     */
    public function isNotStarted()
    {
        return $this->notStarted;
    }

    public function getResponse()
    {
        if($this->callback instanceof CallbackResponse)
        {
            return $this->callback;
        }
        
        return $this->response;
    }

    /**
     * @throws \Exception
     */
    public function execute()
    {
        $this->statusQuery          = false;
        $this->lastResponse         = null;
        $this->signedCallbackFailure = false;
        $this->storedAttemptId      = null;
        $this->attemptRemoved       = false;
        $this->notStarted           = false;

        try
        {
            $this->detectPaynetCallback();
            $this->defineCurrentTransaction();
            $this->processing();

            if($this->isFinished)
            {
                // The transaction already has its result: nothing changes
                $this->integration->debug($this->orderId.": Transaction {$this->transaction->getTransactionId()} is already done, order not changed");
            }
            elseif($this->transaction->isReversal())
            {
                $this->handleReversalTransaction();
            }
            else
            {
                $this->handleTransaction();
            }
        }
        catch (\Exception $exception)
        {
            // The gateway did not answer a request about a payment it already knows:
            // nothing is known about the result, the transaction stays as it is
            // and its status is asked again later.
            if($this->isResultUnknown($exception))
            {
                // The library may have marked the transaction as failed while
                // checking the answer: it stays as it was before the request
                if($this->statusQuery)
                {
                    $this->transaction->setStatus(Transaction::STATUS_PROCESSING);
                }

                $this->integration->error
                (
                    $this->orderId.": No answer from the gateway for transaction {$this->transaction->getTransactionId()}"
                    .', its status will be asked again: '.$exception->getMessage()
                );
                return;
            }

            // A direct sale without an answer may have been charged: the attempt is
            // kept as processing, so no second sale is sent for the order
            if($this->isSaleWithoutAnswer($exception))
            {
                $this->transaction->setStatus(Transaction::STATUS_PROCESSING);
                $this->transaction->setState(Transaction::STATE_PROCESSING);
                $this->transaction->setErrors($exception);
                $this->integration->saveTransaction($this->transaction);
                $this->integration->error
                (
                    $this->orderId.": No answer from the gateway for the sale of transaction {$this->transaction->getTransactionId()}"
                    .', it waits for the callback: '.$exception->getMessage()
                );
                $this->integration->onUnknownResult($this->transaction);
                return;
            }

            // A refund request without an answer may have been made: nothing is recorded
            // as declined, the caller asks the gateway for the result
            if($this->isReversalWithoutAnswer($exception))
            {
                $this->transaction->setStatus(Transaction::STATUS_PROCESSING);
                $this->transaction->setState(Transaction::STATE_PROCESSING);
                $this->transaction->setErrors($exception);
                $this->integration->saveTransaction($this->transaction);
                $this->integration->error
                (
                    $this->orderId.": No answer from the gateway for the refund of transaction {$this->transaction->getTransactionId()}: "
                    .$exception->getMessage()
                );
                return;
            }

            // Kept before the transaction is closed: a sale that was not started is not
            // noted as declined
            $this->notStarted       = $this->isStartWithoutAnswer();

            // A direct sale whose request certainly did not leave is not an attempt
            $this->removeUnsentAttempt($exception);

            // Kept before the transaction is removed: a signed callback that could not be
            // handled is answered so that the gateway sends it again
            $this->signedCallbackFailure = $this->action === self::ACTION_CALLBACK && $this->isSignedReturn();

            $this->handleException($exception);
            // remove components
            $this->response         = null;
            $this->transaction      = null;

            throw $exception;
        }
        
        $this->outResponse();
    }
    
    protected function detectPaynetCallback()
    {
        $this->action               = $this->getPaymentParameter();
        $this->callback             = null;

        // A callback or redirect sent to another page (checkout, progress page,
        // refund) is not a gateway notification: it is ignored there
        if(!$this->gatewayActions
           && in_array($this->action, [self::ACTION_CALLBACK, self::ACTION_REDIRECT], true))
        {
            $this->action           = null;
        }
        
        switch($this->action)
        {
            case self::ACTION_REDIRECT:
            {
                $this->callback     = new CallbackResponse(\PaynetEasy\WoocommerceGateway\WCIntegration::requestData());
                break;
            }
            case self::ACTION_CALLBACK:
            {
                $this->callback     = new CallbackResponse(\PaynetEasy\WoocommerceGateway\WCIntegration::requestData());
                break;
            }
        }
    }
    
    /**
     * @throws PaynetIdUndefined
     * @throws TransactionNotFoundByPaynetId
     */
    protected function defineCurrentTransaction()
    {
        // For reversal
        if($this->callback instanceof CallbackResponse && $this->callback->isReversal())
        {
            $this->integration->debug("Detect reversal callback");
            
            // If current transaction has same type with callback
            // nothing to do
            if($this->transaction !== null && $this->transaction->getTransactionType() === $this->callback->getType())
            {
                return;
            }
    
            $paynetId               = $this->callback->getPaymentPaynetId();
            $orderId                = $this->callback->getPaymentClientId();
    
            $this->integration->debug("Detect reversal callback with paynet_id = $paynetId and order_id = $orderId");
    
            $this->transaction      = $this->integration->findTransactionByPaynetId($paynetId);
            
            // A reversal is recorded only for a payment known to the shop
            if($this->transaction === null)
            {
                throw new TransactionNotFoundByPaynetId($paynetId);
            }
            
            return;
        }
        
        // When transaction already exists return
        if($this->transaction !== null)
        {
            // The progress page of a sale without an answer: the sale is looked up by the order number
            if(!($this->callback instanceof CallbackResponse) && $this->transaction->isWithoutAnswer())
            {
                $this->lookupLostSale($this->transaction);
            }

            return;
        }
        
        if($this->callback instanceof CallbackResponse)
        {
            $paynetId               = $this->callback->getPaymentPaynetId();
            
            if(empty($paynetId))
            {
                throw new PaynetIdUndefined($paynetId);
            }
            
            $this->transaction      = $this->integration->findTransactionByPaynetId($paynetId);
            
            if($this->transaction === null && $this->action === self::ACTION_CALLBACK)
            {
                $this->transaction  = $this->findSaleWithoutAnswer($paynetId);
            }
            
            if($this->transaction === null)
            {
                throw new TransactionNotFoundByPaynetId($paynetId);
            }
            
            return;
        }
        
        // restore transaction by order: the open sale of the order is used again
        if($this->orderId !== null)
        {
            $this->transaction      = $this->integration->findTransactionByOrderId($this->orderId, [
                'transaction_type'  => Transaction::SALE,
                'state'             => [Transaction::STATE_NEW, Transaction::STATE_PROCESSING],
            ]);
    
            // A sale without an answer: the gateway is asked for it by the order number first;
            // a sale found there is attached and its status is asked below as usual
            if($this->transaction !== null && $this->transaction->isWithoutAnswer())
            {
                $this->lookupLostSale($this->transaction);
            }

            // A sale without an answer keeps the order only for a limited time
            if($this->transaction !== null && $this->isUnknownResultExpired($this->transaction))
            {
                $this->closeExpiredSale($this->transaction);
                $this->transaction  = null;
            }

            if($this->transaction !== null)
            {
                return;
            }
        }
        
        $this->transaction          = $this->integration->newTransaction($this->orderId);
    }
    
    /**
     * TRUE if a direct sale without an answer has waited for the callback long enough
     *
     * @param Transaction $transaction
     *
     * @return bool
     */
    protected function isUnknownResultExpired(Transaction $transaction)
    {
        if(!$transaction->isWithoutAnswer())
        {
            return false;
        }

        // The gateway has a sale of this order number that did not match the attempt:
        // the merchant decides, the attempt is not closed by the time limit
        if(isset($this->unmatchedLostSales[(string) $transaction->getTransactionId()]))
        {
            return false;
        }

        if(method_exists($this->integration, 'hasUnmatchedLostSale'))
        {
            try
            {
                if($this->integration->hasUnmatchedLostSale($transaction))
                {
                    return false;
                }
            }
            catch (\Throwable $exception)
            {
                // The mark could not be read: it may be there, the attempt keeps waiting
                $this->integration->error($transaction->getOrderId().": The mark of an unmatched sale of transaction {$transaction->getTransactionId()} was not read ("
                    .get_class($exception).'), the attempt keeps waiting');
                return false;
            }
        }

        $createdAt                  = (int) $transaction->getCreatedAt();

        // Unknown creation time: the attempt is older than this version
        return $createdAt <= 0 || time() - $createdAt >= self::UNKNOWN_RESULT_LIFETIME;
    }

    /**
     * Closes a direct sale whose result was not received: the order may be paid again
     *
     * @param Transaction $transaction
     */
    protected function closeExpiredSale(Transaction $transaction)
    {
        $transaction->setStatus(Transaction::STATUS_ERROR);
        $transaction->setState(Transaction::STATE_DONE);
        $transaction->setErrors(self::UNKNOWN_RESULT_EXPIRED);
        $this->integration->saveTransaction($transaction);
        $this->integration->debug($transaction->getOrderId().": Transaction {$transaction->getTransactionId()} got no result in time and is closed");
        $this->integration->onUnknownResultExpired($transaction);
    }

    /**
     * Asks the gateway for the sale of the order by the order number (a status request without
     * the paynet id) for a direct sale without an answer. Attaches the paynet id of a sale of this
     * order that the shop does not know yet, of the amount and currency of the sale sent, a sale
     * operation created around the time of the transaction. Any other answer changes nothing: the
     * transaction waits as before. A transaction without its creation time (an older version) is
     * never attached.
     *
     * @param Transaction $transaction
     */
    protected function lookupLostSale(Transaction $transaction)
    {
        $before                     = $transaction->getPayment();

        try
        {
            $this->findLostSale($transaction);
        }
        catch (\Exception $exception)
        {
            // The sale stays without an answer: a failure here must not close it
            $this->integration->error($transaction->getOrderId().': The sale found by the order number was not attached ('.get_class($exception).')');
            $transaction->setPayment($before !== null ? $before : new Payment(['client_id' => $transaction->getOrderId()]));
        }
    }

    /**
     * @see lookupLostSale()
     *
     * @param Transaction $transaction
     */
    protected function findLostSale(Transaction $transaction)
    {
        $orderId                    = trim((string) $transaction->getOrderId());
        $since                      = (int) $transaction->getCreatedAt();
        $integration                = $this->integration;

        if($orderId === '' || $since <= 0 || !method_exists($integration, 'getSaleTerms'))
        {
            return;
        }

        $config                     = $transaction->getQueryConfig();

        try
        {
            $request                = new \PaynetEasy\PaynetEasyApi\Transport\Request
            ([
                'login'             => $config->getLogin(),
                'client_orderid'    => $orderId,
            ]);
            $request
                ->setApiMethod('status')
                ->setEndPoint($config->getEndPoint())
                ->setEndPointGroup($config->getEndPointGroup())
                ->setGatewayUrl($config->getGatewayUrl())
                ->setSignature(sha1($config->getLogin().$orderId.$config->getSigningKey()));

            $response               = $this->createPaymentProcessor()->makeRequest($request);
        }
        catch (\Exception $exception)
        {
            $this->integration->error($orderId.': The sale was not looked up by the order number ('.get_class($exception).')');
            return;
        }

        $field                      = function ($name) use ($response)
        {
            return $response !== null && isset($response[$name]) && is_scalar($response[$name]) ? trim((string) $response[$name]) : '';
        };
        $paynetId                   = $field('paynet-order-id');

        if($field('type') !== 'status-response' || $field('merchant-order-id') !== $orderId || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetId))
        {
            if($field('merchant-order-id') === $orderId && !($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND'))
            {
                // Only the code of the answer goes to the log
                $this->integration->error($orderId.': The sale was not found by the order number: '
                    .(preg_match('/^[a-z-]{1,20}$/', $field('status')) ? $field('status') : '?').' '
                    .(preg_match('/^[A-Z_]{1,64}$/', $field('error-message')) ? $field('error-message') : ''));
            }
            return;
        }

        if($this->integration->findTransactionByPaynetId($paynetId) !== null)
        {
            return;
        }

        // A payment already held as not matching is never attached
        $held                       = $this->isUnmatchedSale($transaction, $paynetId);

        if($held === null)
        {
            // Not known: nothing is attached or held, the attempt waits as before
            return;
        }

        // The same order number may belong to another shop on the endpoint or to an old database:
        // only the sale of the amount and currency the transaction sent, created around its time,
        // is taken (the gateway gives the time with its zone)
        $reasons                    = $held ? ['recorded as not matching'] : $this->lostSaleMismatchReasons($transaction, $field);

        // The answer lacks a compared field: not known, the attempt waits as before
        if($reasons === null)
        {
            $this->integration->error($orderId.": The payment {$paynetId} found by the order number can not be compared with transaction "
                .$transaction->getTransactionId().' (fields missing in the answer), not attached');
            return;
        }

        if(!empty($reasons))
        {
            $this->integration->error($orderId.": The payment {$paynetId} found by the order number is not the sale of transaction "
                .$transaction->getTransactionId().' ('.implode(', ', $reasons).'), not attached');

            // Kept in this request even if it is not stored: the next lookup holds it again
            $this->holdUnmatchedSale($transaction, $paynetId, $reasons);
            return;
        }

        $transaction->setPayment(new Payment(['client_id' => $orderId, 'paynet_id' => $paynetId]));
        $this->integration->saveTransaction($transaction);
        $this->integration->debug($orderId.": Paynet id {$paynetId} found by the order number is attached to transaction {$transaction->getTransactionId()}");

        if(method_exists($integration, 'onLostSaleFound'))
        {
            // The id is saved: a failed order note does not undo it
            try
            {
                $integration->onLostSaleFound($transaction);
            }
            catch (\Exception $exception)
            {
                $this->integration->error($orderId.': The order note about the found sale was not added ('.get_class($exception).')');
            }
        }
    }

    /**
     * What does not match between a sale found in the gateway (fields of its status answer)
     * and the direct sale the transaction sent: the amount and currency of the sale, the
     * operation and the time of the request (the gateway gives the time with its zone).
     * The same order number may belong to another shop on the endpoint or to an old database.
     *
     * An answer without one of the compared fields (or with one that cannot be read) is not
     * conclusive: NULL, nothing is attached or held. Only fields that are present and differ
     * make a mismatch. The shop's own data that is missing (the amount of the sale sent, the
     * time of an attempt of an older version) is a mismatch: such a sale can never be checked.
     *
     * @param Transaction $transaction
     * @param callable    $field        Field of the status answer as a trimmed string
     *
     * @return array|null  Empty when the sale is the sale of the transaction, NULL when not known
     */
    protected function lostSaleMismatchReasons(Transaction $transaction, callable $field)
    {
        $created                    = $field('transaction-date') === '' ? false : strtotime($field('transaction-date'));

        if(!is_numeric($field('amount')) || $field('currency') === '' || $field('transaction-type') === '' || !$created)
        {
            return null;
        }

        $integration                = $this->integration;
        $since                      = (int) $transaction->getCreatedAt();
        $terms                      = method_exists($integration, 'getSaleTerms') ? $integration->getSaleTerms($transaction) : null;
        $reasons                    = [];

        if(!is_array($terms))
        {
            $reasons[]              = 'the amount of the sale sent is not known';
        }
        else
        {
            if((int) round((float) $field('amount') * 100) !== (int) round((float) $terms['amount'] * 100))
            {
                $reasons[]          = 'amount';
            }

            if(strtoupper($field('currency')) !== strtoupper((string) $terms['currency']))
            {
                $reasons[]          = 'currency';
            }
        }

        if(strtolower($field('transaction-type')) !== 'sale')
        {
            $reasons[]              = 'operation';
        }

        // Without the time of the request (an older version) no sale is taken
        if($since <= 0 || $created < $since - 600 || $created > $since + 3600)
        {
            $reasons[]              = 'time';
        }

        return $reasons;
    }

    /**
     * A sale of the order number that does not match the attempt is left to the merchant:
     * the attempt keeps waiting (in this request even if the mark is not stored), the
     * merchant gets a note once per payment
     *
     * @param Transaction $transaction
     * @param string      $paynetId
     * @param array       $reasons
     *
     * @return \Throwable|null  The failure when the hold was not stored
     */
    protected function holdUnmatchedSale(Transaction $transaction, $paynetId, array $reasons)
    {
        $this->unmatchedLostSales[(string) $transaction->getTransactionId()][(string) $paynetId] = true;

        if(!method_exists($this->integration, 'onUnmatchedLostSale'))
        {
            return null;
        }

        try
        {
            // Stores the hold; a note that fails is tried again by the integration itself
            $this->integration->onUnmatchedLostSale($transaction, $paynetId, $reasons);
        }
        catch (\Throwable $exception)
        {
            $this->integration->error($transaction->getOrderId().': The mark of the unmatched sale is not stored ('.get_class($exception).')');
            return $exception;
        }

        return null;
    }

    /**
     * TRUE if the paynet id is recorded as a sale of the order number that does not match the attempt
     *
     * @param Transaction $transaction
     * @param string      $paynetId
     *
     * @return bool|null  NULL when the records could not be read
     */
    protected function isUnmatchedSale(Transaction $transaction, $paynetId)
    {
        if(isset($this->unmatchedLostSales[(string) $transaction->getTransactionId()][(string) $paynetId]))
        {
            return true;
        }

        if(!method_exists($this->integration, 'isUnmatchedLostSale'))
        {
            return false;
        }

        try
        {
            return (bool) $this->integration->isUnmatchedLostSale($transaction, $paynetId);
        }
        catch (\Throwable $exception)
        {
            // Not known: the caller neither attaches nor holds the payment
            $this->integration->error($transaction->getOrderId().': The marks of unmatched sales were not read ('.get_class($exception).')');
            return null;
        }
    }

    /**
     * The direct sale of the callback order that got no answer from the gateway.
     * The paynet id of a callback signed by the gateway is attached to it only
     * when the gateway status answer names the same order and paynet id.
     *
     * @param string $paynetId
     *
     * @return Transaction|null
     */
    protected function findSaleWithoutAnswer($paynetId)
    {
        $orderId                    = trim((string) $this->callback->getPaymentClientId());
        $paynetId                   = trim((string) $paynetId);

        if($orderId === '' || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetId))
        {
            return null;
        }

        $transaction                = $this->integration->findTransactionByOrderId($orderId, [
            'transaction_type'      => Transaction::SALE,
            'integration_method'    => Transaction::METHOD_INLINE,
            'state'                 => Transaction::STATE_PROCESSING,
            'paynet_order_id'       => 0,
        ]);

        // A late callback: the newest attempt closed without a result
        if($transaction === null)
        {
            $transaction            = $this->integration->findTransactionByOrderId($orderId, [
                'transaction_type'  => Transaction::SALE,
                'integration_method' => Transaction::METHOD_INLINE,
                'state'             => Transaction::STATE_DONE,
                'status'            => Transaction::STATUS_ERROR,
                'paynet_order_id'   => 0,
                'errors'            => json_encode([self::UNKNOWN_RESULT_EXPIRED]),
            ]);

            if($transaction !== null && !in_array(self::UNKNOWN_RESULT_EXPIRED, (array) $transaction->getErrors(), true))
            {
                $transaction        = null;
            }
        }

        if($transaction === null
           || (string) $transaction->getOrderId() !== $orderId
           || ($transaction->getPayment() !== null && !empty($transaction->getPayment()->getPaynetId())))
        {
            return null;
        }

        $this->transaction          = $transaction;
        $signed                     = $this->isSignedReturn();
        $this->transaction          = null;

        if(!$signed)
        {
            return null;
        }

        try
        {
            $probe                  = $this->integration->newTransaction($orderId, false);
            $probe->setPayment(new Payment(['client_id' => $orderId, 'paynet_id' => $paynetId]));

            // The answer of this request only is checked when it fails
            $this->lastResponse     = null;
            $response               = $this->createPaymentProcessor()->executeQuery('status', $probe);
        }
        catch (\Exception $exception)
        {
            $this->integration->error($orderId.': The paynet id of the callback is not confirmed by the gateway: '.$exception->getMessage());

            // The answer names another order or payment (the library checks both ids):
            // the callback is not about this attempt, as below
            if($this->isOtherPaymentAnswer($exception, $orderId, $paynetId))
            {
                return null;
            }

            $response               = $this->finalAnswerAbout($orderId, $paynetId);

            // The status of the notified payment could not be read (no answer, an answer that
            // cannot be read, an error answer that names no payment): the callback has to come again
            if($response === null)
            {
                throw new ValidationException('Payment status was not confirmed by the gateway: '.$exception->getMessage(), 0, $exception);
            }

            // A final answer about a reversal or chargeback of the payment: it is not a result of
            // the sale. An approved one gets one merchant note, the order is not changed
            $type                   = strtolower(trim((string) (isset($response['transaction-type']) && is_scalar($response['transaction-type']) ? $response['transaction-type'] : '')));

            if(in_array($type, [Transaction::REVERSAL, Transaction::CHARGEBACK], true))
            {
                if($response->getStatus() === 'approved' && method_exists($this->integration, 'onUnattachedReversal'))
                {
                    try
                    {
                        $this->integration->onUnattachedReversal($orderId, $paynetId, $type);
                    }
                    catch (\Exception $noteException)
                    {
                        // The note was not written: the callback has to come again
                        throw new ValidationException('The note about the reversal was not added: '.$noteException->getMessage(), 0, $noteException);
                    }
                }

                $this->integration->debug($orderId.": The payment {$paynetId} of the callback has a {$type} ({$response->getStatus()}), order not changed");
                return null;
            }
        }

        $field                      = function ($name) use ($response)
        {
            return $response !== null && isset($response[$name]) && is_scalar($response[$name]) ? trim((string) $response[$name]) : '';
        };

        // A final decline of the notified sale: no money was taken. It is handled as the decline
        // of the attempt it matches; when it matches no single attempt nothing is recorded
        $declined                   = in_array(strtolower($field('status')), ['declined', 'filtered', 'error'], true);

        // An answer without the order number or the payment id says nothing about the payment
        if($field('merchant-order-id') === '' || $field('paynet-order-id') === '')
        {
            $this->integration->error($orderId.': The status answer for the paynet id of the callback names no order or payment');

            throw new ValidationException('Payment status was not confirmed by the gateway: no order or payment id',
                0, new ResponseException('The status answer names no order or payment'));
        }

        // The gateway names another order or payment: the callback is not about this attempt
        if($field('merchant-order-id') !== $orderId || $field('paynet-order-id') !== $paynetId)
        {
            $this->integration->error($orderId.': The paynet id of the callback is not confirmed by the gateway');
            return null;
        }

        // The same checks as for a sale found by the order number, against every attempt of the
        // order without an answer (closed ones after the time limit included): the payment is
        // attached to the only attempt it matches. No match: the newest attempt keeps waiting
        // with a hold and the merchant gets a note. Not conclusive: the callback comes again
        try
        {
            $candidates             = method_exists($this->integration, 'findSaleAttemptsWithoutAnswer')
                                    ? $this->integration->findSaleAttemptsWithoutAnswer($orderId) : [];
        }
        catch (\Exception $exception)
        {
            // The attempts could not be read: the callback has to come again
            throw new ValidationException('The attempts of the order were not read: '.$exception->getMessage(), 0, $exception);
        }

        $candidates                 = is_array($candidates) ? $candidates : [];
        $known                      = [];

        foreach($candidates as $candidate)
        {
            $known[(string) $candidate->getTransactionId()] = true;
        }

        if(!isset($known[(string) $transaction->getTransactionId()]))
        {
            $candidates[]           = $transaction;
        }

        $matches                    = [];
        $reasons                    = [];

        foreach($candidates as $candidate)
        {
            if((string) $candidate->getOrderId() !== $orderId
               || ($candidate->getPayment() !== null && !empty($candidate->getPayment()->getPaynetId())))
            {
                continue;
            }

            $held                   = $this->isUnmatchedSale($candidate, $paynetId);

            // The records could not be read: the callback has to come again
            if($held === null)
            {
                throw new ValidationException('The marks of unmatched sales were not read', 0,
                    new ResponseException('The marks of unmatched sales were not read'));
            }

            try
            {
                $candidateReasons   = $held ? ['recorded as not matching'] : $this->lostSaleMismatchReasons($candidate, $field);
            }
            catch (\Exception $exception)
            {
                // The order or its sale data could not be read: the callback has to come again
                throw new ValidationException('The sale data of the order was not read: '.$exception->getMessage(), 0, $exception);
            }

            // A decline that can not be compared: nothing is recorded, no money was taken
            if($candidateReasons === null && $declined)
            {
                $this->integration->error($orderId.": The declined payment {$paynetId} of the callback can not be compared with the attempts, nothing recorded");
                return null;
            }

            // The answer lacks a compared field: nothing is recorded, the callback comes again
            if($candidateReasons === null)
            {
                $this->integration->error($orderId.": The payment {$paynetId} of the callback can not be compared with the attempts (fields missing in the answer)");

                throw new ValidationException('Payment status was not confirmed by the gateway: fields missing', 0,
                    new ResponseException('The status answer lacks the amount, currency, operation or date'));
            }

            if(empty($candidateReasons))
            {
                $matches[]          = $candidate;
            }
            elseif((string) $candidate->getTransactionId() === (string) $transaction->getTransactionId())
            {
                $reasons            = $candidateReasons;
            }
        }

        // A decline that matches no single attempt: nothing is recorded, no money was taken
        if($declined && count($matches) !== 1)
        {
            $this->integration->debug($orderId.": The declined payment {$paynetId} of the callback matches ".count($matches)." attempts, nothing recorded");
            return null;
        }

        if(count($matches) > 1)
        {
            // The payment matches several attempts: which one it belongs to is not known. The newest
            // of them is held, the merchant gets one note with the payment and the attempts
            usort($matches, function ($a, $b)
            {
                return (int) $b->getTransactionId() - (int) $a->getTransactionId();
            });

            $ids                    = array_map(function ($match)
            {
                return (string) $match->getTransactionId();
            }, $matches);

            $transaction            = $matches[0];
            $reasons                = ['it matches several attempts (transaction_id '.implode(', ', $ids).'), the shop can not tell which one'];
        }
        elseif(count($matches) === 1)
        {
            $transaction            = $matches[0];
            $reasons                = [];
        }
        elseif(empty($reasons))
        {
            $reasons[]              = 'no attempt matches';
        }

        if(!empty($reasons))
        {
            $this->integration->error($orderId.": The payment {$paynetId} of the callback is not the sale of transaction "
                .$transaction->getTransactionId().' ('.implode(', ', $reasons).'), not attached');

            $failure                = $this->holdUnmatchedSale($transaction, $paynetId, $reasons);

            // The hold was not stored: the callback has to come again
            if($failure !== null)
            {
                throw new ValidationException('The unmatched sale of the callback was not held: '.$failure->getMessage(), 0,
                    $failure instanceof \Exception ? $failure : new ResponseException(get_class($failure)));
            }

            // An attempt closed after the time limit is open again with an unknown result:
            // no new sale and no automatic cancellation while the merchant checks the payment
            if($transaction->getState() === Transaction::STATE_DONE)
            {
                $transaction->setStatus(Transaction::STATUS_PROCESSING);
                $transaction->setState(Transaction::STATE_PROCESSING);
                $transaction->setErrors([]);

                try
                {
                    $this->integration->saveTransaction($transaction);
                }
                catch (\Exception $exception)
                {
                    throw new ValidationException('The attempt of the unmatched sale was not reopened: '.$exception->getMessage(), 0, $exception);
                }

                $this->integration->debug($orderId.": Transaction {$transaction->getTransactionId()} is open again: the payment {$paynetId} of the callback does not match it");
            }

            return null;
        }

        $transaction->setPayment(new Payment(['client_id' => $orderId, 'paynet_id' => $paynetId]));

        // An attempt closed without a result is processed again by this callback
        if($transaction->getState() === Transaction::STATE_DONE)
        {
            $transaction->setStatus(Transaction::STATUS_PROCESSING);
            $transaction->setState(Transaction::STATE_PROCESSING);
            $transaction->setErrors([]);
        }

        try
        {
            $this->integration->saveTransaction($transaction);
        }
        catch (\Exception $exception)
        {
            // Not recorded: the callback has to come again
            $this->integration->error($orderId.": Paynet id {$paynetId} is not attached to transaction {$transaction->getTransactionId()}: ".$exception->getMessage());

            throw new ValidationException('The paynet id of the callback was not saved: '.$exception->getMessage(), 0, $exception);
        }

        $this->integration->debug($orderId.": Paynet id {$paynetId} attached to transaction {$transaction->getTransactionId()}");

        return $transaction;
    }

    /**
     * The last gateway answer when it names the order and the payment and carries a final
     * status (approved, declined, filtered, error): the status of the payment is known even
     * though the library did not accept the answer
     *
     * @param string $orderId
     * @param string $paynetId
     *
     * @return Response|null
     */
    protected function finalAnswerAbout($orderId, $paynetId)
    {
        $response                   = $this->lastResponse;

        if(!$response instanceof Response
           || trim((string) $response->getPaymentClientId()) !== (string) $orderId
           || trim((string) $response->getPaymentPaynetId()) !== (string) $paynetId
           || !in_array($response->getStatus(), ['approved', 'declined', 'filtered', 'error'], true))
        {
            return null;
        }

        return $response;
    }

    /**
     * TRUE if the status request failed because the gateway answer names another order
     * or another payment than the one asked about (a definite answer, not a failure)
     *
     * @param \Exception $exception
     * @param string     $orderId
     * @param string     $paynetId
     *
     * @return bool
     */
    protected function isOtherPaymentAnswer(\Exception $exception, $orderId, $paynetId)
    {
        if(!$exception instanceof ValidationException || !$this->lastResponse instanceof Response)
        {
            return false;
        }

        $answerOrderId              = trim((string) $this->lastResponse->getPaymentClientId());
        $answerPaynetId             = trim((string) $this->lastResponse->getPaymentPaynetId());

        return ($answerOrderId !== '' && $answerOrderId !== (string) $orderId)
            || ($answerPaynetId !== '' && $answerPaynetId !== (string) $paynetId);
    }

    /**
     * @return Transaction
     *
     * @throws PaynetException
     */
    public function createReversalTransaction()
    {
        if($this->orderId === null)
        {
            throw new PaynetException('The orderId must be defined for Reversal');
        }
        
        $this->transaction          = $this->integration->newTransaction($this->orderId, false);
        $this->transaction->setTransactionType(Transaction::REVERSAL);
        $this->transaction->setOperation(Transaction::REVERSAL);
        
        return $this->transaction;
    }
    
    /**
     * @throws TransactionHasWrongState
     */
    protected function processing()
    {
        $paymentProcessor           = $this->createPaymentProcessor();
    
        // check transaction inside callback
        if($this->callback instanceof CallbackResponse && $this->transaction->getState() === Transaction::STATE_NEW)
        {
            throw new TransactionHasWrongState
            (
                Transaction::STATE_NEW,
                'A transaction cannot have a NEW state while the callback from the server is handled'
            );
        }
    
        // A finished sale transaction keeps its result: a repeated or late callback,
        // customer return or request of the progress page must not run the order
        // handlers again or send the sale again.
        // The callback type is not signed: a reversal or chargeback callback never
        // runs the sale handlers of a sale transaction.
        if(!$this->transaction->isReversal()
           && ($this->transaction->getState() === Transaction::STATE_DONE
               || (($this->action === self::ACTION_CALLBACK || $this->action === self::ACTION_REDIRECT)
                   && $this->callback instanceof CallbackResponse && $this->callback->isReversal())))
        {
            // The stored result leads the customer to the order page: only a return
            // signed by the gateway for this very order may get it.
            if($this->action === self::ACTION_REDIRECT && !$this->isSignedReturn())
            {
                throw new ValidationException('Invalid callback control code');
            }

            // A late approval of a sale closed as declined is processed like a first
            // callback: the gateway has to confirm it by its status answer
            if($this->isLateApproval())
            {
                $status             = $this->transaction->getStatus();

                $this->integration->debug($this->orderId.": Late approval for transaction {$this->transaction->getTransactionId()}");
                $this->transaction->setStatus(Transaction::STATUS_PROCESSING);
                $this->transaction->setState(Transaction::STATE_PROCESSING);

                try
                {
                    $this->response = $this->processVerifiedCallback($paymentProcessor, false);
                }
                catch (\Exception $exception)
                {
                    // Not confirmed: the stored result stays
                    $this->transaction->setStatus($status);
                    $this->transaction->setState(Transaction::STATE_DONE);

                    throw $exception;
                }

                if($this->response === null || !$this->transaction->isApproved())
                {
                    $this->transaction->setStatus($status);
                    $this->transaction->setState(Transaction::STATE_DONE);
                    $this->response = $this->transaction->getResponse();
                    $this->isFinished = true;
                    return;
                }

                $this->transaction->setErrors([]);
                $this->transaction->setResponse($this->response);
                return;
            }

            // The gateway reports a reversal or chargeback of this sale. Nothing from
            // the callback is used: the gateway is asked what happened to the sale.
            // Only a notification signed by the gateway for this order makes the shop ask
            if($this->action === self::ACTION_CALLBACK
               && $this->callback instanceof CallbackResponse && $this->callback->isReversal()
               && $this->isSignedReturn())
            {
                $this->recordReversalFromGateway($paymentProcessor);
            }

            $this->response     = $this->transaction->getResponse();
            $this->isFinished   = true;
            return;
        }

        if($this->action === self::ACTION_CALLBACK)
        {
            $this->integration->debug($this->orderId.": Detect callback for transaction {$this->transaction->getTransactionId()}");

            // The client keeps the status answer that confirms the callback: the library does
            // not pass it on when it refuses it
            $client             = null;

            try
            {
                $client         = new TrackedGatewayClient();
                $paymentProcessor->setGatewayClient($client);
            }
            catch (\Throwable $error)
            {
                $client         = null;
            }

            try
            {
                $this->response = $this->processVerifiedCallback($paymentProcessor, false);
            }
            catch (\Exception $exception)
            {
                $type           = $this->nonPaymentApprovalType($exception, $client);

                if($type === null || !method_exists($this->integration, 'onNonPaymentApproval'))
                {
                    throw $exception;
                }

                // The gateway confirms an approved operation after the payment (a cancel, void,
                // refund or chargeback): it is never a payment. The merchant gets one note, the
                // order and the transaction are not changed, the callback needs no repeat
                $paynetId       = (string) $this->transaction->getPayment()->getPaynetId();

                try
                {
                    $this->integration->onNonPaymentApproval($this->transaction->getOrderId(), $paynetId, $type, 'approved');
                }
                catch (\Exception $noteException)
                {
                    // The note was not written: the callback has to come again
                    throw new ValidationException('The note about the '.$type.' was not added: '.$noteException->getMessage(), 0, $noteException);
                }

                $this->integration->debug($this->orderId.": The status answer for the callback of transaction {$this->transaction->getTransactionId()}"
                    ." is an approved {$type}, not a payment: order not changed");

                $this->transaction->setStatus(Transaction::STATUS_PROCESSING);
                $this->response = $this->transaction->getResponse();
                $this->isFinished = true;
                return;
            }
        }
        elseif ($this->action === self::ACTION_REDIRECT)
        {
            $this->integration->debug($this->orderId.": Detect redirect for transaction {$this->transaction->getTransactionId()}");

            // The redirect data is not verified here: keep the stored result
            if(!$this->transaction->isProcessing())
            {
                $this->response     = $this->transaction->getResponse();
                $this->isFinished   = true;
                return;
            }

            $this->response     = $this->processVerifiedCallback($paymentProcessor, true);
            
            if($this->response !== null) {
                // mark transaction is done
                $this->transaction->stop();
            }
        }
        elseif ($this->transaction->isProcessing()
                && ($this->transaction->getPayment() === null || empty($this->transaction->getPayment()->getPaynetId())))
        {
            // A sale without an answer has no paynet id to ask about: it waits for the callback
            $this->integration->debug($this->orderId.": Transaction {$this->transaction->getTransactionId()} waits for the callback");
        }
        elseif ($this->transaction->isProcessing())
        {
            $this->integration->debug($this->orderId.": Update status for transaction {$this->transaction->getTransactionId()}");
            $this->statusQuery  = true;
            // The status of a refund is the answer about a reversal, not about a payment
            $this->response     = $paymentProcessor->executeQuery($this->transaction->isReversal() ? 'reversal-status' : 'status', $this->transaction);
        }
        elseif ($this->transaction->isReversal())
        {
            // start reversal
            $this->integration->debug($this->orderId.": Start reversal transaction {$this->transaction->getTransactionId()}");
            $this->response     = $paymentProcessor->executeQuery('return', $this->transaction);
        }
        else
        {
            // No new sale while an attempt of the order may be paid and has no answer
            if($this->takeUnresolvedAttempt())
            {
                return;
            }

            $this->integration->debug($this->orderId.": Start process transaction {$this->transaction->getTransactionId()}");
            $this->storeSaleAttempt();
            $this->response     = $this->executeSale($paymentProcessor);
        }
        
        if($this->response !== null)
        {
            $this->transaction->setResponse($this->response);
        }
    }
    
    /**
     * The operation of the status answer when the library refused to confirm a signed callback
     * only because the gateway answered with an approved operation after the payment (a cancel,
     * void, refund or chargeback) of this very payment and order. NULL for any other failure
     * (no answer, an answer that is not final or names another payment): those stay temporary.
     *
     * @param \Exception               $exception
     * @param TrackedGatewayClient|null $client     The client of the status request
     *
     * @return string|null
     */
    protected function nonPaymentApprovalType(\Exception $exception, $client)
    {
        if(!$exception instanceof StatusNotConfirmedException
           || $exception->getReason() !== StatusNotConfirmedException::REASON_MISMATCH
           || $exception->getGatewayStatus() !== 'approved'
           || !$client instanceof TrackedGatewayClient
           || $this->transaction === null
           || $this->transaction->getPayment() === null)
        {
            return null;
        }

        // Only the operation (and the money of it) differs from a payment approval
        $failed                     = $exception->getFailedFields();

        if(!in_array('transaction-type', $failed, true)
           || array_diff($failed, ['transaction-type', 'amount', 'currency']) !== [])
        {
            return null;
        }

        $response                   = $client->getLastResponse();
        $field                      = function ($name) use ($response)
        {
            return $response !== null && isset($response[$name]) && is_scalar($response[$name]) ? trim((string) $response[$name]) : '';
        };

        $type                       = strtolower($field('transaction-type'));

        if(!$response instanceof Response
           || $response->getStatus() !== 'approved'
           || $field('paynet-order-id') === ''
           || $field('paynet-order-id') !== (string) $this->transaction->getPayment()->getPaynetId()
           || $field('merchant-order-id') !== (string) $this->transaction->getOrderId()
           || !in_array($type, ['cancel', 'void', Transaction::REVERSAL, 'return', Transaction::CHARGEBACK], true))
        {
            return null;
        }

        return $type;
    }

    /**
     * TRUE if the callback, signed by the gateway, approves the sale of the current
     * transaction that was closed as declined or failed
     *
     * @return bool
     */
    protected function isLateApproval()
    {
        return $this->action === self::ACTION_CALLBACK
            && $this->callback instanceof CallbackResponse
            && !$this->callback->isReversal()
            && $this->callback->isApproved()
            && $this->transaction->getState() === Transaction::STATE_DONE
            && ($this->transaction->isDeclined() || $this->transaction->isError())
            && $this->transaction->getPayment() !== null
            && !empty($this->transaction->getPayment()->getPaynetId())
            && (string) $this->callback->getPaymentPaynetId() === (string) $this->transaction->getPayment()->getPaynetId()
            && $this->isSignedReturn();
    }

    /**
     * The amount of the callback or customer return, when present, is the amount of the sale
     *
     * @throws ValidationException
     */
    protected function validateCallbackAmount()
    {
        $amount                     = isset($this->callback['amount']) && is_scalar($this->callback['amount'])
                                    ? trim((string) $this->callback['amount']) : '';
        $expected                   = $amount === '' ? null : $this->integration->getSaleAmount($this->transaction);

        if($expected === null || !is_numeric($expected))
        {
            return;
        }

        if(!is_numeric($amount) || (int) round((float) $amount * 100) !== (int) round((float) $expected * 100))
        {
            throw new ValidationException('Callback amount does not match the amount of the sale');
        }
    }

    /**
     * Processes the callback or the customer return.
     * The library reports the status "error" as an exception even when the data
     * is signed by the gateway: such a result is final and is handled like a decline.
     *
     * @param PaymentProcessor $paymentProcessor
     * @param bool             $isCustomerReturn
     *
     * @return CallbackResponse|null
     *
     * @throws \Exception
     */
    protected function processVerifiedCallback($paymentProcessor, $isCustomerReturn)
    {
        $this->validateCallbackAmount();

        try
        {
            $response               = $isCustomerReturn
                ? $paymentProcessor->processCustomerReturn($this->callback, $this->transaction)
                : $paymentProcessor->processPaynetEasyCallback($this->callback, $this->transaction);

            // Payment details are taken from the status answer of the gateway only
            if($paymentProcessor->getConfirmedStatus() !== null)
            {
                $this->transaction->setStatusResponse($paymentProcessor->getConfirmedStatus());
            }

            return $response;
        }
        catch (\Exception $exception)
        {
            if($exception instanceof ValidationException
               || !$this->callback->isError()
               || !$this->isSignedReturn()
               || (string) $this->callback->getPaymentPaynetId() === ''
               || $this->transaction->getPayment() === null
               || (string) $this->callback->getPaymentPaynetId() !== (string) $this->transaction->getPayment()->getPaynetId())
            {
                throw $exception;
            }

            $this->integration->debug($this->orderId.": Signed status 'error' for transaction {$this->transaction->getTransactionId()}");
            $this->transaction->setStatus(Transaction::STATUS_ERROR);

            return $this->callback;
        }
    }

    /**
     * TRUE if the exception is a transport failure (timeout, no answer) of a request
     * about a payment that the gateway already knows by its paynet id.
     *
     * @param \Exception $exception
     *
     * @return bool
     */
    protected function isResultUnknown(\Exception $exception)
    {
        // A status request of a started payment or refund that failed for any reason
        // other than a gateway answer with the status "error" says nothing about the result
        if($this->statusQuery
           && !in_array($this->action, [self::ACTION_CALLBACK, self::ACTION_REDIRECT], true)
           && $this->transaction !== null
           && $this->transaction->getTransactionId() !== null
           && $this->transaction->getPayment() !== null
           && !empty($this->transaction->getPayment()->getPaynetId())
           && !($this->lastResponse instanceof Response && $this->lastResponse->getStatus() === 'error'
                && !$exception instanceof ValidationException))
        {
            return true;
        }

        if(!$exception instanceof RequestException
           || in_array($this->action, [self::ACTION_CALLBACK, self::ACTION_REDIRECT], true)
           || $this->transaction === null
           || $this->transaction->isReversal()
           || $this->transaction->getTransactionId() === null
           || $this->transaction->getState() !== Transaction::STATE_PROCESSING
           || $this->transaction->getPayment() === null)
        {
            return false;
        }

        return !empty($this->transaction->getPayment()->getPaynetId());
    }

    /**
     * TRUE if a new direct sale got no answer from the gateway after the request
     * was sent (timeout after the connection was made, broken connection, server
     * error of the gateway, answer that cannot be read).
     * FALSE when the request did not leave or the gateway answered with an error:
     * the sale is not started and the order may be paid again.
     *
     * @param \Exception $exception
     *
     * @return bool
     */
    protected function isSaleWithoutAnswer(\Exception $exception)
    {
        if($this->statusQuery
           || in_array($this->action, [self::ACTION_CALLBACK, self::ACTION_REDIRECT], true)
           || $this->transaction === null
           || $this->transaction->isReversal()
           || !$this->transaction->isInlineIntegration()
           || $this->transaction->getState() !== Transaction::STATE_NEW
           || empty($this->transaction->getOrderId())
           || $this->transaction->getPayment() === null
           || !empty($this->transaction->getPayment()->getPaynetId()))
        {
            return false;
        }

        return $this->isRequestWithoutAnswer($exception);
    }

    /**
     * TRUE if a new refund request got no answer from the gateway after it was sent
     *
     * @param \Exception $exception
     *
     * @return bool
     */
    protected function isReversalWithoutAnswer(\Exception $exception)
    {
        if($this->statusQuery
           || in_array($this->action, [self::ACTION_CALLBACK, self::ACTION_REDIRECT], true)
           || $this->transaction === null
           || !$this->transaction->isReversal()
           || $this->transaction->getState() !== Transaction::STATE_NEW
           || empty($this->transaction->getOrderId())
           || $this->transaction->getPayment() === null
           || empty($this->transaction->getPayment()->getPaynetId()))
        {
            return false;
        }

        return $this->isRequestWithoutAnswer($exception);
    }

    /**
     * TRUE if the request left and got no answer (timeout after the connection was
     * made, broken connection, server error of the gateway, answer that cannot be read)
     *
     * @param \Exception $exception
     *
     * @return bool
     */
    protected function isRequestWithoutAnswer(\Exception $exception)
    {
        if($exception instanceof RequestException)
        {
            $code                   = (int) $exception->getCode();

            // cURL error (codes below 100): the request left when the connection was ready
            // before the failure (timeout, empty reply, broken or cut answer)
            if($code > 0 && $code < 100)
            {
                return $exception->isConnected() && !in_array($code, [3, 5, 6, 7, 35, 58, 59, 60, 77], true);
            }

            // HTTP: only the answers that refuse the request before it is processed mean
            // "not sent"; any other answer (a redirect after a POST, a timeout of a proxy,
            // a server error) came after the request may have reached the gateway
            if($code >= 100)
            {
                return !in_array($code, self::HTTP_REFUSAL_CODES, true);
            }

            return $exception->isConnected();
        }

        // Empty answer
        if($exception instanceof ResponseException)
        {
            return true;
        }

        // An answer that is not a gateway error and cannot be read
        return $exception instanceof ValidationException
            && $this->lastResponse instanceof Response
            && !$this->lastResponse->isError();
    }

    /**
     * Before a new sale: an attempt of the order without an answer (waiting, or held because
     * the gateway has a sale of the order number that does not match it) may have been
     * charged. Then no sale is sent: the strategy goes on with that attempt, the customer
     * gets the "result not known" text. A held attempt closed by the time limit is open again.
     *
     * @return bool  TRUE if such an attempt is taken instead of the new sale
     *
     * @throws \Exception  The attempts could not be checked: no sale is sent
     */
    protected function takeUnresolvedAttempt()
    {
        $transaction                = $this->transaction;

        if($transaction->isReversal()
           || $transaction->getTransactionId() !== null
           || empty($transaction->getOrderId()))
        {
            return false;
        }

        // A waiting attempt is looked up by the order number and closed after the time limit
        // as on a repeated payment; then the next one is checked
        for($checked = 0; ; $checked++)
        {
            $attempt                = method_exists($this->integration, 'findUnresolvedSaleAttempt')
                                    ? $this->integration->findUnresolvedSaleAttempt($transaction->getOrderId()) : null;

            if($attempt === null)
            {
                return false;
            }

            if($checked >= 10)
            {
                throw new PaynetException('Too many attempts of the order without an answer');
            }

            if(!$attempt->isWithoutAnswer())
            {
                break;
            }

            $this->lookupLostSale($attempt);

            if(!$this->isUnknownResultExpired($attempt))
            {
                break;
            }

            $this->closeExpiredSale($attempt);
        }

        if($attempt->getState() !== Transaction::STATE_PROCESSING)
        {
            $attempt->setStatus(Transaction::STATUS_PROCESSING);
            $attempt->setState(Transaction::STATE_PROCESSING);
            $attempt->setErrors([]);
            $this->integration->saveTransaction($attempt);
        }

        $this->integration->debug($transaction->getOrderId().": No new sale: transaction {$attempt->getTransactionId()} has no answer yet");

        $this->transaction          = $attempt;
        $this->response             = null;
        $this->isFinished           = true;

        return true;
    }

    /**
     * Sends a new sale. The library handles only exceptions: an Error (a PHP failure) is turned
     * into an exception the strategy handles. Before the transport of the request was started
     * the request certainly did not leave (handled as "not sent"); after it the result is not
     * known (handled as a sale without an answer).
     *
     * @param PaymentProcessor $paymentProcessor
     *
     * @return Response|null
     *
     * @throws \Exception
     */
    protected function executeSale($paymentProcessor)
    {
        $client                     = null;

        try
        {
            $client                 = $this->createSaleGatewayClient();
            $paymentProcessor->setGatewayClient($client);

            return $paymentProcessor->executeQuery($this->transaction->definePaymentMethod(), $this->transaction);
        }
        catch (\Error $error)
        {
            if($client === null || !$client->isSendStarted())
            {
                throw new PaynetException('The sale request was not sent: '.get_class($error).': '.$error->getMessage(), 0, $error);
            }

            throw new ResponseException('The sale request failed after it was started: '.get_class($error).': '.$error->getMessage(), 0, $error);
        }
    }

    /**
     * Gateway client of a new sale. Its creation may fail (no cURL constants without the
     * extension): nothing is sent then.
     *
     * @return TrackedGatewayClient
     */
    protected function createSaleGatewayClient()
    {
        return new TrackedGatewayClient();
    }

    /**
     * Stores a new direct sale as an attempt of the order before its request is sent:
     * if the process ends during the request, the attempt stays as a sale without an
     * answer and no second sale is sent for the order. The transaction itself keeps
     * its state until the answer comes.
     */
    protected function storeSaleAttempt()
    {
        $transaction                = $this->transaction;

        if($transaction->isReversal()
           || !$transaction->isInlineIntegration()
           || $transaction->getTransactionId() !== null
           || $transaction->getState() !== Transaction::STATE_NEW
           || empty($transaction->getOrderId())
           || $transaction->getPayment() === null
           || !empty($transaction->getPayment()->getPaynetId()))
        {
            return;
        }

        $attempt                    = clone $transaction;
        $attempt->setState(Transaction::STATE_PROCESSING);
        $attempt->setStatus(Transaction::STATUS_PROCESSING);

        try
        {
            $this->integration->saveTransaction($attempt);
        }
        catch (\Error $error)
        {
            // Nothing was sent: a stored row is removed as for a request that did not leave
            throw new PaynetException('The sale attempt was not stored: '.get_class($error).': '.$error->getMessage(), 0, $error);
        }
        finally
        {
            // The row may exist even when a later step of the save failed
            if($attempt->getTransactionId() !== null)
            {
                $transaction->setTransactionId($attempt->getTransactionId());
                $this->storedAttemptId = $attempt->getTransactionId();
            }
        }
    }

    /**
     * Removes the attempt stored before the sale request when the request certainly
     * did not leave (no connection, a refusal of the request, data that could not be
     * sent): such a sale is not an attempt of the order.
     *
     * @param \Exception $exception
     */
    protected function removeUnsentAttempt(\Exception $exception)
    {
        if($this->storedAttemptId === null
           || $this->transaction === null
           || (string) $this->transaction->getTransactionId() !== (string) $this->storedAttemptId
           || $this->lastResponse !== null
           || $this->isRequestWithoutAnswer($exception)
           || !method_exists($this->integration, 'removeTransaction'))
        {
            return;
        }

        try
        {
            if($this->integration->removeTransaction($this->transaction))
            {
                $this->integration->debug($this->orderId.": Transaction {$this->storedAttemptId} is removed: its sale request did not leave");
                $this->transaction->setTransactionId(null);
                $this->storedAttemptId = null;
                $this->attemptRemoved  = true;
            }
        }
        catch (\Exception $removeException)
        {
            // The attempt is closed with the error as before
            $this->integration->error($this->orderId.": Transaction {$this->storedAttemptId} is not removed: ".$removeException->getMessage());
        }
    }

    /**
     * TRUE if the failed request was a new sale that did not start a payment: the request did
     * not leave, the gateway refused it without an answer, or answered with an error that names
     * no payment. A sale without an answer is kept as processing before this is asked.
     *
     * @return bool
     */
    protected function isStartWithoutAnswer()
    {
        if($this->statusQuery
           || in_array($this->action, [self::ACTION_CALLBACK, self::ACTION_REDIRECT], true)
           || $this->transaction === null
           || $this->transaction->isReversal()
           || $this->transaction->getState() !== Transaction::STATE_NEW)
        {
            return false;
        }

        if(!$this->lastResponse instanceof Response)
        {
            return true;
        }

        return $this->lastResponse->isError() && trim((string) $this->lastResponse->getPaymentPaynetId()) === '';
    }

    /**
     * TRUE if the customer return carries the gateway signature for the current transaction.
     *
     * @return bool
     */
    protected function isSignedReturn()
    {
        if(!$this->callback instanceof CallbackResponse || $this->transaction === null)
        {
            return false;
        }

        $clientId                   = (string) $this->callback->getPaymentClientId();
        $signingKey                 = (string) $this->transaction->getQueryConfig()->getSigningKey();

        if($signingKey === '' || $clientId === '' || $clientId !== (string) $this->transaction->getOrderId())
        {
            return false;
        }

        $expected                   = sha1
        (
            $this->callback->getStatus() .
            $this->callback->getPaymentPaynetId() .
            $clientId .
            $signingKey
        );

        return hash_equals($expected, (string) $this->callback->getControlCode());
    }

    /**
     * Records a reversal or chargeback that the gateway confirms for the sale
     * of the current transaction (started outside the shop, or a shop refund
     * whose result was not known).
     *
     * @param PaymentProcessor $paymentProcessor
     */
    protected function recordReversalFromGateway($paymentProcessor)
    {
        $sale                       = $this->transaction;

        if($sale->getState() !== Transaction::STATE_DONE || !$sale->isApproved() || $sale->getPayment() === null)
        {
            return;
        }

        $orderId                    = $sale->getOrderId();
        $paynetId                   = $sale->getPayment()->getPaynetId();

        if(empty($orderId) || empty($paynetId))
        {
            return;
        }

        try
        {
            $types                  = [Transaction::REVERSAL, Transaction::CHARGEBACK];

            // The gateway is asked what happened to the payment of the sale
            $probe                  = $this->integration->newTransaction($orderId, false);
            $probe->setTransactionType(Transaction::REVERSAL);
            $probe->setOperation(Transaction::REVERSAL);
            $probe->setPayment(new Payment(['client_id' => $orderId, 'paynet_id' => $paynetId]));

            // The answer may be a reversal or a chargeback of the sale: it is not a payment result
            $response               = $paymentProcessor->executeQuery('reversal-status', $probe);

            if($response === null)
            {
                return;
            }

            $type                   = isset($response['transaction-type']) ? strtolower(trim((string) $response['transaction-type'])) : '';

            if(!in_array($type, $types, true) || (!$response->isApproved() && !$response->isDeclined()))
            {
                $this->integration->debug($orderId.": Reversal callback is not confirmed by the gateway (type '{$type}'), order not changed");
                return;
            }

            // What is new for the order is decided by the refund total of the gateway
            $this->integration->reconcileReversal($sale, $response);
        }
        catch (\Exception $exception)
        {
            $this->integration->error('Reversal callback: '.$exception->getMessage());

            // No answer to the status request: the notification has to come again
            if($exception instanceof RequestException || $exception instanceof ResponseException)
            {
                throw new ValidationException('Reversal was not confirmed by the gateway: '.$exception->getMessage(), 0, $exception);
            }
        }
    }

    protected function handleReversalTransaction()
    {
        // Right after the return request the gateway may still answer with the
        // approved sale or with an earlier reversal: that is not the result of this one yet.
        $type                       = $this->response !== null && isset($this->response['transaction-type'])
                                    ? strtolower(trim((string) $this->response['transaction-type'])) : '';

        if($this->transaction->isApproved()
           && ($this->response === null
               || !in_array($type, ['reversal', 'chargeback'], true)
               || !$this->integration->isReversalConfirmed($this->transaction, $this->response)))
        {
            $this->transaction->setStatus(Transaction::STATUS_PROCESSING);
        }

        if($this->transaction->isDeclined() || $this->transaction->isError())
        {
            $this->transaction->setState(Transaction::STATE_DONE);
            $this->integration->debug($this->orderId.": Reversal has error {$this->transaction->getTransactionId()}");
            $this->integration->onReversalDeclined($this->transaction);
        }
        elseif($this->transaction->isApproved())
        {
            $this->transaction->setState(Transaction::STATE_DONE);
            $this->integration->debug($this->orderId.": Reversal has approved {$this->transaction->getTransactionId()}");
            $this->integration->onReversal($this->transaction);
        }
        elseif($this->transaction->isProcessing())
        {
            $this->transaction->setState(Transaction::STATE_PROCESSING);
            $this->integration->debug($this->orderId.": Reversal processing {$this->transaction->getTransactionId()}");
        }
    
        // save modifications
        $this->integration->saveTransaction($this->transaction);
    }
    
    protected function handleTransaction()
    {
        // early save transaction
        $this->integration->saveTransaction($this->transaction);

        if($this->transaction->isDeclined() || $this->transaction->isError())
        {
            $this->handleError();
        }
        elseif($this->transaction->isApproved())
        {
            // The customer return is verified by its signature: complete the order
            // here too, the server callback may come later or not at all.
            $this->handleApprove();
        }
        elseif($this->transaction->isProcessing())
        {
            $this->handleProcess();
        }
    
        // save final modifications
        $this->integration->saveTransaction($this->transaction);
    }
    
    protected function handleError()
    {
        // Done
        $this->transaction->setState(Transaction::STATE_DONE);
        $this->integration->debug($this->orderId.": Transaction has error {$this->transaction->getTransactionId()}");
        $this->integration->onError($this->transaction);
    }
    
    protected function handleApprove()
    {
        $this->transaction->setState(Transaction::STATE_DONE);
        $this->integration->debug($this->orderId.": Transaction approved {$this->transaction->getTransactionId()}");
        $this->integration->onApprove($this->transaction);
    }
    
    protected function handleProcess()
    {
        if($this->response !== null && $this->response->isShowHtmlNeeded())
        {
            // save html to transaction
            $this->transaction->setHtml($this->response->getHtml());
        }
        
        $this->transaction->setState(Transaction::STATE_PROCESSING);
        $this->integration->debug($this->orderId.": Transaction continue processing {$this->transaction->getTransactionId()}");
        $this->integration->onProcess($this->transaction);
    }
    
    protected function outResponse()
    {
    
    }
    
    protected function handleException(\Exception $exception)
    {
        // The message only: a trace may carry call arguments, card data among them
        $text                       = 'Exception: '.get_class($exception).': '.$exception->getMessage().' at '.basename($exception->getFile()).':'.$exception->getLine();

        // A failed callback or redirect (bad data, unknown transaction, gateway
        // error) says nothing about the payment: leave the transaction and order as they are.
        if(in_array($this->action, [self::ACTION_CALLBACK, self::ACTION_REDIRECT], true))
        {
            // Anyone can send a request without the gateway signature or about a payment
            // the shop does not know: it is not an error of the shop
            if($this->isSignedReturn())
            {
                $this->integration->error($text);
            }
            else
            {
                $this->integration->notice($text);
            }

            return;
        }

        $this->integration->error($text);

        // A removed attempt is not stored again
        if($this->transaction !== null && !$this->attemptRemoved)
        {
            $this->transaction->setState(Transaction::STATE_DONE);
            $this->transaction->setErrors($exception);
            $this->integration->saveTransaction($this->transaction);
        }
        
        $this->integration->onException($exception);
    }
    
    protected function createPaymentProcessor()
    {
        $payment_processor          = new PaymentProcessor();

        // The shop loads the transaction of a callback or a return without the amount and
        // checks the paid amount against the sale it stored itself; an error callback ends
        // with an exception that the strategy handles; a customer may return while the
        // payment is still processing, the strategy keeps such an order waiting
        $payment_processor->setPaymentAmountRequired(false)
                          ->setErrorCallbackThrows(true)
                          ->setCustomerReturnProcessingAllowed(true);

        // Keeps the gateway answer: an exception does not carry it
        $payment_processor->setHandler(PaymentProcessor::HANDLER_SAVE_CHANGES, function($transaction, $response = null)
        {
            $this->lastResponse     = $response;
        });
        
        return $payment_processor;
    }
}