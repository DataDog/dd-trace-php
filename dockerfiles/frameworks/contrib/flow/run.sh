#!/bin/bash -xe
switch_php 7.3

if [ -d /flow-patches ]; then
    for patch in /flow-patches/*.patch; do
        if git apply --reverse --check "$patch" 2>/dev/null; then
            continue
        fi
        git apply "$patch"
    done
fi

for cnt in {1..100}; do
    mysql -h mysql -e 'CREATE DATABASE IF NOT EXISTS flow_functional_testing;' && break || true
    sleep 1
done


bin/phpunit --colors -c Build/BuildEssentials/PhpUnit/UnitTests.xml
bin/phpunit --colors --stop-on-failure -c Build/BuildEssentials/PhpUnit/FunctionalTests.xml --testsuite "Framework tests"
