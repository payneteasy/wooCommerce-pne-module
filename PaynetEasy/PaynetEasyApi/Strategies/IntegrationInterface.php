<?php
namespace PaynetEasy\PaynetEasyApi\Strategies;

interface IntegrationInterface      extends LoggerInterface
{
    /**
     * @param int $order_id
     * @param bool $is_define_data
     *
     * @return Transaction
     */
    public function newTransaction($order_id = null, $is_define_data = true);
    public function saveTransaction(Transaction $transaction);
    public function definePaymentData(Transaction $transaction);
    
    /**
     * Returns transaction id or null
     *
     * @param $paynetId
     * @param array $filters
     *
     * @return Transaction
     */
    public function findTransactionByPaynetId($paynetId, array $filters = []);
    public function findTransactionById($transactionId);
    public function findTransactionByOrderId($orderId, array $filters = []);
    
    public function onError(Transaction $transaction);
    public function onApprove(Transaction $transaction);
    public function onProcess(Transaction $transaction);
    public function onException(\Exception $exception);
    
    public function onReversal(Transaction $transaction);

    /**
     * A refund whose result was not known is declined by the gateway
     */
    public function onReversalDeclined(Transaction $transaction);

    /**
     * A sale got no answer from the gateway: its result is not known
     */
    public function onUnknownResult(Transaction $transaction);

    /**
     * A sale without an answer got no result in time and is closed
     */
    public function onUnknownResultExpired(Transaction $transaction);

    /**
     * The gateway status answer reports a reversal or chargeback of the sale:
     * what is new for the order is recorded once
     */
    public function reconcileReversal(Transaction $sale, \PaynetEasy\PaynetEasyApi\Transport\Response $response);

    /**
     * TRUE if the approved status answer is the result of this refund
     *
     * @return bool
     */
    public function isReversalConfirmed(Transaction $transaction, \PaynetEasy\PaynetEasyApi\Transport\Response $response);

    /**
     * Amount of the sale as it was sent to the gateway, NULL when not known
     *
     * @return string|null
     */
    public function getSaleAmount(Transaction $transaction);
}