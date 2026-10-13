# Payment service

A payment service built as a technical assignment, supporting sandbox charges through Stripe and Authorize.net, merchant email notifications and CLI payment reports.

Built from scratch under time constraints, the project prioritizes an extensible
architecture and a working end-to-end sandbox flow over comprehensive payment
business logic. PSP integrations implement the basic charging flows needed
for the assignment.

### What was prioritized

- Dockerized application and separate test tooling, suitable for local development and reuse in CI pipelines such as Jenkins.
- OpenAPI request and response validation, with a single specification defining the HTTP contract.
- Feature-based route registration and reusable middleware, making it straightforward to add and group endpoints.
- A common charging use case with PSP adapters and provider selection, allowing additional providers without changing the core workflow.
- Repository interfaces with PostgreSQL implementations, so another storage implementation can be introduced without putting database queries in business logic.
- Merchant authentication, persisted charge state, duplicate-request protection, email notification tracking and merchant-specific CLI reports.
- Basic application-side idempotency checks before calling the PSP: matching requests reuse the stored charge, while changed input under the same merchant reference is rejected to help prevent duplicate payments.

### Future work

- Expand provider business flows: customer authentication such as 3D Secure, saved payment methods and multiple cards, reconciliation of uncertain outcomes, and controlled retries.
- Add centralized logging, retention, monitoring and an audit history. Docker collects application logs, and charges store selected PSP failure details, but there is no dedicated request-log database or external log collection.
- Add email retry and delivery tracking; SMTP acceptance currently does not confirm inbox delivery.
- Introduce a template engine such as Twig for HTML emails; the current emails use simple plain-text PHP templates.
- Harden authentication, authorization and operational security for production. Sandbox credentials are configured in `.env`
 and merchant api keys are included in Postman collection to help with testing; production secrets should be injected from a central service such as AWS Secrets Manager rather than committed to the repository. Review logging to ensure card details, credentials and sensitive financial data are not exposed.
- Extend validation beyond unit tests with automated database and PSP sandbox integration checks.


## Build and start

Requires Docker with Docker Compose.

Build with Make:

```sh
make build
```

This builds the application image and a `payment-service-test` image containing PHPUnit and the tests. Both use the same version tag.

Or build manually with Docker:

```sh
docker build \
  --build-arg PHP_VERSION=<PHP_VERSION> \
  -t <DOCKER_REGISTRY>/payment-service:<APP_VERSION> \
  -f docker/php/Dockerfile \
  .
```

Start with either command:

```sh
make start
# Or:
docker compose up -d --wait
```

- Payment API: http://localhost:8080/api/v1/payments
- pgAdmin: http://localhost:5050

## Use the API

`POST /api/v1/payments` requires a merchant Bearer key and `Content-Type: application/json`.

There is a Postman collection included inside the `dev-tools` folder.

Copy the appropriate merchant key from the comments in `database/002_seed.sql` into
the `<MERCHANT_API_KEY>` placeholders below.

The service uses one platform account per PSP (payment service provider).
Merchants authenticate with our service and do not supply their own PSP credentials.

The seeded Merchant_A uses Stripe; Merchant_B uses Authorize.net by default.

To switch a merchant's PSP, update `provider_id` in the `merchants` table.
Both merchants have configurations for both providers in `merchant_psp_configs`.
The current request format depends on the selected provider: Stripe accepts a
PaymentMethod ID, while Authorize.net accepts card details, as shown below.

Configure the platform sandbox credentials in `.env`:

- Stripe: `STRIPE_SECRET_KEY`.
- Authorize.net: `AUTHORIZENET_API_LOGIN_ID` and `AUTHORIZENET_TRANSACTION_KEY`.

These values are passed to the app container. For production, we would use a secret manager
such as AWS Secrets Manager or HashiCorp Vault rather than committing real credentials.
After changing `.env`, recreate the app container:

```sh
docker compose up -d --no-deps --force-recreate app
```

### Stripe — Merchant_A

```sh
curl -i http://localhost:8080/api/v1/payments \
  -H 'Authorization: Bearer <MERCHANT_API_KEY>' \
  -H 'Content-Type: application/json' \
  -d '{
    "merchant_ref": "STRIPE-ORDER-001",
    "amount": 2000,
    "currency": "EUR",
    "description": "Stripe sandbox payment",
    "token": "pm_card_visa"
  }'
```

`pm_card_visa` is a shared Stripe sandbox PaymentMethod that simulates a Visa card.

