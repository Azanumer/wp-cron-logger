# WP Cron Logger

Logs every WP-Cron execution — hook name, scheduled time, duration and peak memory — so you can see which cron jobs actually run, which are slow, and which never finish.

## Why

WP-Cron is invisible: a scheduled event can silently fail, run for 40 seconds on every hit, or never run at all, and WordPress tells you nothing. The existing event listers (including this author's WP Cron Monitor) show what *should* run — this plugin shows what *did* run, and how long it took.

## What it logs

Each execution gets one row in a dedicated table:

- **Hook** — the cron hook that ran.
- **Scheduled for** — when the event was due (UTC).
- **Started** — when it actually started (UTC).
- **Duration** — milliseconds, measured hook-start to next-hook-start (or request end).
- **Peak memory** — `memory_get_peak_usage()` at the end of the event.
- **Status** — `Completed`, or `Never finished` if the request died before the event ended (timeout, fatal error, killed process).

## How it works

WordPress has no "cron event finished" hook, so the plugin watches the `all` action hook during real `wp-cron.php` requests (`DOING_CRON`), matches fired actions against the scheduled cron array, and finalises each run when the next event starts or the request shuts down. A run left on "started" is itself the signal — the hook never completed.

## Viewing the log

**Tools → Cron Log** lists the last runs (50 per page, newest first), with filters for All / Completed / Never finished. Retention defaults to 30 days (daily cleanup cron) and is adjustable on the same page; a Clear Log button empties the table.

## Notes

- Logging only happens during `wp-cron.php` requests, so there is zero overhead on normal page loads.
- Durations are approximate by construction (next-hook-start), which is exact in the normal case where cron hooks run one after another.
- An event scheduled *during* a cron run is not in that request's snapshot, so its execution is logged on the next run instead.
- Uninstalling drops the log table and removes the settings and cleanup cron.

## Requirements

- WordPress 5.8+
- PHP 7.4+

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
