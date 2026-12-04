<?php
namespace PaynetEasy\PaynetEasyApi\Exception;

class RequestException extends PaynetException
{
    /**
     * TRUE if the connection to the gateway was ready and the request could leave
     *
     * @var bool
     */
    protected $connected = false;

    /**
     * @param       bool        $connected
     *
     * @return      self
     */
    public function setConnected($connected)
    {
        $this->connected = (bool) $connected;

        return $this;
    }

    /**
     * @return      bool
     */
    public function isConnected()
    {
        return $this->connected;
    }
}