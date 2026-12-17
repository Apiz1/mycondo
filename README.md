# MyCondo

[![Tests](https://github.com/Apiz1/mycondo/actions/workflows/tests.yml/badge.svg)](https://github.com/Apiz1/mycondo/actions/workflows/tests.yml)

A backend API for running a condominium or gated community: monthly maintenance fees, online and manual payments, facility bookings, complaints, visitor passes with gate check-in, announcements and in-app notifications.

Built with **Laravel 13**, **PostgreSQL** and **Laravel Sanctum**. It has a 168-test feature suite that runs on GitHub Actions against PostgreSQL 16.

## The three repositories

| Part | Stack | Repo | Live |
|---|---|---|---|
| **API** (this repo) | Laravel, PostgreSQL, Sanctum | [mycondo](https://github.com/Apiz1/mycondo) | https://mycondo-api.tukang-perak.com/api/v1 |
| **Web** (all roles) | Vite, React, TypeScript, Tailwind | [mycondo-web](https://github.com/Apiz1/mycondo-web) | https://mycondo-web-flax.vercel.app |
| **Mobile** (residents) | Expo Router, React Native, TypeScript | [mycondo-mobile](https://github.com/Apiz1/mycondo-mobile) | Expo Go |

## Features

| Area | What it does |
|---|---|
| **Units and residents** | Units with unit types (each with a monthly fee). Residents are linked to units as owner or tenant, with move-in and move-out dates. Moving out immediately ends access to that unit's data. |
| **Fees and invoices** | One invoice per unit per month, with the fee copied from the unit type at generation time. Scheduled commands generate invoices on the 1st and mark unpaid ones overdue. |
| **Payments** | Bank transfer with proof upload, reviewed by the committee (approve or reject with a reason), or online through **Billplz** or **Stripe Checkout**, both with signed webhooks. |
| **Facility bookings** | Residents book facilities such as a function hall in half-hour slots. Opening hours, maximum duration and approval rules are enforced, and **double-booking is impossible at the database level** (a PostgreSQL exclusion constraint). |
| **Complaints** | Residents file complaints (optional photo) for their unit. The committee moves them through statuses, and the unit and committee can comment. |
| **Visitor passes** | Residents register visitors and get a pass code and QR code. Security checks visitors in and out at the gate, by typing the code or scanning the QR. |
| **Announcements** | The committee posts announcements (pinned ones first). Every active resident is notified. |
| **Notifications** | In-app notifications through Laravel's `database` channel, with endpoints to list, count unread and mark as read. |
| **Activity log** | Every important action is logged with the actor. Security events are logged separately and admins can filter by category. |

## Roles

| Role | Can do |
|---|---|
| `resident` | See their own unit's invoices, pay, book facilities, file complaints, register visitors, read announcements |
| `committee` | Manage units and residents, review transfer payments and bookings, post announcements, manage facilities, handle complaints, see the visitor log |
| `admin` | Everything the committee can do, plus manage staff accounts (create committee and security users, deactivate or reactivate accounts, reset passwords) and read the activity log |
| `security` | Check visitors in and out at the gate |

The mobile app is for residents only. Staff use the web app.

## Online payments

1. The resident starts a payment on an unpaid invoice (`POST /invoices/{invoice}/pay/stripe` or `/pay/billplz`). The API creates a gateway session and returns its payment URL.
2. The resident pays on the gateway's page.
3. The gateway calls a webhook (`/api/webhooks/stripe` or `/api/webhooks/billplz`). The API verifies the signature, checks the amount, and marks the payment approved and the invoice paid. Replayed webhooks change nothing.
4. A resident can cancel a pending online payment (`POST /payments/{payment}/cancel`). The gateway session is voided first, then the payment is marked cancelled.
5. A payment that arrives after a cancel is still approved. If the invoice was already paid another way, it is logged as a security event so a refund can be made.
6. Online payments that are never completed are cancelled automatically after 24 hours (`payments:cancel-stale`, hourly).
7. The committee can approve or reject transfer payments only. Online payments are confirmed by the gateway.

## Scheduled commands

| Command | When | What |
|---|---|---|
| `invoices:generate` | 1st of each month, 00:05 | Creates the month's invoice for every unit (safe to run twice) |
| `invoices:mark-overdue` | Daily, 00:10 | Marks unpaid invoices past their due date as overdue |
| `payments:cancel-stale` | Hourly | Cancels online payments not completed within 24 hours |
| `model:prune` | Daily | Removes expired records |

Production needs one cron entry: `* * * * * cd /path/to/app && php artisan schedule:run`

## API conventions

JSON only, with `Accept: application/json` and `Authorization: Bearer <token>`. Lists return `{ data, meta }`. Validation errors return `422` with `{ message, errors }`. Routes are under `/api/v1`.

## Run it locally (Laravel Sail)

```bash
git clone https://github.com/Apiz1/mycondo.git
cd mycondo
cp .env.example .env
```

In `.env`, switch the database to PostgreSQL:

```
DB_CONNECTION=pgsql
DB_HOST=pgsql
DB_PORT=5432
DB_DATABASE=laravel
DB_USERNAME=sail
DB_PASSWORD=password
```

Then:

```bash
docker run --rm -v "$(pwd)":/app -w /app composer:latest composer install --ignore-platform-reqs
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate --seed
```

The API is now at `http://localhost/api/v1`.

Payment gateway keys (Stripe, Billplz) are read from `config/services.php`. Stripe and Billplz cannot call `localhost`, so test real payments on a deployed site, with ngrok, or with the Postman webhook simulators.

## Demo accounts

`php artisan migrate --seed` creates one account per role, a few units, two facilities and the current month's invoices. The password for all of them is `DEMO_PASSWORD`.

| Role | Email |
|---|---|
| Admin | admin@mycondo.test |
| Committee | committee@mycondo.test |
| Resident | resident@mycondo.test |
| Security | security@mycondo.test |

## Tests and CI

```bash
./vendor/bin/sail artisan test
```

The suite covers fees, bookings, complaints, visitors, notifications, roles, and both payment gateways (signed webhooks, amount mismatch, replayed webhooks, cancel, late payment, stale-payment command). GitHub Actions runs it on every push to `master` and every pull request, against PostgreSQL 16 and PHP 8.5. PostgreSQL is required because the booking exclusion constraint does not exist in SQLite.

## Postman

[`MyCondo_postman_collection.json`](MyCondo_postman_collection.json) covers every endpoint, including simulators for the Stripe and Billplz callbacks. Import it into Postman and set `base_url` to your API.

## Deployment

The live API runs on a DigitalOcean droplet (nginx, PHP-FPM, PostgreSQL 16) behind Cloudflare. Deploy by pulling `master` on the server. After changing `.env`, run `php artisan config:cache` and reload PHP-FPM.