# Running the Order Printer in Docker

The image runs both Messenger consumers (the 10-second Shopware poll and the print worker)
under supervisor in one container. It is meant for a central deployment, e.g. on Dokploy,
printing to a Raspberry Pi or a network printer over TCP.

## Build

```bash
docker build -t shopbite/order-printer .
```

Multi-stage `Dockerfile`:

| Stage     | Base                 | Purpose                                                                                   |
| --------- | -------------------- | ----------------------------------------------------------------------------------------- |
| `base`    | `php:8.6-cli-alpine` | adds `bcmath`, `intl`, `mbstring`, `pcntl`; production `php.ini`; `APP_ENV=prod`           |
| `vendor`  | `base`               | `composer install --no-dev` on the real runtime PHP, so platform requirements are verified |
| `runtime` | `base`               | app code, authoritative classmap, warmed cache, supervisor, `su-exec`, health check        |

Composer accepts a polyfill in `vendor/` for a missing extension, so CI checks the built image for
the real ones: `docker run --rm -i --entrypoint php shopbite/order-printer < docker/check-extensions.php`.

The image is about 81 MB compressed (what a registry stores and transfers) and 370 MB
uncompressed on disk. The `php:8.6-cli-alpine` base alone is 216 MB uncompressed, and supervisor
adds about 50 MB for its Python runtime, so an uncompressed image below 200 MB is not possible
with this base.

## Run

```bash
docker run -d --name order-printer \
  -e APP_SECRET=$(openssl rand -hex 16) \
  -e SHOPWARE_HOST=https://shop.example.com \
  -e SHOPWARE_CLIENT_ID=... \
  -e SHOPWARE_CLIENT_SECRET=... \
  -e PRINTER_DSN=tcp://100.64.0.5:9100 \
  -v order-printer-data:/app/data \
  shopbite/order-printer
```

or with the reference `compose.yaml` and the variables below in a file, here `.env.local` (ignored by Git
and by the image build). Every `docker compose` command reads them, so pass the file each time:

```bash
docker compose --env-file .env.local up -d
docker compose --env-file .env.local logs -f
docker compose --env-file .env.local exec order-printer supervisorctl status
docker compose --env-file .env.local exec order-printer su-exec app php bin/console printer:test
```

### Environment variables

| Variable                 | Required | Description                                                                                                    |
| ------------------------ | -------- | -------------------------------------------------------------------------------------------------------------- |
| `SHOPWARE_HOST`          | yes      | Shop URL, e.g. `https://shop.example.com`                                                                      |
| `SHOPWARE_CLIENT_ID`     | yes      | Admin API integration client id                                                                                |
| `SHOPWARE_CLIENT_SECRET` | yes      | Admin API integration client secret                                                                            |
| `PRINTER_DSN`            | yes      | `tcp://<host>:9100` (network printer / Pi gateway), `file:///dev/usb/lp0` (USB device), `dummy://` (dry run: no printer, orders stay open) |
| `APP_SECRET`             | yes      | Any random string (Symfony kernel secret)                                                                      |
| `SHOP_NAME`              | no       | Restaurant name on `printer:test` receipts, defaults to the `SHOPWARE_HOST` domain                            |
| `DATA_DIR`               | no       | Receipt copies, relative to `/app`; default `/data/receipts/`                                                  |
| `RECEIPT_RETENTION_DAYS` | no       | Delete receipt copies (personal data) after this many days, daily at 04:00 Europe/Berlin; default `30`, `0` keeps them |
| `HEARTBEAT_URL`          | no       | Uptime Kuma push URL: every minute the printer is checked and the result pushed, see [monitoring.md](monitoring.md); empty = off |
| `LOG_LEVEL`              | no       | Minimum level of the JSON log lines on stderr; default `notice` (one line per printed order)                   |

The image ships `docker/app.env` as `/app/.env` (production defaults: `APP_ENV=prod`, the SQLite
`DATABASE_URL`, the Doctrine Messenger transport, `PRINTER_DSN=dummy://`, `DATA_DIR`,
`RECEIPT_RETENTION_DAYS`). It deliberately does not copy the repository's `.env`: Dokploy writes
the service environment to `.env` next to `compose.yaml` before it builds, so copying that file
would bake the instance's secrets into an image layer and drop the defaults. `.env.local` is never
copied either. Real environment variables always win.

