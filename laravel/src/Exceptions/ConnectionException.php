<?php

namespace Kivora\Laravel\Exceptions;

/** The request never got an HTTP answer (DNS, TLS, timeout). */
class ConnectionException extends KivoraException {}
