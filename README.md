# Order Printer for Shopware 6

A small Symfony 8 service that watches a Shopware 6 shop for new orders and prints each one as a receipt on an ESC/POS thermal printer. It runs next to the shop (on a server, in a container on Dokploy) or on a Raspberry Pi at the restaurant, and reaches the printer either as a local USB/serial device or over the network on TCP port 9100. No CUPS, no drivers.

## How it works

```
Shopware 6 ──(Admin API, every 10 s)──► scheduler worker ──► SQLite queue ──► print worker ──► printer
                                                                                      └──► copy in data/receipts/
```

1. The **scheduler worker** polls the Admin API every 10 seconds for orders in state *open* and queues one print job per order. An order for a later day waits until its receipt is due (see [Orders for another day](#orders-for-another-day)).
2. The **print worker** renders the receipt (42 columns, order number, time, delivery or pickup (from the shipping method's `shopbite_fulfillment` custom field), address, items with extras, totals) and sends it to the printer. A copy of the raw bytes is kept in `data/receipts/`.
3. Only after the receipt was printed is the order set to *in progress* in Shopware. A failed print leaves it *open* and is retried with backoff for about 30 minutes; the poll never queues the same order twice while a job is pending (see [Failure handling](#failure-handling)).

Line items are printed by name, or by product number when the ShopBite Shopware plugin marks them with the `number` receipt print type (for example `26 +Knoblauch` instead of `Pizza Mix +Knoblauch`).

Vouchers and other discounts stand in a block of their own below the dishes, with their name and negative amount. A discount on the shipping costs shows there with 0,00 €, and `Lieferkosten` is what is left of them. A line of any other type (custom lines, types of other plugins) is printed with its label, quantity and amount.

### Orders for another day

Two custom fields of the order, both ISO 8601 with an offset (`2027-01-02T17:00:00+01:00`), decide about orders a guest places for later:

| Custom field         | Effect                                                                                                                                                      |
| -------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `shopbite_print_at`  | The receipt is due at this moment. Until then the order is not printed and stays *open*; the first poll after it queues it, also when the service was off at that moment. When the printer was off, the receipt comes with the next retry, up to 5 minutes after the printer is back (see [Failure handling](#failure-handling)) |
| `shopbite_wished_at` | When the guest wants the food. If that is another day than the day of the order, the receipt has a black block over its full width below the shipping method, in the largest type: `VORBESTELLUNG`, below it `Sa 02.01. 18:30` (time zone Europe/Berlin). Printed before the day of `shopbite_print_at` (without a readable one: before the wished day), the block starts with `NICHT HEUTE`, so nobody cooks it at once |

- An order without `shopbite_print_at`, or with an empty one, prints at once. So does one whose value cannot be read (no offset, no date); that leaves one warning in the log.
- Only orders in state *open* are queued. An order that is cancelled, or set to *in progress* by hand, while it waits gets no receipt, also when its print job is already queued, for example while the printer is off. A pending "Jetzt drucken" still prints it, and so does `app:print-order --order-number=…`, in every state.
- When the print time is moved to a later moment while the print job is already queued, the order prints at the new time, not when the printer is back.
- To print a waiting order early, use `app:print-order --order-number=…` or "Jetzt drucken" in the backoffice. It moves to *in progress* and does not print again when it is due. With `--no-mark-in-progress` it stays *open* and prints again then.
- The clock of the machine the service runs on decides when a receipt is due, so keep it synchronised (NTP).

## Quick start

### With Docker (recommended for servers and Dokploy)

```bash
cat > .env.local <<EOF
APP_SECRET=$(openssl rand -hex 16)
SHOPWARE_HOST=https://shopware.example.com
SHOPWARE_CLIENT_ID=...
SHOPWARE_CLIENT_SECRET=...
PRINTER_DSN=tcp://192.168.1.50:9100
EOF

docker compose --env-file .env.local up -d
docker compose --env-file .env.local logs -f
docker compose --env-file .env.local exec order-printer su-exec app php bin/console printer:test
```

The image runs both workers under supervisor, checks the printer connection as its health check and keeps the queue and receipt copies on the `/app/data` volume. Build, environment variables and USB devices are described in [docs/docker.md](docs/docker.md), the per-restaurant setup on Dokploy in [docs/dokploy-deployment.md](docs/dokploy-deployment.md). The private network between the Dokploy host and the printer Pis is described in [docs/tailscale.md](docs/tailscale.md), and the Pi that exposes the USB printer on that network in [docs/pi-gateway.md](docs/pi-gateway.md).

### On a host (Raspberry Pi, bare server)

Requirements: PHP 8.5 or newer with `intl`, `mbstring`, `bcmath`, `pdo_sqlite` and `sqlite3`; Composer.

```bash
git clone https://github.com/shopbite-de/order-printer.git
cd order-printer
composer install
cp .env .env.local            # then fill in the variables below
bin/console printer:test       # prints a test receipt
```

Run the two workers, for example under supervisor (`dev-ops/supervisor/conf.d/message.consumer.conf`):

```bash
bin/console messenger:consume scheduler_default --time-limit=3600   # polls Shopware
bin/console messenger:consume async --time-limit=3600               # prints
```

In the `dev` environment print jobs run synchronously, so `bin/console app:print-order --all-open` prints without any worker.

## Configuration

All configuration is done through environment variables (`.env.local` on a host, the container environment in Docker).

| Variable                 | Required | Description                                                                                                                  |
| ------------------------ | -------- | ---------------------------------------------------------------------------------------------------------------------------- |
| `SHOPWARE_HOST`          | yes      | Shop URL, e.g. `https://shopware.example.com`                                                                                |
| `SHOPWARE_CLIENT_ID`     | yes      | Client id of a Shopware *Integration* (Settings › System › Integrations) with read and update access to orders               |
| `SHOPWARE_CLIENT_SECRET` | yes      | Its client secret                                                                                                            |
| `PRINTER_DSN`            | yes      | How to reach the printer, see below                                                                                          |
| `APP_SECRET`             | prod     | Any random string                                                                                                            |
| `DATA_DIR`               | no       | Where receipt copies are stored, relative to the project root. Default `/data/receipts/`                                     |
| `RECEIPT_RETENTION_DAYS` | no       | Receipt copies contain names and addresses; they are deleted daily at 04:00 after this many days. Default `30`, `0` keeps them |
| `SHOP_NAME`              | no       | Restaurant name on `printer:test` receipts. Defaults to the domain of `SHOPWARE_HOST`                                        |

### Printer DSN

| `PRINTER_DSN`              | Use for                                                                                                      |
| -------------------------- | ------------------------------------------------------------------------------------------------------------ |
| `file:///dev/usb/lp0`      | USB or serial printer on this machine. The user running the service needs write access (`usermod -aG lp …`; in Docker see [docs/docker.md](docs/docker.md#usb-printer-on-the-docker-host)). Any writable path works, e.g. `file:///dev/null` in development |
| `tcp://192.168.1.50:9100`  | Network printer, or a Raspberry Pi acting as printer gateway, speaking raw ESC/POS. The port defaults to 9100; connecting times out after 5 seconds |
| `dummy://`                 | No printer, dry run. Receipts are only archived in `DATA_DIR` and orders stay *open* in Shopware, so a `dummy://` instance can run against a live shop without swallowing orders |

## Commands

| Command                                              | Purpose                                                                                                       |
| ---------------------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| `bin/console printer:check [--dsn=…]`                | Is the printer reachable? Prints nothing, exit code 0/1, answers in under 5 s. Used as Docker health check    |
| `bin/console printer:test [--dsn=…]`                 | Prints a test receipt with shop name, time, hostname and DSN through the same connector as real receipts      |
| `bin/console app:print-order --order-number=10556`   | Prints one order. Add `--no-mark-in-progress` to leave the Shopware state untouched                          |
| `bin/console app:print-order --all-open`             | Queues every order in state *open* whose receipt is due                                                       |
| `bin/console messenger:consume scheduler_default`    | The poll worker                                                                                               |
| `bin/console messenger:consume async`                | The print worker                                                                                              |
| `bin/console messenger:failed:show` / `:remove <id>` | Inspect and clean up permanently failed print jobs                                                            |

Both `printer:*` commands accept `--dsn=tcp://…` to try another printer than the configured one and exit with 1 and a readable message on failure.

## Failure handling

Short printer outages (Pi reboot, restaurant WLAN, paper out) are expected, so a print job is never dropped after one failed attempt.

- **Retries with backoff.** A failed print job is retried 10 times: after 10 s, 20 s, 40 s, 80 s, 160 s and then every 5 minutes, about 30 minutes in total (`retry_strategy` in `config/packages/messenger.yaml`).
- **The order stays *open* in Shopware** until the receipt was actually printed. Only a successful print marks it as *in progress*.
- **A receipt that broke off counts as not printed.** When the printer, the gateway or the network goes away while a receipt is sent, or a USB device does not take all of it, the job is retried like after a failed connect. The kitchen may then find a torn receipt and later a whole one: better twice than never. For this the app holds the cut back for a second and sends it only when the connection still stands. It needs no answer from the printer, and nothing a printer does after the last byte makes the receipt print again. Each receipt therefore takes about 1 second longer, 2 seconds with a printer that never closes the connection. A printer or a gateway of your own must keep a silent connection open for at least 3 seconds (no `socat -T 1`, no `nc -w 1`), or it hangs up before the cut and the receipt is printed again and again.
- **What the app cannot know.** Data the network or the printer has taken, but that never reached the paper, looks like a success: the network cable is pulled or the WLAN drops without a word, the printer runs out of paper or is switched off with the receipt in its memory, a bad connection swallows the printer's hang-up, or the connection breaks after the last byte.
- **No duplicates.** Every queued print job holds a Messenger deduplication lock for its order (stored in the same SQLite database), so the 10-second poll does not queue an order that is already queued or retrying. When the printer comes back, each order that is still *open* and due, or that "Jetzt drucken" asks for, is printed once; one that was cancelled or moved on meanwhile is not.
- **Permanent failure.** After the last retry the job is moved to the `failed` transport, its lock is released and an `error` log line with the order number is written, e.g. `Printing order 10556 failed permanently after 11 attempt(s): Cannot connect to printer "tcp://…"`. As long as the order is still *open* in Shopware the next poll queues it again and a new retry window starts, so nothing is lost as long as the printer comes back eventually.
- **Printer off before the service.** The receipt of an order for another day is due in the morning, when the printer is usually still off. Until 3 hours and 45 minutes before the wished time, a job that is given up because a network printer or its gateway (`tcp://`) cannot be reached is no error: the log has a `notice` line `Order 10556 waits for the printer, its receipt is not needed yet: …` instead. After that the `error` line comes as for every other order, so it is normally in the log 3 hours before the wished time; many waiting orders and a gateway that does not answer (5 seconds per attempt) can delay it. The rule allows for lead times of up to 2 hours; with a longer one the error may come later than the kitchen wants the receipt. Retries and printing are the same in both cases. Orders for today, "Jetzt drucken", `app:print-order --order-number=…`, a local device (`file://`) and every other failure always log the error; `app:print-order --all-open` counts like the poll.
- **Orders Shopware does not know** fail immediately without retries.

Failed messages are kept for inspection only; since the poll re-queues open orders on its own, prefer `messenger:failed:remove` over `messenger:failed:retry` to avoid printing a receipt twice.

## Development

```bash
make tests            # PHPUnit, unit + integration suites
make cs-fix           # php-cs-fixer
make psalm            # static analysis
make qa               # all of the above
```

- Receipt layout is covered by byte-for-byte snapshots in `tests/Snapshots/<orderNumber>/`. On a mismatch the actual output lands next to the snapshot as `actual.txt`; accept it with `UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --filter testSnapshots`.
- `tests/Integration/PrintRetryFlowTest` drives a real Messenger worker against a closed TCP port that is opened later, on a mock clock, to prove the retry and deduplication behaviour end to end.
- `BrokenConnectionTest` (unit and integration) prints to a printer in another process (`tests/Support/printer.php`) that breaks off midway, or is slow, resets, answers or never closes.
- CI (`.github/workflows/ci.yml`) runs syntax check, Psalm, PHPUnit, php-cs-fixer, `composer audit`, the Doctrine schema validation and a `docker build` with a smoke test and a check of the PHP extensions in the built image. PHPUnit runs a second time in the `vendor` stage of the `Dockerfile`, on the PHP version of the image.

Architecture notes for contributors are in [CLAUDE.md](CLAUDE.md); user documentation lives on [shopbite.de](https://shopbite.de) (receipt printer section).
