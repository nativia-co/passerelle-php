## 0.6.0

- README only: `passerelle start` sends a webhook again for 72 hours, instead of a little over an hour. No change in the client.

## 0.5.4

- Comment only: it says when a payment whose answer was lost ends as `operator_unavailable`. No change in the client.

## 0.5.3

- README only: it says what webhook delivery does today. No change in the client.

## 0.5.2

- First version on Packagist: `composer require nativia/passerelle`. From now on the PHP client has the same version as the rest of Passerelle and is published with it.

## 0.2.0

- First preview: every call of the API, generated from `spec/openapi.yaml`, typed errors that keep the idempotency key, and `Webhook::parse` to check and read signed webhooks.