### Volumes

| Path        | Content                                                                                        |
| ----------- | ---------------------------------------------------------------------------------------------- |
| `/app/data` | `queue_prod.db` (SQLite: Messenger queue, failed messages, deduplication locks) and `receipts/` |

Without the volume, queued and failed print jobs are lost when the container is recreated.
The entrypoint `chown`s the volume to the unprivileged `app` user (uid 1000) on every start.

### USB printer on the Docker host

Both workers run as `app` (uid and gid 1000) without additional groups, so `group_add` has no
effect. The device must be writable on the host for uid or gid 1000. Find the name of the host group with
gid 1000 (`getent group 1000`; if there is none, create it: `sudo groupadd -g 1000 printer`) and put it
into a udev rule in `/etc/udev/rules.d/99-receipt-printer.rules`, here for `printer`:

```
SUBSYSTEM=="usbmisc", KERNEL=="lp[0-9]*", GROUP="printer", MODE="0660"
```

`OWNER="<name of the user with uid 1000>"` instead of `GROUP` works as well. User and group must exist
on the host, also when given as a number: otherwise newer systemd versions ignore the setting. Check the
file with `udevadm verify <file>`; newer versions warn that ownership by a non-system account is
deprecated, but still apply it.

If neither is possible, use `MODE="0666"` without `GROUP`. Every local user and process can then send data
to the printer.

Reconnect the printer, check with `ls -l /dev/usb/lp0`, then map the device:

```yaml
    environment:
      PRINTER_DSN: file:///dev/usb/lp0
    devices:
      - /dev/usb/lp0:/dev/usb/lp0
```

The container keeps the permissions the device had when it started; after a change on the host
recreate it (`up -d --force-recreate`). `printer:check` tells whether the device is writable. If the permissions
cannot be changed, use the [Pi gateway](pi-gateway.md) or an installation without Docker (see the
[README](../README.md)).

## What happens at start

`docker/entrypoint.sh` runs as root, prepares `/app/data` and `/app/var`, runs
`messenger:setup-transports` as `app` (creates the SQLite file and the `messenger_messages`
table, fails loudly if the volume is not writable), then `exec`s supervisor.
`docker/supervisord.conf` starts:

- `scheduler`: `messenger:consume scheduler_default --time-limit=3600` (polls Shopware, queues print jobs)
- `worker`: `messenger:consume async --time-limit=3600` (prints, retries with backoff)

Both run as `app`, log to the container's stdout/stderr, and are restarted by supervisor when
the hourly time limit ends. `pcntl` is installed so `SIGTERM` stops a worker after the current
message. There are no Doctrine migrations in this project; the `lock_keys` table is created on
first use.

## Health check

```dockerfile
HEALTHCHECK --interval=60s --timeout=10s --start-period=30s --retries=3 \
    CMD su-exec app php bin/console printer:check || exit 1
```

`printer:check` verifies the printer is reachable (TCP connect with a 3 s timeout, or a writable
device file) without printing. The container is `healthy` when the printer answers and
`unhealthy` after three failures, which Dokploy shows and can alert on.

## Dokploy

One compose service per restaurant; the full procedure and the checklist for a new restaurant
are in [dokploy-deployment.md](dokploy-deployment.md). In short:

1. Create a **Compose** service from this repository (branch `main`, compose file `compose.yaml`).
   Dokploy builds the image itself; no registry is needed.
2. Set the environment variables from the table above in the service's *Environment* tab.
   For a Pi on Tailscale use its Tailscale IP: `PRINTER_DSN=tcp://100.x.y.z:9100`
   (tailnet, tags and ACL: [tailscale.md](tailscale.md)).
3. Deploy. Check *Logs* for `Consuming messages from transport "async"` and the health status.
4. Send a test receipt: open a terminal on the service and run
   `su-exec app php bin/console printer:test`.

Pushing to GHCR from GitHub Actions is only worth it once several instances should pull the
same image; CI currently only builds the image and tests it (PHP extensions,
PHPUnit on its PHP version, a smoke test), it does not push it.

## Updating

Redeploy in Dokploy (or `docker compose --env-file .env.local up -d --build`). The volume keeps the queue, so print
jobs that were retrying continue after the restart; the deduplication locks expire after two
hours at the latest.
