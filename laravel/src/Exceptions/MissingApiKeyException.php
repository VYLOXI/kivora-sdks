<?php

namespace Kivora\Laravel\Exceptions;

class MissingApiKeyException extends KivoraException
{
    public function __construct()
    {
        parent::__construct('No Kivora API key. Set KIVORA_API_KEY in your .env file.');
    }
}
