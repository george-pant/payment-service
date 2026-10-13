include .env
export APP_VERSION DOCKER_REGISTRY

.DEFAULT_GOAL := start
.PHONY: build start rebuild restart clean-restart stop push logs shell composer test test-build format lint

build:
	docker build --build-arg PHP_VERSION=$(PHP_VERSION) -t $(DOCKER_REGISTRY)/payment-service:$(APP_VERSION) -f docker/php/Dockerfile .
	$(MAKE) test-build

start:
	docker compose up -d --wait

rebuild: build
	docker compose up -d --wait --force-recreate --remove-orphans

restart:
	docker compose restart

# Rebuilds the image, deletes local database data, and reruns initialization scripts.
clean-restart: build
	docker compose down -v
	docker compose up -d --wait --force-recreate --remove-orphans

stop:
	docker compose down

push:
	docker push $(DOCKER_REGISTRY)/payment-service:$(APP_VERSION)

logs:
	docker compose logs -f

format:
	docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR):/code" -w /code \
		ghcr.io/php-cs-fixer/php-cs-fixer:3-php8.4 fix --config=.php-cs-fixer.dist.php

lint:
	docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR):/code:ro" -w /code \
		ghcr.io/php-cs-fixer/php-cs-fixer:3-php8.4 fix --config=.php-cs-fixer.dist.php --dry-run --diff

shell:
	docker compose exec app sh

# Run Composer against local project files using the application's PHP runtime.
composer:
	docker compose run --rm --no-deps \
		--user "$$(id -u):$$(id -g)" \
		-e COMPOSER_HOME=/tmp/composer \
		-v "$(CURDIR):/var/www/html" \
		-w /var/www/html \
		app composer $(ARGS)

# Extends the already-built application image with PHPUnit and the test suite.
test-build:
	docker build --build-arg APP_IMAGE=$(DOCKER_REGISTRY)/payment-service:$(APP_VERSION) -t $(TEST_IMAGE) -f docker/php-tests/Dockerfile .

test:
	docker run --rm \
		-v "$(CURDIR)/src:/var/www/html/src:ro" \
		-v "$(CURDIR)/config:/var/www/html/config:ro" \
		-v "$(CURDIR)/templates:/var/www/html/templates:ro" \
		-v "$(CURDIR)/tests:/var/www/html/tests:ro" \
		-v "$(CURDIR)/phpunit.xml:/var/www/html/phpunit.xml:ro" \
		$(TEST_IMAGE) --testdox $(ARGS)
