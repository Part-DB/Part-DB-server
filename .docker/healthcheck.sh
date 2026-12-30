#!/bin/sh
#
# Used as HEALTHCHECK by the docker images: Checks that the web server answers, and that Part-DB can handle requests.

URL="${HEALTHCHECK_URL:-http://localhost:80/en/system/update-manager/health}"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$URL")"
CURL_EXIT="$?"

# The web server can be configured to use another port (e.g. via SERVER_NAME in the FrankenPHP image), so do not treat a
# refused connection (exit code 7) as an error there. The web server itself is checked separately in this image
if [ "$CURL_EXIT" = "7" ] && [ -n "$FRANKENPHP_CONFIG" ]; then
    exit 0
fi

if [ "$CURL_EXIT" != "0" ]; then
    echo "Request failed (curl exit code $CURL_EXIT)"
    exit 1
fi

# Only server errors are a problem. Redirects to HTTPS and rejected host names (if TRUSTED_HOSTS is set) are expected
case "$STATUS" in
    5*) echo "Part-DB returned HTTP status $STATUS"; exit 1 ;;
esac

echo "OK (HTTP status $STATUS)"
