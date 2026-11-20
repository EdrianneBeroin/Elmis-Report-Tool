# ELMIS Report Tool

A faster web front end for the ELMIS (Electronic Logistics Management Information System)
reports of the Supply Chain Management Service. Users sign in with their existing ELMIS v3
account and run the same reports as v3, with the same saved templates, against the live ERP
database. The UI is rebuilt in Next.js, and the reports are served by a Laravel API.

## Reports

| Report | Key | v3 form |
|---|---|---|
| Annex 10 – Monthly Inventory Report | `a10-monthly-inventory` | 6367 |
| Current Stock Status Report | `current-stock-status` | 6364 |
| Near Expiry Report | `near-expiry` | 6287 |
| Stock Detail Report | `stock-detail` | 6369 |
| Commodity Dispense Report | `dispense` | 6357 |
| In-Transit Commodity Detail Report | `in-transit` | 6373 |
| Requisition Summary Report | `requisition-summary` | 6303 |
| Commodity Receive Status | `pending-receive` | 6309 |
| Commodity Receive Status Detailed | `receive-status` | 9039 |
| Commodity Dispose Detail | `dispose-detail` | 6280 |
| Batch Wise Statement | `batch-wise-statement` | 6302 |
| Property Transfer Report | `property-transfer` | |

The reports with a v3 form number support:

- **Saved templates:** the same report templates as v3, read from and saved to the
  METADATAWEB database, so a template saved here also shows up in v3.
- **Filters:** period, warehouse, product and organization pickers scoped to the user's
  tenant and warehouse.
- **Pagination:** results are paged on the server (`OFFSET`/`FETCH` with a total count), so
  large reports open quickly.
- **PDF and print:** a formatted PDF built in the browser, plus a print view.

## Tech stack

### Frontend (`frontend/`)

