<?php

namespace App\Services;

use Symfony\Component\HttpFoundation\Response;

/**
 * @internal Thrown inside LinkIdempotency's transaction to carry a retryable
 * response out of it, so the business change and the link_events row roll back.
 */
final class LinkRollback extends \RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('link rollback');
    }
}
