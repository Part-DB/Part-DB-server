#!/bin/sh
#
# Executes the due scheduled tasks of Part-DB regularly. It is started in the background by the entrypoints of the docker
# images, and must be run as www-data in the folder of Part-DB.
#
# The consumer is started again every few minutes instead of running permanently, as tasks are only triggered once an hour.
# So it does not need memory in the meantime, and always uses the current settings. Missed triggers are caught up.

INTERVAL="${SCHEDULER_CONSUMER_INTERVAL:-900}"

# Do not slow down the start of the container
sleep "${SCHEDULER_CONSUMER_DELAY:-60}"

while true; do
	# A running task is not interrupted by the time limit. Errors must not end the loop, as they can be temporary
	php bin/console messenger:consume scheduler_default scheduler_heavy --time-limit=5 --quiet --no-interaction \
		|| echo "WARNING: The execution of the scheduled tasks failed. Trying again in ${INTERVAL} seconds." >&2

	# Avoid an endless loop without a pause, if the interval is invalid
	sleep "$INTERVAL" || sleep 900
done
