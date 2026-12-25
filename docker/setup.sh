#!/bin/sh
# Installs a throwaway site. Safe to run twice. Run it in the cli container:
#   docker compose run --rm -T cli sh /app/docker/setup.sh
# That is the site to try things on. For the automated tests' own site, add `--env-file docker/test.env` after `compose`.
# Set WITH_WOOCOMMERCE=0 to leave WooCommerce out (it needs WordPress 7.0 or later).
set -eu

W="php -d memory_limit=512M /usr/local/bin/wp --allow-root --path=/var/www/html"

$W core is-installed || $W core install --url="http://localhost:${RV_PORT:-8095}" --title="Test site" \
	--admin_user=admin --admin_password=password --admin_email=admin@example.test --skip-email

if [ "${WITH_WOOCOMMERCE:-1}" != "0" ]; then
	$W plugin is-installed woocommerce || $W plugin install woocommerce --version=11.1.2
	$W plugin activate woocommerce
	$W option update woocommerce_coming_soon no
fi

$W plugin activate reusable-values
$W rewrite structure '/%postname%/'
$W user get editor >/dev/null 2>&1 || $W user create editor editor@example.test --role=editor --user_pass=password

# The tests remove every post of their types above this ID, so they never touch the site's own.
$W eval 'global $wpdb; add_option( "rv_test_baseline_post_id", (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ), "", false );'

mkdir -p /var/www/html/wp-content/uploads
chown -R 33:33 /var/www/html/wp-content/uploads
