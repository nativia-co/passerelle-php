<?php

declare(strict_types=1);

namespace Nativia\Passerelle;

/** Reads the webhooks Passerelle sends you. */
final class Webhook
{
    /**
     * Checks that a webhook comes from your Passerelle server, then reads it.
     *
     * The same event can arrive more than once: handle each `$event->id` once.
     *
     * @param string $payload The raw body, e.g. file_get_contents('php://input'), not decoded and encoded again
     * @param ?string $signature The `Passerelle-Signature` header
     * @param string|list<string> $secret Your webhook secret, or both while you replace one with another
     * @param int $tolerance Accepted age in seconds, so an old webhook cannot be played again
     * @throws SignatureException
     */
    public static function parse(
        string $payload,
        ?string $signature,
        #[\SensitiveParameter] string|array $secret,
        int $tolerance = 300,
    ): Event {
        $secrets = (array) $secret;
        if ($secrets === [] || in_array('', $secrets, true)) {
            throw new \InvalidArgumentException('The webhook secret is empty: anyone could sign a webhook');
        }
        preg_match('/(?:^|,)\s*t=(\d{1,12})(?:,|$)/', $signature ?? '', $time);
        preg_match_all('/(?:^|,)\s*v1=([0-9a-f]{64})/', $signature ?? '', $given);
        if ($time === [] || $given[1] === []) {
            throw new SignatureException('Missing or malformed Passerelle-Signature header');
        }
        if (abs(time() - (int) $time[1]) > $tolerance) {
            throw new SignatureException('This webhook is too old, or the clock of this server is wrong');
        }
        foreach ($secrets as $s) {
            $expected = hash_hmac('sha256', "$time[1].$payload", $s);
            foreach ($given[1] as $v1) {
                if (hash_equals($expected, $v1)) {
                    return Event::fromArray(json_decode($payload, true, flags: JSON_THROW_ON_ERROR));
                }
            }
        }
        throw new SignatureException('Wrong signature: check the webhook secret, and that the body is the raw one');
    }

    /** The `Passerelle-Signature` header Passerelle would send with this body. For your tests. */
    public static function sign(string $payload, #[\SensitiveParameter] string $secret, ?int $time = null): string
    {
        $time ??= time();

        return "t=$time,v1=" . hash_hmac('sha256', "$time.$payload", $secret);
    }
}
