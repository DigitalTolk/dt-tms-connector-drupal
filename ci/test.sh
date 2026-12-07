#!/bin/sh
set -eu

MODULE_DIR=$(cd "$(dirname "$0")/.." && pwd)
SITE=${SITE:-/tmp/site}
DRUPAL_CORE=${DRUPAL_CORE:-^11}
MODULE=web/modules/contrib/tmgmt_digitaltolk

if [ ! -f "$SITE/composer.json" ]; then
  composer create-project --no-interaction --no-progress --no-install "drupal/recommended-project:$DRUPAL_CORE" "$SITE"
fi
cd "$SITE"
if [ "${ALLOW_INSECURE_CORE:-0}" = 1 ]; then
  composer config audit.block-insecure false
fi
composer config repositories.module "{\"type\": \"path\", \"url\": \"$MODULE_DIR\", \"options\": {\"symlink\": true}}"
composer config --no-plugins allow-plugins.phpstan/extension-installer true
composer config --no-plugins allow-plugins.dealerdirect/phpcodesniffer-composer-installer true
composer config --no-plugins allow-plugins.tbachert/spi true
composer require --no-interaction --no-progress --with-all-dependencies "digitaltolk/tmgmt_digitaltolk:*@dev"
composer require --dev --no-interaction --no-progress --with-all-dependencies "drupal/core-dev:$DRUPAL_CORE" mglaman/phpstan-drupal phpstan/extension-installer phpstan/phpstan-deprecation-rules drupal/coder "drupal/key:^1.23"

vendor/bin/phpcs --standard="$MODULE_DIR/phpcs.xml.dist" "$MODULE"
vendor/bin/phpstan analyse --no-progress --memory-limit=1G -c "$MODULE_DIR/phpstan.neon.dist" "$MODULE/src" "$MODULE/tests"
SIMPLETEST_DB=${SIMPLETEST_DB:-sqlite://localhost//tmp/tmgmt_digitaltolk.sqlite} SIMPLETEST_BASE_URL=${SIMPLETEST_BASE_URL:-http://localhost} \
  vendor/bin/phpunit -c web/core "$MODULE"
