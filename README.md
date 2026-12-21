# GharKharcha API · Laravel 12 + PostgreSQL

Backend for the GharKharcha Flutter app. This package holds only the files
that GharKharcha adds or changes. You drop them into a fresh Laravel 12
project.

```
app/
  Http/Controllers/Api/   AuthController, HouseholdController, BudgetController, CategoryController
  Http/Middleware/        EnsureHouseholdMember (sets the current household)
  Http/Requests/          CreateHouseholdRequest (onboarding validation)
  Http/Resources/         JSON shapes returned to the app
  Mail/LoginCodeMail.php  the 6-digit code email
  Models/                 15 models; Concerns/BelongsToHousehold.php is the privacy rule
  Support/CurrentHousehold.php
database/
  migrations/             users for code login + 14 household tables
  seeders/                20 built-in expense categories (English + Urdu)
routes/api.php            all V1 endpoints
tests/Feature/            24 tests: login, onboarding, expenses, dashboard, data isolation
```

---

## 1. Create the project (once)

You need PHP 8.3+, Composer and PostgreSQL 15+. On Windows or Mac, Laravel
Herd plus DBngin (or the PostgreSQL installer) is the easiest way.

```bash
composer create-project laravel/laravel gharkharcha-api "^12.0"
cd gharkharcha-api
php artisan install:api        # installs Sanctum; answer "no" if it asks to migrate
```

Copy everything from this package into the project, replacing files when
asked (`app/Models/User.php`, `database/seeders/DatabaseSeeder.php`,
`routes/api.php`).

## 2. Database and .env

Create an empty database:

```bash
createdb gharkharcha          # or create it in pgAdmin / DBngin
```

In `.env`:

```dotenv
APP_NAME=GharKharcha
APP_ENV=local
APP_DEBUG=true
APP_TIMEZONE=Asia/Karachi   # if config/app.php has 'timezone' => 'UTC', set it to 'Asia/Karachi' there

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=gharkharcha
DB_USERNAME=postgres
DB_PASSWORD=your-password

# While building: codes are written to storage/logs/laravel.log
# and also returned as "debug_code" (local + debug only).
MAIL_MAILER=log
MAIL_FROM_ADDRESS=no-reply@gharkharcha.pk
MAIL_FROM_NAME=GharKharcha
```

When you want real emails, switch to your hosting's SMTP:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=mail.gharkharcha.pk
MAIL_PORT=465
MAIL_USERNAME=no-reply@gharkharcha.pk
MAIL_PASSWORD=...
MAIL_SCHEME=smtps
```

Then:

```bash
php artisan migrate --seed
php artisan test
```

All 14 tests should pass. The test suite uses SQLite in memory by default.
To run it on PostgreSQL too, create `gharkharcha_test` and set
`DB_CONNECTION=pgsql` and `DB_DATABASE=gharkharcha_test` in `phpunit.xml`.

## 3. Run it

```bash
php artisan serve --host=0.0.0.0 --port=8000
```

`--host=0.0.0.0` lets your phone reach the laptop over Wi-Fi.

Quick check:

```bash
curl http://127.0.0.1:8000/api/health
curl -X POST http://127.0.0.1:8000/api/auth/request-code \
     -H "Accept: application/json" -H "Content-Type: application/json" \
     -d '{"email":"you@example.com"}'
```

The second call returns `debug_code` while `APP_ENV=local` and `APP_DEBUG=true`.
It is never returned in production.

## 4. Endpoints (V1 so far)

Send `Accept: application/json` on every call, and
`Authorization: Bearer <token>` after sign-in.

| Method | Path | What it does |
|---|---|---|
| GET | /api/health | Server is up |
| POST | /api/auth/request-code | `{email}` → emails a 6-digit code (3 per 10 min) |
| POST | /api/auth/verify-code | `{email, code, device_name?}` → `{token, user, household, member}` |
| POST | /api/auth/logout | Deletes this phone's token |
| GET | /api/me | `{user, household, member}`; household is null until setup |
| POST | /api/households | Onboarding: creates household, admin member, 9 budget lines |
| GET | /api/household | Current household with budget |
| GET | /api/categories | 20 built-in + the household's own |
| GET | /api/budget | Budget lines and total |
| PUT | /api/budget | `{lines: {rent: 36000, ...}}`, admin only |
| GET | /api/dashboard | Home: left until payday, daily limit, alerts, recent |
| GET | /api/expenses?month=2026-10 | Kharcha: month summary per group + expense list |
| POST | /api/expenses | `{category_id, amount, spent_on?, payment_method?, note?}` |
| PUT | /api/expenses/{id} | Edit (whoever added it, or an admin) |
| DELETE | /api/expenses/{id} | Delete (soft) |

Errors come back as `{message, errors?, code?}`:
422 = validation, 401 = not signed in, 409 with `code: household_required`
= set up the household first, 409 with `code: household_exists` = already
has one, 429 = too many tries.

## 5. How the data is protected

- Every household table has `household_id`. The `BelongsToHousehold` trait
  adds `where household_id = <current household>` to every query and fills
  `household_id` and `created_by` on every new row.
- `EnsureHouseholdMember` finds the signed-in user's household on each
  request. Routes inside it can only ever see that household.
- Tests check that a second family sees none of the first family's data.
- On PostgreSQL, extra CHECK rules (amounts > 0, valid days) protect the
  data even if the API has a bug.

## 6. GitHub

Keep the API and the app as two private repos, `gharkharcha-api` and
`gharkharcha-app`. Laravel's `.gitignore` already excludes `.env` and `vendor/`.
