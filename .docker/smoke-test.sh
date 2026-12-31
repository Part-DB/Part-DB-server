#!/usr/bin/env bash
#
# Starts the given Part-DB docker image with an empty SQLite database, and checks that it serves the login page and assets.
# Usage: smoke-test.sh <image>

set -euo pipefail

IMAGE="$1"
NAME="partdb-smoke-test"
PORT="${SMOKE_TEST_PORT:-8080}"
TIMEOUT="${SMOKE_TEST_TIMEOUT:-180}"
URL="http://127.0.0.1:${PORT}"

fail() {
    echo "::error::Smoke test of ${IMAGE} failed: $1"
    docker logs "$NAME" 2>&1 | tail -n 100 || true
    exit 1
}

trap 'docker rm -f "$NAME" > /dev/null 2>&1 || true' EXIT

# SERVER_NAME is only used by the FrankenPHP image, and DB_AUTOMIGRATE is only required for the Apache image
docker run -d --name "$NAME" -p "127.0.0.1:${PORT}:80" \
    -e SERVER_NAME=:80 \
    -e DB_AUTOMIGRATE=true \
    -e APP_SECRET=smoke-test-only-not-a-real-secret \
    "$IMAGE" > /dev/null

echo "Waiting for the login page..."
SECONDS=0
until PAGE="$(curl -fsS --max-time 30 "${URL}/en/login" 2> /dev/null)"; do
    [ "$(docker inspect -f '{{.State.Running}}' "$NAME")" = "true" ] || fail "the container stopped"
    [ "$SECONDS" -lt "$TIMEOUT" ] || fail "the login page was not available after ${TIMEOUT}s"
    sleep 2
done
echo "Login page available after ${SECONDS}s"

grep -q 'name="_username"' <<< "$PAGE" || fail "the login page does not contain the login form"

ASSET="$(grep -oE '/build/[^"]+\.js' <<< "$PAGE" | head -n 1 || true)"
[ -n "$ASSET" ] || fail "the login page does not reference any JavaScript"
curl -fsS --max-time 30 -o /dev/null "${URL}${ASSET}" || fail "the asset ${ASSET} is not available"

docker exec "$NAME" partdb-healthcheck || fail "the health check of the image failed"

# The brackets prevent that grep finds itself
docker exec "$NAME" sh -c 'grep -lq "[p]artdb-scheduler" /proc/[0-9]*/cmdline 2> /dev/null' || fail "the scheduler is not running"
docker exec --user=www-data "$NAME" php bin/console messenger:consume scheduler_default scheduler_heavy --time-limit=1 --quiet \
    || fail "the scheduled tasks can not be executed"

# Everything must be executed as www-data, so root must not have created any files in the data folder
[ -z "$(docker exec "$NAME" find uploads ! -user www-data)" ] || fail "the uploads folder contains files not owned by www-data"

# A container which ignores the stop signal is killed by docker after the timeout (exit code 137)
docker stop "$NAME" > /dev/null
EXIT_CODE="$(docker inspect -f '{{.State.ExitCode}}' "$NAME")"
if [ "$EXIT_CODE" = "137" ]; then
    echo "::warning::${IMAGE} did not shut down in time and was killed"
fi

echo "Smoke test of ${IMAGE} successful"
