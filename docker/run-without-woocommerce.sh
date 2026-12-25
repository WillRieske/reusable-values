#!/bin/sh
# Runs the integration suite with WooCommerce deactivated, then activates it again.
#   docker compose --env-file docker/test.env run --rm -T cli sh /app/docker/run-without-woocommerce.sh
# The exit status is the tests' own. If the tests passed but WooCommerce could not be activated
# again, the status is 1, so the next full run does not start on a site that lacks WooCommerce.
W="php -d memory_limit=512M /usr/local/bin/wp --allow-root --path=/var/www/html"
STATUS=0

if [ "${RV_TEST_SITE:-0}" != "1" ]; then
	echo "This is not the test site. Add --env-file docker/test.env after docker compose." >&2
	exit 1
fi

# Reactivate WooCommerce even when the run is interrupted, so later runs find the site as setup.sh left it.
restore() {
	# Keep the first non-zero status: a failed run stays failed, a failed activation fails a passed run.
	trap - EXIT
	if ! $W plugin activate woocommerce && [ "$STATUS" -eq 0 ]; then
		STATUS=1
	fi
	exit "$STATUS"
}
trap restore EXIT
trap 'STATUS=130; exit 130' INT
trap 'STATUS=143; exit 143' TERM

$W plugin deactivate woocommerce
php /app/vendor/bin/phpunit -c /app/phpunit.integration.xml.dist --exclude-group woocommerce "$@"
STATUS=$?
