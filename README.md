# ELMIS Login

A login page modeled on the ELMIS v3 login form (`Documents/GitHub/Elmis-V3`), rebuilt with a
Next.js frontend and a Laravel backend.

- `frontend/` — Next.js (App Router, TypeScript, Tailwind CSS v4)
- `backend/` — Laravel API with Sanctum SPA (cookie-based) authentication

## Setup

### Backend

```
cd backend
composer install
cp .env.example .env   # fill in ERP_TENANT_ID, ERP_DB_*, ERP_METADATA_DB_* and ERP_REPORT_DB_* (ask the team for the values; never commit .env)
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan serve --port=8001
```

### Frontend

```
cd frontend
cp .env.example .env.local   # NEXT_PUBLIC_API_URL must point at the backend
npm install
npm run dev -- --port 3000
```

Visit http://localhost:3000 — it redirects to `/login`.

## How auth works

The frontend calls `GET /sanctum/csrf-cookie` on the Laravel API before submitting the login
form, then posts credentials to `POST /api/login` with the `X-XSRF-TOKEN` header (standard
Laravel Sanctum SPA flow). See `frontend/src/lib/api.ts` and
`backend/app/Http/Controllers/Auth/AuthController.php`.

Credentials are verified against the **same ERP database as the `Elmis-V3` project**
(`ERPWEB` on SQL Server, `admin.User` table) — not a local users table. This mirrors the
`ErpAuthenticator` / lazy-local-user pattern already sketched out in that project's `User` model:

- `backend/config/database.php` defines a second `sqlsrv` connection (read-only, only used by
  `ErpAuthenticator`) alongside the app's own local `sqlite` connection (sessions, tokens).
- `backend/app/Services/ErpAuthenticator.php` runs the same `admin.User` / `HASHBYTES('SHA2_512', ...)`
  check as the Blade app's `LoginController`.
- On success, `AuthController::login` finds-or-creates a local `users` row keyed by
  `(tenant_id, erp_user_id)` — this row never stores a real password, it exists only so
  Sanctum/`Auth::login()` has a session owner — then logs it in via the standard `web` guard.
  `GET /api/user` and `POST /api/logout` are protected by `auth:sanctum` as before.
- The ERP role/org returned by the query is stashed in the session (`erp_profile`) and merged
  into the `user` JSON payload.

There are no demo credentials anymore — login requires a real ERP account (same ones that work
on the Blade login page in `Elmis-V3`).

### Key environment variables

| File | Variable | Purpose |
|---|---|---|
| `backend/.env` | `FRONTEND_URL` | Allowed CORS origin |
| `backend/.env` | `SANCTUM_STATEFUL_DOMAINS` | Domains allowed to authenticate via session cookie |
| `backend/.env` | `SESSION_DOMAIN` | Cookie domain shared between frontend/backend during local dev |
| `backend/.env` | `ERP_TENANT_ID`, `ERP_DB_*` | ERP SQL Server connection + tenant scope (same values as `Elmis-V3/.env`) |
| `frontend/.env.local` | `NEXT_PUBLIC_API_URL` | Base URL of the Laravel API |

Both servers must run on `localhost` (not `127.0.0.1`) for the session cookie to be shared, since
`SESSION_DOMAIN=localhost`.

## Design notes

The visual design (split-panel layout, copy, color tokens, DOH seal branding) is carried over
from the original ELMIS v3 Blade login view. The "I have read and agree with the privacy notice"
checkbox gates the submit button client-side only, matching the source form's behavior.