| Technology | Version | Used for |
|---|---|---|
| [Next.js](https://nextjs.org) | 16.3.1 | App Router, routing between login and dashboard, `next/image` |
| [React](https://react.dev) | 19.2.8 | UI components and state |
| [TypeScript](https://www.typescriptlang.org) | 5.9 | Typed API client, report rows and filters |
| [Tailwind CSS](https://tailwindcss.com) | 4.3 | Styling, with design tokens in `globals.css` |
| [jsPDF](https://github.com/parallax/jsPDF) | 4.2.1 | Client-side PDF export |
| [jspdf-autotable](https://github.com/simonbengtsson/jsPDF-AutoTable) | 5.0.8 | Multi-page report tables in the PDF |
| ESLint | 9 | `eslint-config-next` rules, including the React hooks rules |

### Backend (`backend/`)

| Technology | Version | Used for |
|---|---|---|
| [PHP](https://www.php.net) | 8.3+ (runs on 8.4) | Runtime |
| [Laravel](https://laravel.com) | 13 | JSON API, routing, validation, sessions |
| [Laravel Sanctum](https://laravel.com/docs/sanctum) | 4.3 | SPA cookie authentication (CSRF cookie + session) |
| Microsoft SQL Server | | ERP data, via `pdo_sqlsrv` and the ODBC Driver for SQL Server |
| SQLite | | Local sessions and the local users table |
| PHPUnit / Laravel Pint | 12 / 1.27 | Tests and code style |

## How it works

```
Browser ──> Next.js (login, dashboard) ──cookie session──> Laravel API
                                                              ├── ERPWEB         sign-in check (sqlsrv)
                                                              ├── METADATAWEB    report templates (sqlsrv_metadata)
                                                              └── REPORTSERVICE  report data (sqlsrv_report)
```

1. The user signs in on `/login`. The frontend fetches `GET /sanctum/csrf-cookie`, then posts
   to `POST /api/login` with the `X-XSRF-TOKEN` header (the standard Sanctum SPA flow).
2. `ErpAuthenticator` checks the credentials against `admin.User` in ERPWEB with the same
   `HASHBYTES('SHA2_512', ...)` check as v3. On success, `AuthController` finds or creates a
   local `users` row keyed by `(tenant_id, erp_user_id)` (it never stores a real password)
   and starts a session. The ERP role and organization are kept in the session.
3. The dashboard lists the reports. Picking one loads its saved templates from METADATAWEB.
4. Running a report calls `/api/reports/{report}/data`. The matching `Erp*Query` service runs
   the report's SQL against REPORTSERVICE, scoped to the user's tenant and warehouse, and
   returns one page of rows plus the total count.

### Highlights

- **No stored procedures.** Each report's v3 stored procedure is ported to inline SQL in an
  `Erp*Query` service, so the logic is versioned with the code and can be tuned without
  database changes. The output matches the original procedures.
- **Query tuning.** Filters are pushed down into the first step of each query, and derived
  tables are staged into indexed temp tables to avoid bad join plans. The Commodity Receive
  Status report went from about 11 minutes to under 5 seconds with identical results.
- **One batch per report.** Multi-step reports run as a single SQL batch, so their temp
  tables live for the whole query and it takes one round trip.
- **Same templates as v3.** Templates are read from and written to the v3 metadata tables,
  so both systems stay in sync.
- **Clear failure messages.** Database and network failures show a readable message instead
  of a blank page (`DatabaseFailure`, `error.tsx`, `global-error.tsx`).

## Project structure

```
backend/
  app/Http/Controllers/   one controller per report, plus Auth, filters and templates
  app/Services/           Erp*Query report SQL, ErpAuthenticator, template directory/resolver/writer
  app/Support/            DatabaseFailure (readable database errors)
  config/database.php     SQL Server connections: sqlsrv, sqlsrv_metadata, sqlsrv_report
  routes/api.php          API routes
frontend/
  src/app/login/          sign-in page
  src/app/dashboard/      report list, filter panel, report views, pager, PDF export
  src/lib/api.ts          typed API client (CSRF, session, report data)
  public/images/          DOH seal
```

## Setup

### Requirements

- PHP 8.3+ with the `pdo_sqlsrv` and `sqlsrv` extensions, plus the Microsoft ODBC Driver
  for SQL Server (17 or 18). Without them Laravel reports "could not find driver".
- Composer
- Node.js 20+ and npm
- Network access to the ERP SQL Server, and an ELMIS v3 account to sign in with

### Backend

```
cd backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan serve --port=8001
```

Fill in `ERP_TENANT_ID`, `ERP_DB_*`, `ERP_METADATA_DB_*` and `ERP_REPORT_DB_*` in `.env`;
ask the team for the values.

### Frontend

```
cd frontend
cp .env.example .env.local
npm install
npm run dev -- --port 3000
```

Visit http://localhost:3000. It redirects to `/login`.

Both servers must run on `localhost` (not `127.0.0.1`) so the session cookie is shared,
since `SESSION_DOMAIN=localhost`.

## Environment variables

Backend (`backend/.env`):

| Variable | Purpose |
|---|---|
| `FRONTEND_URL` | Allowed CORS origin |
| `SANCTUM_STATEFUL_DOMAINS` | Domains allowed to authenticate with the session cookie |
| `SESSION_DOMAIN` | Cookie domain shared by frontend and backend during local dev |
| `ERP_TENANT_ID` | ERP tenant the reports are scoped to |
| `ERP_DB_*` | ERPWEB database (`sqlsrv`): read-only credential check against `admin.User` |
| `ERP_METADATA_DB_*` | METADATAWEB database (`sqlsrv_metadata`): report templates |
| `ERP_REPORT_DB_*` | REPORTSERVICE database (`sqlsrv_report`): report data, as a direct connection |
| `DB_CONNECTION` | `sqlite`, for local sessions and users |

Frontend (`frontend/.env.local`):

| Variable | Purpose |
|---|---|
| `NEXT_PUBLIC_API_URL` | Base URL of the Laravel API, `http://localhost:8001` |

Never commit `.env` or `.env.local`; only the `.env.example` files belong in git.

## API

All routes except `POST /api/login` require a signed-in session (`auth:sanctum`).

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/login` | Sign in with ELMIS credentials |
| POST | `/api/logout` | Sign out |
| GET | `/api/user` | Signed-in user with ERP role and organization |
| GET | `/api/reports/filters/{periods,warehouses,products,organizations}` | Filter options |
| GET, POST | `/api/reports/{report}/templates` | List or save report templates |
| GET | `/api/reports/{report}/data` | Run a report (paged) |
| GET | `/api/reports/dispense/fiscal-years` | Fiscal years for the Dispense report |
| GET | `/api/reports/property-transfer/documents` | Property transfer documents |
| GET | `/api/reports/property-transfer/{docId}` | One property transfer document |

## Design notes

The login page's split-panel layout, copy, colors and DOH seal are carried over from the
ELMIS v3 login view. The privacy-notice checkbox gates the submit button on the client only,
as in v3.
