FROM drupal:11-php8.3

WORKDIR /opt/drupal

RUN composer require -q --no-interaction \
      drupal/tmgmt:^1.20 \
      drupal/paragraphs:^1.19 \
      drupal/metatag:^2.1 \
      drush/drush:^13.8 \
 && mkdir -p web/modules/custom
