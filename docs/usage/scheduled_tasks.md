---
title: Scheduled tasks
layout: default
parent: Usage
---

# Scheduled tasks

Part-DB can execute some tasks regularly in the background. Currently, this is the daily update of the currency exchange
rates, which has to be enabled in the system settings (Misc -> Money exchange rates).

A daily task is executed for the first time around one day after Part-DB started to track it, not immediately after you
enable it. Use `php bin/console debug:scheduler` to list the tasks.

## How the tasks are executed

### Browser requests (default)

Without any further configuration, Part-DB checks at most once a minute after a request, whether a task is due, and executes
it after the page was sent to the browser. Therefore, tasks are only executed if somebody uses Part-DB.

If PHP is run as Apache module (`mod_php`), the browser might show the page as loading until the task has finished. PHP-FPM
and FrankenPHP do not have this problem. You can disable this mechanism by setting the env variable
`SCHEDULER_BROWSER_FALLBACK` to `0`.

### Cronjob

To be independent of browser requests, call the messenger consumer regularly. Missed tasks are caught up (once), so it does
not have to run all the time. Add this to the crontab of the webserver user (e.g. with `sudo crontab -u www-data -e`):

```
*/15 * * * * cd /var/www/partdb && php bin/console messenger:consume scheduler_default --time-limit=10 --quiet
```

### Permanently running consumer

Alternatively, run the consumer permanently as the webserver user, using a process manager like systemd or supervisor,
which starts it again when it exits:

```
php bin/console messenger:consume scheduler_default --time-limit=3600
```

The time limit is important, as a running consumer does not notice changed settings and updates of Part-DB.

When a consumer or cronjob was active during the last 25 hours, tasks are not executed by browser requests anymore.
