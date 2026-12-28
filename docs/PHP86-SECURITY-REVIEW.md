# PHP 8.6 and security review — 27 December 2026

## Scope and status

The supplied Laravel application and its installed vendor source were inspected
locally, including PHP entry points, application/controller/model/service
code, middleware, config, migrations, Blade templates, Artisan command
definitions, tests and dependencies. This is a source review, not a penetration
test of your live server or a certification of regulatory compliance.

The workspace contains PHP source and Composer metadata but no PHP CLI or
Composer executable. Consequently, runtime PHP 8.6 lint, migrations,
application/SMTP integration tests, platform checks and live advisory auditing
must be run on your Windows staging copy. JavaScript syntax checks and the
existing mocked dashboard tests passed. Do not claim that all deprecations are
eliminated or that the payment application is safe to deploy until these checks
pass.

## Compatibility findings

The source inventory covered **275 first-party PHP/Blade/CLI files and 5,855
installed vendor PHP files** (including the new audit and regression scripts).
A targeted lexical scan found no direct first-party calls to the explicit
deprecated/removed-function list. The list includes PHP 8.6's object hash,
mbregex, type alias and mysqli deprecations and PHP 8.5's curl/file-info/GD
deprecations, plus commonly removed older functions. This is not exhaustive
type/argument analysis. The included PHP runtime audit enumerates deprecated
internal functions through reflection as well as the explicit list and flags
context-dependent calls. It cannot prove that every code path is safe.

| Finding | Evidence and response |
|---|---|
| Framework | composer.lock and vendor metadata: Laravel v12.77.0; Composer PHP constraint is ~8.6.0. Laravel's release support matrix lists 12.x for PHP 8.2–8.5, and Laravel 13.x for PHP 8.3–8.6. A Composer constraint accepting 8.6 does not make 12.x officially supported. Plan a staged upgrade to Laravel 13.x. |
| mb_split | Installed Illuminate Support Str.php: 4 unguarded calls in headline, initials, apa and studly. An optional version/content-guarded bridge replaces them with Unicode PCRE splitting. |
| spl_object_hash | Installed HasGlobalScopes.php and Onceable.php (Laravel) and Xcallable.php (PsySH): 4 unguarded calls in total. Optional bridge replaces with spl_object_id while retaining the previous string representation. Current Container.php already uses spl_object_id. The serializable-closure package has a guarded fallback for older PHP; leave it alone. |
| strcoll / SORT_LOCALE_STRING | Laravel Collection locale-sort branch still uses strcoll. No first-party call selecting SORT_LOCALE_STRING found. Do not silently change collation semantics. Upgrade the dependency and test locale sorting if used. |
| curl_close / curl_share_close | Guzzle and PsySH hits are in PHP <8.0 branches, so they are not executed in PHP 8.6. Do not remove backward-compatibility branches blindly. |
| utf8_encode | Monolog fallback only when mb_convert_encoding is unavailable. Ensure mbstring is installed, as required by the framework. |
| PDO MySQL constants | config/database.php already chooses Pdo\\Mysql::ATTR_SSL_CA on PHP >=8.5. Symfony polyfill stubs contain older compatibility branches. |
| Session adapters | Existing bootstrap/php86.php has a narrowly scoped warning handler for legacy Laravel SessionHandlerInterface adapters. This is a workaround, not a compatibility fix. Do not disable PHP session strict mode or broadly silence errors. Upgrade the framework and retest session handling. |
| PHP 8.5/8.6 conditional behavior | Review return-in-finally, constructor/destructor returns, canonical casts, nullable parameters, array-walk/http_build_query object arguments and dynamic values. Direct source review cannot prove all dynamic types, extension-specific method use, or every Artisan command runtime. |

### Temporary vendor bridge (optional; staging only)

No vendor files or composer.lock are overwritten by this ZIP. The optional
bridge targets only the exact four audited vendor files, including their
SHA-256 pre/post content hashes. It refuses to write if any file differs, and
supports restoring the exact original bytes. The transformation was checked
for counts, hashes and byte-for-byte reversibility; PHP runtime behavior is
untested. Stop the staging application/workers while editing vendor files.

~~~powershell
php scripts/php86-vendor-compat.php --check
# Only if all files are recognized and staging testing is possible:
php scripts/php86-vendor-compat.php --apply
php scripts/php86-audit.php --app-only --lint
# To revert the temporary bridge:
php scripts/php86-vendor-compat.php --restore
~~~

If versions/hashes differ, do not force modifications. Install the exact
supported dependency set or upgrade upstream. Reapplying after a Composer
install is not automatic. The bridge does not resolve every possible vendor
deprecation. Never suppress E_DEPRECATED globally to hide problems.

### Verification commands on Windows

From the project directory, first create a disposable test copy with separate
database and no real production credentials. Confirm your web PHP service and
CLI use PHP 8.6.x and the same extensions/configuration.

~~~powershell
php -v
php --ini
composer --version
composer validate --strict
composer check-platform-reqs --lock --no-dev
composer check-platform-reqs --no-dev
composer audit --locked --no-dev
php -d error_reporting=E_ALL -d display_errors=1 scripts/php86-audit.php --app-only --lint
php -d error_reporting=E_ALL scripts/php86-audit.php
# Optional complete per-file source lint, including installed vendor; slower:
php -d error_reporting=E_ALL scripts/php86-audit.php --lint
php artisan route:list
php artisan view:cache
php artisan optimize:clear
~~~

