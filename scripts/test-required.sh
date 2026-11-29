#!/usr/bin/env bash
# Required test set: everything except the fixture-dependent classes (excluded in phpunit.xml). Same as: php vendor/bin/phpunit --testsuite Required
exec php vendor/bin/phpunit --no-coverage --testsuite Required "$@"
