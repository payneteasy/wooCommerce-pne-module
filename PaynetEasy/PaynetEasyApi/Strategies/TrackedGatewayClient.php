<?php
namespace PaynetEasy\PaynetEasyApi\Strategies;

use PaynetEasy\PaynetEasyApi\Transport\GatewayClient;
use PaynetEasy\PaynetEasyApi\Transport\Request;

/**
 * Gateway client that tells whether the transport of a request was started:
 * a failure before it means that the request certainly did not leave
 */
class TrackedGatewayClient extends GatewayClient
{
    /**
     * TRUE once the transport of a request was started
     *
     * @var bool
     */
    protected $sendStarted = false;

    /**
     * @return bool
     */
    public function isSendStarted()
    {
        return $this->sendStarted;
    }

    /**
     * {@inheritdoc}
     */
    protected function sendRequest(Request $request)
    {
        // From here on the request may reach the gateway
        $this->sendStarted = true;

        return parent::sendRequest($request);
    }
}
