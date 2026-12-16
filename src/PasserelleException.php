<?php

declare(strict_types=1);

namespace Nativia\Passerelle;

/** A call that did not go through. */
abstract class PasserelleException extends \RuntimeException
{
    /**
     * @param ?string $idempotencyKey The key the call was sent with, on calls that create something.
     *   Calling again with it and the same arguments never pays twice
     */
    public function __construct(string $message, public readonly ?string $idempotencyKey = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