The audit emits path/line candidates and lint issues. Argument-dependent hits
and version-guarded hits are reviews, not automatically active bugs. The Blade
compiler and application tests cover code that raw PHP lint cannot. Review
composer audit results and remediate security advisories before release.
Use official Laravel 13 upgrade guidance and test all payment integrations,
webhooks, billing and queued jobs in staging before any major upgrade.
Do not use --ignore-platform-reqs or run composer update blindly on production.

## Security assessment

| Control | Source evidence / assessment |
|---|---|
| CSRF and authorization | Web middleware CSRF validation, auth/active routes, ownership checks and account policies. Incoming PG callbacks exempt where necessary; signed webhook verification and merchant/account/mode checks are separate. |
| Passwords and secrets | User hashed password cast; API/webhook secrets and PG account credentials encrypted at rest. Preserve APP_KEY securely. Current webhook signing secret helper permits legacy API-secret fallback; migrate merchants to distinct signing secrets before disabling it. |
| Browser security | SecurityHeaders provides CSP, no-store, HSTS for secure requests, frame restrictions and nosniff. AppServiceProvider forces production debug off, encrypted/HttpOnly sessions and secure cookies on nonlocal origins. CSP still permits inline styles, which should be migrated gradually. |
| Webhooks | Razorpay raw-body signature comparison, inbox deduplication, and processing retries. Outgoing webhook URL validation and DNS/IP pinning in SendWebhook prevent private/reserved destinations and rebinding; never weaken this to support local endpoints. |
| OTP hardening added | Email-only step-up for Save Profile. Challenge bound to authenticated user, browser session, proposed details and identity state. Random 6-digit code, 5-minute expiry, 60-second resend cooldown, 5 attempts per challenge, shared account-level rate limits. Single-use atomic update. Code stored only as an APP_KEY-keyed HMAC; pending values encrypted. Failures invalidate the OTP; expired rows pruned. No logging/queue transport for OTP. |
| Password-reset delivery | Production mailer now rejects logging, array and composite/fallback transports that might reveal password-reset links. Configure a direct delivery mailer. |
| Sensitive settings | Added rate limits to previously unthrottled API credential regeneration/revocation, webhook endpoint and redirect settings routes. Add step-up authentication before these operations in a future release; avoid breaking existing integrations without a migration plan. |

### Prioritized further improvements

1. **High — supported dependencies:** upgrade Laravel to the PHP 8.6-supported
   major version in staging, audit Composer and npm dependencies on each
   deployment, install current PHP patch releases. No online dependency audit
   was run in this workspace.
2. **High — stronger account security:** implement passkeys/WebAuthn or TOTP
   for administrators and merchants, especially API-key generation, PG
   credentials, default account changes, webhook/redirect changes, payout and
   billing modifications. Email codes are a step-up check, not phishing-resistant
   MFA. Add notifications for sensitive changes and account recovery.
3. **High — production deployment:** configure Nginx with Laravel's public
   directory as document root; never serve .env, logs, backups, vendor,
   storage or .git. Lock/remove installer after setup, restrict admin access,
   use TLS, correct trusted-proxy addresses rather than trusting every IP, and
   block database port 3306 from the public Internet. Keep Unbound recursion
   restricted to your trusted LAN. Verify external configuration on your own
   server; it was not tested here.
4. **High — database and secrets:** use a dedicated least-privilege DB account
   (not root); restrict and encrypt backups and APP_KEY, protect service and
   mail credentials with Windows ACLs; enable DB TLS for remote connections.
   Do not run key:generate on an existing encrypted application.
5. **Medium — monitoring and audit:** centralized tamper-resistant redacted
   logs, alert on login/OTP failures, secret regeneration, admin overrides,
   failed webhooks and settlement discrepancies; monitor queue workers.
   Audit OTP events have only user ID and outcome, not codes or email bodies.
6. **Medium — outbound controls:** restrict outbound network paths for the
   payment application, keep TLS certificate validation and SSRF controls
   enabled, replace the legacy API-secret-signing fallback only after clients
   migrate. Never bypass verification to accept a webhook.
7. **Medium — browser controls:** progressively migrate inline styles to CSS
   and tighten style-src; test each provider's checkout CSP before enforcing.
   Add dependency and authorization regression tests in CI.
8. **Compliance — independent review:** use OWASP ASVS for an application
   assessment and payment provider/PCI DSS scoping with a qualified reviewer.
   Do not store card numbers or CVVs. Source review is not certification.

## Official references

- PHP 8.6 deprecated features: https://www.php.net/manual/en/migration86.deprecated.php
- PHP 8.5 deprecated features: https://www.php.net/manual/en/migration85.deprecated.php
- PHP 8.4 deprecated features: https://www.php.net/manual/en/migration84.deprecated.php
- Laravel support matrix: https://laravel.com/docs/releases
- Laravel 13 upgrade: https://laravel.com/docs/13.x/upgrade
- Composer commands: https://getcomposer.org/doc/03-cli.md
- OWASP MFA guidance: https://cheatsheetseries.owasp.org/cheatsheets/Multifactor_Authentication_Cheat_Sheet.html
