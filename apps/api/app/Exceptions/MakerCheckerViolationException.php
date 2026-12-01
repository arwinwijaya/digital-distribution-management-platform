<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A maker-checker rule blocked a payment action (HTTP 403).
 *
 * It is a distinct type so the service can write the denial to the audit log AFTER the
 * surrounding transaction has rolled back: an audit row written inside that transaction
 * would be rolled back together with the denied action and the denial would vanish.
 */
class MakerCheckerViolationException extends HttpException
{
    public function __construct(
        public readonly int $paymentId,
        public readonly string $action,
        public readonly string $rule,
        string $message,
    ) {
        parent::__construct(403, $message);
    }
}
