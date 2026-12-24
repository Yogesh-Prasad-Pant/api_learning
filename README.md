# Nepal Hyperlocal API

Backend API for a hyperlocal marketplace that connects customers with nearby shops. The platform maintains a shared product catalogue, shop-specific listings and inventory, customer carts, checkout groups, payment collection, shop-wise orders, fulfillment, delivery, returns, refunds, vendor settlements, and review moderation.

This repository contains the Laravel backend. It does not imply that a customer-facing web or mobile frontend is included.

## Main capabilities

- Customer registration, login, password recovery, profile and saved addresses.
- Public shop storefronts, marketplace product discovery, categories, brands, and reviews.
- Guest and authenticated carts, including guest-cart merge/synchronization.
- Checkout preparation, COD/online grouping, stock reservations, and reservation expiry.
- Platform-level eSewa and Khalti payment initiation and callback verification.
- Shop-wise orders, item-level fulfillment decisions, cancellation requests, delivery attempts and OTP confirmation.
- Returns, inspection, refunds, vendor payout requests and settlement records.
- Vendor shop/product management and super-admin controls for KYC, catalogue, categories, brands, refunds, deliveries and review moderation.

## Technology

- PHP 8.2+
- Laravel 12
- Laravel Sanctum personal access tokens
- Relational database configured through Laravel's database environment variables
- Database-backed queue and scheduled tasks (configuration-dependent)
- eSewa and Khalti payment integrations

## Repository layout

| Path | Responsibility |
|---|---|
| `app/Http/Controllers` | HTTP endpoints and request validation |
| `app/Services` | Checkout, payment, cart, fulfillment, return and settlement workflows |
| `app/Models` | Eloquent models and relationships |
| `database/migrations` | Database schema and indexes |
| `routes/customer.php` | Customer and public marketplace API |
| `routes/admin.php` | Vendor API |
| `routes/superadmin.php` | Platform administration API |
| `routes/payment.php` | Payment initiation and gateway callbacks |
| `routes/console.php` | Scheduled maintenance tasks |
| `ADMIN_API_DOCS.md` | API reference for all route groups |

## Local setup

Requirements: PHP 8.2+, Composer, a supported database, and the PHP extensions required by Laravel and the installed packages.

```bash
git clone https://github.com/Yogesh-Prasad-Pant/api_learning.git
cd api_learning
composer install
cp .env.example .env
php artisan key:generate
```

Configure `.env` for your local database and integrations before migrating. At minimum, review:

- `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL`
- `DB_CONNECTION` and the matching database host, port, database, username and password
- `CACHE_STORE` and `QUEUE_CONNECTION`
- `MAIL_MAILER` and the mail transport settings
- `FILESYSTEM_DISK`
- eSewa and Khalti credentials/settings under the `services` configuration

The committed `.env.example` is the source for the exact environment variable names. Do not commit real credentials or production secrets.

Run migrations:

```bash
php artisan migrate
```

If the application uses public-disk images, create the storage symlink:

```bash
php artisan storage:link
```

Start the API locally:

```bash
php artisan serve
```

The default local URL is `http://127.0.0.1:8000`. The custom API route groups are mounted at `/customer`, `/admin`, `/superadmin`, and `/payments` (not under an additional `/api` prefix). See [API documentation](ADMIN_API_DOCS.md) for the route list and request contracts.

## Background processing

The application schedules checkout-reservation expiry and customer quantity-approval reminder/expiry tasks in `routes/console.php`. In a deployment, configure Laravel's scheduler to run every minute:

```bash
php artisan schedule:run
```

For a continuously running local scheduler, use:

```bash
php artisan schedule:work
```

Queued notifications require a queue worker. With the database queue configured:

```bash
php artisan queue:work database --tries=3 --timeout=60
```

Run the scheduler and queue worker as separate processes in production. A successful API deployment alone does not prove that either background process is running.

## Tests and code checks

Run the test suite:

```bash
php artisan test
```

Check patch formatting before committing:

```bash
git diff --check
```

Use the test database configured for the environment; do not run destructive test/migration commands against production data.

## Deployment notes

The repository has previously been deployed to Render, with the production API URL:

`https://nepal-hyperlocal-api.onrender.com`

Set production environment variables in the hosting provider rather than committing an environment file. Configure the web service, database connectivity, writable storage, queue worker and scheduler separately. Confirm payment gateway callback URLs and credentials against the production environment before accepting real payments.

Do not assume the queue worker, scheduler, mail delivery, storage access or payment credentials are operational merely because the web service is reachable.

## Business rules worth knowing

- A vendor can manage/operate a shop only when the account is active, KYC-verified and business-authorized (`is_verified`). Shop onboarding and product preparation are separate from permission to sell.
- Shop `is_open` is a physical-visit indicator; it is not the switch that determines whether online checkout is possible.
- A checkout has at most two payment categories: one COD group and one Online group. The Online group may contain eligible items from multiple shops. The customer chooses one platform gateway (eSewa or Khalti) for that online group.
- Shops do not receive gateway payments directly. The platform records shop-wise orders/allocations and handles vendor settlement.
- Stock is reserved during checkout. Successful online payment confirms the group and deducts stock; expired or released reservations return availability.
- Orders are shop-wise. Fulfillment, delivery, returns and financial records are tracked against those orders and their items.
- COD is collected on delivery; an uncollected COD order is not treated as a gateway payment refund.

These are implementation rules, not a promise that every operational process is automated. For example, refund completion and production queue execution require the configured operational processes.

## API reference

See [ADMIN_API_DOCS.md](ADMIN_API_DOCS.md) for authentication, endpoint purposes, request formats, validation notes, and workflow details.

## License

Review the repository's `LICENSE` file (if present) before redistributing or deploying this project.
