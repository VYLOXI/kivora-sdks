<?php

namespace Kivora\Laravel\Exceptions;

/** An error event, or garbage, inside a stream. */
class StreamException extends KivoraException
{
    public function __construct(string $message, public readonly ?string $errorCode = null, public readonly ?string $requestId = null)
    {
        parent::__construct($message);
    }
}
