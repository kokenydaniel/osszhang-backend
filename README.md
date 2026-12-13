# Összhang Backend

REST API for **Összhang** — a family money app.  
It stores households, users, budgets, bills, debts, savings, meters, and business orders.

This repo is the **backend**. The web app lives in the [frontend repo](https://github.com/kokenydaniel/osszhang-frontend).

---

## Live API

| | URL |
|---|---|
| **Base URL** | `https://osszhang-backend.fly.dev/api` |

Hosted on [Fly.io](https://fly.io). Database: PostgreSQL.

---

## Demo data

Every deploy runs migrations and seeds a **demo household**.  
Safe to run again — it skips if the demo already exists.

### Demo login

| Username | Password | Role |
|----------|----------|------|
| `demo` | `demo1234` | Admin |
| `viki` | `demo1234` | Member |

- Household name: **Összhang Demo**
- Both users have sample data in all modules

### Seed commands (local or SSH)

```bash
# Create demo if missing
php artisan demo:seed

# Delete old demo and create again
php artisan demo:seed --fresh
```

---

## Users and households

- **Register** (`POST /api/register`) — creates a new household and the first **admin** user.
- **Login** (`POST /api/login`) — username and password.
- **Add member** (`POST /api/household/members`) — **admin only**. Admin sets username, password, role, and permissions.
- **Update / remove member** — admin only.
- Members do **not** join with an invite code. Only the admin creates accounts.

---

## What the API does

| Module | Endpoints (examples) |
|--------|----------------------|
| **Auth** | `POST /login`, `POST /register`, `GET /me` |
| **Household** | settings, members, categories |
| **Budget** | `transactions` — income and expenses |
| **Utilities** | bills, monthly settlement |
| **Debts** | loans and payments |
| **Savings** | goals and ledger entries |
| **Investments** | investment records |
| **Meters** | meters and readings |
| **Business** | orders (+ optional Shopify import) |
| **AI** | budget tips, categorization (needs OpenAI key) |

All protected routes need a **Sanctum Bearer token**:

```http
Authorization: Bearer YOUR_TOKEN
```

---

## Tech stack

| Tool | Version |
|------|---------|
| [Laravel](https://laravel.com) | 11 |
| [PHP](https://www.php.net) | 8.3+ |
| [Laravel Sanctum](https://laravel.com/docs/sanctum) | API tokens |
| PostgreSQL | production |
| SQLite | local (default in `.env.example`) |

Optional: OpenAI (AI features), Shopify (order import).

Sensitive household data can be encrypted at rest (see `HouseholdCipherService`).

---

## Requirements

- **PHP** 8.2 or newer (8.3 recommended)
- **Composer**
- **PostgreSQL** or **SQLite**
- **Node.js** — only if you run the full Laravel dev script with Vite

---

## Run on your computer

### 1. Install PHP packages

```bash
composer install
```

### 2. Environment file

```bash
cp .env.example .env
php artisan key:generate
```

Default database is **SQLite** (`database/database.sqlite`).

For PostgreSQL:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=osszhang
DB_USERNAME=your_user
DB_PASSWORD=your_password
```

### 3. Database

```bash
touch database/database.sqlite   # only for SQLite
php artisan migrate
php artisan demo:seed
```

### 4. Start the server

```bash
php artisan serve
```

API base URL: [http://localhost:8000/api](http://localhost:8000/api)

### 5. Test login

```bash
curl -X POST http://localhost:8000/api/login \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{"username":"demo","password":"demo1234"}'
```

You should get `access_token` and `user` in the JSON response.

### 6. Add a member (admin token)

```bash
curl -X POST http://localhost:8000/api/household/members \
  -H "Authorization: Bearer YOUR_ADMIN_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "username": "ildi",
    "password": "temp1234",
    "first_name": "Ildi",
    "last_name": "Demo",
    "role": "member",
    "permissions": ["budget", "utilities"]
  }'
```

---

## Environment variables

| Variable | Required | Description |
|----------|----------|-------------|
| `APP_KEY` | Yes | App encryption key (`php artisan key:generate`) |
| `APP_URL` | Yes | Public URL of the API |
| `DB_*` | Yes | Database connection |
| `OPENAI_API_KEY` | No | AI features |
| `SHOPIFY_STORE_URL` | No | Shopify import |
| `SHOPIFY_ACCESS_TOKEN` | No | Shopify import |
| `CRON_SECRET` | No | Shared secret for `POST /api/cron/maintenance` and `POST /api/cron/shopify-sync` (GitHub Actions cron) |
| `VAPID_PUBLIC_KEY` | No | Web push public key (see Push notifications below) |
| `VAPID_PRIVATE_KEY` | No | Web push private key — secret, never commit |
| `VAPID_SUBJECT` | No | Web push contact (`mailto:` or `https:` URL with a real TLD; required by Apple/Safari) |
| `FRONTEND_URL` | No | Next.js app URL (e.g. `https://osszhang.vercel.app`) |

On Fly.io, set secrets with `fly secrets set KEY=value`.

**Beta mode:** Super admins can enable **Platform → Beta version** in Settings. While beta mode is on, tier restrictions are disabled and all features stay usable. Turn beta off to enforce Free/Pro/Premium limits.

---

## Push notifications + hourly maintenance cron

Web push is **opt-in per user and per device, default off**. Nothing is sent
until a user enables it in the app and the server has VAPID keys.

**What is sent:** at most one daily summary per user, on the first maintenance
run at/after **08:00 Europe/Budapest**, with category counts only (utilities
due within 3 days or overdue, missing meter reading from the household's
reminder day, debts due within `reminder_days_before`, insurance
renewal/coverage within `reminder_days_before`). Notification text never
contains amounts or names. Household module switches, user permissions, and
the existing reminder settings are respected. Delivery is deduped per
user + local date (`push_notification_deliveries`).

**API** (Sanctum, same group as `/me`):

- `GET /api/push-notifications/config`
- `PUT /api/push-notifications/preferences`
- `POST /api/push-notifications/subscriptions`
- `DELETE /api/push-notifications/subscriptions`
- `POST /api/push-notifications/test`

**Setup (once):**

1. Generate a VAPID key pair locally: `php artisan webpush:vapid`
   (writes `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` to your local `.env`).
   **Never rotate the pair** — existing subscriptions are bound to it.
2. Set the Fly secrets (names only here; use your generated values):
   `fly secrets set VAPID_PUBLIC_KEY=... VAPID_PRIVATE_KEY=... VAPID_SUBJECT=mailto:you@example.com CRON_SECRET=...`
3. Set the GitHub Actions repository secret `CRON_SECRET` to the same value
   as the Fly `CRON_SECRET`.
4. Deploy the backend (migrations run via the release command), then deploy
   the frontend. Push stays off for everyone until each user opts in.

**Scheduling / cost:** `.github/workflows/shopify-sync-cron.yml` runs hourly
at minute 7 UTC and POSTs `/api/cron/maintenance` (due Shopify syncs + daily
push summary; the legacy `/api/cron/shopify-sync` still works). That is at
most **24 Fly wake-ups/day (~720–744/month)**, down from 96/day with the old
every-15-minutes schedule, on the existing auto-stop 256 MB machine — no new
machine, volume, worker, or scheduler. At Fly's published `fra` shared-CPU
pricing, the wake-ups themselves are estimated in cents per month even after
allowing several minutes of auto-stop lag per wake-up, but a zero invoice
cannot be guaranteed from code alone: it also depends on the organisation's
Fly plan/legacy allowance and any other billable resources (volumes,
dedicated IPs, other apps, rootfs, bandwidth). Check the Fly Billing page
once before rollout. The endpoint no-ops quickly when nothing is due, but
the machine still wakes briefly each hour. A missing `CRON_SECRET` or a
failed run now fails the workflow visibly instead of silently skipping.

**If scheduled runs stop:** GitHub automatically disables scheduled
workflows in **public** repositories after 60 days without repository
activity. Re-enable the workflow in the repo's **Actions** tab
("Enable workflow"), push any commit to reset the inactivity timer, or
trigger a one-off run with **Run workflow** (`workflow_dispatch`).

**Rollout order:** backend PR (this code + CI green) → set Fly/GitHub
secrets → deploy backend → verify `GET /api/push-notifications/config`
returns `configured: true` → deploy frontend → opt in on one device → send a
test notification → watch the next maintenance runs in Actions/Fly logs.

---

## Useful commands

| Command | What it does |
|---------|--------------|
| `php artisan serve` | Start local server (port 8000) |
| `php artisan migrate` | Run database migrations |
| `php artisan demo:seed` | Create demo household |
| `php artisan demo:seed --fresh` | Reset demo household |
| `php artisan test` | Run tests |
| `composer run dev` | Server + queue + logs (full dev stack) |

---

## Project folders

```
app/
├── Http/Controllers/Api/   # API endpoints
├── Services/               # Business logic
├── Models/                 # Database models
└── Console/Commands/       # Artisan commands

routes/api.php              # All API routes
database/migrations/        # Database schema
database/seeders/           # DemoHouseholdSeeder
docker/                     # Nginx + start script for Docker/Fly
fly.toml                    # Fly.io config
```

---

## Deploy on Fly.io

Region: **fra** (Frankfurt). Config is in `fly.toml`.

```bash
fly deploy
```

### Release command (automatic)

On each deploy, Fly runs:

```bash
php artisan migrate --force && php artisan demo:seed
```

Both commands run inside `sh -c` in `fly.toml`.

### Set secrets (example)

```bash
fly secrets set APP_KEY=base64:...
fly secrets set DATABASE_URL=postgres://...
fly secrets set OPENAI_API_KEY=sk-...
fly secrets set OPENAI_MODEL=gpt-4o-mini
# Optional overrides only — default rates: config/openai_model_pricing.php (OpenAI docs)
# fly secrets set OPENAI_MODEL_PRICING='{"gpt-4o-mini":{"input":0.15,"output":0.60,"cached":0.075}}'
```

After deploy, optional backfill for AI cost rows created before pricing was enabled:

```bash
fly ssh console -a osszhang-backend -C "php /var/www/artisan ai:backfill-usage-costs"
```

---

## API routes (short list)

**Public**

- `POST /api/login` — body: `{ "username", "password" }`
- `POST /api/register` — create household + admin user

**Protected** (need `Authorization: Bearer TOKEN`)

- `GET /api/me` — current user and household
- `POST /api/logout`
- `POST /api/household/members` — add member (admin)
- `PUT /api/household/members/{id}` — update member (admin)
- `DELETE /api/household/members/{id}` — remove member (admin)
- `GET|POST|PUT|DELETE /api/transactions`
- `GET|POST|PUT|DELETE /api/utilities`
- `GET|POST|PUT|DELETE /api/debts`
- `GET|POST|PUT|DELETE /api/savings`
- `GET|POST|PUT|DELETE /api/meters`
- `GET|POST|PUT|DELETE /api/business-orders`
- `GET|POST|PUT|DELETE /api/investments`
- `POST /api/ai/query` — AI chat
- `POST /api/ai/v1/...` — AI finance tools

Full list: see `routes/api.php`.

---

## CORS

The API allows browser requests from any origin (`config/cors.php`).  
The frontend sends JSON with a Bearer token.

---

## Related repo

- **Frontend (Next.js):** [github.com/kokenydaniel/osszhang-frontend](https://github.com/kokenydaniel/osszhang-frontend)

---

## License

Private project. All rights reserved.
