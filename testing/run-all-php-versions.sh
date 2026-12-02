#!/bin/bash

# Runs lint and the smoke tests (testing/main.php) on every supported version of PHP, each in its own Docker
# container, against the newest supported PostgreSQL, then PHPStan once. This catches code that only works on newer
# versions of PHP than the minimum this package supports. run-all-postgresql-versions.sh tests every PostgreSQL.
#
# Usage:
#   testing/run-all-php-versions.sh                # test every supported version
#   testing/run-all-php-versions.sh 8.3 8.5        # test only these versions
#   testing/run-all-php-versions.sh --rebuild      # rebuild the Docker images first (e.g. for the latest patch release)
#
# Requires Docker, and "composer install" to have been run. Set TASK_QUEUE_TEST_ONLY to run only the tests whose name
# contains it. Exits with 0 if every version passed, or 1 if any failed.

set -o nounset
source "$(dirname "${BASH_SOURCE[0]}")/docker-helpers.sh"

SUPPORTED_VERSIONS="8.3 8.4 8.5"
POSTGRESQL_VERSION=18
REBUILD=0
VERSIONS=""

for ARG in "$@"
do
    if [ "$ARG" = "--rebuild" ]
    then
        REBUILD=1
    else
        VERSIONS="$VERSIONS $ARG"
    fi
done

if [ -z "$VERSIONS" ]
then
    VERSIONS=$SUPPORTED_VERSIONS
fi

requireVendor
trap cleanUp EXIT
FAILED_VERSIONS=""
PHPSTAN_FAILED=0

if ! startDatabase "${POSTGRESQL_VERSION}"
then
    echo "FAILED to start PostgreSQL ${POSTGRESQL_VERSION}"
    exit 1
fi

for VERSION in $VERSIONS
do
    echo
    echo "################ PHP ${VERSION}"

    if ! buildPhpImage "$VERSION" "$REBUILD"
    then
        echo "FAILED to build the image for PHP ${VERSION}"
        FAILED_VERSIONS="$FAILED_VERSIONS $VERSION"
    elif ! runTests "$VERSION"
    then
        FAILED_VERSIONS="$FAILED_VERSIONS $VERSION"
    fi
done

# Static analysis only needs to run once. It runs on the lowest version tested, as that is the most likely to differ.
LOWEST_VERSION=$(echo $VERSIONS | tr ' ' '\n' | sort --version-sort | head --lines=1)
echo
echo "################ PHPStan (PHP ${LOWEST_VERSION})"

if ! runPhpStan "${LOWEST_VERSION}"
then
    PHPSTAN_FAILED=1
fi

echo
if [ -z "$FAILED_VERSIONS" ] && [ "$PHPSTAN_FAILED" -eq 0 ]
then
    echo "All passed:" $VERSIONS
    exit 0
else
    [ -z "$FAILED_VERSIONS" ] || echo "FAILED on PHP:" $FAILED_VERSIONS
    [ "$PHPSTAN_FAILED" -eq 0 ] || echo "FAILED PHPStan"
    exit 1
fi
