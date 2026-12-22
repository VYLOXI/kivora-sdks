<?php

namespace Kivora\Laravel\Jobs\Middleware;

use Closure;
use Kivora\Laravel\Exceptions\ApiException;
use Kivora\Laravel\Exceptions\AuthenticationException;
use Kivora\Laravel\Exceptions\BadRequestException;
use Kivora\Laravel\Exceptions\BudgetExceededException;
use Kivora\Laravel\Exceptions\ConnectionException;
use Kivora\Laravel\Exceptions\InsufficientBalanceException;
use Kivora\Laravel\Exceptions\PermissionDeniedException;
use Kivora\Laravel\Exceptions\RateLimitException;
use Kivora\Laravel\Exceptions\ServerException;

/**
 * Job middleware: wait and retry on rate limits and outages, fail at once on errors a retry cannot fix
 * (bad key, empty wallet, budget, bad request). Add it to any job that calls Kivora.
 */
final class HandlesKivoraErrors
{
    public function handle(object $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (RateLimitException|ServerException|ConnectionException $e) {
            if ($e instanceof ApiException && ! $e->shouldRetry()) {
                $job->fail($e);

                return null;
            }
            $delay = ($e instanceof ApiException ? $e->retryAfter() : null) ?? min(2 ** $job->attempts(), 60);
            $job->release((int) ceil($delay));

            return null;
        } catch (InsufficientBalanceException|BudgetExceededException|AuthenticationException|PermissionDeniedException|BadRequestException $e) {
            $job->fail($e);

            return null;
        }
    }
}
