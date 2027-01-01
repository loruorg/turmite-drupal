# Commerce Turmite

Takes Bitcoin, Monero, USDT and USDC in Drupal Commerce through your own
[Turmite](https://turmite.com) server.

Turmite is a free, open-source crypto payment gateway that you run on your own
server. This module adds an off-site payment gateway to Drupal Commerce. The
customer pays on the Turmite checkout, and a signed payment update (IPN) from
your server completes the payment in Commerce.

For a full description, visit the [project
page](https://www.drupal.org/project/commerce_turmite). To report a problem, use
the [issue queue](https://github.com/turmitehq/turmite-drupal/issues).

## Table of contents

- Requirements
- Installation
- Configuration
- Payment states
- Refunds
- Troubleshooting
- Maintainers

## Requirements

This module requires the following:

- Drupal 10.5, 11.2 or 12.
- [Drupal Commerce](https://www.drupal.org/project/commerce) 3 with Drupal 10 or
  11, or Commerce 4 with Drupal 11.5 or 12. The module uses its Payment and
  Checkout modules.
- A Turmite server that your site can reach, and that can reach your site. See
  [Install Turmite](https://turmite.com/docs/install/).

## Installation

Run `composer require drupal/commerce_turmite` in the folder of your site, then
install the module in **Extend**. For further information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

## Configuration

1. In Turmite, create an API key for the project and copy the IPN secret of the
   project.
2. In Drupal, go to **Commerce > Configuration > Payment > Payment gateways**
   and add a payment gateway.
3. Select the plugin **Turmite (crypto payments)**.
4. Fill in the settings and save.

| Setting | Value |
| --- | --- |
| Display name | The name of the payment method at checkout: "Crypto" |
| Description | The text below the payment method at checkout |
| Turmite URL | The site URL of your server. It can have a path |
| API key | The project API key (`tm_...`) |
| IPN secret | The project IPN secret |

Customers see the payment method only when the URL, the key and the secret are
set.

The key and the secret are part of the configuration of the site, so a
configuration export has them. To keep them out of it, set them in
`settings.php`. For a gateway with the machine name `turmite`:

```php
$turmite = &$config['commerce_payment.commerce_payment_gateway.turmite'];
$turmite['configuration']['api_key'] = 'tm_...';
$turmite['configuration']['ipn_secret'] = '...';
```

Turn on the Commerce Log module to see each payment update in the activity of
the order.

## Payment states

| Turmite | Payment in Commerce |
| --- | --- |
| `waiting` | No payment yet |
| `confirming`, `confirmed` | Waiting for confirmations |
| `partially_paid` | Partially paid |
| `finished` | Completed. Commerce places the order |
| `expired` | Expired, when a payment exists |
| `refunded` | Refunded |

Commerce places the order when the payment is completed. A customer who comes
back earlier sees a page that says that the payment is not confirmed yet.

After an expired payment, the order stays in checkout, and the customer can try
again. A late payment that finishes still completes the order.

When the price, the currency or the invoice of a payment does not agree with the
order, the payment gets the state "Needs review" and does not count for the
order. This also happens to a second payment for a paid order.

## Refunds

Send the funds from Turmite or your wallet, then click **Mark as refunded** in
Turmite. The payment in Commerce then gets the state "Refunded". The module
sends no funds.

## Troubleshooting

In Turmite, **Webhooks > Deliveries** shows the answer of your site to each
payment update.

- `401`: the IPN secret is wrong, or the clock of the server is wrong.
- `404`: the order or the payment gateway does not exist on this site.
- The payment does not start: **Reports > Recent log messages** has the answer
  of the Turmite server.

The full guide is at <https://turmite.com/docs/drupal-commerce/>.

## Maintainers

Turmite, <https://turmite.com>, contact@turmite.com
