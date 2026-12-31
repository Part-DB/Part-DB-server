---
title: Scheduled tasks
layout: default
parent: Usage
---

# Scheduled tasks

Part-DB can execute some tasks regularly in the background. Currently, this is the update of the currency exchange
rates. You can choose how often each task is executed in the system settings (System -> Scheduled tasks). By default, all
tasks are disabled.

Part-DB checks once an hour whether a task is due, so a newly enabled task is executed within around one hour. A failed
task is repeated after one day at the latest, even if you chose a longer interval. Use `php bin/console debug:scheduler`
to list the tasks. It shows the time of the next check, not the interval from the settings.

## How the tasks are executed

### Docker images

The official docker images execute due tasks (including heavy ones) in the background automatically, by starting the
messenger consumer every 15 minutes. You do not have to configure anything. The following env variables are available:

* `SCHEDULER_CONSUMER` (default `1`): Set to `0` to not start the consumer. Light tasks are then executed by browser requests.
* `SCHEDULER_CONSUMER_INTERVAL` (default `900`): The time between two starts of the consumer in seconds.

The options below are only relevant for other installation types.

### Browser requests (default without docker)

Without any further configuration, Part-DB checks at most once a minute after a request, whether a task is due, and executes
it after the page was sent to the browser. Therefore, tasks are only executed if somebody uses Part-DB.

Heavy tasks, which can take longer than a few seconds, are never executed this way. They require a cronjob or a permanently
running consumer (see below). Currently, there are no such tasks.

If PHP is run as Apache module (`mod_php`), the browser might show the page as loading until the task has finished. PHP-FPM
and FrankenPHP do not have this problem. You can disable this mechanism by setting the env variable
`SCHEDULER_BROWSER_FALLBACK` to `0`.

### Cronjob

To be independent of browser requests, call the messenger consumer regularly. Missed tasks are caught up (once), so it does
not have to run all the time. Add this to the crontab of the webserver user (e.g. with `sudo crontab -u www-data -e`):

```
*/15 * * * * cd /var/www/partdb && php bin/console messenger:consume scheduler_default scheduler_heavy --time-limit=10 --quiet
```

### Permanently running consumer

Alternatively, run the consumer permanently as the webserver user, using a process manager like systemd or supervisor,
which starts it again when it exits:

```
php bin/console messenger:consume scheduler_default scheduler_heavy --time-limit=3600
```

The time limit is important, as a running consumer notices changed intervals, but no other changed settings and
no updates of Part-DB.

When a consumer or cronjob was active during the last 25 hours, tasks are not executed by browser requests anymore.
