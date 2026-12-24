#!/bin/sh
# Runs the integration suite with WooCommerce deactivated, then activates it again.
#   docker compose run --rm -T cli sh /app/docker/run-without-woocommerce.sh
W="php -d memory_limit=512M /usr/local/bin/wp --allow-root --path=/var/www/html"

$W plugin deactivate woocommerce
php /app/vendor/bin/phpunit -c /app/phpunit.integration.xml.dist --exclude-group woocommerce "$@"
status=$?
$W plugin activate woocommerce
exit "$status"
