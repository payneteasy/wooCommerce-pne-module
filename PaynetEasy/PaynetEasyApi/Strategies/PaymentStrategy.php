<?php
namespace PaynetEasy\PaynetEasyApi\Strategies;

use PaynetEasy\PaynetEasyApi\PaymentData\Payment;
use PaynetEasy\PaynetEasyApi\Exception\PaynetException;
use PaynetEasy\PaynetEasyApi\Exception\RequestException;
use PaynetEasy\PaynetEasyApi\Exception\ResponseException;
use PaynetEasy\PaynetEasyApi\Exception\ValidationException;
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

        // The same order number may belong to another shop on the endpoint or to an old database:
        // only the sale of the amount and currency the transaction sent, created around its time,
        // is taken (the gateway gives the time with its zone)
        $terms                      = $integration->getSaleTerms($transaction);
        $created                    = strtotime($field('transaction-date'));

        if(!is_array($terms) || strtolower($field('transaction-type')) !== 'sale'
           || !is_numeric($field('amount'))
           || (int) round((float) $field('amount') * 100) !== (int) round((float) $terms['amount'] * 100)
           || strtoupper($field('currency')) !== strtoupper((string) $terms['currency'])
           || !$created || $created < $since - 600 || $created > $since + 3600)
        {
            $this->integration->error($orderId.": The payment {$paynetId} found by the order number is not the sale of transaction "
                .$transaction->getTransactionId().' (operation, amount, currency or time), not attached');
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

            $response               = $this->createPaymentProcessor()->executeQuery('status', $probe);
        }
        catch (\Exception $exception)
        {
            $this->integration->error($orderId.': The paynet id of the callback is not confirmed by the gateway: '.$exception->getMessage());

            // No answer to the status request: the callback has to come again
            if($exception instanceof RequestException || $exception instanceof ResponseException)
            {
                throw new ValidationException('Payment status was not confirmed by the gateway: '.$exception->getMessage(), 0, $exception);
            }

            return null;
        }

        $field                      = function ($name) use ($response)
        {
            return $response !== null && isset($response[$name]) && is_scalar($response[$name]) ? trim((string) $response[$name]) : '';
        };

        if($field('merchant-order-id') !== $orderId || $field('paynet-order-id') !== $paynetId)
        {
            $this->integration->error($orderId.': The paynet id of the callback is not confirmed by the gateway');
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

        $this->integration->saveTransaction($transaction);
        $this->integration->debug($orderId.": Paynet id {$paynetId} attached to transaction {$transaction->getTransactionId()}");

        return $transaction;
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
            $this->response     = $this->processVerifiedCallback($paymentProcessor, false);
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
            $this->integration->debug($this->orderId.": Start process transaction {$this->transaction->getTransactionId()}");
            $this->response     = $paymentProcessor->executeQuery($this->transaction->definePaymentMethod(), $this->transaction);
        }
        
        if($this->response !== null)
        {
            $this->transaction->setResponse($this->response);
        }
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

            // HTTP: server errors
            return $code >= 500 && $code <= 599;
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
        $this->integration->error('Exception: '.get_class($exception).': '.$exception->getMessage().' at '.basename($exception->getFile()).':'.$exception->getLine());

        // A failed callback or redirect (bad data, unknown transaction, gateway
        // error) says nothing about the payment: leave the transaction and order as they are.
        if(in_array($this->action, [self::ACTION_CALLBACK, self::ACTION_REDIRECT], true))
        {
            return;
        }
        
        if($this->transaction !== null)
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