ON_CONTAINER :=

.PHONY: cs-fix
cs-fix:
	XDEBUG_MODE=off PHP_CS_FIXER_FUTURE_MODE=1 PHP_CS_FIXER_IGNORE_ENV=1 $(ON_CONTAINER) vendor/bin/php-cs-fixer fix --allow-risky=yes --verbose

.PHONY: psalm
psalm:
	XDEBUG_MODE=off $(ON_CONTAINER) vendor/bin/psalm --no-cache

.PHONY: psalm-fix
psalm-fix:
	XDEBUG_MODE=off $(ON_CONTAINER) vendor/bin/psalm --no-cache --alter --issues=MissingOverrideAttribute

.PHONY: psalm-baseline
psalm-baseline:
	XDEBUG_MODE=off $(ON_CONTAINER) vendor/bin/psalm --set-baseline=psalm-baseline.xml

.PHONY: tests
tests:
	XDEBUG_MODE=off $(ON_CONTAINER) vendor/bin/phpunit --testdox

.PHONY: qa
qa: cs-fix psalm tests
