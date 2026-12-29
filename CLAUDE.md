# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A Symfony 8 console/Messenger microservice (PHP 8.5 or newer, the Docker image runs 8.6; no HTTP entry point) that polls a Shopware 6 shop for orders in state `open`, prints each one as an ESC/POS receipt on a thermal printer (local device file or raw TCP, selected by `PRINTER_DSN`), saves a copy of the raw ESC/POS bytes to `data/receipts/`, and moves the order to `in_progress`. It is part of the ShopBite monorepo (see `../CLAUDE.md`); the receipt print type per line item comes from the `shopbite_receipt_print_type` line-item payload written by `../shopware-plugin`.

Namespace root is `Veliu\OrderPrinter\` → `src/`, tests under `Veliu\OrderPrinter\Tests\` → `tests/`.

## Commands

```bash
composer install
make tests            # phpunit --testdox (unit + integration suites)
make cs-fix           # php-cs-fixer, @Symfony ruleset, risky rules allowed, src/ only
make psalm            # errorLevel 7, findUnusedCode=true, baseline in psalm-baseline.xml
make qa               # cs-fix + psalm + tests — run before committing
make psalm-baseline   # regenerate baseline after intentionally adding unused code
```

Run a single test:

```bash
XDEBUG_MODE=off vendor/bin/phpunit tests/Unit/Domain/Receipt/ReceiptPositionGeneratorTest.php
XDEBUG_MODE=off vendor/bin/phpunit --filter testSnapshots
XDEBUG_MODE=off vendor/bin/phpunit --testsuite unit      # or: integration
```

Receipt snapshots (`tests/Snapshots/<orderNumber>/{order.json,receipt.txt}`) are compared byte for byte, including ESC/POS control bytes. The clock is fixed; an order for another day (10700) also has `receipt-printed-the-day-before.txt`. On mismatch the actual output lands in `tests/Snapshots/<orderNumber>/actual.txt`. To accept new output:

```bash
UPDATE_SNAPSHOTS=1 XDEBUG_MODE=off vendor/bin/phpunit --filter testSnapshots
```

To add a snapshot, drop a `FindDeliveriesResponse`-shaped JSON (an `/api/search/order-delivery` response) as `order.json` in a new directory and run with `UPDATE_SNAPSHOTS=1`.

Run the service locally:

```bash
bin/console app:print-order --order-number=10556 [--no-mark-in-progress]   # one order
bin/console app:print-order --all-open                                       # everything in state open that is due
bin/console messenger:consume scheduler_default                              # poll loop (every 10s)
bin/console messenger:consume async                                          # worker (prod only, see below)
bin/console printer:check [--dsn=tcp://host:9100]                            # reachability only, exit 0/1, < 5 s (health check)
bin/console printer:test  [--dsn=tcp://host:9100]                            # prints a test receipt via the real connector
docker build -t order-printer:local .                                        # multi-stage image, see docs/docker.md
docker compose up -d                                                         # needs APP_SECRET, SHOPWARE_*, PRINTER_DSN in the env
```

CI (`.github/workflows/ci.yml`) additionally runs `php -l` on every file, `php-cs-fixer --dry-run`, `composer audit`, and `doctrine:schema:validate`. PHPUnit is configured with `failOnDeprecation/Notice/Warning=true`, so deprecations from `src/` fail the build. The validation job runs on the oldest PHP version `composer.json` allows; the `docker` job runs PHPUnit again on the PHP of the image (stage `vendor` of the `Dockerfile`) and `docker/check-extensions.php` in the built image.

## Dependency updates (Renovate)

`renovate.json`, checked with `npx --package renovate -- renovate-config-validator --strict`:

- Composer uses `rangeStrategy: bump`: Renovate itself raises the range in `composer.json` and commits it with `composer.lock`. Of what `composer update` changes, it commits the lock file only, so without `bump` the rewrite by `bump-after-update` is lost and the lock file no longer matches. `vulnerabilityAlerts` needs its own `rangeStrategy`, because its default (`update-lockfile`) overrides the one of the manager. `php` is excluded, otherwise Renovate would raise it to the newest PHP release.
- Transitive packages move only with the weekly `lockFileMaintenance` (Monday before 4:00 UTC) or together with a direct dependency. It changes `composer.lock` only and fits `bump-after-update` only while `symfony/flex` is locked: then Renovate runs `composer install` first, which writes the new lock file, and the `composer update` after it has nothing left to bump. Remove `bump-after-update` if flex goes.
- Maintenance PRs may contain releases younger than three days, because Composer resolves them, not Renovate. They open as drafts: mark one as ready only when every changed package in `composer.lock` is at least three days old. Security fixes skip the age.
- `osvVulnerabilityAlerts` covers direct dependencies listed on osv.dev, which misses many Symfony advisories. `composer audit` in CI stays the complete check.

## Architecture

Layers under `src/`:

- `Domain/` — model and ports: `Order`, `OrderItem`, `Address`, `PrintOrderProcessorInterface`, `OrderRepositoryInterface`, the Messenger messages and handlers, and the receipt-position rules.
- `Infra/` — adapters: `Shopware/` (Admin API client), `EscPos/` (printer connector factory + receipt layout), `Symfony/Scheduler/`, `Symfony/Messenger/` (failed-job logging).
- `Adapter/Command/` — the single console command.

Service wiring is explicit in `config/services.yaml` and `config/services/*.yaml`; there is no directory-wide resource autoload. Every new class must be registered there, and every interface must be aliased to its implementation.

### Message flow

```
OpenOrderProvider (#[AsSchedule], handled inside the scheduler_default worker)
  ├─ PurgeReceiptsCommand(retentionDays), daily 04:00 Europe/Berlin → no transport: PurgeReceiptsHandler deletes
  │    receipt copies older than RECEIPT_RETENTION_DAYS (0 = never scheduled) via ReceiptArchiveInterface
  ├─ Infra\Monitoring\SendHeartbeat, every minute, only when HEARTBEAT_URL is set → no transport: SendHeartbeatHandler
  │    runs PrinterChecker and pushes status=up|down (+ reason) to the Uptime Kuma push URL, never throws (docs/monitoring.md)
  └─ PrintOpenOrdersCommand(markInProgress: true), every 10 s → no transport: handled synchronously
       └─ PrintOpenOrdersHandler: OrderRepository::findNewNumbers() + findReprintRequests()
            ├─ PrintOrderCommand(orderNumber, markInProgress) + DeduplicateStamp("print-order-<n>") → transport "async"
            ├─ PrintOrderCommand(orderNumber, markInProgress, reprintRequestedAt) + DeduplicateStamp("reprint-order-<n>-<md5(requestedAt)>")
            │    for "Jetzt drucken" from the backoffice (open orders skipped, the first path prints them)
            │    ├─ DeduplicateMiddleware: lock already held (queued/retrying) → message silently dropped
            └─── PrintOrderHandler: getByOrderNumber() → PrintOrderProcessorInterface → lock released
```

**"Jetzt drucken" (reprint on request):** the backoffice sets the order custom field `shopbite_print_requested_at` (ISO, UTC; custom field set of the ShopBite plugin). `findReprintRequests()` searches orders with a request in the last 24 h (`ReprintRequest::WINDOW`) and keeps those whose request is newer than `shopbite_printed_at`. After every successful print (normal and reprint, not with `dummy://`) `PrintProcessor` sets `shopbite_printed_at` (PATCH `/api/order/{id}`, 204); a failure there is logged as `warning`, never retried, because the receipt is out. So that a request can never print twice even if storing the time keeps failing, `PrintOrderHandler` takes a non-auto-released lock `reprinted-<md5(number+requestedAt)>` (same lock store) before a reprint: for `PRINTING_LOCK_TTL` (10 min) while it prints, extended to `REPRINT_LOCK_TTL` (25 h) once the receipt is out, released when the print throws or was a dry run (`PrintOrderProcessorInterface` returns false for `dummy://`). Never lock it for longer before the print: a killed process leaves the lock behind, and the request would be dropped without a receipt. When the extension fails, that is a `warning`, not a retry: one receipt too many is better than none. Every print of an order with a pending request takes this lock, also the first print of an open order (the handler reads the request from the fresh order, `Order::$printRequestedAt`): between `markInProgress()` and a stored newer print time the order is not open but its request looks pending, and a poll in that gap would print it twice. The job of a request prints only while the fresh order still has a pending one (`Order::$printRequestedAt`): the queue hands out the job of a killed worker again after an hour, and by then a second press may have brought the receipt. Pending is not a question of age (`ReprintRequest::WINDOW` limits only the poll), so a job that is still in the queue prints. But a job is retried for about 30 minutes and the poll queues a request for 24 hours only: after a printer outage of more than about a day the staff must press again. The lock key uses the pending request of the fresh order, not the one in the job, so a receipt answers an older and a newer request together even when storing the print time fails. A held lock stops only a job that has no other reason to print than the request, never an open (reopened) order or a print by hand. The log line "Order <n> printed." carries `reprint: true|false`. The order printer role needs nothing new (`order:read`, `order:update`).

**Orders for another day:** the plugin writes `shopbite_print_at` (receipt due) and `shopbite_wished_at` (wished moment) to the order, ISO 8601 with offset. `OrderRepository::findNewNumbers()` reads every page of open orders and hands on only those that are due (`OpenOrder::isDue()`; missing, empty or unreadable means now, parsing is strict in `Moment`). Nothing about a waiting order is kept in the printer: no job, no lock, so every poll decides anew from Shopware. Rules that are easy to break:

- The print time must not become a search filter. Shopware compares a custom field as text unless it is defined as a date, so offsets sort wrong, and a negated range (`not` + `range gt now`) drops every order **without** the field, i.e. all orders for today (checked against Shopware 6.7).
- Pages continue with `autoIncrement > last seen`, not a page number: orders leave the state while pages are read. `findNewNumbers()` is a generator, so the orders of a page are queued before the next page can fail.
- "Jetzt drucken" on a waiting order makes it due and it prints under the normal key `print-order-<n>`. Requests older than `ReprintRequest::WINDOW` do not count here either. The reprint loop skips every open order (`ReprintRequest::$isOpen`), otherwise two keys could print it twice.
- The warning about an unreadable value is logged once per order and value (lock `unreadable-print-at-…`, 30 days), not by every poll.
- `tests/Integration/PrintWhenDueTest` walks the states and events against `Tests\Support\FakeShopware`; `PreorderReceiptTest` holds the block on the receipt.

**A job that waited while its order moved on:** a job the poll queued prints only while the fresh order is still `open` and due, or has a pending request. Otherwise it ends with the `info` line "Order <n> is no longer open, nothing to do." or "Order <n> is not due yet, nothing to do." and gives its deduplication lock back, so a reopened order prints with the next poll, and one whose print time was moved back prints with the first poll that finds it due. A job by hand (`app:print-order --order-number`) prints in every state. `PrintOrderHandler` tells them apart by the `DeduplicateStamp`: only a job of the poll carries `print-order-<n>`. Rules that are easy to break:

- Do not mark jobs with a new property of `PrintOrderCommand` or a new stamp class. The queue holds serialised PHP objects, and an older version cannot decode either (`Cannot create dynamic property`, class not found), so after a rollback those jobs would fail without a receipt. The stamp and its key are the same since v1.0.0. `tests/Fixtures/queue-v1.3.0/` holds jobs written by that release; the tests read them and compare the format this version writes.
- When in doubt it prints: no stamp, or a key nobody knows, counts as a print by hand.
- A closed order with a pending request prints from the poll's job too, under the lock and the rules of the request: the poll forgets a request after 24 h, so this job may be the last one to answer it.
- Order numbers are not unique in Shopware, and a job knows only the number. `FindDeliveriesResponse::first()` picks the order: a request gets the order it was made for, every other job an open one that is due (`OpenOrder::isDue()`, the rule of the poll), so a closed order never hides an open one. Without such an order the job gets a closed one and ends. No job of the poll prints an order that still waits for its print time, not even when there is no other: the job may be the leftover of a cancelled, moved or deleted order, and would print this one days early. The poll queues it when it is due. The one exception is the job of a request made for exactly this order. By hand a closed order comes before a waiting one, and of several waiting ones the one that is due first. Two open orders print one after the other, the second with the next poll once the first is *in progress*. Each time the repository logs a `warning` with the id it took.
- A request makes an order due for 24 h, and a job counts these back from the moment it was *queued* (`PrintOrderHandler::queuedFor()`, from the end of the lock in the `DeduplicateStamp`), not from now. Otherwise a request that runs out while its job is retried would get no receipt. The moment is calculated before Shopware is asked, because a slow answer would shift it, and set a minute earlier, because the poll takes the lock a little after it found the order due. Do not drop the limit instead: a request nobody answered for days would let the leftover job of another order with the number print the order early.
- `tests/Integration/PrintWhenDueTest` has the table of jobs and states in its docblock.

`PrintOpenOrdersCommand` is deliberately **not** routed to a transport: the scheduler worker runs the poll inline, a failed poll (Shopware down) is just logged and repeated 10 s later, never retried or sent to the failure transport. `PrintOrderCommand` carries `#[AsMessage(transport: 'async')]`. The `async` transport is Doctrine/SQLite (`data/queue_<env>.db`) in prod, `sync://` in dev, and `in-memory://` in test, so in dev `app:print-order` prints immediately without a worker.

Production runs two supervisor programs, one consuming `scheduler_default` (polling), one consuming `async` (printing): in Docker via `docker/supervisord.conf` (logs to stdout, programs run as uid 1000 `app`, `docker/entrypoint.sh` runs `messenger:setup-transports` first), on a bare host via `dev-ops/supervisor/conf.d/message.consumer.conf`. The image (`Dockerfile`, `compose.yaml`, `docs/docker.md`) is built in CI as a smoke test; its `HEALTHCHECK` is `printer:check`. `composer install` runs on the runtime PHP inside the build, so a missing extension fails the build (that is how `bcmath` was found), unless a package in `vendor/` polyfills it: `php:8.6-cli-alpine` lost `mbstring` unnoticed that way, so CI runs `docker/check-extensions.php` in the image. Both programs run without additional groups, so a USB device must be writable for uid/gid 1000 or everyone; `group_add` has no effect. Note: `doctrine:database:create --if-not-exists` does not work on SQLite, and DoctrineBundle 3 rejects `proxy_dir`, which had broken `APP_ENV=prod` until the Docker work.

### Retries and de-duplication

- `async` has `retry_strategy` 10 retries, 10 s delay, multiplier 2, max 5 min, jitter 0: 10, 20, 40, 80, 160 s, then 5 × 300 s = 1810 s ≈ 30 min before a job fails permanently. `PrintRetryFlowTest` pins these numbers.
- `PrintProcessor` marks the order in progress only after `Printer::close()` succeeded, so a failed print leaves the order `open`; the deduplication lock is released by Messenger only after the handler returned.
- De-duplication is Messenger's own `DeduplicateStamp` (`symfony/lock`): `PrintOpenOrdersHandler` stamps every queued `PrintOrderCommand` with key `print-order-<number>` and `DEDUPLICATION_TTL` 7200 s. `DeduplicateMiddleware` acquires the lock on dispatch and drops the message while it is held; the lock is released after a successful handle and, via `ReleaseDeduplicationLockOnFailureListener`, when Messenger gives up. The TTL only covers a worker dying mid-job and must exceed retry window + Doctrine `redeliver_timeout` (1 h). The store is `doctrine.dbal.default_connection` (`config/packages/lock.yaml`), table `lock_keys` auto-created: it must be a shared, token-based store because the scheduler worker acquires and the print worker releases; `flock` would neither cross processes nor expire. With the dev `sync://` transport the handler releases the lock itself when the inline print throws.
- `PrintOrderFailedListener` (`WorkerMessageFailedEvent`, after Messenger's retry listener) logs a `warning` per retried attempt and an `error` with `orderNumber`, `attempts` and `error` context when Messenger gives up. While the receipt of an order for a later day can wait (`Order::canWaitForPrinter()`, its docblock has the table), a network printer that cannot be reached (`PrinterUnreachable`, `tcp://` only) is a `notice` instead: `PrintOrderHandler` throws `ReceiptCanWait` with the same text, the listener and `WaitingReceiptLogger` look for it. That logger exists because Messenger's retry listener writes its own `critical` line per given-up job; `Kernel::process()` hands it to that listener only. Retries, locks and the failure transport do not know the difference (`PrinterOffBeforeTheServiceTest`). The lead time is a fixed allowance: reading the real one needs `delivery_time:read`, which the role lacks, and Shopware answers a search with a forbidden association with 403, so no receipt would print. The message also lands in the `failed` transport for inspection; the released lock lets the next poll re-queue the order if it is still open.
- `OrderNotFound` is wrapped in `UnrecoverableMessageHandlingException`: no retries for orders Shopware does not know.
- `PrintOrderHandler` logs `notice` "Order <n> printed." after every successful print; monitoring counts these lines.
- Logging: no Monolog. `config/services.yaml` redefines Symfony's built-in `logger` (`HttpKernel\Log\Logger`) to write JSON lines (`Infra\Symfony\Log\JsonLogFormatter`) to stderr from `LOG_LEVEL` up; without that it would log plain text from `error` up only. PHPUnit sets `LOG_LEVEL=emergency`, unit tests use `Tests\Support\SpyLogger`.
- Known gap: if the print succeeds but `markInProgress()` fails (Shopware API error), the retry prints the receipt again while the order is still open. When it is not (only the answer was lost, or it was cancelled during the print), the retry ends without a receipt, and `shopbite_printed_at` stays unset.
- `Client` maps an empty response body (204) to `[]`; before, a 204 broke `ResponseHandler::handle()`.

### Printing

`Infra\EscPos\PrintProcessor` is the only `PrintOrderProcessorInterface` implementation (bound in `config/services/escpos.yaml`). It uses `mike42/escpos-php` with a `MultiplePrintConnector` that writes to the real printer and simultaneously to `<project>/<DATA_DIR>/<orderNumber>_<createdAt>.txt`. All receipt layout lives here: 42-column width, German labels, header shows the shipping method, address is skipped for pickup orders (`Order::$isPickup`, true only when the shipping method's custom field `shopbite_fulfillment` of the ShopBite plugin is `pickup`, read from `translated.customFields` (merged over the language fallback; raw `customFields` only when `translated` has none); a method without it delivers, the name never decides), the customer comment (which starts with the wished time, "Wunschlieferzeit: …" or "Wunschabholzeit: …") is printed as is, words starting with `+`/`-` are printed in reverse colours, long lines wrap with 4-space indent. An order whose `shopbite_wished_at` lies on another day than `createdAt` (both in Europe/Berlin) gets a block in reverse colours at double width and height below the shipping method: `VORBESTELLUNG`, then `Sa 02.01. 18:30`, each line filled to 21 characters (half of the 42 columns), so the block is as wide as the receipt. It starts with `NICHT HEUTE` while the day of `shopbite_print_at` has not come (the wished day without a readable one): that is usually the day of the service, so an order for 00:30 is for "today" on the evening before when the service opened then. When the kitchen has to start before midnight for a service that opens at midnight or in the small hours, it is the day before the service. Known limit: a receipt printed by hand on that day before, even in the morning, has no `NICHT HEUTE`. The day of printing comes from the injected clock at the moment of printing, so a retried job goes by the day it really prints. Every other receipt has no trace of the block.

Order text is untrusted: `Domain\Receipt\ReceiptText` strips ESC/FS/GS + command byte and every other control character (C0 except `\n` in multi-line text, DEL, C1), replaces invalid UTF-8 with `?`, and caps with `...`. The Shopware response objects (`Order`, `OrderAddress`, `OrderLineItem`, `ShippingMethod`) clean every text field on parse, `PrintProcessor` cleans again and caps (`MAX_COMMENT` 500 for the customer comment, `MAX_FIELD` 100 for names, address lines, phone, shipping method, `MAX_POSITION` 300 per line item). New text fields printed on the receipt go through `ReceiptText` too.

The printer connector comes from `Infra\EscPos\PrintConnectorFactory::create(PRINTER_DSN)`:

| DSN | Connector |
| --- | --- |
| `file://<path>` (e.g. `file:///dev/usb/lp0`, `file:///dev/null`, `file://php://memory`) | `CheckedFilePrintConnector` |
| `tcp://<host>[:<port>]` (port defaults to 9100) | `CheckedNetworkPrintConnector`, 5 s connect timeout, unreachable host throws `PrinterUnreachable` |
| `dummy://` | `DummyPrintConnector`, output discarded |

**A connection that breaks midway:** the connectors of the library ignore what `fwrite()` returns, so ours extend them and throw a `RuntimeException` ("The receipt was not sent completely to printer …") for a write that fails or takes only a part, and for a file that fails on closing. Never a `PrinterUnreachable`: that one is quiet for orders of a later day. Rules that are easy to break:

- A failure must be certain, because it prints the receipt again, and for a printer that always behaves like that forever. So only a write that fails counts. An end of the stream while reading, a reset after the last byte and silence do not: healthy printers do all of that.
- The gateway (`dev-ops/pi-gateway/install.sh`) must keep a silent connection open for at least 3 seconds: with an idle timeout (`socat -T 1`) it hangs up before the held-back cut, and every receipt prints again and again.
- The network takes a whole receipt before a closed connection can answer with its reset. So `CheckedNetworkPrintConnector` holds back the last write (the cut) for a second. When the other side has closed its sending direction by then, the very last byte waits once more: a closed connection answers with a reset, a printer that only never sends does not.
- After the last byte it closes its sending direction and reads for up to a second until the printer closes. Closing with unread answers makes the kernel drop what is still on its way (a printer that sends its status got torn receipts), and the gateway opens the device per connection, so it turns away a receipt that comes while the one before is not done.
- The copy in `DATA_DIR` keeps the unchecked connector: a full disk must not turn a printed receipt into a failed one. After a break the copy is as torn as the receipt until the retry overwrites it.
- `patience` is 0.01 s in the test environment (`config/services/escpos.yaml`), because most tests hold the printer in their own process. `BrokenConnectionTest` runs with the one of production.

Anything else throws `InvalidArgumentException`. DSN parsing lives in `PrinterDsn::parse()` (`PrinterScheme` enum), shared with `PrinterChecker` (reachability without printing: TCP connect with 3 s timeout, `file_exists` + `is_writable` for files, `php://` wrappers skipped) and `TestReceiptPrinter` (the `printer:test` receipt: `SHOP_NAME` or the `SHOPWARE_HOST` domain, time in Europe/Berlin, `gethostname()`, DSN). The commands in `Adapter/Command/` map exceptions to exit code 1 with the message. There is deliberately no CUPS/`lp` path: the production container has no CUPS. `PrintProcessor` takes the factory as an optional constructor argument, so tests build it with a `dummy://` or `file://php://memory` DSN and no mocks.

`PrintProcessor` calls `OrderRepository::markInProgress()` only when `markInProgress` is true **and** `Order::$isNew` (Shopware state `open`) **and** the DSN is not `dummy://`, so reprinting an in-progress order never touches state, and a `dummy://` instance is a dry run: receipts are archived, orders stay `open` and are re-queued by every poll (safe against a live shop, see `docs/dokploy-deployment.md`).

### Line items and discounts

A line, or a field of it, that the parser refuses keeps the whole order from being printed: the job fails, is retried and the kitchen never sees the order. So `OrderLineItem::arrayShape()` requires only what every Shopware line has (id, quantity, total price); type, label and payload may be anything. Do not narrow it. Without a product number the label is printed, without a label the product number. `tests/Integration/UnusualOrderReceiptTest` holds these cases, from the API answer to the receipt text.

`OrderLineItem::isDiscount()` (type `promotion`, or a negative amount, e.g. `credit`) puts a line into its own block below the dishes, its name without the reverse colours for `+`/`-` words. Shopware stores a discount on the shipping costs as a promotion line of 0.00 plus a second `order_delivery` with negative costs, so `FindDeliveriesResponse::first()` adds up the costs of all deliveries of the order.

### Line-item print type

`OrderItem::$receiptPositionPrintType` (`ReceiptPositionPrintTypeEnum`) is read from the line-item payload key `shopbite_receipt_print_type`, defaulting to `LABEL`. `ReceiptPositionGenerator` turns `NUMBER` items into `<productNumber> <extras>` by regex-replacing the base product name up to the first ` +`, ` -`, or ` (`. Only top-level line items (`parentId === null`, i.e. the plugin's container items) are printed; children are dropped in `OrderRepository::transform()`.

### Shopware Admin API client

`Domain\Api\ClientInterface` + `RequestInterface` is a small hand-rolled PSR-18 wrapper (no Shopware SDK calls in practice despite `vin-sw/shopware-sdk` being required). Requests are value objects in `Infra/Shopware/Api/<Resource>/`, responses are parsed with `php-standard-library/php-standard-library` (the renamed `azjezz/psl`, `Psl\` namespace) type shapes in `Infra/Shopware/ResponseObject/` — extend the `arrayShape()` there when you need a new field from the API.

Auth is OAuth client credentials. `config/services/shopware.yaml` defines a second, unaliased `Client` instance (`access.token.provider.client`) with `$accessTokenProvider: null` that `AccessTokenProvider` uses to fetch tokens; the main `Client` gets the provider and adds the `Authorization` header. Do not autowire `Client` directly into new services, inject `ClientInterface`. Tokens are cached in memory and refreshed 10 seconds before expiry using `ClockInterface`.

`OrderStateEnum` maps transition names (`process`, `complete`, ...) used by `UpdateOrderStateRequest`; `fromTechnicalName()` maps the state names the API returns (`in_progress`, `completed`, ...).

## Environment

Copy `.env` to `.env.local`. Required: `SHOPWARE_HOST`, `SHOPWARE_CLIENT_ID`, `SHOPWARE_CLIENT_SECRET`, `PRINTER_DSN` (see the table above; `.env` defaults to `file:///dev/null`), `DATA_DIR` (relative to project dir, default `/data/receipts/`), `RECEIPT_RETENTION_DAYS` (default 30). Optional: `SHOP_NAME` for test receipts (read with `env(default::SHOP_NAME)`, so it may be absent), `HEARTBEAT_URL` (empty = no heartbeat), `LOG_LEVEL` (default `notice`). `DATABASE_URL` points at SQLite and backs the Messenger queue (`messenger_messages`) and the deduplication locks (`lock_keys`); both tables are created on first use. There are no Doctrine entities.

## Conventions

- `declare(strict_types=1)`, `final readonly` classes, constructor promotion, `#[\Override]` on interface methods (Psalm enforces `MissingOverrideAttribute`; `make psalm-fix` adds them).
- Psalm `findUnusedCode=true`: classes only reached through DI or attributes need `/** @psalm-api */` or `@psalm-suppress UnusedClass`.
- Money is formatted as a string at the repository boundary (`number_format(..., 2, ',', '')`); domain objects carry the formatted string, not floats.
- Times printed on receipts are converted to `Europe/Berlin` in `PrintProcessor`.
