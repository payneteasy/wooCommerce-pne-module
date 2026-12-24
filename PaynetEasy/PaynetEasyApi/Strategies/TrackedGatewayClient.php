<?php
namespace PaynetEasy\PaynetEasyApi\Strategies;

use PaynetEasy\PaynetEasyApi\Transport\GatewayClient;
use PaynetEasy\PaynetEasyApi\Transport\Request;
use PaynetEasy\PaynetEasyApi\Transport\Response;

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
     * The answer of the last request, NULL when it got none
     *
     * @var Response|null
     */
    protected $lastResponse = null;

    /**
     * @return bool
     */
    public function isSendStarted()
    {
        return $this->sendStarted;
    }

    /**
     * The answer of the last request: the library does not pass the status answer that
     * confirms a callback on when it refuses it
     *
     * @return Response|null
     */
    public function getLastResponse()
    {
        return $this->lastResponse;
    }

    /**
     * {@inheritdoc}
     */
    public function makeRequest(Request $request)
    {
        $this->lastResponse = null;
        $this->lastResponse = parent::makeRequest($request);

        return $this->lastResponse;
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
