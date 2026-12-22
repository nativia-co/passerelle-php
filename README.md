# Passerelle for PHP

The PHP client for [Passerelle](https://github.com/nativia-co/passerelle), the open source API for mobile money in Africa: ask a customer to pay, send money, refund, and read signed webhooks. No dependency but PHP 8.2 and its cURL extension.

With Laravel, use [the Laravel package](https://github.com/nativia-co/passerelle/blob/main/sdk/laravel/README.md): it sets this client up and receives the webhooks for you.

> **Status: preview.** The API can still change before 1.0.

## Install

```bash
composer require nativia/passerelle
```

## Ask a customer to pay

```php
use Nativia\Passerelle\Passerelle;

$passerelle = new Passerelle('http://localhost:8787', 'sk_test_passerelle'); // the local simulator

$payment = $passerelle->createPayment(
    amount: 15000,                  // 15 000 FCFA, in the currency's minor unit
    currency: 'XAF',
    phone: '+237670000000',
    reference: 'CMD-1042',
    idempotencyKey: 'CMD-1042-1',   // this order, first try
);

$payment->status;                   // Status::Pending: the customer confirms on their phone
$payment->nextAction?->url;         // a page to open, with Wave and Orange Money
```

The final status comes by webhook. `$passerelle->getPayment($payment->id)` reads it at any time.

Use named arguments, as above: a new optional one can come anywhere.

## One key per try

The idempotency key keeps you from charging twice when a call is cut or a form is sent twice: the same key with the same arguments gives back the first payment.

That holds for a payment that failed too. When the customer tries again, after a refusal or with another number, change the key: `CMD-1042-2`.

Without a key, the client makes a random one for each call.

## When a call fails

| Exception | What happened | What to do |
| --- | --- | --- |
| `ConnectionException` | No answer. The payment may exist | Call again with the same arguments and `$e->idempotencyKey` |
| `ApiException`, `status` 4xx | Refused, nothing was created. `type` and `param` say why | Fix the call. On `IdempotencyConflict`, the first call may still be running: wait, then call again |
| `ApiException`, `type` `ErrorType::OperatorError`, `status` 502 | The operator could not be reached, nothing was created | Offer another operator, or try later |
| `ApiException`, any other 5xx | An error in Passerelle, or in a proxy in front of it. The payment may exist | Call again with the same arguments and `$e->idempotencyKey` |

Both extend `PasserelleException`.

## Receive webhooks

```php
use Nativia\Passerelle\{EventType, SignatureException, Webhook};

try {
    $event = Webhook::parse(
        file_get_contents('php://input'),
        $_SERVER['HTTP_PASSERELLE_SIGNATURE'] ?? null,
        'whsec_test_passerelle', // the simulator's secret
    );
} catch (SignatureException) {
    http_response_code(400);
    exit;
}

match ($event->type) {
    EventType::PaymentSucceeded => deliver($event->data->reference),
    EventType::PaymentFailed, EventType::PaymentExpired => release($event->data->reference),
    default => null, // PaymentUnconfirmed: do not deliver, do not cancel, wait for the final event
};
```

- The same event can arrive more than once: handle each `$event->id` once.
- Passerelle sends an event again when your server does not answer a 2xx within 10 seconds, for 72 hours. An event can still be missed, for example when your server stays down longer: when you have not heard about a transaction in time, read it with `getPayment`, `getPayout` or `getRefund`.
- To replace a secret, pass the old and the new one in an array until the change is done.

## What you get back

Objects with typed, read-only properties: `Transaction` for payments, payouts and refunds, `Event`, `Transition`, `Checkout`. `json_encode($payment)` gives the JSON Passerelle sent, which is what the Android, iOS, Flutter and React Native sheets expect from your backend.

Passerelle can add an operator or a failure code without a new version of the API. A value this client does not know stays a string instead of an enum, so `$payment->status === Status::Succeeded` is always safe. Fields it does not know are in `$payment->raw`.

Every call is in [`src/Operations.php`](https://github.com/nativia-co/passerelle/blob/main/sdk/php/src/Operations.php), with the same names as in [spec/openapi.yaml](https://github.com/nativia-co/passerelle/blob/main/spec/openapi.yaml).

## Test your integration

Run the simulator, which plays every operator. The last four digits of the number choose what happens: `0000` pays, `0001` lacks funds, `0005` sends the webhook twice.

```bash
npx @nativia/passerelle dev --forward-to http://localhost:8000/webhook.php
```

`Webhook::sign($body, $secret)` writes a valid signature for your own tests.

## Develop

Everything marked "Generated" in `src/` comes from `spec/openapi.yaml`: change it, then run `node tools/codegen/generate.mjs` from the repository root.

```bash
composer install
composer test                                              # without a server
PASSERELLE_URL=http://localhost:8787 composer test         # with `passerelle dev --delay 200` running
```
