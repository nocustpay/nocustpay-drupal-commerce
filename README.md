# NoCustPay for Drupal Commerce

Accept crypto payments in Drupal Commerce 3 through NoCustPay with an off-site redirect payment gateway. The module loads the NoCustPay PHP SDK (`nocustpay/nocustpay-php`) from its own `vendor/autoload.php` (`commerce_nocustpay.module`). Licence GPL-2.0-or-later.

## Requirements

- Drupal 10.3 or 11 with `drupal/commerce: ^3` (`commerce_payment` and `commerce_log`)
- PHP 8.3 or newer with `ext-curl` (the SDK sends its requests with cURL)
- A fixed site URL: every checkout session is bound to a fingerprint of the site base URL (scheme and host), so changing it later makes the module ignore the sessions created before

## Install

Inside the module folder:

```bash
composer install --no-dev --optimize-autoloader
```

Zip the folder so that the zip holds one top folder named `commerce_nocustpay/`, `vendor/` included (for example `cp -R drupal-commerce commerce_nocustpay && zip -r commerce_nocustpay.zip commerce_nocustpay`). Leave out `composer.lock`, `phpcs.xml.dist`, `README.md`, `CHANGELOG.md`, `.git/` and `.DS_Store`. Extract it into `modules/contrib/`, so the module sits at `modules/contrib/commerce_nocustpay`, and enable it under Extend or with `drush en commerce_nocustpay`.

Drupal includes the `.module` file of every enabled module when it boots, which loads `vendor/autoload.php`, and Drupal itself autoloads the module's `src/` through its PSR-4 mapping, so no Composer step in the site root is needed.

## Configure

Commerce > Configuration > Payment > Payment gateways > Add payment gateway > NoCustPay Crypto.

| Setting | Notes |
|---|---|
| Status | the gateway's Enabled toggle |
| Display name | the title customers see; default `Crypto (USDT, USDC, ETH, BTC)` |
| API key | needs `payments:read` and `payments:write`; password field, never filled back in, leave blank to keep the saved key |
| Webhook signing secret | from the Webhooks page of the NoCustPay dashboard; same masking |
| Sandbox mode | off by default; calls the NoCustPay sandbox API, so use sandbox keys; payments are simulated |
| Webhook URL | read-only, `/payment/notify/<gateway id>`; sent to NoCustPay with every checkout session |
| Debug log | off by default; entries go to the `commerce_nocustpay` log channel |

Keys are stored in the gateway's configuration. Override them per environment from `settings.php` (`$config['commerce_payment.commerce_payment_gateway.<id>']['configuration']['api_key']`) to keep them out of exported config.

The gateway is hidden for orders whose total is in a currency NoCustPay does not support: `UnsupportedCurrencyFilter` subscribes to `PaymentEvents::FILTER_PAYMENT_GATEWAYS` and drops the `nocustpay` gateway. Drupal Commerce shows only the display name at checkout, so there is no separate Description field; API failures are always written to the `commerce_nocustpay` channel at error level (Reports > Recent log messages).

## Data sent to NoCustPay

