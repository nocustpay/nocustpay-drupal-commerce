# Changelog

## 1.0.0

- First release: off-site redirect gateway, webhook and return confirmation through the NoCustPay PHP SDK.
- Uses NoCustPay checkout sessions: the customer returns with `session_id`, and the session is fetched from the API before the order is updated.
- Webhooks are verified first and answer 401, 200 or 500 so failed deliveries are retried.
- Orders are updated through the platform's own APIs inside a per-order lock.
- Sandbox mode setting for testing with a NoCustPay sandbox account.
