<?php
namespace PaynetEasy\PaynetEasyApi\Strategies;

use PaynetEasy\PaynetEasyApi\PaymentData\Payment;
use PaynetEasy\PaynetEasyApi\Exception\PaynetException;
use PaynetEasy\PaynetEasyApi\Exception\RequestException;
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
    
            if($this->transaction !== null)
            {
                return;
            }
        }
        
        $this->transaction          = $this->integration->newTransaction($this->orderId);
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
            'state'                 => Transaction::STATE_PROCESSING,
        ]);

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
            $this->response     = $paymentProcessor->executeQuery('status', $this->transaction);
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
     * was sent (timeout, broken connection, server error of the gateway).
     *
     * @param \Exception $exception
     *
     * @return bool
     */
    protected function isSaleWithoutAnswer(\Exception $exception)
    {
        if(!$exception instanceof RequestException
           || $this->statusQuery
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

        $code                       = (int) $exception->getCode();

        // cURL: timeout, empty reply, send or receive failure; HTTP: server errors
        return in_array($code, [28, 52, 55, 56], true) || ($code >= 500 && $code <= 599);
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

            // Already recorded: a repeated callback changes nothing
            if($this->integration->findTransactionByOrderId($orderId, [
                'transaction_type'  => $types,
                'state'             => Transaction::STATE_DONE,
                'status'            => Transaction::STATUS_APPROVED,
            ]) !== null)
            {
                return;
            }

            // A refund of the shop that still waits for its result is finished here
            $reversal               = $this->integration->findTransactionByOrderId($orderId, [
                'transaction_type'  => $types,
                'state'             => Transaction::STATE_PROCESSING,
            ]);

            $isShopRefund           = $reversal !== null;

            if($reversal === null)
            {
                $reversal           = $this->integration->newTransaction($orderId, false);
                $reversal->setTransactionType(Transaction::REVERSAL);
                $reversal->setOperation(Transaction::REVERSAL);
                $reversal->setPayment(new Payment(['client_id' => $orderId, 'paynet_id' => $paynetId]));
            }

            $response               = $paymentProcessor->executeQuery('status', $reversal);

            if($response === null)
            {
                return;
            }

            $type                   = isset($response['transaction-type']) ? strtolower(trim((string) $response['transaction-type'])) : '';

            // A refund of the shop declined by the gateway is undone in the order
            if($isShopRefund && $response->isDeclined() && in_array($type, $types, true))
            {
                $reversal->setResponse($response);
                $reversal->setState(Transaction::STATE_DONE);
                $this->integration->saveTransaction($reversal);
                $this->integration->debug($orderId.": Reversal declined by the gateway {$reversal->getTransactionId()}");
                $this->integration->onReversalDeclined($reversal);
                return;
            }

            if(!$response->isApproved() || !in_array($type, $types, true))
            {
                $this->integration->debug($orderId.": Reversal callback is not confirmed by the gateway (type '{$type}'), order not changed");
                return;
            }

            $reversal->setTransactionType($type);
            $reversal->setOperation($type);
            $reversal->setResponse($response);
            $reversal->setState(Transaction::STATE_DONE);
            $this->integration->saveTransaction($reversal);
            $this->integration->debug($orderId.": Reversal confirmed by the gateway {$reversal->getTransactionId()}");
            $this->integration->onReversal($reversal);
        }
        catch (\Exception $exception)
        {
            $this->integration->error('Reversal callback: '.$exception->getMessage());
        }
    }

    protected function handleReversalTransaction()
    {
        // Right after the return request the gateway may still answer with the
        // approved sale: that is not the result of the reversal yet.
        $type                       = $this->response !== null && isset($this->response['transaction-type'])
                                    ? strtolower(trim((string) $this->response['transaction-type'])) : '';

        if($this->transaction->isApproved() && $type !== '' && !in_array($type, ['reversal', 'chargeback'], true))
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

        // Keeps the gateway answer: an exception does not carry it
        $payment_processor->setHandler(PaymentProcessor::HANDLER_SAVE_CHANGES, function($transaction, $response = null)
        {
            $this->lastResponse     = $response;
        });
        
        return $payment_processor;
    }
}