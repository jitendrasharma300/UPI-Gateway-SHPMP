# Live account controls, order search and order deletion

## Install the cumulative update

Back up the code and database. Extract the included files into the existing
Laravel application (the directory containing artisan). Keep your .env,
APP_KEY, storage, database and vendor dependencies.

~~~powershell
php artisan optimize:clear
php artisan migrate --force
php artisan queue:restart
~~~

Migration `2026_12_26_000005_add_dashboard_archived_at_to_orders.php` adds
`orders.dashboard_archived_at` and an index. It is required for the new order
listing. The payment account migration from the preceding update remains
included. Refresh once after installing the release so the new versioned JS
and CSS are loaded. Do not run migration rollback to remove existing history.
No npm or Composer rebuild is necessary.

## Use

- In UPI Accounts, Enable, Disable, Make default and Remove default send a
  CSRF-protected request. After the database commit, the browser fetches the
  fresh account state and updates the badges, default designation on **all**
  cards, Delete eligibility, and active-account summary without a manual
  page refresh. A message appears under the account's controls. Clicking
  Enable/Disable sends the intended state (duplicate clicks do not invert it).
- In Orders, type part of an order ID, client reference, UTR, provider
  transaction ID, customer name, or customer mobile number. Results and filter
  counts refresh after a short debounce. Search, status tabs, Live/Sandbox,
  pagination and account filters work together. Clear resets search.
- Filter to Pending, Failed or Expired and tick one or more rows. The header
  checkbox selects eligible rows on the current page. **Select all N matching**
  selects the snapshot of all matching eligible orders across pages, up to
  500 per request. Narrow the filter for larger results.
- Review the selected count, click **Delete selected**, and confirm. The list
  refreshes. Changing the search, filter or page clears selection to avoid
  accidentally deleting someone else's intended selection. Protected and
  newly ineligible orders are skipped; merchants cannot mutate another
  merchant's order or cross Live/Sandbox boundaries.
- Open **Deleted history** to see the deleted order records and open the
  original order detail. Account history also links to deleted orders.

## Financial-record preservation

Deletion here is dashboard-only archiving. Pending, failed and expired
ordinary merchant orders may be archived; paid orders, UTR-review orders,
and subscription invoice orders are protected. No physical DELETE is performed,
and no status, amount, UTR, provider ID, webhook, invoice, audit or payment
link is removed or changed. A pending payment link may still be paid;
verification, recovery, webhooks, quotas and financial statistics continue
normally. Archived records that later become paid or need review reappear
in Current orders so merchants can reconcile them. The prior archive
timestamp remains in Deleted history. Admin read-only previews retain all
records. Merchant dashboard recent-order listings also hide archived pending,
failed and expired orders.

## Regression testing

Run only against a disposable clean project copy (no .env and no cached
config; PHP with PDO SQLite, vendor installed).

~~~powershell
php tests/order-dashboard-management.php
php tests/payment-account-removal.php
php tests/banking.php
~~~

The first test covers explicit account state, repeat default actions, partial
search, filter counts, selection snapshots across pages, single/bulk archive,
merchant ownership, environment separation, billing protection, late payment
visibility and history retention.

JavaScript syntax and mocked DOM/fetch tests were checked with Node (run
`node tests/dashboard-ui.test.cjs`). PHP CLI and a runnable browser were
not available in the editing environment; run the PHP regression tests and
confirm the browser interactions on a test installation before deploying.
