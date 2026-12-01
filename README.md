# StoreEngine Freemius Connector

Move a Freemius customer base to StoreEngine while Freemius keeps billing the subscriptions it already has.

Customers' saved cards stay in Freemius, so an existing Freemius subscription can't be charged by StoreEngine. This plugin keeps those customers active in StoreEngine and in sync with Freemius instead.

## What it does

The plugin adds its own **Freemius Connector** menu in wp-admin, outside the StoreEngine menu. The page has these steps:

1. **Connect.** Enter your Freemius **developer ID, public key and secret key** (Freemius dashboard → My Profile → Keys). One set of keys reads all your products.
   - Requests are signed the way Freemius's PHP SDK signs them (developer scope).
   - Your products are listed, and you tick the ones to migrate. When they connect, the page saves and opens Fetch.
   - A product API bearer token can still be used as a fallback (Advanced).
   - **Store keys are not enough.** Freemius only lets them list products; every per-product path under `/v1/stores/{id}/…` returns "Invalid request path". Tested against a real store.
2. **Fetch.** Copies plans, pricing, customers, subscriptions (including cancelled ones), licenses, payments and refunds into staging tables (`storeengine_fs_*`).
   - Nothing is created in the store at this step.
3. **Map plans.** Pairs each Freemius plan × pricing × billing cycle with a StoreEngine product and price, with suggestions.
4. **Review & import.** Each staged item is checked against the store first:
   - **New:** will be imported if you accept.
   - **Already in StoreEngine:** skipped. This includes anything StoreEngine's old built-in Freemius import created; it's recognised by `_freemius_user_id`, `_freemius_subscription_id`, the license key and `_freemius_order_id`.
   - **Not mapped:** can't be imported until its plan is mapped.

   You open any count to see the items behind it, choose what to import and accept. The import runs **chunk by chunk** in this order:
   1. customers;
   2. subscriptions and licenses (billed by Freemius);
   3. optionally, linking already-imported subscriptions to Freemius billing;
   4. payments, which become completed orders (the first payment is the subscription's parent order, renewals are renewal orders);
   5. refunds.
   - Running it again never duplicates anything.
   - No customer emails are sent, and order status hooks are silenced, so there is no conversion tracking and no license minting for historical orders.
5. **Customers.** One row per purchase, with its package and status: active, trial, past due, cancelled, expired, lifetime, non-renewing or replaced. Filter, export CSV, or push to GemCRM with `freemius-*` tags.
6. **Affiliates** (when the Affiliate addon is on). Upload the Freemius affiliates CSV, see which affiliates are new, and import them chunk by chunk. Existing affiliates are skipped.

Real Freemius data the import handles:
- **Oldest first.** Customers, subscriptions, licenses, payments and refunds are created in date order, so StoreEngine IDs follow the real dates. Customers keep their Freemius registration date.
- **Bundles.** Freemius gives every product in a bundle the same key; StoreEngine keys are unique per product. The bundle's license keeps the key, and each included product gets a new key as a child license. Find them under Customers → "New key issued (bundle)"; the CSV export includes the new keys so you can tell those customers.
- **Bundled licenses without a pricing** are mapped per plan ("Bundled license" rows on the Map page).
- **Deleted plans** show as "Deleted in Freemius", with site limits taken from the customers' licenses. **Payment-only packages** (e.g. a license later upgraded) are listed so their payments can be imported.
- **Unlimited licenses.** An empty Freemius quota stays unlimited.
- **Unclaimed licenses** (no customer) and replaced subscriptions are listed but not imported.
- **Suggestions.** A price is filled in only when it clearly matches; otherwise the row says "Choose the price".

Imported subscriptions use the payment method `freemius`:
- StoreEngine never puts them on hold or charges them.
- Customers see a "Manage billing" link to the Freemius portal.
- Renewals, cancellations and license expiry come from Freemius, through the webhook and a daily sync.
- StoreEngine's own reminder emails (upcoming charge, renewal reminder, …) are never scheduled or sent for them; Freemius emails these customers.
- If Subscription or License Management is off, the page shows a one-click "Turn on" button.

**Background jobs.** Fetch, review and import run through Action Scheduler. While the page is open it also processes one chunk per poll (`POST …/tick`), so progress doesn't depend on the site's WP-Cron. A MySQL lock keeps the two from running the same chunk twice.

## Requirements

- StoreEngine, for fetching, mapping and exporting.
- StoreEngine Pro with the **Subscription** and **License Management** addons on, for creating and syncing subscriptions and licenses.
- PHP 7.4+ and WordPress 6.5+.

## Development

The admin page is its own React app on the connector's top-level page. It reuses StoreEngine's `ui/` component kit and Tailwind config, so the build expects the `storeengine` plugin checkout next to this one.

```bash
npm install
npm run build      # assets/build/admin.{js,css}
npm run dist       # packaged zip (see build.config.json)
```

The REST API is under `/wp-json/storeengine-freemius-connector/v1/`. The webhook is `POST …/webhook`, verified with an HMAC-SHA256 `x-signature` header. It accepts the product's secret key, which Freemius uses to sign, plus the account secret and an optional webhook secret.
