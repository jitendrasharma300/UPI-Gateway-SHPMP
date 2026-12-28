# UPI Gateway SHPMP (Self-Hosted Payment Management Platform) v1.0.0 · Setup and operations

**Windows 11 · macOS · Linux** | PHP 8.6.x · Laravel 12 · MySQL 8 · Nginx · HTTPS · Node

Release archive **UPI-Gateway_SHPMP_v1.0.1.zip**. The package includes vendor dependencies and compiled assets. The instructions use MySQL for deployment and SQLite only in disposable tests.

## Choose your path

| Platform | Install or upgrade | After deployment |
|---|---|---|
| Windows 11 | [Windows instructions](#windows-installation) in PowerShell. Use sections 1–3 for upgrades or 1–2 and 4–5 for new sites. | Sections 6–12, Windows Task Scheduler |
| macOS Intel or Apple Silicon | [macOS and Linux instructions](#macos-and-linux-installation) with Homebrew and Bash | Sections 6–12, LaunchAgents |
| Linux | [macOS and Linux instructions](#macos-and-linux-installation) with Debian or Ubuntu, PHP-FPM and systemd | Sections 6–12, systemd timer and worker |

**Conventions.** Run only the commands for your platform. The Windows section also contains the common SQL and Nginx examples referenced by the Unix instructions. In all sections substitute your actual host and HTTPS port for the example. Browser links assume port 443. Mac users running on 8443 should add the port explicitly. Never mix test and production data.

> **Payment verification boundary** — This release saves one encrypted bank configuration draft per merchant QR account. No IndusInd enquiry requests, automatic statement reconciliation or authenticated bank callbacks run in v1.0.1. The bank callback deliberately returns HTTP 503. Manual UTR review stays active. The bank draft's Sandbox selection does **not** make a merchant QR a test QR. Use the internal Sandbox for simulations.

## macOS and Linux installation

These steps use Bash. On macOS open Terminal and run `bash` first. Use one session so variables persist. Run the commands for your OS, then continue with **Extract and check**. Never run Laravel as root. For Windows skip to the Windows section.

### macOS · Apple Silicon or Intel

Use a dedicated macOS user for a local installation. Install [Homebrew](https://brew.sh/) if needed. Use the same Homebrew prefix throughout. Check for pre-existing services before starting another MySQL or PHP instance.

```bash
brew install php@8.6 mysql@8.4 nginx node
prefix="$(brew --prefix)"
phpdir="$(brew --prefix php@8.6)"
export PATH="$phpdir/bin:$phpdir/sbin:$(brew --prefix mysql@8.4)/bin:$PATH"
brew services list
brew services start mysql@8.4
brew services start php@8.6
php-fpm -t
grep -E '^[[:space:]]*listen[[:space:]]*=' "$prefix/etc/php/8.6/php-fpm.d/www.conf"
root="$HOME/Sites/UPI-Gateway-SHPMP"
mkdir -p "$HOME/Sites"
mkdir -p "$prefix/etc/nginx/servers"
printf '%s\n' "$root/public" "$prefix/etc/nginx/servers/upi.conf"
```

The example runs Homebrew services as the logged-in user. Confirm PHP-FPM listens on loopback, for example 127.0.0.1:9000. Use the actual listen value in Nginx. For newly initialized MySQL, follow `brew info mysql@8.4` and run `mysql_secure_installation` to secure the local administrator before creating the app user. Do not reset a working MySQL installation. Use HTTPS port 8443 for unprivileged Nginx and include `:8443` in APP_URL and every browser URL. For unattended hosting use managed system services on an always-on machine.

### Linux · Debian or Ubuntu with systemd

These commands assume repositories providing PHP 8.6 and MySQL 8. Check availability first. Other distributions need equivalent packages, service names, PHP-FPM user, socket and Nginx include paths. Do not substitute another PHP minor release or bypass Composer's platform checks.

```bash
sudo apt-get update
apt-cache policy php8.6-cli php8.6-fpm mysql-server
```

If no candidate exists, install PHP 8.6 from an approved package source and MySQL 8 from your supported distribution or MySQL repository before continuing. Review the packages on a host already serving other applications.

```bash
sudo apt-get install nginx nodejs npm unzip ca-certificates mysql-server php8.6-cli php8.6-fpm \
  php8.6-mysql php8.6-mbstring php8.6-xml php8.6-curl php8.6-bcmath php8.6-sqlite3
sudo systemctl enable --now mysql php8.6-fpm
sudo php-fpm8.6 -t
sudo grep -E '^(user|group|listen)[[:space:]]*=' /etc/php/8.6/fpm/pool.d/www.conf
php -v
root=/var/www/UPI-Gateway-shpmp
```

The Linux examples assume `www-data`, `/usr/bin/php8.6` and `/run/php/php8.6-fpm.sock`. If `php -v` points elsewhere, call `php8.6` explicitly in all examples. For CLI jobs and Artisan after deployment, use `sudo -u www-data /usr/bin/php8.6 artisan …` from the project root. Keep PHP-FPM and CLI settings consistent.

### Extract and check

Transfer the ZIP to the server first. Adjust the downloads path for a headless Linux host.

```bash
umask 077
archive="$HOME/Downloads/UPI-Gateway_SHPMP_v1.0.0.zip"
stage="$(mktemp -d)"
unzip -q "$archive" -d "$stage"
new="$stage/UPI-Gateway-SHPMP"
cd "$new" || exit 1
test -f artisan && test -f vendor/autoload.php && test -f public/build/manifest.json || exit 1
php --ini
php -m
php -r 'if (PHP_MAJOR_VERSION !== 8 || PHP_MINOR_VERSION !== 6) exit(1); foreach (["pdo_mysql","openssl","mbstring","tokenizer","json","curl","fileinfo","xml","dom","session","ctype","bcmath"] as $e) if (!extension_loaded($e)) {fwrite(STDERR,"Missing $e\n"); exit(1);} echo "PHP checks passed\n";' || exit 1
mysql --version
```

In both PHP configurations use `display_errors=Off`, `log_errors=On`, `expose_php=Off` and `cgi.fix_pathinfo=0`. Restart the FPM service after editing. Test only a disposable duplicate with PDO SQLite. Look for BANK TEST PASS.

```bash
cp -R "$new" "$stage/test-copy"
(cd "$stage/test-copy" && php tests/banking.php)
```

### Existing macOS or Linux installation

Set `root` to the actual deployed folder. Skip the fresh-install steps. Stop scheduled tasks and workers after current jobs finish. Pause traffic. Preserve the installed marker, storage and original APP_KEY. Never run the installation wizard on this database.

```bash
cd "$root" || exit 1
if [ "$(uname)" = Linux ]; then
  sudo test -f .env && sudo test -f storage/installed || exit 1
else
  test -f .env && test -f storage/installed || exit 1
fi
backup="$HOME/upi-backup-$(date +%Y%m%d-%H%M%S)"
mkdir -m 700 "$backup" || exit 1
mysqldump -u root -p --single-transaction --no-tablespaces upi_gateway > "$backup/db.sql" || exit 1
test -s "$backup/db.sql" || exit 1
if [ "$(uname)" = Linux ]; then
  sudo tar -czf - -C "$root" . > "$backup/application.tar.gz" || exit 1
else
  tar -czf "$backup/application.tar.gz" -C "$root" . || exit 1
fi
tar -tzf "$backup/application.tar.gz" | grep -E '^\./(\.env|storage/installed)$'
```

If MySQL uses socket authentication, use `sudo mysqldump` without `-p` or an authorized backup account. Confirm both files appear above and verify the SQL backup on an isolated database. For the same application base, compare the 14 release files before copying.

```bash
sed -nE 's/^- ((app|resources|routes)\/.*\.php)$/\1/p' "$new/BANKING-v1.0.1.md" > "$stage/files"
test "$(wc -l < "$stage/files")" -eq 14 || exit 1
while IFS= read -r file; do
  test -f "$new/$file" || exit 1
  if test -f "$root/$file"; then diff -u "$root/$file" "$new/$file"; else echo "New $file"; fi
done < "$stage/files"
```

Merge local edits into staging first. Apply the following only when the staged copies are ready to replace the deployed files. On Linux this assumes the deployment owner can write the application code. Do not change permissions recursively on an existing deployment.

```bash
if [ "$(uname)" = Linux ]; then
  gateway_php() { sudo -u www-data /usr/bin/php8.6 "$@"; }
else
  gateway_php() { php "$@"; }
fi
gateway_php artisan down || exit 1
while IFS= read -r file; do
  if [ "$(uname)" = Linux ]; then
    sudo install -m 0640 -o "$(id -un)" -g www-data "$new/$file" "$root/$file" || exit 1
  else
    cp "$new/$file" "$root/$file" || exit 1
  fi
done < "$stage/files"
gateway_php artisan config:clear
gateway_php artisan route:clear
gateway_php artisan view:clear
gateway_php artisan migrate:status
```

No database migration is required for this banking patch on the matching base. Continue at section 6, then restart the workers. Run `gateway_php artisan up` only after validation.

### Fresh macOS or Linux installation

Create the project directory only when absent. The Linux setup temporarily grants PHP permission to create .env. Restore ownership immediately after completing the wizard.

```bash
test ! -e "$root" || exit 1
if [ "$(uname)" = Linux ]; then
  sudo mkdir -p "$root" || exit 1
  sudo cp -R "$new/." "$root/" || exit 1
  sudo chown -R "$(id -un):www-data" "$root"
  sudo find "$root" -type d -exec chmod 0750 {} +
  sudo find "$root" -type f -exec chmod 0640 {} +
  sudo chown -R www-data:www-data "$root/storage" "$root/bootstrap/cache"
  sudo chmod 0770 "$root"
else
  cp -R "$new" "$root" || exit 1
  chmod -R u+rwX,go-rwx "$root"
fi
cd "$root" || exit 1
```

Open `mysql -u root -p` or `sudo mysql` for a local socket administrator. Run the **SQL block in section 4** once. Verify using `mysql -h 127.0.0.1 -u upi_app -p upi_gateway -e 'SELECT DATABASE();'`. Do not run the Windows commands in that section.

### Nginx, HTTPS and the wizard on macOS and Linux

Use a hostname resolving to the server and a trusted certificate for it. For local-only testing map `upi.aisolution.in.net` to 127.0.0.1 in the client hosts file. For a LAN use private DNS. Distribute only the CA certificate. Keep private keys restricted.

Copy the Nginx **server blocks in section 4** into the applicable include file, making all substitutions below. Use absolute paths without shell variables. On macOS omit the HTTP redirect block if using only HTTPS on 8443.

| Setting | macOS | Linux |
|---|---|---|
| Config file | Path printed above ending in `servers/upi.conf` | `/etc/nginx/sites-available/upi.conf` |
| Listen | `listen 8443 ssl;` | `listen 443 ssl;` |
| Root | Absolute `$HOME/Sites/UPI-Gateway-SHPMP/public` with home expanded | `/var/www/UPI-Gateway-SHPMP/public` |
| FastCGI | `fastcgi_pass 127.0.0.1:9000;` if confirmed | `fastcgi_pass unix:/run/php/php8.6-fpm.sock;` |
| TLS paths | Actual absolute PEM certificate chain and key paths | Actual absolute PEM certificate chain and key paths |
| Installer access | 127.0.0.1 or your exact client IP | Your exact management IP |

Replace the sample Windows LAN allow entry. Check that the parent nginx.conf includes the selected directory inside http. Run only your OS block.

```bash
# macOS
nginx -t && brew services restart nginx
```

```bash
# Linux, create the link once
sudo ln -s /etc/nginx/sites-available/upi.conf /etc/nginx/sites-enabled/upi.conf
sudo nginx -t && sudo systemctl enable --now nginx && sudo systemctl reload nginx
```

Open the 30-minute setup window only on the new installation.

```bash
cd "$root" || exit 1
if [ "$(uname)" = Linux ]; then
  sudo -u www-data test ! -e storage/installed || exit 1
  sudo -u www-data touch storage/enable-install
else
  test ! -e storage/installed || exit 1
  touch storage/enable-install
fi
```

Visit `https://upi.aisolution.in.net:8443/install.php` on the example Mac or `https://upi.aisolution.in.net/install.php` on Linux. After opening the page, retrieve the one-time token privately.

```bash
if [ "$(uname)" = Linux ]; then sudo -u www-data cut -d: -f1 storage/installer-setup-token; else cut -d: -f1 storage/installer-setup-token; fi
```

Complete the browser steps in section 5, including database setup, migrations and administrator creation. Verify the exact APP_URL including the port. Close the window and restore permissions.

```bash
if [ "$(uname)" = Linux ]; then
  sudo rm -f storage/enable-install
  sudo chmod 0750 "$root"
  sudo chown "$(id -un):www-data" .env && sudo chmod 0640 .env
  sudo -u www-data test -f storage/installed || exit 1
else
  rm -f storage/enable-install
  chmod 0600 .env
  test -f storage/installed || exit 1
fi
```

If installation is interrupted, remove the flag, restore Linux root directory mode 0750 and diagnose before retrying. After success restrict the Nginx PHP matcher to index.php, replace setup-only access with your intended policy, test and reload. Continue at section 6.


## Windows installation

Examples use Windows PowerShell, the project under your Music folder and the private LAN hostname upi.aisolution.in.net.

## 1. Prepare the release

Use a separate staging folder so extraction cannot overwrite your working copy. The ZIP contains a top-level `UPI-Gateway-SHPMP` directory, vendor dependencies and built frontend assets. Python, npm and a Composer update are unnecessary for this package.

```powershell
$root = 'C:\Users\JITENDRA\Music\UPI-Gateway-SHPMP'
$zip = Join-Path $HOME 'Downloads\UPI-SHPMP.0.1.0.zip'
$stage = Join-Path $HOME ('Music\upi-stage-' + (Get-Date -Format yyyyMMdd-HHmmss))
Expand-Archive -LiteralPath $zip -DestinationPath $stage -ErrorAction Stop
$new = Join-Path $stage 'UPI-Gateway-SHPMP'
Set-Location $new
'artisan','vendor\autoload.php','public\build\manifest.json','.env.example','BANKING-v1.0.1.md' |
    ForEach-Object { if (!(Test-Path $_)) { throw "Missing file $_" } }
```

Keep this PowerShell session open for the paths used below. A second terminal needs its own variables. Keep all backups outside the web root.

## 2. Check PHP and MySQL

```powershell
Get-Command php,php-cgi.exe
php -v
php --ini
php -m
Get-Service -Name 'MySQL*'
Test-NetConnection 127.0.0.1 -Port 3306
```

If PHP or MySQL is missing, install [PHP for Windows](https://windows.php.net/download/) 8.6.x x64 NTS for FastCGI and [MySQL Community Server](https://dev.mysql.com/downloads/mysql/) 8.4 with its Windows service. Add the PHP folder to PATH and create php.ini from php.ini-production if absent. For a fresh web server extract the [Nginx Windows build](https://nginx.org/en/download.html) into the directory used in section 4.

Use PHP 8.6.x for CLI and the web process. Verify PDO, pdo_mysql, OpenSSL, mbstring, tokenizer, JSON, cURL, fileinfo, XML, DOM, session, ctype and BCMath. In the loaded php.ini enable missing dynamic extensions from the matching PHP distribution. Built-in modules need no duplicate entries. Restart PHP processes after changes.

```ini
display_errors = Off
log_errors = On
expose_php = Off
cgi.fix_pathinfo = 0
```

Use a private writable error log. For cURL certificate errors configure `curl.cainfo` and `openssl.cafile` with a trusted CA bundle, including your private root when needed. Leave certificate verification enabled. If PHP CLI and web disagree, check which executable and php.ini the FastCGI service uses.

For this machine the MySQL service was previously named `MySQL01`. Start it from elevated PowerShell only if stopped. Locate the client even if it is absent from PATH.

```powershell
$mysqlBin = 'C:\Program Files\MySQL\MySQL Server 8.4\bin'
& "$mysqlBin\mysql.exe" --version
```

Optional clean-copy test before entering any secrets, with PDO SQLite enabled. Run only in the disposable staging copy without .env or cached configuration. The test uses in-memory SQLite. Production uses MySQL. Look for **BANK TEST PASS** even if CLI deprecation notices appear.

```powershell
Set-Location $new
php tests/banking.php
```

For a fresh install after testing, repeat section 1 in a new staging folder to exclude test logs and caches.

## 3. Upgrade the existing installation

**Do not create an installer flag, regenerate APP_KEY, run migrate:fresh or replace your database.** Preserve .env, storage, storage/installed, application key, private files and the machine's verification identity. Losing the old key can make saved credentials unreadable.

1. Schedule downtime. Stop scheduled gateway tasks and queue workers after current jobs finish. Pause customer traffic and pause new orders.
2. Keep a protected file backup and a consistent database dump. Replace database name and backup username if different. Use a database operator with backup privileges. The command prompts for the password.

```powershell
Set-Location $root
if (!(Test-Path .env) -or !(Test-Path .\storage\installed)) { throw 'Check the existing installation before continuing.' }
$backup = Join-Path $HOME ('UPI-backups\' + (Get-Date -Format yyyyMMdd-HHmmss))
New-Item -ItemType Directory -Path $backup -Force | Out-Null
& "$mysqlBin\mysqldump.exe" --host=127.0.0.1 --user=root --password --single-transaction --no-tablespaces --result-file="$backup\gateway.sql" upi_gateway
if ($LASTEXITCODE -ne 0 -or (Get-Item "$backup\gateway.sql").Length -eq 0) { throw 'Database backup failed' }
robocopy $root "$backup\app" /E /XJ /R:1 /W:1
if ($LASTEXITCODE -ge 8) { throw 'File backup failed' }
```

3. Confirm the backup contains .env and the installed marker. Verify the database backup on an isolated database before a production upgrade. Restrict backup access.
4. For the same PHP 8.6 base project, compare the 14 files listed in `BANKING-v1.0.1.md` in the new release. Merge any local changes, especially routes and controllers. The block below copies those files only. **Run it only if overwriting these files is appropriate.** For another base version, compare the whole application and dependencies first. If you merged local edits manually, skip the copy loop and clear caches after placing your merged files.

```powershell
Set-Location $root
$files = Get-Content "$new\BANKING-v1.0.1.md" | ForEach-Object {
    if ($_ -match '^- ((app|resources|routes)/.+\.php)$') { $Matches[1] }
}
if ($files.Count -ne 14) { throw 'Review the release file list manually.' }
foreach ($file in $files) {
    if (!(Test-Path (Join-Path $new $file))) { throw "Missing $file" }
}
php artisan down
if ($LASTEXITCODE -ne 0) { throw 'Could not enter maintenance mode' }
foreach ($file in $files) {
    Copy-Item -LiteralPath (Join-Path $new $file) -Destination (Join-Path $root $file) -Force -ErrorAction Stop
}
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan migrate:status
```

No new banking migration is required on the matching base. Review unrelated pending migrations individually before applying them. Continue at section 6. Keep maintenance mode until checks succeed.

## 4. Fresh install only — database and web server

If an existing application folder is present, stop and use section 3. For a new installation move the clean release into place.

```powershell
Set-Location $HOME
if (Test-Path $root) { throw 'Existing application folder found.' }
Move-Item -LiteralPath $new -Destination $root -ErrorAction Stop
Set-Location $root
& "$mysqlBin\mysql.exe" -u root -p
```

In the MySQL prompt, replace the example password with a unique generated secret. This creates a dedicated user scoped to one database. Preserve the same host in the installer.

```sql
CREATE DATABASE upi_gateway CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'upi_app'@'127.0.0.1' IDENTIFIED BY 'REPLACE_WITH_A_UNIQUE_LONG_PASSWORD';
GRANT ALL PRIVILEGES ON upi_gateway.* TO 'upi_app'@'127.0.0.1';
EXIT;
```

Test the application account before running the wizard.

```powershell
& "$mysqlBin\mysql.exe" -h 127.0.0.1 -u upi_app -p upi_gateway -e 'SELECT DATABASE();'
```

### DNS and TLS

For LAN use, point the private DNS A record for `upi.aisolution.in.net` at the gateway machine, previously `192.168.1.7`. Configure clients to use your private DNS and trust the issuing private CA. Install only the public root certificate on clients. Keep the private key on the server. The HTTPS certificate must cover this hostname.

```powershell
Resolve-DnsName upi.aisolution.in.net
Resolve-DnsName upi.aisolution.in.net -Server 192.168.1.7
```

A mobile customer outside the private network needs a reachable checkout hostname, public DNS and trusted HTTPS, or approved private connectivity. Plan that hostname before onboarding providers.

### FastCGI and Nginx example

Use the existing PHP handler if one is already running. Otherwise test a loopback-only handler in a separate PowerShell window. This command runs in the foreground. For unattended operation use your Windows process supervisor to restart failed PHP processes. A single foreground process is suitable for initial testing only.

```powershell
Set-Location 'C:\Users\JITENDRA\Music\UPI-Gateway-SHPMP'
Get-NetTCPConnection -LocalPort 9076 -State Listen -ErrorAction SilentlyContinue
# Only if the port is free
php-cgi.exe -b 127.0.0.1:9076
```

Give the PHP service identity read access to the application and modify access to storage and bootstrap/cache. The installer also needs temporary permission to create .env in the project root. Remove extra write permissions after setup. Give Nginx read access to public assets. Do not grant Everyone full control.

Add the following server blocks inside the existing Nginx `http` block. Replace both TLS paths and the FastCGI address if needed. Keep the installation restricted to the operator during setup. If installing remotely, use your exact management address in the allow list. On macOS and Linux replace the Windows paths, operator addresses, ports and FastCGI target as specified in the Unix instructions. The sample uses a local browser resolving the private name to this server.

```nginx
server {
    listen 80;
    server_name upi.aisolution.in.net;
    return 301 https://upi.aisolution.in.net$request_uri;
}
server {
    listen 443 ssl;
    server_name upi.aisolution.in.net;
    root C:/Users/JITENDRA/Music/UPI-Gateway-SHPMP/public;
    index index.php;
    ssl_certificate     C:/certs/upi-fullchain.pem;
    ssl_certificate_key C:/certs/upi-key.pem;
    ssl_protocols TLSv1.2 TLSv1.3;

    # Temporary setup access. Replace with your operator address.
    allow 127.0.0.1;
    allow 192.168.1.7;
    deny all;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }
    location ~ ^/(index|install)\.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTPS on;
        fastcgi_param HTTP_PROXY "";
        fastcgi_pass 127.0.0.1:9076;
    }
    location ~* \.php(?:/|$) { return 404; }
    location ~ /\. { return 404; }
}
```

Use the actual Nginx installation directory. Test before reload. If Nginx is stopped start it with `.\nginx.exe` after the test succeeds.

```powershell
Push-Location 'C:\Program Files (x86)\nginx'
.\nginx.exe -t
if ($LASTEXITCODE -eq 0) { .\nginx.exe -s reload }
Pop-Location
```

## 5. Fresh install only — browser wizard

1. From the application root open the 30-minute setup window. The installed marker prevents reopening the installer on an existing deployment.

```powershell
Set-Location $root
if (Test-Path .\storage\installed) { throw 'Already installed' }
New-Item -ItemType File -Path .\storage\enable-install -Force
```

2. Open [the installer](https://upi.aisolution.in.net/install.php). Check extensions, session support, paths, asset checks and private-file protection.
3. Read the one-time token locally after initialization. Keep it private.

```powershell
(Get-Content .\storage\installer-setup-token -Raw).Split(':')[0]
```

4. Confirm `https://upi.aisolution.in.net`, enter the token, review the licence and supply the empty database details. Use `127.0.0.1`, port `3306`, database `upi_gateway` and user `upi_app`. Test and save. The wizard writes .env and generates APP_KEY. Use **Resume saved setup** if interrupted after saving.
5. Run migrations through the wizard, create the administrator with a unique password and finish. Verify the marker and remove the temporary flag even if pausing setup.

```powershell
Remove-Item .\storage\enable-install -ErrorAction SilentlyContinue
Test-Path .\storage\installed
Test-Path .\.env
```

Both checks should return True on success. Change the Nginx PHP matcher to `location ~ ^/index\.php$ {` so the catch-all denies install.php. Replace the temporary allow list with the intended LAN or VPN rules. Retest Nginx and reload. Never expose the installation wizard publicly.


---

**Shared configuration and operation for all three platforms starts here.**

## 6. Configure the application after installation or upgrade

For the macOS example keep `APP_URL=https://upi.aisolution.in.net:8443` in place of the sample below. On Linux verify .env is readable by www-data after editing. Open the existing file with `notepad.exe .\.env` on Windows or `nano .env` on macOS and Linux. Edit existing lines rather than appending duplicate keys. Preserve APP_KEY, database credentials and any working site-specific settings. These are selected settings, not a replacement .env.

```dotenv
APP_NAME="UPI Gateway"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://upi.aisolution.in.net
TRUSTED_PROXIES=
ALLOW_REGISTRATION=True
SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SESSION_DOMAIN=null
SESSION_PATH=/
CACHE_STORE=database
CACHE_LIMITER=database
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=90
GATEWAY_ORDER_EXPIRY_MINUTES=15
GATEWAY_PROVIDER_TIMEZONE=Asia/Kolkata
GATEWAY_WEBHOOK_ALLOW_INSECURE=false
GATEWAY_ALLOW_INSECURE_REDIRECTS=false
GATEWAY_CSP_ENFORCE=true
```

- Set ALLOW_REGISTRATION to true only when accepting merchant signups. False hides public signup and returns 404 at /register. Changing encryption settings on an existing system can invalidate active sessions.
- With Nginx terminating TLS directly into FastCGI as shown, pass HTTPS on. If an HTTP reverse proxy sits in front, configure only its trusted source IPs in TRUSTED_PROXIES and have it overwrite forwarded headers. Keep the same HTTPS hostname throughout login and password confirmation.
- For a single machine, use one stable verification node ID across web, scheduler and queue workers. Preserve an existing valid ID. If the current value is blank or a placeholder, generate a unique line once and paste it into .env, replacing the old line.

```powershell
'GATEWAY_VERIFICATION_NODE_ID=aisolution-' + [guid]::NewGuid().ToString('N')
```

Do not use `localhost`, `node-1` or `change-me-unique-node-id`. Give separate hosts their own identities. Preserve `storage/framework/verification-node-installation-id` on the same machine. Do not change the ID to bypass a lock.

On macOS and Linux generate the value once with the command below. Paste the output into .env only if a new ID is needed.

```bash
php -r 'echo "GATEWAY_VERIFICATION_NODE_ID=upi-",bin2hex(random_bytes(16)),PHP_EOL;'
```

### Optional SMTP

The default log mailer does not send email. For real password resets and billing reminders configure a mail provider and verified sender. Adapt the example to its SMTP instructions. Keep secrets outside source control.

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME="REPLACE_WITH_SMTP_USERNAME"
MAIL_PASSWORD="REPLACE_WITH_SMTP_PASSWORD"
MAIL_FROM_ADDRESS="no-reply@example.com"
MAIL_FROM_NAME="UPI Gateway"
```

### Validate before reopening traffic

On macOS and Linux use this block. On Windows use the following PowerShell block instead. Run the maintenance exit only after checks pass.

```bash
cd "$root" || exit 1
if [ "$(uname)" = Linux ]; then
  gateway_php() { sudo -u www-data /usr/bin/php8.6 "$@"; }
else
  gateway_php() { php "$@"; }
fi
for action in config:clear route:clear view:clear migrate:status config:cache view:cache schedule:list; do
  gateway_php artisan "$action" || exit 1
done
gateway_php artisan route:list --path=bank
gateway_php artisan tinker --execute='dump(app(\App\Services\VerificationNodeIdentity::class)->nodeId());'
```

**Windows PowerShell**

```powershell
Set-Location $root
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan migrate:status
php artisan config:cache
php artisan view:cache
php artisan route:list --path=bank
php artisan tinker --execute="dump(app(\App\Services\VerificationNodeIdentity::class)->nodeId());"
php artisan schedule:list
```

Stop on any exception or unexpected pending migration. Expect GET and POST on `accounts/{account}/banking`, POST on `api/webhooks/bank/{accountId}` and the intended unique node ID. If Tinker is unavailable, inspect the node ID in the deployed settings and verify through the app logs.

On macOS or Linux inspect the node setting with `grep "^GATEWAY_VERIFICATION_NODE_ID=" .env` and `printenv GATEWAY_VERIFICATION_NODE_ID`. Check service overrides too. On Windows, for an ignored node ID, clear config first. Check the active environment file and any Windows override. Never print the complete environment.

```powershell
php artisan config:clear
Select-String -Path .\.env -Pattern '^GATEWAY_VERIFICATION_NODE_ID='
Get-Item Env:GATEWAY_VERIFICATION_NODE_ID -ErrorAction SilentlyContinue
php artisan tinker --execute="dump(app()->environmentFilePath(), config('gateway.verification_node_id'));"
```

Correct stale service environment variables, then rebuild the configuration cache and restart PHP and queue processes. If you used maintenance mode and all checks passed, run `php artisan up`. Resume scheduled tasks and workers.

## 7. Run the scheduler and webhook worker

### Linux background processing

For the Debian or Ubuntu paths above, create the following files using sudoedit. If using a different PHP binary or FPM user, change the paths and user together. Run a single scheduler and a separate worker. Avoid duplicate cron jobs.

`/etc/systemd/system/upi-queue.service`

```ini
[Unit]
Description=UPI Gateway queue
After=network-online.target mysql.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/UPI-Gateway-SHPMP
ExecStart=/usr/bin/php8.6 artisan queue:work database --queue=default --sleep=3 --tries=6 --timeout=60
Restart=always
RestartSec=5
TimeoutStopSec=120

[Install]
WantedBy=multi-user.target
```

`/etc/systemd/system/upi-scheduler.service`

```ini
[Unit]
Description=Run UPI Gateway scheduled tasks
After=mysql.service

[Service]
Type=oneshot
User=www-data
Group=www-data
WorkingDirectory=/var/www/UPI-Gateway-SHPMP
ExecStart=/usr/bin/php8.6 artisan schedule:run
```

`/etc/systemd/system/upi-scheduler.timer`

```ini
[Unit]
Description=UPI Gateway minute timer

[Timer]
OnCalendar=*-*-* *:*:00
AccuracySec=1s
Unit=upi-scheduler.service

[Install]
WantedBy=timers.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now upi-queue.service upi-scheduler.timer
systemctl list-timers upi-scheduler.timer
sudo journalctl -u upi-queue -u upi-scheduler -n 40 --no-pager
```

For maintenance stop the timer and allow an active scheduler run to finish, then stop the queue. After the upgrade restart both with `sudo systemctl restart upi-queue.service upi-scheduler.timer`.

### macOS background processing

Use two per-user LaunchAgents under the same account as Homebrew. They operate while the user is logged in and the machine is awake. For a public payment deployment choose an always-on host. Run from the installed project directory after completing setup. This example creates new labels only. Check for existing tasks first.

```bash
cd "$root" || exit 1
phpbin="$(brew --prefix php@8.6)/bin/php"
agents="$HOME/Library/LaunchAgents"
mkdir -p "$agents" "$root/storage/logs"
for job in scheduler queue; do
  label="local.upigateway.$job"
  file="$agents/$label.plist"
  test ! -e "$file" || { echo "Already exists $file"; continue; }
  if [ "$job" = scheduler ]; then
    args='<string>schedule:run</string>'
  else
    args='<string>queue:work</string><string>database</string><string>--queue=default</string><string>--stop-when-empty</string><string>--tries=6</string><string>--timeout=60</string>'
  fi
  cat > "$file" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<plist version="1.0"><dict>
<key>Label</key><string>$label</string>
<key>WorkingDirectory</key><string>$root</string>
<key>ProgramArguments</key><array><string>$phpbin</string><string>artisan</string>$args</array>
<key>StartInterval</key><integer>60</integer>
<key>RunAtLoad</key><true/>
<key>StandardOutPath</key><string>$root/storage/logs/$job.log</string>
<key>StandardErrorPath</key><string>$root/storage/logs/$job-error.log</string>
</dict></plist>
PLIST
  plutil -lint "$file" && launchctl bootstrap "gui/$(id -u)" "$file"
done
launchctl print "gui/$(id -u)/local.upigateway.scheduler"
launchctl print "gui/$(id -u)/local.upigateway.queue"
```

If paths contain XML special characters, escape them in the plist before loading. For updates use `launchctl bootout "gui/$(id -u)" "$file"` for each plist, then `launchctl bootstrap "gui/$(id -u)" "$file"` after maintenance. Check the log files and configure rotation. The one-minute worker may delay callbacks by up to a minute.

### Windows background processing

From separate PowerShell windows in the project folder run these foreground commands for testing.

```powershell
winget install -e --id OpenJS.NodeJS.LTS
winget install -e --id PHP.PHP.8.6
winget install -e --id Oracle.MySQL --version 8.4.9
```

```powershell
php artisan schedule:work
```

```powershell
php artisan queue:work database --queue=default --sleep=3 --tries=6 --timeout=60
```

For unattended Windows operation use Task Scheduler instead of leaving those terminals open. Obtain the absolute PHP path using `(Get-Command php.exe).Source`. Create two tasks. Use that executable in **Program/script** and the project root in **Start in**. Set the tasks to run even when logged off with a restricted user that can read .env and write storage and bootstrap/cache. Configure **Do not start a new instance** for each task.

| Task | Trigger | Arguments |
|---|---|---|
| Gateway scheduler | Every minute indefinitely | `artisan schedule:run` |
| Gateway queue | Every minute indefinitely | `artisan queue:work database --queue=default --stop-when-empty --tries=6 --timeout=60 --sleep=3` |

The once-per-minute worker can add delivery latency. For low latency supervise the continuous worker instead. Do not run both scheduler approaches. Windows PHP may lack PCNTL worker timeouts, so monitor stuck processes and enforce finite network timeouts. The scheduler dispatches webhook outbox events and checks pending orders each minute. Billing and retention jobs run separately.

```powershell
php artisan schedule:list
php artisan queue:failed
Get-Content .\storage\logs\laravel.log -Tail 40
```

After deployment use `php artisan queue:restart` for long-running workers and ensure the supervisor starts them again. Investigate failures before retrying. A retry can deliver an event twice.

## 8. Create a merchant and configure direct banking

1. Open [Login](https://upi.aisolution.in.net/login). Sign in with the administrator created during installation.
2. Use an existing merchant or enable registration temporarily and register a separate merchant. Review and approve it in the administrator's merchant list. Check plan eligibility and account limits if payment-link creation is unavailable.
3. Sign in as the merchant and open [UPI Accounts](https://upi.aisolution.in.net/accounts). Admin preview is read-only.
4. For an existing **UPI merchant** account select **Direct banking integration** on its card. A regular **Any UPI ID** account lacks the merchant metadata needed for this link.
5. For a new account open [Add UPI account](https://upi.aisolution.in.net/accounts/create), select **Direct banking integration · UPI merchant**, and enter a label, registered payee name, acquiring bank, assigned four-digit MCC, merchant UPI ID and optional daily limit. Preserve leading zeros. Use the details assigned by your acquiring bank.
6. Save the account. This creates a real receiving account and opens the banking page. Check default account and rotation settings before creating any live orders.

### Choose the verification method

| Option | What to enter | Behaviour in v1.0.1 |
|---|---|---|
| IndusInd UPI Transaction Enquiry API | Environment, merchant ID, HTTPS endpoint, optional client ID and key reference, interval | Saves enquiry configuration only |
| Bank payment confirmation webhook | Environment, merchant ID, optional key reference | Shows the reserved callback URL |
| Bank transaction reporting API | Environment, merchant ID, HTTPS endpoint, optional client ID and key reference, interval | Saves reporting configuration only |
| Manual UTR verification | No bank API fields | Removes the saved draft and keeps manual review |

Each new save replaces the previous draft for that account. Values are encrypted using the Laravel application key. Endpoints must omit embedded credentials, query strings and fragments. The requested interval range is 10–86,400 seconds. A key reference is a label only. Never paste a bank secret, password, PIN, OTP or private key into these fields.

**Bank onboarding:** Visit the [IndusInd developer portal](https://sandbox.indusind.com/). Ask about UPIMerchantAPI and UPITransactionEnquiryAPI, order reference support, sandbox payloads, authentication, signature verification, callback retries, reversal handling and production approval. An approved connector must still be implemented and tested before automatic payments can be trusted. See [NPCI's UPI FAQ](https://www.npci.org.in/what-we-do/upi/faqs) for merchant onboarding.

## 9. Webhooks and customer redirects

| Direction | Where configured | Expected result |
|---|---|---|
| Bank → gateway | `/api/webhooks/bank/{accountId}` | Reserved. POST returns 503 while disconnected. Do not register this URL with the bank. |
| Gateway → merchant site | [API & Webhooks](https://upi.aisolution.in.net/settings) | Signed POST events to the separate Live and Sandbox endpoints you operate |
| Customer browser → merchant site | Allowed redirect domains in settings and `redirect_url` on the order | Browser returns after confirmed payment. A return URL alone proves nothing about funds. |

### Outgoing merchant notifications

1. Deploy an HTTPS POST receiver on a publicly resolvable hostname with a valid certificate. Use distinct paths for Sandbox and Live. The default port is 443. The gateway rejects raw IPs and private, reserved or loopback DNS results. An address resolving to 192.168.1.7 will fail this check even with trusted TLS. Keep the safety checks enabled.
2. Save the correct URL in each section of Settings. For a LAN-only test with no public receiver, leave the endpoints blank and use the authenticated order status API.
3. Use separate signing secrets. Copy newly generated secrets to protected server configuration when displayed. Coordinate rotation with the receiver.
4. On receipt parse `X-Signature` as `t={timestamp},v1={hex}`. Reject timestamps outside five minutes. Compute HMAC-SHA256 using the signing secret over the timestamp, a literal dot and the **unmodified raw JSON bytes**. Compare with a constant-time function such as PHP hash_equals before processing.
5. Deduplicate signed event_id transactionally. Apply event_sequence per order. Verify order number, client_order_id, currency, amount, environment and paid status before fulfilling once. A test event must never trigger real delivery.
6. Return 2xx after durable acceptance. Inspect transaction delivery attempts and failed jobs if a callback is missing. See [built-in API documentation](https://upi.aisolution.in.net/docs) and `docs/WEBHOOK-OUTBOX.md`.

For redirects, allow the merchant site's exact host and supply a valid HTTPS return URL during order creation. The patched paid page shows a receipt for three seconds and offers **Continue now** when a permitted destination exists. Without one it stays on the receipt. Keep webhook endpoints separate from browser return pages.

## 10. Test without transferring money

Generate **Sandbox** credentials in Settings. Use the example for your platform.

### macOS and Linux sandbox test

Run in Bash from the deployed project root. Use the full origin including port. The example uses PHP cURL so credentials are read from standard input and stay out of process arguments. Use a private terminal with tracing disabled.

```bash
set +x
read -r -p 'Gateway HTTPS origin including port if needed: ' origin
read -r -s -p 'Sandbox key: ' key; echo
read -r -s -p 'Sandbox secret: ' secret; echo
sandbox_api() {
  printf '%s\n%s\n' "$key" "$secret" | php -r '
    $base = rtrim($argv[1],"/");
    $key = trim(fgets(STDIN));
    $secret = trim(fgets(STDIN));
    if (parse_url($base, PHP_URL_SCHEME)!=="https" || !str_starts_with($key,"test_key_") || !str_starts_with($secret,"test_sec_")) exit("Check HTTPS and sandbox keys\n");
    $id = $argv[2];
    $ch = curl_init($base."/api/v1/orders".($id === "" ? "" : "/".rawurlencode($id)));
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>["Accept: application/json","Content-Type: application/json","X-Api-Key: ".$key,"X-Api-Secret: ".$secret]]);
    if ($id === "") curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode(["amount"=>10,"client_order_id"=>"TEST".bin2hex(random_bytes(6))]));
    $body = curl_exec($ch);
    if ($body === false) exit(curl_error($ch)."\n");
    echo "HTTP ",curl_getinfo($ch,CURLINFO_HTTP_CODE),PHP_EOL,$body,PHP_EOL;
  ' "$origin" "$1"
}
sandbox_api ""
```

Check HTTP 201, sandbox environment, test true and the correct /sandbox/pay/ URL. Open it and choose a simulated outcome. Copy the returned order_id and run this in the same shell.

```bash
read -r -p 'Sandbox order ID: ' order_id
if [ -n "$order_id" ]; then sandbox_api "$order_id"; fi
unset key secret order_id
unset -f sandbox_api
```

### Windows sandbox test

In a private PowerShell session enter only Sandbox credentials when prompted. This example omits payment_account_id and uses the internal simulator. The secret is briefly in process memory. Avoid shared terminals and transcripts.

```powershell
$base = 'https://upi.aisolution.in.net'
$key = Read-Host 'Sandbox API key'
if ($key -cnotlike 'test_key_*') { throw 'Check that you selected Sandbox keys before continuing.' }
$secret = Read-Host 'Sandbox API secret' -AsSecureString
$auth = [System.Net.NetworkCredential]::new('', $secret)
$headers = @{
    'X-Api-Key' = $key
    'X-Api-Secret' = $auth.Password
    'Accept' = 'application/json'
}
$body = @{ amount = 10; client_order_id = 'TEST' + [guid]::NewGuid().ToString('N').Substring(0,12) } | ConvertTo-Json
$result = Invoke-RestMethod -Method Post -Uri "$base/api/v1/orders" -Headers $headers -ContentType 'application/json' -Body $body
$result.data | Select-Object order_id,environment,test,status,payment_url
```

Confirm the environment is sandbox, test is true and the returned URL is on your gateway under `/sandbox/pay/`. Open it, select a simulation outcome, then check the same order in that PowerShell session.

```powershell
$id = $result.data.order_id
if (!$id) { throw 'No order ID returned' }
$status = Invoke-RestMethod -Method Get -Uri "$base/api/v1/orders/$id" -Headers $headers
$status.data | Select-Object order_id,client_order_id,status,amount,environment,test
Remove-Variable headers,secret,auth,key
```

Use a new order for each simulation. Verify success, failure and expired cases. Check that Sandbox notifications go only to the Sandbox receiver. Never use live keys to work around a failed Sandbox request.

### Real merchant QR review

Only after bank onboarding and merchant approval, create a controlled order at [Create payment link](https://upi.aisolution.in.net/orders/create). Confirm the selected UPI ID, payee and amount before anyone pays. This flow can move real money.

- Customer pays once and submits the 12-digit reference. The order enters Review.
- The merchant checks the credited account in the bank statement independently. Match the exact amount, unique UTR and order. If ambiguous, keep it under review and investigate. Never approve from a screenshot alone.
- In this build the merchant review form accepts the bank-verified UTR and amount. The implementation checks the submitted reference, amount and prior use, then marks the order paid on approval. It cannot check the statement itself. This differs from the older note in docs/INSTALLATION.md.
- Reopen the order and verify the receipt, redirect and merchant webhook. Do not ask a debited customer to pay again because checkout still says Pending.

## 11. Troubleshooting

On macOS check `brew services list`, `nginx -t` and the LaunchAgent logs. On Linux check `sudo systemctl status php8.6-fpm mysql nginx`, `sudo nginx -t` and `sudo journalctl -u php8.6-fpm -n 40`. A missing socket usually means the configured FPM listen address differs from fastcgi_pass. For permission errors verify access to every parent directory, storage and bootstrap/cache. Avoid global write permissions.

```bash
# macOS or Linux, from the project root
tail -n 60 storage/logs/laravel.log
```

Use sudo for that log on Linux if required. The table uses Windows examples where explicitly indicated.

| Symptom | Check first |
|---|---|
| Installer 404 | Existing marker, expired 30-minute flag, Nginx access rules and public root. Never remove the installed marker to force setup. |
| Nginx 502 | PHP process, FastCGI port or socket and Nginx error log. On Windows check `Test-NetConnection 127.0.0.1 -Port 9076`. |
| 419 Page Expired or password confirmation loop | Hostname, HTTPS, proxy headers, secure cookie, sessions table, persistent APP_KEY and PHP clock. Clear only this site's cookies after correcting the configuration. |
| Database error 1045 or 1146 | MySQL username, host grant, selected schema and migration status. Avoid manual creation of missing Laravel tables. |
| Verification node exception | Check section 6. Replace the placeholder, clear cached configuration and restart workers. |
| Banking option missing | Confirm the merchant QR type, signed-in owner, appropriate views and routes. Clear old view and route caches. |
| Manual verification still displayed | Expected for all three bank drafts. Saving a draft does not enable polling. |
| Bank webhook returns 503 | Intentional pending bank connector implementation. |
| Merchant webhook rejected | Check public DNS, HTTPS, port 443, distinct endpoint URLs, scheduler, worker, signing secret and server time. |
| cURL error 60 | Check the CA bundle loaded in web and CLI PHP. Never disable peer verification. |
| Paid order stays on receipt | Check redirect_url, allowed domain, actual paid status and checkout patch. |
| 500 Server Error | Capture the first exception below. Redact API keys, personal information and transaction details before sharing. |

```powershell
Set-Location $root
Select-String -Path .\storage\logs\laravel.log -Pattern '\.ERROR:' -Context 0,8 | Select-Object -Last 1
# To watch only new lines, reproduce the issue once and stop with Ctrl+C
Get-Content .\storage\logs\laravel.log -Tail 0 -Wait
```

## 12. Acceptance checklist and rollback

- [ ] HTTPS login succeeds. Requests for /.env, /storage/logs/laravel.log and /vendor/autoload.php return 403 or 404.
- [ ] Debug is off, the installation is locked and the correct host is configured.
- [ ] Backup can be restored and includes the original encryption key.
- [ ] Two separate merchants cannot access each other's bank settings.
- [ ] All three drafts save, replace and clear correctly. Active verification remains manual.
- [ ] Sandbox checkout, order query and configured webhook delivery work.
- [ ] Scheduler tasks run, workers restart, logs are private and SMTP is tested if enabled.
- [ ] No bank automation is advertised until an approved connector has passed sandbox and production acceptance checks.

**Rollback:** Pause traffic and workers. Restore the backed-up versions of changed files and move newly added banking files out of the application. Preserve current .env, APP_KEY, storage and database. Clear route, configuration and view caches. Validate login, recent orders and delivery state before reopening. This banking update does not require a database rollback. Restoring an old database after new payments can lose transactions. Reconcile any intervening payments and callbacks before considering database recovery.


### Verification scope and references

PHP 8.6.1 CLI tests on Linux with temporary SQLite passed for account creation, QR fields, encrypted drafts, validation, cross-account access control and the intentionally disconnected callback. Native Windows and macOS services and live PHP-FPM, MySQL, HTTPS, SMTP and bank connections were not tested. Run the checklist on each target host before enabling traffic.

- Package documents include PHP86.md, BANKING-v1.0.1.md and docs/WEBHOOK-OUTBOX.md.
- Homebrew packages for [PHP](https://formulae.brew.sh/formula/php), [MySQL 8.4](https://formulae.brew.sh/formula/mysql@8.4) and [Nginx](https://formulae.brew.sh/formula/nginx).
- [Laravel deployment](https://laravel.com/docs/12.x/deployment), [queues](https://laravel.com/docs/12.x/queues) and [scheduling](https://laravel.com/docs/12.x/scheduling).
