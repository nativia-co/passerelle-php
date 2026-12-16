<?php

declare(strict_types=1);

namespace Nativia\Passerelle\Tests;

use Nativia\Passerelle\ApiException;
use Nativia\Passerelle\ErrorType;
use Nativia\Passerelle\FailureCode;
use Nativia\Passerelle\NextAction;
use Nativia\Passerelle\Operator;
use Nativia\Passerelle\Passerelle;
use Nativia\Passerelle\Status;
use Nativia\Passerelle\Transaction;
use Nativia\Passerelle\TransactionKind;
use PHPUnit\Framework\TestCase;

/** Every call, against a real server: `passerelle dev --delay 200`, with its address in PASSERELLE_URL. */
final class SimulatorTest extends TestCase
{
    private Passerelle $passerelle;

    protected function setUp(): void
    {
        $url = getenv('PASSERELLE_URL');
        if ($url === false) {
            self::markTestSkipped('Set PASSERELLE_URL to test against the simulator');
        }
        $this->passerelle = new Passerelle($url, getenv('PASSERELLE_API_KEY') ?: 'sk_test_passerelle');
    }

    private function settled(Transaction $tx): Transaction
    {
        $read = match ($tx->object) {
            TransactionKind::Payment => $this->passerelle->getPayment(...),
            TransactionKind::Payout => $this->passerelle->getPayout(...),
            TransactionKind::Refund => $this->passerelle->getRefund(...),
        };
        for ($i = 0; $i < 100 && $tx->status === Status::Pending; $i++) {
            usleep(100_000);
            $tx = $read($tx->id);
        }

        return $tx;
    }

    public function testAPaymentFromStartToRefund(): void
    {
        $p = $this->passerelle;
        $key = 'CMD-' . bin2hex(random_bytes(6));
        $order = ['amount' => 15000, 'currency' => 'XAF', 'phone' => '+237670000000', 'reference' => 'CMD-1042', 'metadata' => ['cart' => '7é'], 'idempotencyKey' => $key];
        $payment = $p->createPayment(...$order);
        self::assertSame([Status::Pending, Operator::MtnMomo, ['cart' => '7é']], [$payment->status, $payment->operator, $payment->metadata]);
        self::assertSame($payment->id, $p->createPayment(...$order)->id, 'the same key pays once');

        $paid = $this->settled($payment);
        self::assertSame(Status::Succeeded, $paid->status);
        self::assertSame(Status::Succeeded, $p->refreshPayment($payment->id)->status);
        self::assertSame([null, Status::Pending], [$p->listPaymentTransitions($payment->id)[0]->from, $p->listPaymentTransitions($payment->id)[0]->to]);
        self::assertContains($payment->id, array_column($p->listPayments(100), 'id'));
        self::assertStringNotContainsString('670000000', $p->getCheckout($payment->id)->phone);

        $refund = $this->settled($p->createRefund($payment->id, amount: 5000, reason: 'Article returned'));
        self::assertSame([Status::Succeeded, $payment->id, 5000], [$refund->status, $refund->paymentId, $refund->amount]);
        self::assertSame(5000, $p->getPayment($payment->id)->amountRefunded);
        self::assertSame($refund->id, $p->listPaymentRefunds($payment->id)[0]->id);
        self::assertContains($refund->id, array_column($p->listRefunds(), 'id'));
        self::assertSame($refund->id, $p->refreshRefund($refund->id)->id);
        self::assertNotEmpty($p->listRefundTransitions($refund->id));
        self::assertSame(10000, $p->createRefund($payment->id)->amount, 'without an amount, what is left');
    }

    public function testAPayout(): void
    {
        $payout = $this->settled($this->passerelle->createPayout(2000, 'XAF', '+237670000000'));
        self::assertSame([Status::Succeeded, TransactionKind::Payout], [$payout->status, $payout->object]);
        self::assertContains($payout->id, array_column($this->passerelle->listPayouts(), 'id'));
        self::assertSame($payout->id, $this->passerelle->refreshPayout($payout->id)->id);
        self::assertNotEmpty($this->passerelle->listPayoutTransitions($payout->id));
    }

    public function testFailures(): void
    {
        foreach (['0001' => FailureCode::InsufficientFunds, '0002' => FailureCode::RejectedByUser, '0006' => FailureCode::InvalidAccount] as $suffix => $code) {
            $payment = $this->settled($this->passerelle->createPayment(500, 'XAF', "+23767000$suffix"));
            self::assertSame([Status::Failed, $code], [$payment->status, $payment->failureCode]);
        }

        $try = fn (string $key) => $this->passerelle->createPayment(500, 'XAF', '+237670000006', idempotencyKey: $key)->id;
        $key = bin2hex(random_bytes(8));
        self::assertSame($try("$key-1"), $try("$key-1"), 'the same key gives back the failed payment');
        self::assertNotSame($try("$key-1"), $try("$key-2"), 'a new try needs a new key');
    }

    public function testAnOperatorWithAPage(): void
    {
        $payment = $this->passerelle->createPayment(500, 'XOF', '+221770000009', Operator::Wave);
        self::assertInstanceOf(NextAction::class, $payment->nextAction);
        self::assertStringEndsWith("/checkout/{$payment->id}", $payment->nextAction->url);
        self::assertSame(Status::Succeeded, $this->passerelle->approveSimulated($payment->id)->status);

        $other = $this->passerelle->createPayment(500, 'XAF', '+237670000009');
        self::assertSame(Status::Failed, $this->passerelle->declineSimulated($other->id)->status);
    }

    public function testErrors(): void
    {
        $p = $this->passerelle;
        $cases = [
            [400, ErrorType::InvalidRequest, fn () => $p->createPayment(0, 'XAF', '+237670000000')],
            [404, ErrorType::NotFound, fn () => $p->getPayment('pay_unknown')],
            [502, ErrorType::OperatorError, fn () => $p->createPayment(500, 'XAF', '+237670000011')],
            [401, ErrorType::AuthenticationError, fn () => (new Passerelle((string) getenv('PASSERELLE_URL'), 'wrong'))->listPayments()],
        ];
        foreach ($cases as [$status, $type, $call]) {
            try {
                $call();
                self::fail("no exception for $status");
            } catch (ApiException $e) {
                self::assertSame([$status, $type], [$e->status, $e->type]);
            }
        }

        $key = bin2hex(random_bytes(8));
        $p->createPayment(500, 'XAF', '+237670000000', idempotencyKey: $key);
        $this->expectExceptionMessage('already used with a different request');
        $p->createPayment(600, 'XAF', '+237670000000', idempotencyKey: $key);
    }

    public function testTheRest(): void
    {
        $this->passerelle->health();
        self::assertContains(Operator::MtnMomo, array_column($this->passerelle->listOperators(), 'operator'));
        self::assertContains('insufficient_funds', array_column($this->passerelle->listScenarios(), 'name'));
    }
}
