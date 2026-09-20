# Deploying this API to a server

Written for a staging ("development live") server on Ubuntu 22.04 or 24.04 with
nginx. A production server is the same, with the differences called out.

The application needs **PHP 8.3 or newer**; 8.4 is what it is developed against
and what this guide installs.

Nothing here needs the SMS gateway: with `SMS_DRIVER=log`, customers register
with an **email address** and codes are written to the log instead of being
texted. [Adding the gateway](#when-the-client-gives-you-the-sms-gateway) later
is two new files and one line of `.env`.

Everything below is in the order you should do it.

---

## 0. Read this first: `.env` is committed to this repository

`.env` is tracked in git. On a server that is deployed with `git pull`, **every
deploy would overwrite the server's settings with the local ones** - pointing
the live site at `localhost`, turning debug on, and restoring a database
password that is not the server's.

Fix it once, before the first deploy, on your machine:

```sh
git rm --cached .env
printf '\n.env\n' >> .gitignore
git commit -m "Stop tracking .env"
git push
```

The file stays on your machine; git simply stops carrying it. `.env.example`
remains in the repository as the template, and it is the **current** one -
the tracked `.env` is older and is missing the OTP, SMS, SSLCommerz, media and
newer rate-limit keys.

Treat the credentials that were in the tracked file as public: the server gets
its own database password, its own `APP_KEY`, and its own admin password.

---

## 1. Packages on the server

```sh
sudo apt update
sudo apt install -y software-properties-common
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update

sudo apt install -y \
  php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml \
  php8.4-curl php8.4-zip php8.4-gd php8.4-bcmath php8.4-intl php8.4-redis \
  nginx mysql-server redis-server supervisor unzip git curl

curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

Why each of the less obvious ones:

| Extension | Needed for |
|---|---|
| `gd` | resizing product images (**must have WebP support** - see below) |
| `zip` | reading and writing `.xlsx` spreadsheets (openspout) |
| `mbstring` | Bangla text throughout, and mPDF |
| `intl` | locale-aware formatting |
| `redis` | the cache, queue and session driver |
| `bcmath` | required by some of the payment/spreadsheet dependencies |

**Check WebP before going further.** Without it every image upload fails:

```sh
php8.4 -r 'var_dump(gd_info()["WebP Support"]);'   # must print bool(true)
```

### PHP settings

Edit **`/etc/php/8.4/fpm/php.ini`** and set:

```ini
upload_max_filesize = 25M
post_max_size = 25M
memory_limit = 512M
max_execution_time = 120
```

`25M` is not arbitrary: product imports accept files up to 20 MB
(`app/Http/Requests/Api/V1/Admin/ImportProductsRequest.php`), and the request
needs headroom above that.

Then:

```sh
sudo systemctl restart php8.4-fpm
```

### MySQL

Must be **MySQL 8**. Bangla search uses a full-text index with the ngram parser
(`database/migrations/2026_09_19_191743_add_search_index_to_products_table.php`),
which MySQL 5.7 does not have. MariaDB will not work either.

```sh
sudo mysql
```

```sql
CREATE DATABASE ecommerce_api CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'ecommerce_api'@'127.0.0.1' IDENTIFIED BY 'a-long-random-password';
GRANT ALL PRIVILEGES ON ecommerce_api.* TO 'ecommerce_api'@'127.0.0.1';
FLUSH PRIVILEGES;
EXIT;
```

Keep that password; it goes into `.env` in step 3.

---

## 2. Get the code

```sh
sudo mkdir -p /var/www
sudo chown -R $USER:www-data /var/www
cd /var/www
git clone <your-repository-url> ecommerce-api
cd ecommerce-api
git checkout feature/store-build      # or main, once it is merged

composer install --no-dev --optimize-autoloader
```

`--no-dev` matters: it leaves out PHPUnit, PHPStan and the debug tooling.

---

## 3. `.env` on the server

```sh
cp .env.example .env
nano .env
```

Change **exactly these lines**. Everything not listed can stay as
`.env.example` has it.

### Application

| Line | Change to | Why |
|---|---|---|
| `APP_ENV=local` | `APP_ENV=production` | switches off developer conveniences |
| `APP_DEBUG=true` | `APP_DEBUG=false` | **with this on, 500 responses include a stack trace in the JSON body** |
| `APP_KEY=` | leave empty for now | generated in step 4 |
| `APP_URL=http://localhost:8000` | `APP_URL=https://api.yourdomain.com` | the exact scheme and host clients call |
| `APP_FRONTEND_URL=http://localhost:5173` | `APP_FRONTEND_URL=https://shop.yourdomain.com` | password-reset links, payment redirects and unsubscribe links point here |
| `APP_FORCE_HTTPS=false` | `APP_FORCE_HTTPS=true` | |
| `TRUSTED_PROXIES=` | `TRUSTED_PROXIES=*` **only if** Cloudflare or a load balancer sits in front | without it every request looks like it comes from the proxy, and all the per-IP rate limits collapse into one bucket |

Leave `SECURITY_HSTS_ENABLED=false` until TLS is working on every subdomain;
turning it on early can make a misconfigured subdomain unreachable in browsers
for months.

### Database

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=ecommerce_api
DB_USERNAME=ecommerce_api
DB_PASSWORD=the-password-from-step-1
```

### Cache, queue and sessions → Redis

```dotenv
SESSION_DRIVER=redis
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true

QUEUE_CONNECTION=redis
CACHE_STORE=redis
FILESYSTEM_DISK=local
```

On a staging box the `database` driver would also work, but the queue would
compete with the shop for the same tables. Redis is already installed; use it.

### CORS

```dotenv
CORS_ALLOWED_ORIGINS=https://shop.yourdomain.com
```

Exact origins, comma separated, no trailing slash, never `*`. If the frontend
developer is working locally against this server, add their origin too:
`https://shop.yourdomain.com,http://localhost:5173`.

### Mail

Order confirmations, invoices, OTP emails and the newsletter all need this.
With `MAIL_MAILER=log` nothing is sent - which is fine for a first smoke test,
but customers will never receive a code, so sign-up by email will not work
end to end.

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.yourprovider.com
MAIL_PORT=587
MAIL_USERNAME=your-smtp-username
MAIL_PASSWORD=your-smtp-password
MAIL_SCHEME=tls
MAIL_FROM_ADDRESS="no-reply@yourdomain.com"
MAIL_FROM_NAME="${APP_NAME}"
```

### SMS - leave it alone for now

```dotenv
SMS_DRIVER=log
SMS_LOG_CHANNEL=
```

Codes go to `storage/logs/laravel.log`. Do not invent a driver name here: a
name with no driver behind it throws on the first message.

### The first administrator

```dotenv
ADMIN_NAME="Store Owner"
ADMIN_EMAIL=owner@yourdomain.com
ADMIN_PASSWORD="a-long-password-you-will-change"
```

You will **clear `ADMIN_PASSWORD` after the first seed** (step 4). Nothing is
created while it is empty, so a later deploy cannot quietly re-add an account.

### Payments and Google - leave empty until the client provides them

```dotenv
SSLCOMMERZ_STORE_ID=
SSLCOMMERZ_STORE_PASSWORD=
SSLCOMMERZ_SANDBOX=true

GOOGLE_CLIENT_ID=
```

With no store id, the online payment method is simply not offered and the shop
takes cash on delivery and bank transfer. With no Google client id,
`POST /api/v1/auth/google` answers `503`. Neither breaks anything else.

### The API documentation (useful on staging)

```dotenv
SCRAMBLE_DOCS_TOKEN=some-long-random-string
```

The frontend developer can then open `https://api.yourdomain.com/docs/api`
by sending the header `X-Docs-Token: some-long-random-string`. Leave it empty
on a real production server and the page stays shut to everyone.

---

## 4. Install, migrate, seed

```sh
cd /var/www/ecommerce-api

php artisan key:generate            # writes a fresh APP_KEY into .env
php artisan migrate --force         # --force is required in production
php artisan db:seed --force         # roles, BD divisions/districts, the owner
php artisan storage:link
```

`db:seed` runs `DatabaseSeeder`, which is idempotent: it creates the roles and
permissions, seeds the 8 divisions and 64 districts, and creates the owner from
`ADMIN_EMAIL`/`ADMIN_PASSWORD`. Running it twice changes nothing.

**Then empty `ADMIN_PASSWORD` in `.env`**, sign in once, and change the password
through the API.

Want the demo catalogue on staging to click through?

```sh
php artisan db:seed --class=DemoStoreSeeder --force
```

Never on production - it creates a customer with a published password.

### Cache the configuration

```sh
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

> After `config:cache`, `.env` is **not read at all**. Any change to `.env`
> needs `php artisan config:cache` again to take effect. This is why nothing in
> this codebase calls `env()` outside `config/`.

### File permissions

```sh
sudo chown -R www-data:www-data /var/www/ecommerce-api/storage
sudo chown -R www-data:www-data /var/www/ecommerce-api/bootstrap/cache
sudo chmod -R 775 /var/www/ecommerce-api/storage
sudo chmod -R 775 /var/www/ecommerce-api/bootstrap/cache
```

`storage/` holds uploaded images, generated invoices, report files, mPDF's
scratch directory and the logs. If it is not writable by `www-data`, uploads
and PDFs fail with a 500.

---

## 5. nginx

Create **`/etc/nginx/sites-available/ecommerce-api`**:

```nginx
server {
    listen 80;
    server_name api.yourdomain.com;

    root /var/www/ecommerce-api/public;
    index index.php;

    charset utf-8;

    # Product imports are up to 20 MB; leave headroom above that.
    client_max_body_size 25M;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;

        # Report exports and spreadsheet imports can take a while.
        fastcgi_read_timeout 120;
    }

    # Never serve the dotfiles that sit beside the code.
    location ~ /\.(?!well-known).* {
        deny all;
    }

    access_log /var/log/nginx/ecommerce-api-access.log;
    error_log  /var/log/nginx/ecommerce-api-error.log;
}
```

```sh
sudo ln -s /etc/nginx/sites-available/ecommerce-api /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl reload nginx
```

### TLS

```sh
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d api.yourdomain.com
```

Certbot rewrites the file above to listen on 443 and redirect port 80. TLS is
not optional: bearer tokens and the payment callbacks both travel over it.

---

## 6. The queue worker

Without a worker: **no order emails, no imports, no report files, no
newsletter.** Orders are still placed correctly - the work just queues up and
never runs.

Create **`/etc/supervisor/conf.d/ecommerce-api-worker.conf`**:

```ini
[program:ecommerce-api-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/ecommerce-api/artisan queue:work redis --sleep=3 --tries=1 --max-time=3600
directory=/var/www/ecommerce-api
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/ecommerce-api/storage/logs/worker.log
stopwaitsecs=3600
```

```sh
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl start ecommerce-api-worker:*
sudo supervisorctl status
```

`--tries=1` is deliberate: the jobs that matter here (imports, report builds)
record their own failures on a database row rather than being blindly retried.

`--max-time=3600` recycles the worker hourly so a leak can never accumulate.

---

## 7. The scheduler

Without it, **an abandoned online payment holds its stock for ever.**

```sh
sudo crontab -u www-data -e
```

Add exactly one line:

```cron
* * * * * cd /var/www/ecommerce-api && php artisan schedule:run >> /dev/null 2>&1
```

That single entry drives all of these (`routes/console.php`):

| When | What |
|---|---|
| every 5 minutes | cancel unpaid online orders and release their stock |
| hourly | ask the gateway how refunds are getting on |
| 02:30 | delete activity-log entries older than a year |
| 03:00 | delete uploads nothing ever claimed |
| 03:15 | delete sign-ups that never verified |
| 03:30 | delete spent one-time codes |
| 04:00 | delete expired report files |
| 08:00 | email the low-stock digest |

---

## 8. Check it works

```sh
curl https://api.yourdomain.com/api/v1/health
# {"status":"healthy", ...}

curl https://api.yourdomain.com/api/v1/settings
# the store name and the payment methods on offer
```

Then sign in as the owner and confirm the token comes back:

```sh
curl -X POST https://api.yourdomain.com/api/v1/auth/login \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"login":"owner@yourdomain.com","password":"the-admin-password"}'
```

Point the Postman collection at the server by setting `base_url` in its
environment to `https://api.yourdomain.com`, and run the folders as usual.

Check the worker and the scheduler are actually alive:

```sh
sudo supervisorctl status                       # worker RUNNING
php artisan schedule:list                       # the eight entries above
tail -f storage/logs/laravel.log                # and where OTP codes appear
```

---

## 9. Every deploy after the first

```sh
cd /var/www/ecommerce-api

php artisan down --retry=60

git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force

php artisan config:cache
php artisan route:cache
php artisan event:cache

php artisan queue:restart          # workers hold the old code in memory
sudo systemctl reload php8.4-fpm

php artisan up
```

`queue:restart` is easy to forget and produces the strangest bugs: the site
runs new code while the worker keeps running the old.

---

## When the client gives you the SMS gateway

Three steps, and no other file changes:

**1. Write the driver** - `app/Services/Sms/{Gateway}SmsSender.php`:

```php
<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;

class AlphaSmsSender implements SmsSender
{
    public function __construct(
        protected string $apiKey,
        protected string $senderId,
    ) {}

    public function send(string $to, string $message): void
    {
        // $to arrives normalised as +8801XXXXXXXXX. Most BD gateways want
        // 8801XXXXXXXXX, so strip the plus.
        Http::timeout(15)->asForm()->post('https://api.example.com/sendsms', [
            'api_key' => $this->apiKey,
            'sender_id' => $this->senderId,
            'msisdn' => ltrim($to, '+'),
            'message' => $message,
        ])->throw();
    }
}
```

**2. Register it** in `app/Services/Sms/SmsManager.php`, next to
`createLogDriver()`:

```php
protected function createAlphaDriver(): SmsSender
{
    return new AlphaSmsSender(
        (string) $this->config->get('sms.drivers.alpha.api_key'),
        (string) $this->config->get('sms.drivers.alpha.sender_id'),
    );
}
```

and add its settings to `config/sms.php` under `drivers`:

```php
'alpha' => [
    'api_key' => env('SMS_API_KEY'),
    'sender_id' => env('SMS_SENDER_ID'),
],
```

**3. Switch it on** in `.env`, then `php artisan config:cache`:

```dotenv
SMS_DRIVER=alpha
SMS_API_KEY=...
SMS_SENDER_ID=...
```

The method name matters: `createAlphaDriver()` is what makes `SMS_DRIVER=alpha`
work. Nothing else in the application changes - every place that sends a text
already goes through this interface.

---

## When the client gives you SSLCommerz

```dotenv
SSLCOMMERZ_STORE_ID=their-store-id
SSLCOMMERZ_STORE_PASSWORD=their-store-password
SSLCOMMERZ_SANDBOX=false      # true while testing with sandbox credentials
```

`php artisan config:cache`, and the online method appears at checkout by itself.

Then **register the IPN URL in the SSLCommerz merchant panel**:

```
https://api.yourdomain.com/api/v1/payments/sslcommerz/ipn
```

Without it, a shopper who closes the tab after paying never confirms their
order, and it expires with their money taken. This is the single most
commonly missed step of the whole integration.

---

## When things go wrong

| Symptom | Cause |
|---|---|
| Every image upload fails | `gd` built without WebP - check `gd_info()` |
| `.env` change does nothing | `config:cache` is holding the old values; run it again |
| 500 on any upload or PDF | `storage/` not writable by `www-data` |
| Uploads over a few MB fail | `client_max_body_size` in nginx, and `upload_max_filesize`/`post_max_size` in php.ini |
| No emails, imports stuck "queued" | the queue worker is not running: `sudo supervisorctl status` |
| Orders stuck Pending after payment | the IPN URL is not registered in the merchant panel |
| Unpaid orders never release stock | cron is not running `schedule:run` |
| Frontend gets CORS errors | `CORS_ALLOWED_ORIGINS` must list the exact origin, with scheme, no trailing slash |
| Every visitor shares one rate limit | `TRUSTED_PROXIES` not set while behind Cloudflare or a load balancer |
| `/docs/api` returns 403 | send `X-Docs-Token` matching `SCRAMBLE_DOCS_TOKEN` |

Logs to read, in this order: `storage/logs/laravel.log`,
`/var/log/nginx/ecommerce-api-error.log`, `storage/logs/worker.log`.

---

## Before real customers (not needed on staging)

- **Database backups**, tested by restoring one. The orders are the business.
- Log rotation for `storage/logs` (`logrotate`, or set `LOG_CHANNEL=daily`).
- Uptime monitoring on `GET /api/v1/health`.
- `SECURITY_HSTS_ENABLED=true` once TLS covers every subdomain.
- A second server means `storage/` must be shared, or media must move to an
  external provider - otherwise half the image requests will 404.
