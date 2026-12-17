#!/bin/sh
set -eu

# The payment fixtures and PrestaShop both declare ObjectModel. Give each test file its own process.
host=${1:?Usage: tests/run-unit.sh /path/to/prestashop}
php_binary=${PHP_BINARY:-php}
for test_file in tests/Unit/*Test.php; do
    "$php_binary" -d auto_prepend_file="$host/config/defines.inc.php" "${PHPUNIT_PHAR:-phpunit.phar}" \
        --prepend "$host/config/autoload.php" --do-not-cache-result --fail-on-skipped --fail-on-risky "$test_file"
done