When a customer proceeds to payment: billing name (or the order email) and email, the amount due and currency, `Order #<id> - <store name>`, the external id `drupal_commerce-<site fingerprint>-<order id>-<amount>-<CURRENCY>` (when NoCustPay returns an existing session for it that is expired or cancelled, because Commerce keeps the same draft order when the customer tries again, or one created more than five minutes before the order, a new one is created with `-<timestamp>` appended; a returned session that is already paid, overpaid or underpaid sends the customer straight to Commerce's return page), metadata with the order id, the plugin version and a site fingerprint (`site`: `Site::fingerprint()` of `Url::fromUri('base:/', ['absolute' => TRUE])`), and the return, cancel and webhook URLs. The webhook and the return ignore sessions whose `site` differs, so another Drupal site on the same NoCustPay account cannot touch these orders. `base:/` is used instead of `Url::fromRoute('<front>')` because the front-page route carries the language prefix on multilingual sites.

## How an order is confirmed

The signed webhook (`/payment/notify/<gateway id>`, `onNotify()`) and the customer's return (the standard checkout return page, `onReturn()`, which reads `session_id` and retrieves the session) both call `OrderConfirmer`, using Commerce's own payment entities:

- Paid or overpaid: when the order is not paid yet and the amount and currency match the amount due, a `commerce_payment` in state `completed` with `remote_id` = the session id (or the earlier `authorization` payment for that id is completed). Commerce then marks the order paid and its `OrderPaidSubscriber` places it. A mismatch only adds a note.
- Underpaid: a `commerce_payment` in state `authorization` (never captured, not counted as paid) plus a note. A later paid event for the same id completes that payment.
- Expired or cancelled: a placed, unpaid order is cancelled through the workflow's `cancel` transition when the workflow allows it; a draft order stays in checkout. A note is added. On the return page Commerce gets a `PaymentGatewayException`, so the customer is sent back to the payment step.
- Pending: nothing changes. The return page shows "We are waiting for your crypto payment to be confirmed." through the messenger and Commerce places the order; the webhook pays it later.
- Notes are `commerce_log` entries on the order (the order's Activity tab).

`PaymentStorage::loadByRemoteId()` runs before anything is applied: a completed payment for the session id stops the routine, an existing authorization is not held again, and a cancelled order is not cancelled again, so a repeated webhook or a reloaded return page applies nothing twice.

Both paths hold Commerce's own order lock (`OrderStorage::loadForUpdate()`, `commerce_order_update:<id>`): the return page takes it in Commerce's `PaymentCheckoutController`, the webhook takes it in `onNotify()` and releases it when done. The cancel URL stays Commerce's native gateway cancel route.

Webhook answers: invalid signature `401`; session from another platform or site `200`; unknown order `404`; order lock busy `503`; an error while processing `500` (logged), so NoCustPay retries; handled `200`.

## Development

Code standard: `drupal/coder` with the Drupal and DrupalPractice standards, through `phpcs.xml.dist` (it turns off the prose docblock sniffs, because the project keeps type annotations only):

```bash
vendor/bin/phpcs --standard=phpcs.xml.dist
```

## Testing

Turn on Sandbox mode and use your NoCustPay sandbox API key and webhook secret, or test against the live API with a live key. Run the site behind ngrok (`ngrok http <port>`) so NoCustPay can deliver webhooks to `/payment/notify/<gateway id>`, open the site through the ngrok URL, and add the ngrok host to `$settings['trusted_host_patterns']`.

Check on a Drupal 11 + Commerce 3 site:

- The gateway disappears from the payment step for an order in an unsupported currency.
- The "Webhook URL" item renders on the add form before the gateway has an id.
- `AddressItem::getGivenName()` on a billing profile whose address is empty (name falls back to the email).
- `PaymentOrderUpdater` runs on kernel terminate after a webhook, so the order is paid and placed once the response is sent.

## Releasing

`.github/workflows/release.yml` builds the zip and publishes it to the CDN (`https://cdn.nocustpay.com`).

1. Bump the version in the plugin's own files and add a `## <version>` section to `CHANGELOG.md`; the workflow stops without it.
2. Push a tag `v<version>`, for example `v1.0.1`. The workflow uploads `plugins/drupal_commerce/<version>/drupal_commerce-<version>.zip` (never overwritten), refreshes `plugins/drupal_commerce/latest/drupal_commerce.zip` and this plugin's entry in `plugins/manifest.json`, and creates a GitHub release with the zip and the changelog section.

To check a build first, run the workflow by hand (Actions > release > Run workflow) with a version; "Dry run" is on by default. The `cdn` environment holds the bucket secrets `S3_ENDPOINT`, `S3_BUCKET`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`, and the variable `S3_REGION`.
