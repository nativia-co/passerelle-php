<?php

declare(strict_types=1);

namespace Nativia\Passerelle;

/**
 * Passerelle did not answer. The payment may exist all the same: call again with the same
 * `$idempotencyKey` and the same arguments, never with a new key.
 */
final class ConnectionException extends PasserelleException
{
}
