<?php
namespace PaynetEasy\PaynetEasyApi\Exception;

use PaynetEasy\PaynetEasyApi\Util\Serialization;
use Serializable;
use Exception;

class PaynetException extends Exception implements Serializable
{
    /**
     * Serialize all object scalar properties to string
     *
     * @return      string
     */
    public function serialize()
    {
        return serialize($this->__serialize());
    }

    /**
     * Message, code, file and line (PHP 7.4+ serialization)
     *
     * @return      array
     */
    public function __serialize(): array
    {
        return array($this->message, $this->code, $this->file, $this->line);
    }

    /**
     * Restores message, code, file and line (PHP 7.4+ serialization)
     *
     * @param       array       $data       Object data
     */
    public function __unserialize(array $data): void
    {
        list($message, $code, $file, $line) = array_pad(array_values($data), 4, null);

        $this->message  = (string) $message;
        $this->code     = (int) $code;
        $this->file     = (string) $file;
        $this->line     = (int) $line;
    }

    /**
     * Unserialize object from string
     *
     * @param       string      $serialized     Object data
     */
    public function unserialize($serialized)
    {
        $this->__unserialize((array) Serialization::unserialize($serialized));
    }
}