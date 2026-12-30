# IA-Admin

Web backend for the **Intelligent Accelerators** desktop app.

- **Sign-up** (`/register`): users register, confirm their email with a 6-digit code (`/verify-email`) and are approved automatically. A welcome email carries the desktop app download link (`APP_DOWNLOAD_URL`).
- **Admin panel** (`/admin`): dashboard, user management (approve, disable, re-enable, deactivate, edit). Disable is a temporary pause an admin can undo; Deactivate closes the account permanently, keeping its record and usage history. Settings is a placeholder.
- **Desktop API** (`/api/auth/*`): login, refresh, logout and `me`. Tokens are Passport personal access tokens bound to the device's MAC address. See `/api-docs`, or import `/openapi.yaml` (OpenAPI 3.0) into Postman or a client generator. Both are served from `resources/docs` with the base URL taken from `APP_URL`.
- **Usage tracking** (`/api/usage/*`): the desktop app pushes finished accelerator runs (accelerator, status, files, bytes processed) in retry-safe batches; users can read their own summary and history. Admins see totals per accelerator and per user under **Usage Metrics**.

## Stack

Laravel 12 · PHP 8.2+ · Livewire 4 · Alpine · Tailwind 4 / Vite · Laravel Passport 13 · MySQL · ZeptoMail (custom mail transport).

## Setup

```bash
composer install
cp .env.example .env        # then fill in DB_*, ZEPTO_API_KEY, APP_DOWNLOAD_URL, ADMIN_*
php artisan key:generate
php artisan migrate
php artisan passport:keys
php artisan passport:client --personal --no-interaction
php artisan db:seed         # creates the admin from ADMIN_EMAIL / ADMIN_PASSWORD
npm install && npm run build
php artisan serve           # or: composer dev
```

### Serving with XAMPP

Point a virtual host at the `public/` folder (DocumentRoot `C:/xampp/htdocs/IA-Admin/public`). The root `.htaccess` is only a safety net that keeps `.env`, keys and source files from being served if the project is reached through `http://localhost/IA-Admin/`.

## Security notes

- API login is limited to 5 attempts a minute per email and IP; authenticated API calls to 60 a minute per user.
- Admin login, registration, OTP verification (5 wrong codes burns the code) and OTP resend (60 s cooldown, 5 an hour) are rate limited.
- Disabling or deactivating a user revokes all their tokens, and every authenticated API call re-checks that the account is still active.

## Tests

```bash
php artisan test
```
