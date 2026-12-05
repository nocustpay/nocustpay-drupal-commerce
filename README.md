# NoCustPay for Drupal Commerce

## Description

Accept crypto payments (USDT, USDC, ETH, BTC) in Drupal Commerce 3 through NoCustPay. Customers pay on the NoCustPay checkout, and the order is marked paid once NoCustPay confirms the payment. You can test everything in sandbox mode first.

## Requirements

- Drupal 10.3 or 11 with Commerce 3
- PHP 8.3 or newer with `curl`
- A fixed site address: payments are tied to it, so keep it once you take payments
- A NoCustPay account with an API key (`payments:read` and `payments:write`) and a webhook signing secret

## Installation

1. Download `drupal_commerce-<version>.zip` from the [latest release](https://github.com/nocustpay/nocustpay-drupal-commerce/releases/latest). It is ready to install, with nothing to build; the "Source code" archives are not.
2. Extract it into `modules/contrib/`, so the module sits at `modules/contrib/commerce_nocustpay`.
3. Enable it under **Extend** (or run `drush en commerce_nocustpay`).
4. Open **Commerce > Configuration > Payment > Payment gateways > Add payment gateway**, choose **NoCustPay Crypto**, paste your API key and webhook signing secret from the NoCustPay dashboard and save.
