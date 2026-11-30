# Deploying this API to a Contabo VPS

A complete, in-order guide: from the email Contabo sends you to a working API
with TLS, a queue worker and backups.

Written for **Ubuntu 24.04 LTS** (22.04 works the same; the PHP package names
are identical). The server needs root, which a Contabo VPS gives you.

Two things this guide assumes, and both matter:

- **MySQL 8**, not MariaDB. Bangla search uses a full-text index with the ngram
  parser, which MariaDB does not have. Ubuntu's `mysql-server` package is
  MySQL 8, so installing it the way this guide does is correct. (If you ever
  end up on MariaDB, set `DB_CONNECTION=mariadb` in `.env`: the index migration
  then skips itself and search falls back to a substring match. Everything else
  works unchanged.)
- **You are not installing cPanel.** You do not need it for this - see
  [the note at the end](#a-note-on-cpanel) if you were planning to.

The SMS gateway is not needed yet: with `SMS_DRIVER=log`, customers register
with an **email address** and one-time codes are written to the log. Adding the
gateway later is [two files and one line of `.env`](#when-the-client-gives-you-the-sms-gateway).

---

## Contents

1. [Before you start: `.env` is committed to this repo](#0-before-you-start-env-is-committed-to-this-repo)
2. [First hour on the server: accounts, SSH, firewall](#1-first-hour-on-the-server)
3. [DNS](#2-dns)
4. [Install the software](#3-install-the-software)
5. [MySQL](#4-mysql)
6. [Get the code](#5-get-the-code)
7. [`.env`, line by line](#6-env-line-by-line)
8. [Migrate, seed, cache](#7-migrate-seed-cache)
9. [nginx and TLS](#8-nginx-and-tls)
10. [The queue worker](#9-the-queue-worker)
11. [The scheduler](#10-the-scheduler)
12. [Check it works](#11-check-it-works)
13. [Backups](#12-backups)
14. [Every deploy after the first](#13-every-deploy-after-the-first)
15. [When the SMS gateway arrives](#when-the-client-gives-you-the-sms-gateway)
16. [When SSLCommerz credentials arrive](#when-the-client-gives-you-sslcommerz)
17. [Couriers: Steadfast, Pathao, RedX](#couriers-steadfast-pathao-redx)
18. [When things go wrong](#when-things-go-wrong)

---

## 0. Before you start: `.env` is committed to this repo

`.env` is tracked in git. If you deploy with `git pull`, **every deploy would
overwrite the server's settings with the local ones** - pointing the live site
at `localhost`, turning debug on, and restoring a database password that is not
the server's.

Fix it once, on your machine, before the first deploy:

```sh
git rm --cached .env
printf '\n.env\n' >> .gitignore
git commit -m "Stop tracking .env"
git push
```

The file stays on your computer; git stops carrying it. `.env.example` remains
as the template, and it is the current one - the tracked `.env` is older and is
missing the OTP, SMS, SSLCommerz, media and newer rate-limit keys.

Treat every credential that was in that file as public knowledge. The server
gets its own database password, its own `APP_KEY` and its own admin password.

---

## 1. First hour on the server

Contabo emails you an IP address and a root password. Everything in this
section is done once and then forgotten.

### Log in and update

```sh
ssh root@YOUR_SERVER_IP
apt update && apt upgrade -y
```

### Set the hostname and timezone

```sh
hostnamectl set-hostname api.yourdomain.com
timedatectl set-timezone Asia/Dhaka
```

The application itself runs on UTC (`APP_TIMEZONE=UTC` in `.env`) and converts
for display. Setting the server clock to Dhaka only makes log files and cron
schedules read naturally to you - keep both as they are here.

### Create a user to deploy as

Working as root is how servers get broken by accident.

```sh
adduser deploy                       # give it a real password
usermod -aG sudo deploy
rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy   # if you used an SSH key
```

### SSH keys, then lock the door

On **your own machine**, if you do not already have a key:

```sh
ssh-keygen -t ed25519 -C "deploy@ecommerce-api"
ssh-copy-id deploy@YOUR_SERVER_IP
```

Confirm `ssh deploy@YOUR_SERVER_IP` works **in a second terminal** before
continuing - if you lock yourself out here, only Contabo's rescue console gets
you back in.

Then, on the server, edit `/etc/ssh/sshd_config`:

```
PermitRootLogin no
PasswordAuthentication no
```

```sh
systemctl restart ssh
```

### Firewall

A Contabo VPS arrives with everything open.

```sh
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw enable
ufw status
```

MySQL (3306) and Redis (6379) are deliberately **not** opened: both are reached
over localhost only.

### fail2ban and automatic security updates

```sh
apt install -y fail2ban unattended-upgrades
systemctl enable --now fail2ban
dpkg-reconfigure --priority=low unattended-upgrades
```

### Swap

Contabo VPSs usually ship with none, and MySQL plus a composer install can
spike. Two gigabytes of insurance:

```sh
fallocate -l 2G /swapfile
chmod 600 /swapfile
mkswap /swapfile
swapon /swapfile
echo '/swapfile none swap sw 0 0' >> /etc/fstab
sysctl vm.swappiness=10
echo 'vm.swappiness=10' >> /etc/sysctl.conf
```

Check what you are working with before tuning anything later:

```sh
free -h      # RAM
nproc        # CPU cores
df -h        # disk
```

---

## 2. DNS

At your domain registrar, point the API's hostname at the VPS:

| Type | Name | Value |
|---|---|---|
| `A` | `api` | `YOUR_SERVER_IP` |

That gives `api.yourdomain.com`. The frontend developer's app will live
somewhere else (`shop.yourdomain.com`, Vercel, wherever) - you only need its
final URL for `APP_FRONTEND_URL` and `CORS_ALLOWED_ORIGINS`.

Wait for it to resolve before running certbot:

```sh
dig +short api.yourdomain.com     # must print your server's IP
```

---

## 3. Install the software

From here on, log in as `deploy` and use `sudo`.

```sh
sudo apt install -y software-properties-common
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update

sudo apt install -y \
  php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml \
  php8.4-curl php8.4-zip php8.4-gd php8.4-bcmath php8.4-intl \
  php8.4-redis php8.4-opcache \
  nginx mysql-server redis-server supervisor git unzip curl

curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

The application needs **PHP 8.3 or newer**; 8.4 is what it is developed
against. Why the less obvious extensions:

| Extension | Needed for |
|---|---|
| `gd` | resizing product images - **must have WebP support**, checked below |
| `zip` | reading and writing `.xlsx` spreadsheets (openspout) |
| `mbstring` | Bangla text everywhere, and the PDF renderer |
| `intl` | locale-aware formatting |
| `redis` | cache, queue and sessions |
| `bcmath` | required by dependencies |
| `opcache` | compiles PHP once instead of on every request |

**Check WebP now.** Without it, every image upload fails:

```sh
php -r 'var_dump(gd_info()["WebP Support"]);'    # must print bool(true)
```

### PHP settings

Edit `/etc/php/8.4/fpm/php.ini`:

```ini
upload_max_filesize = 25M
post_max_size = 55M
memory_limit = 512M
max_execution_time = 120

opcache.enable = 1
opcache.memory_consumption = 256
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 0
```

`25M` is not arbitrary: product imports accept files up to 20 MB, and the
request needs headroom above that.

`opcache.validate_timestamps = 0` makes PHP never re-check files for changes,
which is what you want on a server - but it means **a deploy has no effect
until PHP-FPM is reloaded**. Step 13 does that.

### PHP-FPM workers

Edit `/etc/php/8.4/fpm/pool.d/www.conf`. A safe rule: each PHP process uses
roughly 60 MB, and you want to leave 2 GB for MySQL, Redis and the OS.

With 8 GB of RAM:

```ini
pm = dynamic
pm.max_children = 40
pm.start_servers = 8
pm.min_spare_servers = 4
pm.max_spare_servers = 12
pm.max_requests = 500
```

With 4 GB, halve `pm.max_children` to 20.

```sh
sudo systemctl restart php8.4-fpm
```

### Redis

Redis holds the cache, the queue and the rate-limit counters. Cap its memory so
it can never squeeze MySQL. Edit `/etc/redis/redis.conf`:

```
maxmemory 512mb
maxmemory-policy allkeys-lru
```

```sh
sudo systemctl restart redis-server
redis-cli ping        # PONG
```

---

## 4. MySQL

```sh
sudo mysql_secure_installation
```

Answer: set a root password, remove anonymous users, disallow remote root,
remove the test database, reload privileges.

Confirm it really is MySQL 8:

```sh
mysql --version       # must say "mysql ... 8.x", not "MariaDB"
```

Create the database and its user:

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

Keep that password - it goes into `.env` next.

Optional but worth it on a small VPS. In `/etc/mysql/mysql.conf.d/mysqld.cnf`,
under `[mysqld]`:

```ini
innodb_buffer_pool_size = 2G      # about a quarter of 8 GB
max_connections = 100
```

```sh
sudo systemctl restart mysql
```

---

## 5. Get the code

```sh
sudo mkdir -p /var/www
sudo chown deploy:www-data /var/www
cd /var/www

git clone https://github.com/you/ecommerce-api.git ecommerce-api
cd ecommerce-api
git checkout main          # or feature/store-build until it is merged

composer install --no-dev --optimize-autoloader
```

`--no-dev` leaves out PHPUnit, PHPStan and the debug tooling.

If the repository is private, deploy with an SSH key: generate one on the
server (`ssh-keygen -t ed25519 -C "contabo-deploy"`) and add
`~/.ssh/id_ed25519.pub` to the repository as a read-only deploy key.

---

## 6. `.env`, line by line

```sh
cp .env.example .env
nano .env
```

Change **exactly these**. Anything not listed stays as `.env.example` has it.

### Application

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.yourdomain.com
APP_FRONTEND_URL=https://shop.yourdomain.com
APP_FORCE_HTTPS=true
TRUSTED_PROXIES=
```

**On a staging server, use `APP_ENV=staging` instead of `production`.** It
changes three things, all of them wanted on a box you are testing against:

- the [stand-in OTP code](#verifying-mobile-numbers-before-the-sms-gateway)
  works, so sign-up by phone can be tested with no SMS gateway - under
  `production` it is ignored whatever `.env` says;
- Eloquent runs in strict mode, so a missing eager load raises a 500 instead of
  quietly firing extra queries. That is a feature here: it catches on staging
  what would otherwise be a slow page in production. If one does surface, the
  fix is the missing `with()`, not turning strictness off;
- `migrate:fresh` is allowed, so the database can be rebuilt from scratch.

`APP_DEBUG` stays `false` either way - with it on, 500 responses carry a full
stack trace in the JSON body.

- `APP_DEBUG=false` matters more than usual: with it on, 500 responses include
  a full stack trace in the JSON body.
- `APP_FRONTEND_URL` is where password-reset links, payment redirects and
  newsletter unsubscribe links point. It is the **frontend's** URL, not this
  API's.
- `TRUSTED_PROXIES` stays empty when nginx on this same box is the only thing
  in front of PHP. Set it to `*` **only** if you later put Cloudflare or a load
  balancer in front - without it every request would appear to come from the
  proxy and all the per-IP rate limits would collapse into one bucket.
- Leave `SECURITY_HSTS_ENABLED=false` until TLS is working on every subdomain.
  Turning it on too early can make a misconfigured subdomain unreachable in
  browsers for months.
- `APP_KEY` stays empty for now; it is generated in the next step.

### Database

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=ecommerce_api
DB_USERNAME=ecommerce_api
DB_PASSWORD=the-password-from-step-4
```

### Cache, queue, sessions

```dotenv
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
FILESYSTEM_DISK=local

REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=null
```

Sessions are unused today (the API uses bearer tokens) but must be right for
the later switch to cookie authentication.

### CORS

```dotenv
CORS_ALLOWED_ORIGINS=https://shop.yourdomain.com
```

Exact origins, comma separated, no trailing slash, never `*`. While the
frontend developer works locally against this server, add their origin:

```dotenv
CORS_ALLOWED_ORIGINS=https://shop.yourdomain.com,http://localhost:5173
```

### Mail

Order confirmations, invoices, one-time codes and the newsletter all go through
this. **Use an SMTP relay, not the VPS itself**: providers commonly restrict
outbound port 25, and mail sent straight from a fresh VPS address lands in spam
because the IP has no reputation. Any of Amazon SES, Mailgun, Postmark, Brevo
or Zoho works; you need host, port 587, username and password.

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.yourprovider.com
MAIL_PORT=587
MAIL_USERNAME=your-smtp-username
MAIL_PASSWORD=your-smtp-password
MAIL_SCHEME=smtp                # port 587 upgrades to TLS by itself; use smtps only with port 465
MAIL_FROM_ADDRESS="no-reply@yourdomain.com"
MAIL_FROM_NAME="${APP_NAME}"
```

`MAIL_SCHEME` is `smtp` or `smtps`, nothing else: this Laravel version rejects
`tls` (the old `MAIL_ENCRYPTION` value) and then no mail goes out at all.

Then add the provider's SPF and DKIM records to your domain's DNS, or the mail
will still be filtered.

Until the relay exists you can leave `MAIL_MAILER=log`: nothing is sent, and
messages (including one-time codes) are written to
`storage/logs/laravel.log` - fine for testing, useless for customers.

### SMS - leave exactly as it is

```dotenv
SMS_DRIVER=log
SMS_LOG_CHANNEL=
```

Codes go to the log. **Do not invent a driver name here**: a name with no
driver behind it throws on the first message sent.

### Verifying mobile numbers before the SMS gateway

```dotenv
OTP_MASTER_CODE=123456
```

With this set, **`123456` verifies any mobile number**, so sign-up by phone,
Buy Now and phone password reset can all be tested before a gateway exists.
Pick your own six digits; the value is not special.

It is a master key to every phone number in the database, so it is fenced in:

| Fence | Effect |
|---|---|
| Phone numbers only | An email address always needs its real code - email already has a working delivery route |
| Never in production | Ignored outright when `APP_ENV=production`, whatever `.env` says. This is why a staging box wants `APP_ENV=staging` |
| Logged | Every use is written to the security activity log as `otp_master_code_used`, and to `laravel.log` at warning level |

Real codes keep working alongside it, and using it still consumes any
outstanding code for that number, so a message already sent cannot be replayed
afterwards.

**Delete this line the day the SMS gateway is connected**, and the fences stop
mattering.

### The first administrator

```dotenv
ADMIN_NAME="Store Owner"
ADMIN_EMAIL=owner@yourdomain.com
ADMIN_PASSWORD="a-long-password-you-will-change"
```

You will clear `ADMIN_PASSWORD` right after the first seed. While it is empty,
nothing is created - so a later deploy can never quietly re-add an account with
a known password.

### Payments and Google - empty until the client provides them

```dotenv
SSLCOMMERZ_STORE_ID=
SSLCOMMERZ_STORE_PASSWORD=
SSLCOMMERZ_SANDBOX=true

GOOGLE_CLIENT_ID=
```

With no store id, the online payment method is simply not offered and the shop
takes cash on delivery and bank transfer. With no Google client id,
`POST /api/v1/auth/google` answers `503`. Neither breaks anything else.

### API documentation for the frontend developer

```dotenv
SCRAMBLE_DOCS_TOKEN=a-long-random-string
```

They can then open `https://api.yourdomain.com/docs/api` by sending the header
`X-Docs-Token: a-long-random-string`. Leave it empty and the page stays shut to
everyone.

---

## 7. Migrate, seed, cache

```sh
cd /var/www/ecommerce-api

php artisan key:generate        # writes a fresh APP_KEY into .env
php artisan migrate --force     # --force is required in production
php artisan db:seed --force     # roles, BD divisions and districts, the owner
php artisan storage:link
```

`db:seed` is idempotent: it creates the permissions and the two reserved roles,
seeds the 8 divisions and 64 districts, and creates the owner from
`ADMIN_EMAIL`/`ADMIN_PASSWORD`. Running it twice changes nothing.

**Now empty `ADMIN_PASSWORD` in `.env`**, sign in once and change the password
through the API.

Want the demo catalogue to click through while testing? On a staging server
only - it creates a customer whose password is in the repository:

```sh
php artisan db:seed --class=DemoStoreSeeder --force
```

### Cache the configuration

```sh
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

> After `config:cache`, **`.env` is not read at all**. Every later change to
> `.env` needs `php artisan config:cache` again to take effect. This is why
> nothing in this codebase calls `env()` outside `config/`.

### Permissions

nginx and PHP-FPM run as `www-data`; you deploy as `deploy`. Both need access.

```sh
sudo chown -R deploy:www-data /var/www/ecommerce-api
sudo find /var/www/ecommerce-api -type f -exec chmod 664 {} \;
sudo find /var/www/ecommerce-api -type d -exec chmod 775 {} \;
sudo chmod -R ug+rwx /var/www/ecommerce-api/storage /var/www/ecommerce-api/bootstrap/cache
```

`storage/` holds uploaded images, generated invoices, report files, the PDF
renderer's scratch directory and the logs. If it is not writable by `www-data`,
uploads and PDFs fail with a 500.

---

## 8. nginx and TLS

Create `/etc/nginx/sites-available/ecommerce-api`:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name api.yourdomain.com;

    root /var/www/ecommerce-api/public;
    index index.php;

    charset utf-8;

    # Product imports are up to 20 MB; a B2B request carries up to five
    # 10 MB attachments. Leave headroom.
    client_max_body_size 55M;

    # The API answers in JSON; let nginx compress it.
    gzip on;
    gzip_types application/json application/javascript text/css;
    gzip_min_length 1024;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    # Uploaded images, served straight off disk through the storage symlink.
    location /storage {
        expires 30d;
        add_header Cache-Control "public";
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;

        # Spreadsheet imports and report builds can take a while.
        fastcgi_read_timeout 120;
    }

    # Never serve the dotfiles sitting beside the code.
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

Certbot edits the file above to listen on 443 and redirects port 80, and
installs a renewal timer. Check it:

```sh
sudo certbot renew --dry-run
```

TLS is not optional here: bearer tokens and the payment callbacks both travel
over it.

---

## 9. The queue worker

Without a worker, **no order email is ever sent, no spreadsheet import runs, no
report file is built and no newsletter goes out**. Orders are still placed
correctly - the work just queues up and waits.

Create `/etc/supervisor/conf.d/ecommerce-api-worker.conf`:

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
numprocs=2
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

- `numprocs=2` is right for a few CPU cores. One is enough at low traffic.
- `--tries=1` is deliberate: the long jobs here (imports, report builds) record
  their own failure on a database row instead of being blindly retried.
- `--max-time=3600` recycles each worker hourly so nothing can accumulate.

---

## 10. The scheduler

Without this, **an abandoned online payment holds its stock for ever.**

```sh
sudo crontab -u www-data -e
```

One line:

```cron
* * * * * cd /var/www/ecommerce-api && php artisan schedule:run >> /dev/null 2>&1
```

That single entry drives everything in `routes/console.php`:

| When | What |
|---|---|
| every 5 minutes | cancel unpaid online orders and put their stock back |
| hourly | ask the gateway how refunds are getting on |
| every 2 hours | ask the couriers about parcels whose webhook never arrived |
| 02:30 | delete activity-log entries older than a year |
| 03:00 | delete uploads nothing ever claimed |
| 03:15 | delete sign-ups that never verified |
| 03:20 | close visitor carts untouched for 30 days (`VISITOR_CART_TTL_DAYS`) |
| 03:30 | delete spent one-time codes |
| 04:00 | delete expired report files |
| 08:00 | email the low-stock digest |

Confirm the list on the server with `php artisan schedule:list`.

---

## 11. Check it works

```sh
curl https://api.yourdomain.com/api/v1/health
curl https://api.yourdomain.com/api/v1/settings
```

Sign in as the owner:

```sh
curl -X POST https://api.yourdomain.com/api/v1/auth/login \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"login":"owner@yourdomain.com","password":"the-admin-password"}'
```

Then point Postman at it: open the environment that came with
`postman/ecommerce-api.postman_collection.json`, set `base_url` to
`https://api.yourdomain.com`, and run the folders in order.

Check the moving parts are alive:

```sh
sudo supervisorctl status                  # workers RUNNING
php artisan schedule:list                  # the eight entries above
redis-cli ping                             # PONG
tail -f storage/logs/laravel.log           # where one-time codes appear
```

---

## 12. Backups

The orders are the business. Contabo sells automatic backups as an add-on -
worth having, but it snapshots the whole machine, which is not the same as a
database you can restore a single table from.

A nightly dump, kept for fourteen days:

```sh
sudo mkdir -p /var/backups/ecommerce-api
sudo chown deploy:deploy /var/backups/ecommerce-api
crontab -e        # as deploy, not www-data
```

```cron
30 2 * * * mysqldump --single-transaction --quick --routines \
  -u ecommerce_api -p'the-password' ecommerce_api \
  | gzip > /var/backups/ecommerce-api/db-$(date +\%F).sql.gz \
  && find /var/backups/ecommerce-api -name 'db-*.sql.gz' -mtime +14 -delete
```

Also back up `storage/app/public` - the uploaded product images live there and
are not in the database - and `storage/app/private`, which holds the trade
licences and national ID cards from business applications. Those are personal
documents: keep the backup copies encrypted and access to them as tight as on
the server.

**Copy both off the server.** A backup on the same machine is not a backup:
rclone to object storage, or pull them nightly to another box. And restore one
at least once, onto a scratch database, before you need to.

---

## 13. Every deploy after the first

```sh
cd /var/www/ecommerce-api

php artisan down --retry=60

git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force

php artisan config:cache
php artisan route:cache
php artisan event:cache

php artisan queue:restart
sudo systemctl reload php8.4-fpm

php artisan up
```

Two of these are easy to forget and produce baffling bugs:

- **`queue:restart`** - workers hold the old code in memory, so the site runs
  new code while the worker runs the old.
- **`systemctl reload php8.4-fpm`** - with `opcache.validate_timestamps = 0`,
  PHP keeps serving the previously compiled files until FPM is reloaded.

---

## When the client gives you the SMS gateway

Three steps, and nothing else in the application changes - every place that
sends a text already goes through one interface.

**1. Write the driver**, `app/Services/Sms/AlphaSmsSender.php` (name it after
the gateway):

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
        // $to arrives normalised as +8801XXXXXXXXX. Most Bangladeshi gateways
        // want 8801XXXXXXXXX, so the plus is stripped.
        Http::timeout(15)->asForm()->post('https://api.example.com/sendsms', [
            'api_key' => $this->apiKey,
            'sender_id' => $this->senderId,
            'msisdn' => ltrim($to, '+'),
            'message' => $message,
        ])->throw();
    }
}
```

**2. Register it** in `app/Services/Sms/SmsManager.php`, beside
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

The method name is what matters: `createAlphaDriver()` is what makes
`SMS_DRIVER=alpha` work.

---

## When the client gives you SSLCommerz

```dotenv
SSLCOMMERZ_STORE_ID=their-store-id
SSLCOMMERZ_STORE_PASSWORD=their-store-password
SSLCOMMERZ_SANDBOX=false        # true while testing with sandbox credentials
```

`php artisan config:cache`, and the online method appears at checkout by
itself.

Then **register the IPN URL in the SSLCommerz merchant panel**:

```
https://api.yourdomain.com/api/v1/payments/sslcommerz/ipn
```

Without it, a shopper who closes the tab after paying never confirms their
order, and it expires with their money taken. This is the most commonly missed
step of the whole integration.

---

## Couriers: Steadfast, Pathao, RedX

Nothing goes in `.env`. The owner enters each courier's keys in the back
office (**Couriers**), where they are stored encrypted with `APP_KEY`.

> **`APP_KEY` must never change on a server that has courier keys saved.** A
> new key makes the saved ones unreadable; the owner would have to enter them
> all again. Back `.env` up with the database.

For each courier the client uses:

1. **Get merchant API access** from the courier. Steadfast: API key and
   secret key from the merchant panel. Pathao: client id and client secret
   from the developer page, plus the merchant email and password. RedX: an
   API access token from support.
2. **Enter them** under Couriers, press **Check the keys**, and for Pathao
   (required) or RedX (optional) pick the pickup store. Then switch it on.
3. **Register the webhook** in the courier's merchant panel. The settings
   screen shows each courier's webhook address and secret:
   - Steadfast: paste the address as the callback URL and the secret as the
     auth token.
   - Pathao: Developer API → Webhook Integration. Paste the address and the
     secret, and tick at least *Delivered*, *Partial Delivery* and *Returned*.
     Pathao tests the address when it is saved; this API answers that test.
   - RedX: send the address to RedX support; they set it up.

Without the webhook, orders still update - the scheduler asks every two hours -
just later.

**Pathao and RedX have test servers** (the *test mode* switch). Steadfast does
not: every Steadfast booking is a real parcel that a rider will come for.

---

## When things go wrong

| Symptom | Cause |
|---|---|
| Every image upload fails | `gd` built without WebP - check `gd_info()` |
| A change to `.env` does nothing | `config:cache` is holding the old values; run it again |
| New code has no effect after a deploy | PHP-FPM not reloaded (opcache), or `queue:restart` not run |
| 500 on any upload or PDF | `storage/` not writable by `www-data` |
| Uploads over a few MB fail | `client_max_body_size` in nginx and `upload_max_filesize`/`post_max_size` in php.ini |
| No emails; imports stuck "queued" | the queue worker is not running: `sudo supervisorctl status` |
| Unpaid orders never release their stock | cron is not running `schedule:run` |
| Orders stay Pending after a successful payment | the IPN URL is not registered in the merchant panel |
| Delivered parcels take hours to show as Delivered | the courier's webhook is not registered; the two-hourly check is catching them instead |
| Every courier says its keys are wrong after a redeploy | `APP_KEY` changed, so the saved keys cannot be decrypted; enter them again |
| Frontend gets CORS errors | `CORS_ALLOWED_ORIGINS` must list the exact origin, with scheme and no trailing slash |
| Every visitor shares one rate limit | `TRUSTED_PROXIES` unset while behind Cloudflare or a load balancer |
| Bangla search returns nothing sensible | the server is MariaDB, not MySQL 8 - set `DB_CONNECTION=mariadb` and search falls back to a substring match |
| `/docs/api` returns 403 | send the `X-Docs-Token` header matching `SCRAMBLE_DOCS_TOKEN` |

Logs, in the order worth reading:

```sh
tail -f /var/www/ecommerce-api/storage/logs/laravel.log
tail -f /var/log/nginx/ecommerce-api-error.log
tail -f /var/www/ecommerce-api/storage/logs/worker.log
```

Keep the application log from filling the disk - in `.env`:

```dotenv
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning
```

`daily` rotates and keeps fourteen files. `warning` stops routine noise; drop
to `debug` temporarily when chasing something.

---

## A note on cPanel

You mentioned cPanel earlier. On your own VPS you do not need it, and for this
application it mostly gets in the way:

- It costs a monthly licence per server.
- It installs its own Apache, PHP and MySQL alongside what this guide sets up,
  and they fight over ports 80 and 443.
- Laravel wants its `public/` directory as the web root; cPanel wants
  `public_html`, which means either a symlink or moving files around on every
  deploy.
- Its PHP is managed through EasyApache rather than `apt`, so extension changes
  go through a different tool than the one you would use for everything else.

cPanel earns its keep when you are hosting many sites for many clients, or when
somebody non-technical needs a GUI for email accounts and DNS. For one API on
one VPS, the setup above is simpler, faster and free.

If the client insists on it, install cPanel **on a fresh machine before
anything else** - it does not sit happily on top of an existing LAMP stack -
and the differences are: the code goes in `/home/username/`, the web root is a
symlink from `public_html` to the project's `public/`, PHP is selected in
MultiPHP Manager, cron is set in cPanel's Cron Jobs page, and the queue worker
runs from cron (`queue:work --stop-when-empty --max-time=55` every minute)
because shared cPanel has no supervisor.
