# Payment account management and retained history

This update supports changing labels, removing a default designation, and
deleting disabled non-default accounts for every payment provider, including
Direct banking integration, manual UPI, Paytm for Business, Paytm PG, PhonePe
PG, Razorpay Standard Checkout and RazorPay QR.

## Installation

Back up the application and database. Extract the update into the existing
project directory containing `artisan`, overwriting the included source files
only. Keep your existing .env, APP_KEY, vendor, storage and database.

~~~powershell
php artisan optimize:clear
php artisan migrate --force
~~~

The existing migration
`2026_12_26_000003_add_archived_at_to_payment_accounts.php` adds
`payment_accounts.archived_at`. If the previous update's migrations already ran,
this update requires no additional database migration. Restart any long-running
queue workers and refresh the browser. No new Composer packages are required.

## How to manage an account

1. Open UPI Accounts. Select **Edit account label**, enter a new label (1–60
   characters) and select **Save label**. This changes only the display label,
   not the account ID, payee, mode, UPI ID, secrets or historical transactions.
   Existing order displays that reference the account will use the new label.
2. If the account is active, select **Disable**. If it is default, select
   **Remove default**, or make another suitable receiving account default.
3. When the account is disabled AND non-default, select **Delete account** and
   confirm. The server also checks both conditions inside a database transaction.
   Unsettled billing invoices and open subscription orders prevent removal;
   reconcile those first.
4. Find the account under **Deleted accounts · History**. The table includes
   the account ID, last label, provider, mode, removal date, order count,
   invoice count, incoming Razorpay event count and a link to order history.

The same rule applies to every provider. A deleted account is archived, never
physically removed (even if unused). It is excluded from new payment selection,
account rotation, active account management and account API listings.
Completed, pending and review orders retain their original account ID and
status. Existing payment links may still receive funds until their normal
expiry; pending UTR review remains available. Encrypted credentials are retained
for old payment verification and delayed provider events. Removing an account
does not cancel or mark any order paid, refund payments, remove external
provider registrations, or erase data. Do not revoke external credentials or
close provider webhooks until old payments are reconciled.

For direct banking, **Delete & recreate** opens the new account form after
archival; the replacement receives a different ID and a fresh bank setup.
**Reset bank settings** is separate and clears only the saved connector draft.
Do not recreate accounts to bypass provider limits. Archived accounts cannot
be re-enabled or modified in the merchant account-management screen.
Do not run SQL DELETE on payment_accounts, since foreign keys may cascade
to payment records.

## Regression checks

Use an isolated disposable copy with PHP, PDO SQLite, no .env and no cached
config:

~~~powershell
php tests/payment-account-removal.php
php tests/banking.php
~~~

The tests cover all providers, label-only updates, both deletion prerequisites,
history, credential retention, ownership, direct-bank replacement, existing UTR
review and billing safeguards. They do not contact payment providers.
PHP CLI is unavailable in the editing environment; run the PHP tests locally.
