# BeyondBasics

[![CI](https://github.com/qqutik/BeyondBasics/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/qqutik/BeyondBasics/actions/workflows/ci.yml)

Backend of an online course marketplace. Authors create and publish courses, students buy them or enroll in free ones,
and the platform keeps a fee from every sale. Payments go through Stripe.

The project is a JSON API built with Laravel as a modular monolith.

## Tech stack

- PHP 8.4, Laravel 13
- PostgreSQL 17
- JWT authentication
- Stripe
- Pest, Larastan, Pint

## Requirements

- PHP 8.4 with the `pdo_pgsql` extension
- Composer
- PostgreSQL 17

## Installation

1. Clone the repository and install the dependencies:

   ```bash
   git clone https://github.com/qqutik/BeyondBasics.git
   cd BeyondBasics
   composer install
   ```

2. Create the settings file and the keys:

   ```bash
   cp .env.example .env
   php artisan key:generate
   php artisan jwt:secret --force
   ```

3. Create the database and set `DB_USERNAME` and `DB_PASSWORD` in `.env`:

   ```bash
   createdb beyond_basics
   ```

4. Create the tables and, if you want, fill the catalog with demo courses:

   ```bash
   php artisan migrate
   php artisan db:seed --class=CatalogDemoSeeder
   ```

   The demo author is `author@beyondbasics.test` with the password `password`.

## Running

Run each command in its own terminal:

```bash
php artisan serve           # the API at http://localhost:8000/api
php artisan queue:work      # background jobs: payments, refunds, access to courses
php artisan schedule:work   # scheduled commands
```

Emails are written to `storage/logs/laravel.log` by default.

### Stripe

Payments need test mode keys from the Stripe dashboard. Put the secret key into `STRIPE_SECRET` in `.env`,
then forward the webhooks with the [Stripe CLI](https://docs.stripe.com/stripe-cli):

```bash
stripe listen --forward-to localhost:8000/api/webhooks/stripe
```

Put the signing secret it prints into `STRIPE_WEBHOOK_SECRET`.

## Usage

Register or log in to get an access token, then send it with every request:

```bash
curl -X POST http://localhost:8000/api/auth/login \
  -H "Accept: application/json" \
  -d "email=author@beyondbasics.test" -d "password=password"

curl http://localhost:8000/api/me \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <access_token>"
```

List all endpoints:

```bash
php artisan route:list --path=api
```

## Project structure

```
app/
├── Modules/
│   ├── Identity/     users, authentication, roles
│   ├── Catalog/      categories, courses, lessons
│   ├── Billing/      checkout, orders, coupons, refunds
│   └── Enrollment/   students' access to courses
└── Shared/           code used by all modules, such as Money
```

Each module owns its tables, routes and business logic. Modules talk to each other only through contracts and events.
Code conventions are described in [RULES.md](RULES.md).

## Tests

The tests need a separate database:

```bash
createdb beyond_basics_test
```

```bash
vendor/bin/pest --parallel   # tests
composer analyse             # static analysis
composer lint                # code style
composer check               # everything at once, without changing files
```