The current adapter accepts only test credentials and token-based payments.
See [Stripe's testing guide](https://docs.stripe.com/testing).

### Authorize.net — Merchant_B

```sh
curl -i http://localhost:8080/api/v1/payments \
  -H 'Authorization: Bearer <MERCHANT_API_KEY>' \
  -H 'Content-Type: application/json' \
  -d '{
    "merchant_ref": "AUTHORIZE-ORDER-001",
    "amount": 1000,
    "currency": "EUR",
    "description": "Authorize.net sandbox payment",
    "card_number": "4111111111111111",
    "expiration_month": 12,
    "expiration_year": 2030,
    "cvv": "900",
    "holder_name": "John Doe"
  }'
```

The current Authorize.net adapter sends card details to its sandbox endpoint.
Use sandbox cards and a future expiry date. The request currency must match the
configured account currency; the seed configuration uses EUR.
See [Authorize.net's testing guide](https://developer.authorize.net/hello_world/testing_guide.html).

Amounts are integer minor units: `2000` EUR means €20.00. `description` is optional;
`holder_name` is also optional for card requests. Do not combine `token` with card fields.

A successful charge returns `201` with its ID, merchant reference, status, amount,
currency, description, provider transaction reference and failure reason.
Repeat the same body and `merchant_ref` to retrieve the stored result without another
PSP call or success email. Changing the amount, currency, description or token under
the same merchant reference returns `409`; use a new reference for a new payment.
Declines return `402`; pending or uncertain outcomes return `202` and must not be
blindly resubmitted with a new reference.

To receive successful-payment emails, configure `SMTP_DSN` and `MAIL_FROM` and recreate
the app container. Recipients are the merchant emails in `database/002_seed.sql`.
On each successful charge, `charges.notification_sent_at` records SMTP acceptance;
`notification_error` records a sending failure. SMTP acceptance does not guarantee
inbox delivery. Email failures do not change the successful payment status, and
repeated payment requests do not retry notifications.

## Payment reports

Send a report to the merchant's configured email address:

```sh
docker compose exec app php bin/payments-report.php \
  --merchant=00000000-0000-0000-0000-000000000001 \
  --from=2026-10-01 \
  --to=2026-10-31
```

`--merchant` is the merchant's public UUID. Dates use `YYYY-MM-DD`; both days are
included in UTC. The report lists all recorded charge statuses, ordered by creation
time, and sends an empty report when there are no matching charges. SMTP must be configured.
CLI failures return a non-zero exit code and log the exception to stderr.

Email bodies are plain-text PHP templates in `templates/emails/payment-success.php`
and `templates/emails/payment-report.php`. Edit these files to change their content.
Run `make rebuild` to include the new templates and CLI command in the app image
and refresh container mounts while preserving database data.

## Tests

The automated test suite focuses on the main application use cases and payment gateway behavior. 

Coverage is intentionally limited for this assignment; database integration and end-to-end tests are not included.

Run the unit tests after building both images with `make build`:

| Action | Command |
|---|---|
| Run unit tests | `make test` |
| Run a specific unit test | `make test ARGS="--filter ChargePaymentTest"` |
| Rebuild only the test image from the existing app image | `make test-build` |

The test image extends the application image with development dependencies and the
test suite. `make test` reuses it and mounts current source code read-only, without
creating a local `vendor` directory. After changing Composer dependencies, run
`make build` to refresh both images. `make rebuild` also builds both images.
Unit tests do not make real PSP calls or require sandbox credentials.

## Useful commands

### Docker

| Action | Make | Equivalent commands |
|---|---|---|
| Restart containers | `make restart` | `docker compose restart` |
| Stop and remove containers; preserve database data | `make stop` | `docker compose down` |
| Build and restart from scratch (deletes all local database data) | `make clean-restart` | `make build &&`<br>`docker compose down -v &&`<br>`docker compose up -d --wait --force-recreate --remove-orphans` |
| Rebuild and recreate containers; preserve database data | `make rebuild` | `make build &&`<br>`docker compose up -d --wait --force-recreate --remove-orphans` |
| Push the application image | `make push` | `docker push <DOCKER_REGISTRY>/payment-service:<APP_VERSION>` |
| Open a PHP container shell | `make shell` | `docker compose exec app sh` |
| Follow logs | `make logs` | `docker compose logs -f` |

### Source code

| Action | Command |
|---|---|
| Format PHP files | `make format` |
| Check formatting without changing files | `make lint` |

## Logging

Logs are written through PHP's `error_log()` and collected by Docker. View them with:

```sh
docker compose logs -f app
```

Explicitly logged technical exceptions include their class, message and stack trace.
Payment declines retain structured provider codes and request IDs. API error responses
remain generic JSON; exception diagnostics appear only in server logs.

This setup is sufficient for the sandbox assignment, but is not a complete production
logging system. Log retention depends on Docker's logging configuration; there is no
dedicated database log table or external log collection. Selected PSP failure details
are stored on charge records, but do not provide a full request or audit history.
