# StoreEngine Freemius Connector

Move a Freemius customer base to StoreEngine while Freemius keeps billing the subscriptions it already has.

Customers' saved cards stay in Freemius, so an existing Freemius subscription can't be charged by StoreEngine. This plugin keeps those customers active in StoreEngine and in sync with Freemius instead.

## What it does

The plugin adds **StoreEngine → Freemius Connector**, with four steps:

1. **Connect.** Enter the Freemius product ID(s), the API bearer token and the webhook secret key. The page shows the webhook URL to add in Freemius.
2. **Fetch.** Copies plans, pricing, customers, subscriptions (including cancelled ones) and licenses into staging tables (`storeengine_fs_*`).
   - It runs in the background through Action Scheduler.
   - Nothing is created in the store at this step, and running it again refreshes the data.
3. **Map plans.** Pairs each Freemius plan × pricing × billing cycle with a StoreEngine product and price.
   - A matching price is suggested by billing interval, site limit and amount.
4. **Customers.** One row per purchase, with the package bought and its status: active, trial, past due, cancelled, expired, lifetime, non-renewing or replaced.
   - Filter, then export a CSV or push contacts to GemCRM. Contacts are tagged `freemius`, `freemius-<status>` and `freemius-plan-<plan>`.
   - **Apply to StoreEngine** creates or adopts the customer, subscription and license.

Applied subscriptions use the payment method `freemius`:
- StoreEngine never puts them on hold or charges them.
- Customers see a "Manage billing" link to the Freemius portal instead of the cancel, pay-early and change-card buttons.
- Renewals, cancellations and license expiry come from Freemius, through the webhook and a daily sync.
- Customer emails are suppressed while syncing.

## Requirements

- StoreEngine, for fetching, mapping and exporting.
- StoreEngine Pro with the **Subscription** and **License Management** addons on, for creating and syncing subscriptions and licenses.
- PHP 7.4+ and WordPress 6.5+.

## Development

The admin page runs inside StoreEngine's admin app and reuses its UI components. The build therefore expects the `storeengine` plugin checkout next to this one, as StoreEngine Pro's build does.

```bash
npm install
npm run build      # assets/build/admin.{js,css}
npm run dist       # packaged zip (see build.config.json)
```

The REST API is under `/wp-json/storeengine-freemius-connector/v1/`. The webhook is `POST …/webhook`. It is verified with an HMAC-SHA256 `x-signature` header, using the product secret key.
