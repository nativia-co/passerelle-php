<?php

declare(strict_types=1);

namespace Nativia\Passerelle;

/** Passerelle refused the call, or something in front of it did. */
final class ApiException extends PasserelleException
{
    /**
     * @param int $status The HTTP status
     * @param ErrorType|string|null $type Null when the answer did not come from Passerelle, e.g. from a proxy
     * @param ?string $param The argument at fault, when there is one
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ErrorType|string|null $type = null,
        public readonly ?string $param = null,
        ?string $idempotencyKey = null,
    ) {
        parent::__construct($message, $idempotencyKey);
    }
}
