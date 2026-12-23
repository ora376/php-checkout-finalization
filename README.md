# Checkout finalization without duplicate orders

A small, independently prepared, AI-assisted PHP/MySQL work sample for a common
e-commerce problem. The code and data are fictional, not extracted from a
client repository. It is not a production payment integration.

A customer pays, closes the browser, and the payment provider delivers two
notifications. The order should still be created exactly once. The same
provider payment must not be attached to a second checkout.

## Design

- A verified, settled payment event arrives at the application boundary.
- Check the payment session, amount and currency against the stored checkout.
- Lock that checkout row in an InnoDB transaction; return the existing order
  for a replay, or insert one order using the stored price snapshot.
- Enforce uniqueness on both the checkout and provider payment ID in MySQL.
  Conflicting events fail rather than silently rewriting the original order.
- Commit before returning the ID. If the caller loses the response, it can
  retry with the same event.

There is one finalization function, two tables and no application framework.
An HTTP handler, queue, provider SDK, webhook signature verification, failure
state machine, inventory reservation, refunds and notification delivery are
intentionally outside this small example. In production a provider adapter
must authenticate the event and confirm that the payment settled before
calling the function; transient database failures can be retried at that
boundary. External side effects should have their own reliable delivery
mechanism, not be performed while holding the checkout lock.

## Run the checks

With Docker and Compose installed, from this directory:

```sh
docker compose up --build --abort-on-container-exit --exit-code-from test
docker compose down -v
```

The database is a dedicated disposable test database; no host port is exposed.
Run the cleanup command only for this local sample. The sample passwords are
deliberately disposable and must not be used for a real deployment.

Alternatively, import `schema.sql` into a new disposable MySQL 8 database
named `checkout_sample_test`, install PHP 8.3+ with PDO MySQL, and run:

```sh
TEST_DSN='mysql:host=127.0.0.1;dbname=checkout_sample_test;charset=utf8mb4' \
TEST_DB_USER=sample TEST_DB_PASSWORD=sample php tests/run.php
```

The script uses unique synthetic fixtures and two independent PHP processes for
the concurrent-delivery check. It tests browser-independent finalization,
exact replay, a conflicting payment, invalid event data, recovery after
rejection, cross-checkout uniqueness and concurrent delivery.

## Files

- `src/CheckoutFinalizer.php`: transaction and validation.
- `schema.sql`: checkout and order constraints.
- `tests/run.php`: executable integration checks.
- `compose.yaml` and `Dockerfile`: optional reproducible local environment.

## Verification

On 23 December 2026, PHP 8.3.33 and MySQL 8.4.11 ran the integration
script against a freshly initialized, socket-only disposable database.
All seven checks passed, including the two-process concurrent-delivery check.
Both PHP files passed syntax validation. The Compose setup is provided for
reproducibility but was not run in this environment.
