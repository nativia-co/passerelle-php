<?php

declare(strict_types=1);

namespace Nativia\Passerelle;

/** The webhook does not come from your Passerelle server, or is too old. Answer 400 and ignore it. */
final class SignatureException extends \RuntimeException
{
}
