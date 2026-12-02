#!/bin/sh
# Runs inside a test container (see docker-helpers.sh). The repository is mounted read-only at /src, so it is copied to
# /app first, so that the tests can't change it.
# Exits with 0 if everything passed, or 1 if anything failed.

cp --recursive /src /app
FAILED=0
INSTALLED_PHP_VERSION=$(php --run 'echo PHP_VERSION;')

echo "=== lint (PHP ${INSTALLED_PHP_VERSION})"
NUM_LINT_FAILURES=0

for FILE in $(find /app/src /app/testing -name '*.php')
do
    if ! OUTPUT=$(php --syntax-check "$FILE" 2>&1)
    then
        echo "$OUTPUT"
        NUM_LINT_FAILURES=$((NUM_LINT_FAILURES + 1))
    fi
done

echo "lint failures: ${NUM_LINT_FAILURES}"
[ "$NUM_LINT_FAILURES" -eq 0 ] || FAILED=1

echo "=== smoke tests"
php --define zend.assertions=1 --define assert.exception=1 /app/testing/main.php || FAILED=1

exit $FAILED
