# UPI Gateway SHPMP v1.0.0

This release adds editable bank configuration drafts. Live payment verification remains manual for UPI merchant accounts. It includes the merchant QR, dashboard and checkout changes. No bank-specific SQL migration is required.

## Existing installation

Back up your application, database and private storage. Extract to a new directory. Review local customizations before merging. Keep your existing .env, APP_KEY, installed marker and storage. Do not run the installer again. See PHP86.md for deployment notes.

For an existing installation based on the same PHP 8.6 project, compare and merge the following files. Keep your other routes and local customizations.

- app/Http/Controllers/BankSetupController.php
- app/Http/Controllers/PaymentAccountController.php
- app/Http/Controllers/DashboardController.php
- app/Http/Controllers/CheckoutController.php
- app/Models/PaymentAccount.php
- app/Models/Order.php
- resources/views/accounts/banking.blade.php
- resources/views/accounts/create.blade.php
- resources/views/accounts/index.blade.php
- resources/views/dashboard.blade.php
- resources/views/settings.blade.php
- resources/views/pay.blade.php
- routes/web.php
- routes/api.php

Run these commands in the project folder after merging.

    php artisan route:clear
    php artisan view:clear
    php artisan config:clear
    php artisan route:list --path=bank

Restart persistent workers. Use php tests/banking.php only in a disposable clean copy with PDO SQLite and no .env or configuration cache.

## Merchant workflow

Open UPI Accounts and select Direct banking integration on a merchant QR account. For a new account choose Add UPI account, then Direct banking integration · UPI merchant. Saving creates a real UPI account subject to the existing rotation and default rules. Choosing Sandbox in the bank draft does not switch that account to test mode.

Each account stores one encrypted draft. Saving another method replaces it. Selecting manual and saving clears the draft. Use only a key reference. Do not enter live secrets. The environment and interval are proposed settings only. No requests are sent to the endpoint.

The incoming bank callback returns 503 until a bank-specific connector is implemented. Do not register it yet. No statement import, automatic matching or bank authentication is enabled. Obtain the approved bank specifications, authentication requirements, sample responses, callback validation rules and sandbox access before implementing a connector. Do not send secrets in chat.
