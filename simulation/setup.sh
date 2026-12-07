#!/bin/sh
set -eu

HERE=$(cd "$(dirname "$0")" && pwd)
MODULE=$(dirname "$HERE")
NAME=${NAME:-tmgmt-sim}
PORT=${PORT:-8093}
IMAGE=${IMAGE:-tmgmt-dt-sim}
ADMIN_PASSWORD=${ADMIN_PASSWORD:-simulation}
ADAPTER_URL=${ADAPTER_URL:-http://host.docker.internal:9878/}
ENV_FILE=${ENV_FILE:-}

docker build -q -t "$IMAGE" "$HERE" >/dev/null

set -- -d --name "$NAME" -p "$PORT:80" \
  --add-host host.docker.internal:host-gateway \
  -v "$MODULE:/opt/drupal/web/modules/custom/tmgmt_digitaltolk:ro"
if [ -n "$ENV_FILE" ]; then
  set -- "$@" --env-file "$ENV_FILE"
fi

docker rm -f "$NAME" >/dev/null 2>&1 || true
docker run "$@" "$IMAGE" >/dev/null

run() {
  docker exec -u www-data -w /opt/drupal "$NAME" "$@"
}

docker exec "$NAME" sh -c "mkdir -p web/sites/default/files && chown -R www-data:www-data web/sites/default"
run vendor/bin/drush site:install standard -y -q \
  --db-url=sqlite://localhost/sites/default/files/.ht.sqlite \
  --account-pass="$ADMIN_PASSWORD" --site-name="Simulation site"
docker exec "$NAME" sh -c 'chmod u+w web/sites/default/settings.php && echo "\$settings[\"tmgmt_digitaltolk\"] = [\"allow_local_http\" => TRUE];" >> web/sites/default/settings.php'
run vendor/bin/drush pm:install -y -q \
  language content_translation config_translation content_moderation \
  media layout_builder paragraphs metatag \
  tmgmt tmgmt_content tmgmt_config tmgmt_file tmgmt_digitaltolk
run vendor/bin/drush pm:uninstall -y -q update
run env ADAPTER_URL="$ADAPTER_URL" vendor/bin/drush php:script \
  web/modules/custom/tmgmt_digitaltolk/simulation/content.php
run vendor/bin/drush cr -q

echo "Started $NAME on http://localhost:$PORT (user admin) against $ADAPTER_URL"
