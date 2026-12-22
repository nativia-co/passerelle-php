<?php

declare(strict_types=1);

namespace Nativia\Passerelle\Tests;

use Nativia\Passerelle\ApiException;
use Nativia\Passerelle\ConnectionException;
use Nativia\Passerelle\ErrorType;
use Nativia\Passerelle\EventType;
use Nativia\Passerelle\Operator;
use Nativia\Passerelle\Passerelle;
use Nativia\Passerelle\SignatureException;
use Nativia\Passerelle\Status;
use Nativia\Passerelle\Transaction;
use Nativia\Passerelle\Webhook;
use PHPUnit\Framework\TestCase;

/** The client without a server: what it sends, and what it makes of the answers. */
final class PasserelleTest extends TestCase
{
    private const PAYMENT = [
        'id' => 'pay_1', 'object' => 'payment', 'account_id' => 'acct_default', 'amount' => 15000, 'currency' => 'XAF',
        'operator' => 'mtn_momo', 'phone' => '+237670000000', 'status' => 'pending', 'failure_code' => null,
        'failure_message' => null, 'reference' => 'CMD-1042', 'description' => null, 'metadata' => [],
        'operator_reference' => null, 'payment_id' => null, 'amount_refunded' => 0, 'next_action' => null,
        'livemode' => false, 'created_at' => '2026-12-16T09:00:00.000Z', 'updated_at' => '2026-12-16T09:00:00.000Z',
        'expires_at' => '2026-12-16T09:05:00.000Z',
    ];

    /** @var list<array{string, string, array<string, string>, ?string}> */
    private array $sent = [];

    private function client(int $status, mixed $answer): Passerelle
    {
        return new Passerelle('https://pay.myshop.cm/', 'sk_test', transport: function (...$request) use ($status, $answer) {
            $this->sent[] = $request;

            return [$status, is_string($answer) ? $answer : json_encode($answer)];
        });
    }

    public function testCreatesAPayment(): void
    {
        $payment = $this->client(201, self::PAYMENT)->createPayment(
            amount: 15000,
            currency: 'XAF',
            phone: '+237670000000',
            operator: Operator::MtnMomo,
            metadata: [],
            idempotencyKey: 'CMD-1042',
        );

        [$method, $url, $headers, $body] = $this->sent[0];
        self::assertSame(['POST', 'https://pay.myshop.cm/v1/payments'], [$method, $url]);
        self::assertSame('Bearer sk_test', $headers['Authorization']);
        self::assertSame('CMD-1042', $headers['Idempotency-Key']);
        self::assertSame('{"amount":15000,"currency":"XAF","phone":"+237670000000","operator":"mtn_momo","metadata":{}}', $body);
        self::assertSame(Status::Pending, $payment->status);
        self::assertSame('2026-12-16T09:05:00+00:00', $payment->expiresAt->format(DATE_ATOM));
    }

    public function testAnEmptyRefundIsAnObjectAndIdsAreEscaped(): void
    {
        $this->client(201, self::PAYMENT)->createRefund('pay/1?');

        self::assertSame('https://pay.myshop.cm/v1/payments/pay%2F1%3F/refunds', $this->sent[0][1]);
        self::assertSame('{}', $this->sent[0][3]);
    }

    /** New operators and failure codes may come without a new /v1: an older client must keep reading its webhooks. */
    public function testKeepsValuesItDoesNotKnowAsText(): void
    {
        $payment = Transaction::fromArray(['operator' => 'new_money', 'status' => 'succeeded', 'new_field' => 1] + self::PAYMENT);

        self::assertSame('new_money', $payment->operator);
        self::assertSame(Status::Succeeded, $payment->status);
        self::assertSame(1, $payment->raw['new_field']);
    }

    public function testGivesBackTheJsonPasserelleSent(): void
    {
        $json = json_encode(['metadata' => (object) [], 'next_action' => ['type' => 'redirect', 'url' => 'https://wave.com/c/1']] + self::PAYMENT);

        self::assertSame($json, json_encode(Transaction::fromArray(json_decode($json, true))));
    }

    public function testErrorsSayWhatHappenedAndKeepTheKey(): void
    {
        $error = ['error' => ['type' => 'invalid_request', 'message' => 'amount must be positive', 'param' => 'amount']];
        try {
            $this->client(400, $error)->createPayment(0, 'XAF', '+237670000000');
            self::fail('no exception');
        } catch (ApiException $e) {
            self::assertSame([400, ErrorType::InvalidRequest, 'amount', 'amount must be positive'], [$e->status, $e->type, $e->param, $e->getMessage()]);
            self::assertSame($this->sent[0][2]['Idempotency-Key'], $e->idempotencyKey);
        }

        foreach ([[502, '<html>Bad gateway</html>'], [200, 'not json'], [500, '{"error":"text"}']] as [$status, $answer]) {
            try {
                $this->client($status, $answer)->getPayment('pay_1');
                self::fail('no exception');
            } catch (ApiException $e) {
                self::assertSame([$status, null], [$e->status, $e->type]);
            }
        }
    }

    public function testACutConnectionKeepsTheKeyToCallAgainWithoutPayingTwice(): void
    {
        $client = new Passerelle('http://127.0.0.1:1', 'sk_test');
        try {
            $client->createPayment(500, 'XAF', '+237670000000');
            self::fail('no exception');
        } catch (ConnectionException $e) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $e->idempotencyKey);
            self::assertStringNotContainsString('sk_test', (string) $e);
        }
    }

    public function testRefusesAKeyThatWouldAddAHeader(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client(201, self::PAYMENT)->createPayment(500, 'XAF', '+237670000000', idempotencyKey: "a\r\nX-Other: b");
    }

    public function testReadsASignedWebhook(): void
    {
        $body = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'payment.succeeded', 'created_at' => '2026-12-16T09:00:03.000Z', 'data' => self::PAYMENT]);
        $event = Webhook::parse($body, Webhook::sign($body, 'new'), ['old', 'new']);

        self::assertSame(['evt_1', EventType::PaymentSucceeded, 'CMD-1042'], [$event->id, $event->type, $event->data->reference]);
    }

    public function testSignsAsTheServerDoes(): void
    {
        // Written by signPayload() in packages/core/src/webhooks/signature.ts.
        self::assertSame('t=1734250000,v1=e26e29e73910180e91f409e3bf3fb5b34021c082d549e6a81859d11cd73eb925', Webhook::sign('{"id":"evt_1","note":"payé"}', 'whsec_test', 1734250000));
    }

    public function testRefusesOtherWebhooks(): void
    {
        $now = time();
        $good = Webhook::sign('{}', 'whsec', $now);
        $cases = [
            'no header' => ['{}', null],
            'malformed' => ['{}', 'v1=abc'],
            'changed body' => ['{"a":1}', $good],
            'other secret' => ['{}', Webhook::sign('{}', 'other')],
            'too old' => ['{}', Webhook::sign('{}', 'whsec', time() - 301)],
            'changed time' => ['{}', preg_replace('/t=\d+/', 't=' . ($now - 1), $good)],
        ];
        foreach ($cases as $name => [$body, $header]) {
            try {
                Webhook::parse($body, $header, 'whsec');
                self::fail("$name was accepted");
            } catch (SignatureException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheVersionIsThePackages(): void
    {
        self::assertSame(json_decode(file_get_contents(__DIR__ . '/../composer.json'), true)['version'], Passerelle::VERSION);
    }

    public function testRefusesAnEmptySecret(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Webhook::parse('{}', Webhook::sign('{}', ''), '');
    }
}
