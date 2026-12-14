# Deploying the API with VPSPilot

VPSPilot builds the repository's `Dockerfile` and runs it as one container.
That container runs everything the API needs, under supervisord:

| Process | Does |
| --- | --- |
| nginx + php-fpm | serves the API on port 8080 |
| `artisan queue:work` | queued jobs on the database queue: emails, Gmail message processing, notifications |
| `artisan schedule:work` | hourly Gmail sync, daily marketing emails, follow-up reminders (`routes/console.php`) |

On every start it caches config, routes, views and events, then runs
`php artisan migrate --force` (set `RUN_MIGRATIONS=false` to skip it).

One container, not a compose file, because VPSPilot gives the app's
variables and its private database network only to the service that
receives traffic; a separate queue or scheduler container would have neither.

## 1. Database

In **Databases → New**, on the server the API will run on, create
**MySQL 8**, e.g. `offerra`. Note the database name, user and password.

Managed databases are containers on VPSPilot's private network, reachable
from the app as `vpdb-<name>` (`vpdb-offerra`). No Redis is needed: the
queue, cache and sessions all live in MySQL.

## 2. Application

**Applications → New**:

| Field | Value |
| --- | --- |
| Source | Git: the `offerra-be` repository (link it through the GitHub App for deploy-on-push) |
| Branch | `master` |
| Run as | **Docker** (not systemd: without the Dockerfile, the folder is served as plain files) |
| Dockerfile | `Dockerfile` |
| Root directory | `.` |
| Application name | `offerra-api` |
| Port (inside the container) | `8080` (nginx listens on `$PORT` instead when VPSPilot sets it) |
| Health check path | `/up` |
| Health timeout | `120` |
| Memory | `1g` |

### Keep uploads between deploys

CVs and documents (and their signed copies) are saved under
`storage/app/private`. Each deploy starts a new container, so mount a
persistent volume at:

```
/var/www/html/storage/app
```

Without it, every deploy starts with an empty folder and those files are gone.

## 3. Environment variables

Add these before the first deploy. Mark keys, secrets and passwords as secret.

```
APP_NAME=Offerra
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:...            # the CURRENT key: Google tokens are stored encrypted with it
APP_URL=https://api.offerra.click
FRONTEND_URL=https://offerra.click
LOG_CHANNEL=stderr
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=vpdb-offerra
DB_PORT=3306
DB_DATABASE=offerra
DB_USERNAME=...
DB_PASSWORD=...

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local

MAIL_MAILER=resend
MAIL_FROM_ADDRESS=hello@offerra.click
MAIL_FROM_NAME=Offerra
RESEND_API_KEY=re_...

DEEPSEEK_API_KEY=sk-...
OPENAI_API_KEY=...                      # optional: used when DeepSeek fails

GOOGLE_CLIENT_ID=...
GOOGLE_CLIENT_SECRET=...
GOOGLE_REDIRECT_URI=https://api.offerra.click/api/auth/google/callback

POLAR_SERVER=production
POLAR_ACCESS_TOKEN=polar_oat_...
POLAR_SUCCESS_URL=https://offerra.click/dashboard/billing?success=true
POLAR_CANCEL_URL=https://offerra.click/dashboard/billing?canceled=true
PAYSTACK_SECRET=sk_live_...

CRON_SECRET=...
```

`APP_KEY` must be the one the old server uses. A new key makes every stored
Google token unreadable, and every user would have to reconnect Gmail.

## 4. Domain

**Domains → Add** `api.offerra.click`, pointed at `offerra-api`. Point the DNS
A record at the server first; VPSPilot's Caddy proxy then gets the
certificate itself. Laravel trusts the proxy (private network addresses
only), so it sees HTTPS, which signed email-verification links need, and
the visitor's real IP, which the rate limits use.

## 5. After the first deploy

- **Google**: `https://api.offerra.click/api/auth/google/callback` must be an
  authorised redirect URI (unchanged if the domain stays the same).
- **Paystack**: webhook `https://api.offerra.click/api/webhooks/paystack`.
- **Polar**: webhook `https://api.offerra.click/api/webhooks/polar`.
- **No external cron.** The scheduler runs inside the container. Do not also
  call `/api/cron/run` from a cron job, or every scheduled task runs twice
  (two marketing emails a day, two reminders).

## Moving from the old server

Do this once, during the switch, so no writes land on the old database after
the dump.

1. On the old server, dump the database and pack the uploads:

   ```bash
   mysqldump --single-transaction --no-tablespaces -u offerra_user -p offerra_db > offerra.sql
   tar -czf offerra-files.tar.gz -C /var/www/offerra/shared/storage/app private
   ```

2. Copy both to the VPSPilot server, then load the database (the database
   container is `vpdb-offerra`; `docker ps` shows the names):

   ```bash
   docker exec -i vpdb-offerra mysql -u root -p offerra < offerra.sql
   ```

3. Unpack the uploads into the app's volume (the app container is
   `vp-offerra-api`):

   ```bash
   docker cp offerra-files.tar.gz vp-offerra-api:/tmp/
   docker exec vp-offerra-api sh -c 'tar -xzf /tmp/offerra-files.tar.gz -C /var/www/html/storage/app && chown -R www-data:www-data /var/www/html/storage/app && rm /tmp/offerra-files.tar.gz'
   ```

4. Point `api.offerra.click` at the VPSPilot server.

`.github/workflows/deploy.yml` still deploys to the old server over SSH on
every push to `master`. Switch it off once traffic is on VPSPilot.

## Updating

Push to `master` (with deploy-on-push on) or press **Deploy** in VPSPilot.
Each deploy builds a new image and starts it as a candidate next to the live
container. Traffic switches only once `/up` answers; a failed candidate is
removed and the live release keeps running. Earlier releases can be rolled
back from the Deployments tab. A rollback brings back the code, not the
database: keep migrations backwards compatible.
