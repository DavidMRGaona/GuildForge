# GuildForge - Makefile

.PHONY: help up down build restart recreate logs ps shell shell-node shell-db \
        es-test es-logs es-health es-indices knowledge-sync knowledge-lint \
        install setup fresh migrate migrate-rollback seed db-backup db-restore \
        test test-unit test-feature test-coverage test-filter test-serial test-changed \
        check check-changed check-fix cs cs-fix phpstan lint-js lint-js-fix types \
        check-q test-q lint format db-reset \
        dev build-assets cache cache-clear routes tinker ide-helper \
        make-model make-migration make-controller make-resource \
        make-request make-test make-filament hooks pre-commit \
        prod-build prod-build-clean prod-up prod-down prod-logs prod-shell prod-fresh prod-ps prod-update prod-reset \
        module-zip

# Default target
.DEFAULT_GOAL := help

# Docker compose command
DOCKER_COMPOSE := docker compose
DOCKER_COMPOSE_PROD := docker compose -f docker-compose.prod.yml
PHP_CONTAINER := guildforge_app
NODE_CONTAINER := guildforge_node
DB_CONTAINER := guildforge_db
PHP_CONTAINER_PROD := guildforge_app_prod
DB_CONTAINER_PROD := guildforge_db_prod

# =============================================================================
# HELP
# =============================================================================

help: ## Show this help message
	@echo "GuildForge"
	@echo ""
	@echo "Usage: make [target]"
	@echo ""
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "  %-20s %s\n", $$1, $$2}'

# =============================================================================
# DOCKER
# =============================================================================

up: ## Start all containers
	@echo "Starting containers..."
	$(DOCKER_COMPOSE) up -d
	@echo "Containers started!"
	@echo "Application: http://localhost:8080"
	@echo "Mailpit: http://localhost:8025"
	@echo "Vite: http://localhost:5173"
	@echo "Elasticsearch: http://localhost:9200"
	@echo "Kibana: http://localhost:5601"

down: ## Stop all containers
	@echo "Stopping containers..."
	$(DOCKER_COMPOSE) down

build: ## Rebuild containers
	@echo "Rebuilding containers..."
	$(DOCKER_COMPOSE) build --no-cache

restart: ## Restart all containers
	$(DOCKER_COMPOSE) restart

recreate: ## Recreate all containers (pulls new images)
	$(DOCKER_COMPOSE) up -d --force-recreate

logs: ## Tail all logs
	$(DOCKER_COMPOSE) logs -f

ps: ## Show container status
	$(DOCKER_COMPOSE) ps

# =============================================================================
# SHELL ACCESS
# =============================================================================

shell: ## Enter PHP container
	docker exec -it $(PHP_CONTAINER) sh

shell-node: ## Enter Node container
	docker exec -it $(NODE_CONTAINER) sh

shell-db: ## Enter PostgreSQL shell
	docker exec -it $(DB_CONTAINER) psql -U $${DB_USERNAME:-guildforge} -d $${DB_DATABASE:-guildforge}

# =============================================================================
# INSTALLATION
# =============================================================================

install: ## Install all dependencies
	@echo "Installing PHP dependencies..."
	docker exec $(PHP_CONTAINER) composer install
	@echo "Installing Node dependencies..."
	docker exec $(NODE_CONTAINER) npm install
	@echo "All dependencies installed!"

setup: install ## Full setup (install + migrate + seed)
	@echo "Running setup..."
	docker exec $(PHP_CONTAINER) sh -c "cp -n .env.example .env 2>/dev/null || true"
	docker exec $(PHP_CONTAINER) php artisan key:generate --ansi
	docker exec $(PHP_CONTAINER) php artisan migrate --seed
	docker exec $(PHP_CONTAINER) php artisan storage:link
	@echo "Setup complete!"

fresh: ## Fresh migration with seeders
	@echo "Running fresh migrations..."
	docker exec $(PHP_CONTAINER) php artisan migrate:fresh --seed

# =============================================================================
# DATABASE
# =============================================================================

migrate: ## Run migrations
	docker exec $(PHP_CONTAINER) php artisan migrate

migrate-rollback: ## Rollback last migration
	docker exec $(PHP_CONTAINER) php artisan migrate:rollback

seed: ## Run seeders
	docker exec $(PHP_CONTAINER) php artisan db:seed

db-backup: ## Backup database to ./backups/
	@mkdir -p backups
	docker exec $(DB_CONTAINER) pg_dump -U $${DB_USERNAME:-guildforge} $${DB_DATABASE:-guildforge} > backups/backup_$$(date +%Y%m%d_%H%M%S).sql
	@echo "Backup created in ./backups/"

db-restore: ## Restore from latest backup
	@LATEST=$$(ls -t backups/*.sql 2>/dev/null | head -1); \
	if [ -z "$$LATEST" ]; then \
		echo "No backup files found in ./backups/"; \
		exit 1; \
	fi; \
	echo "Restoring from $$LATEST"; \
	cat $$LATEST | docker exec -i $(DB_CONTAINER) psql -U $${DB_USERNAME:-guildforge} -d $${DB_DATABASE:-guildforge}

# =============================================================================
# TESTING (all tests run in parallel with 8 processes)
# Never in Xdebug's develop mode, which tests/bootstrap.php refuses (see XdebugDevelopModeGuard)
# =============================================================================

ifdef MODULE
# make test MODULE=<name>: the module's whole suite inside the host, as its CI runs it (its help
# line is the one below, so `make help` lists the target once)
test:
	docker exec -e XDEBUG_MODE=off $(PHP_CONTAINER) php -d memory_limit=512M artisan test --parallel --processes=4 --configuration=modules/$(MODULE)/phpunit.xml
else
test: ## Run all tests (parallel; MODULE=<name>: that module's suite)
	docker exec -e XDEBUG_MODE=off $(PHP_CONTAINER) php -d memory_limit=512M artisan test --parallel --processes=8
endif

# Only the tests a change against origin/main is likely to break, and Vitest on the core's changed
# front-end files (src/scripts/test-changed.sh). A quicker check before pushing: CI still runs
# everything the change can break. It warns when the change touches the base, which any test can
# depend on: then run `make test` too
test-changed: ## Run the tests related to the change against origin/main (MODULE=<name>: in that module)
	@sh src/scripts/test-changed.sh $(PHP_CONTAINER) $(NODE_CONTAINER) $(MODULE)

test-unit: ## Run unit tests only (parallel)
	docker exec -e XDEBUG_MODE=off $(PHP_CONTAINER) php artisan test --testsuite=Unit --parallel --processes=8

test-feature: ## Run feature tests only (parallel)
	docker exec -e XDEBUG_MODE=off $(PHP_CONTAINER) php artisan test --testsuite=Feature --parallel --processes=8

test-coverage: ## Run tests with coverage report (parallel)
	docker exec -e XDEBUG_MODE=coverage $(PHP_CONTAINER) php artisan test --parallel --processes=8 --coverage --coverage-html=coverage

test-filter: ## Run specific test (usage: make test-filter FILTER=EventTest)
	docker exec -e XDEBUG_MODE=off $(PHP_CONTAINER) php artisan test --filter=$(FILTER)

test-serial: ## Run all tests without parallelization
	docker exec -e XDEBUG_MODE=off $(PHP_CONTAINER) php artisan test

# =============================================================================
# CODE QUALITY
# =============================================================================

ifdef MODULE
# make check MODULE=<name>: the core's tools and configuration on src/modules/<name>,
# as the module's Quality job does in CI
check: ## Run ALL checks (MODULE=<name>: on that module, as its CI Quality job)
	@docker exec $(PHP_CONTAINER) sh scripts/check-module-quality.sh php $(MODULE); php=$$?; \
	docker exec $(NODE_CONTAINER) sh scripts/check-module-quality.sh js $(MODULE); js=$$?; \
	[ $$php -eq 0 ] && [ $$js -eq 0 ]
else
check: rector cs phpstan lint-js format-check types
	@echo "All checks passed!"
endif

# Rector and Pint on the changed PHP files, PHPStan, ESLint and Prettier on the changed front end
# and vue-tsc, for the change against origin/main (src/scripts/check-changed.sh)
check-changed: ## Run the checks on the change against origin/main (the core)
	@sh src/scripts/check-changed.sh $(PHP_CONTAINER) $(NODE_CONTAINER)

check-fix: rector-fix cs-fix lint-js-fix format-fix ## Fix all auto-fixable issues (Rector before Pint)
	@echo "All auto-fixable issues resolved!"

rector: ## Rector dry run (runs before Pint: its output is not Pint-clean)
	docker exec $(PHP_CONTAINER) vendor/bin/rector process --dry-run

rector-fix: ## Apply Rector (then run cs-fix)
	docker exec $(PHP_CONTAINER) vendor/bin/rector process

cs: ## PHP code style check (Pint)
	docker exec $(PHP_CONTAINER) vendor/bin/pint --test

cs-fix: ## Fix PHP code style (Pint)
	docker exec $(PHP_CONTAINER) vendor/bin/pint

phpstan: ## Static analysis
	docker exec $(PHP_CONTAINER) vendor/bin/phpstan analyse

lint-js: ## ESLint
	docker exec $(NODE_CONTAINER) npm run lint

lint-js-fix: ## Fix ESLint issues
	docker exec $(NODE_CONTAINER) npm run lint:fix

format-check: ## Prettier check
	docker exec $(NODE_CONTAINER) npm run format:check

format-fix: ## Prettier write
	docker exec $(NODE_CONTAINER) npm run format

types: ## TypeScript type check
	docker exec $(NODE_CONTAINER) npm run type-check

# =============================================================================
# QUIET VERSIONS (for CI - minimal output)
# =============================================================================

check-q: ## Check with minimal output
	@docker exec $(PHP_CONTAINER) vendor/bin/rector process --dry-run --no-progress-bar > /dev/null && echo "✓ Rector" || echo "✗ Rector"
	@docker exec $(PHP_CONTAINER) vendor/bin/pint --test -q && echo "✓ CS" || echo "✗ CS"
	@docker exec $(PHP_CONTAINER) vendor/bin/phpstan analyse --no-progress -q && echo "✓ PHPStan" || echo "✗ PHPStan"
	@docker exec $(NODE_CONTAINER) npm run lint --silent && echo "✓ ESLint" || echo "✗ ESLint"
	@docker exec $(NODE_CONTAINER) npm run format:check --silent > /dev/null 2>&1 && echo "✓ Prettier" || echo "✗ Prettier"
	@docker exec $(NODE_CONTAINER) npm run type-check --silent && echo "✓ Types" || echo "✗ Types"

test-q: ## Tests with compact output (parallel)
	@docker exec -e XDEBUG_MODE=off $(PHP_CONTAINER) php artisan test --parallel --processes=8 --compact

lint: check ## Alias for check

format: ## Format all (Pint + ESLint + Prettier)
	@docker exec $(PHP_CONTAINER) vendor/bin/pint -q
	@docker exec $(NODE_CONTAINER) npm run lint:fix --silent
	@docker exec $(NODE_CONTAINER) npx prettier --write "resources/js/**/*.{ts,vue}" --log-level error

db-reset: ## Reset database completely
	@docker exec $(PHP_CONTAINER) php artisan db:wipe --force && docker exec $(PHP_CONTAINER) php artisan migrate --seed

# =============================================================================
# FRONTEND
# =============================================================================

dev: ## Vite dev server with HMR
	docker exec $(NODE_CONTAINER) npm run dev

build-assets: ## Production build
	docker exec $(NODE_CONTAINER) npm run build

# =============================================================================
# MODULE PACKAGING
# =============================================================================

module-zip: ## Build and package a module as a production-ready ZIP
	@MODULES=""; \
	INDEX=0; \
	for MANIFEST in src/modules/*/module.json; do \
		if [ ! -f "$$MANIFEST" ]; then \
			echo "No modules found in src/modules/"; \
			exit 1; \
		fi; \
		MOD_NAME=$$(grep '"name"' "$$MANIFEST" | head -1 | sed 's/.*: *"\([^"]*\)".*/\1/'); \
		MOD_DISPLAY=$$(grep '"displayName"' "$$MANIFEST" | head -1 | sed 's/.*: *"\([^"]*\)".*/\1/'); \
		MOD_VERSION=$$(grep '"version"' "$$MANIFEST" | head -1 | sed 's/.*: *"\([^"]*\)".*/\1/'); \
		INDEX=$$((INDEX + 1)); \
		MODULES="$$MODULES$$INDEX|$$MOD_NAME|$$MOD_DISPLAY|$$MOD_VERSION\n"; \
		echo "  $$INDEX) $$MOD_NAME ($$MOD_DISPLAY) v$$MOD_VERSION"; \
	done; \
	if [ $$INDEX -eq 0 ]; then \
		echo "No modules found in src/modules/"; \
		exit 1; \
	fi; \
	echo ""; \
	printf "Select module [1-$$INDEX]: "; \
	read SELECTION; \
	if [ -z "$$SELECTION" ] || [ "$$SELECTION" -lt 1 ] 2>/dev/null || [ "$$SELECTION" -gt $$INDEX ] 2>/dev/null; then \
		echo "Invalid selection"; \
		exit 1; \
	fi; \
	SELECTED=$$(echo "$$MODULES" | sed -n "$${SELECTION}p"); \
	MODULE_NAME=$$(echo "$$SELECTED" | cut -d'|' -f2); \
	MODULE_DISPLAY=$$(echo "$$SELECTED" | cut -d'|' -f3); \
	MODULE_VERSION=$$(echo "$$SELECTED" | cut -d'|' -f4); \
	echo ""; \
	echo "Packaging $$MODULE_NAME v$$MODULE_VERSION..."; \
	echo ""; \
	MODE=$$(sh src/scripts/module-build-mode.sh "src/modules/$$MODULE_NAME"); \
	if [ "$$MODE" = invalid ]; then \
		echo "src/modules/$$MODULE_NAME/vite.config.ts does not build with the core's toolchain (defineModuleConfig)"; \
		exit 1; \
	fi; \
	if [ "$$MODE" != none ]; then \
		echo "Building Vue assets..."; \
		docker exec -e MODULE_STANDALONE_OUTPUT=true $(NODE_CONTAINER) \
			sh -c "{ [ ! -f modules/$$MODULE_NAME/package.json ] || (cd modules/$$MODULE_NAME && npm ci); } && npm run build:module -- $$MODULE_NAME"; \
		if [ ! -f "src/modules/$$MODULE_NAME/public/build/manifest.json" ]; then \
			echo "Build failed: manifest.json not found"; \
			exit 1; \
		fi; \
		echo "Vue assets built successfully"; \
		echo ""; \
	else \
		echo "No vite.config.ts found, skipping Vue build"; \
		echo ""; \
	fi; \
	PACKAGE_DIR="$$MODULE_NAME-$$MODULE_VERSION"; \
	ZIP_NAME="$$MODULE_NAME-$$MODULE_VERSION.zip"; \
	mkdir -p dist; \
	rm -rf "/tmp/$$PACKAGE_DIR"; \
	mkdir -p "/tmp/$$PACKAGE_DIR"; \
	rsync -a "src/modules/$$MODULE_NAME/" "/tmp/$$PACKAGE_DIR/" \
		--exclude='.git' \
		--exclude='.github' \
		--exclude='tests' \
		--exclude='node_modules' \
		--exclude='.env*' \
		--exclude='*.log' \
		--exclude='.phpunit*' \
		--exclude='phpunit.xml' \
		--exclude='.gitignore' \
		--exclude='.gitattributes' \
		--exclude='vite.config.ts' \
		--exclude='tsconfig.json' \
		--exclude='package-lock.json'; \
	cd /tmp && zip -r "$$ZIP_NAME" "$$PACKAGE_DIR" > /dev/null && cd - > /dev/null; \
	mv "/tmp/$$ZIP_NAME" "dist/$$ZIP_NAME"; \
	rm -rf "/tmp/$$PACKAGE_DIR"; \
	cd dist && shasum -a 256 "$$ZIP_NAME" > "$$ZIP_NAME.sha256" && cd - > /dev/null; \
	echo ""; \
	echo "Package created:"; \
	echo "  dist/$$ZIP_NAME"; \
	echo "  dist/$$ZIP_NAME.sha256"; \
	echo ""; \
	echo "Checksum: $$(cat dist/$$ZIP_NAME.sha256)"

# =============================================================================
# CODE GENERATION
# =============================================================================

make-model: ## Create Model + migration + factory (usage: make make-model NAME=Event)
	docker exec $(PHP_CONTAINER) php artisan make:model $(NAME) -mf

make-migration: ## Create migration (usage: make make-migration NAME=create_events_table)
	docker exec $(PHP_CONTAINER) php artisan make:migration $(NAME)

make-controller: ## Create controller (usage: make make-controller NAME=EventController)
	docker exec $(PHP_CONTAINER) php artisan make:controller $(NAME)

make-resource: ## Create API resource (usage: make make-resource NAME=EventResource)
	docker exec $(PHP_CONTAINER) php artisan make:resource $(NAME)

make-request: ## Create form request (usage: make make-request NAME=StoreEventRequest)
	docker exec $(PHP_CONTAINER) php artisan make:request $(NAME)

make-test: ## Create test (usage: make make-test NAME=EventTest)
	docker exec $(PHP_CONTAINER) php artisan make:test $(NAME)

make-filament: ## Create Filament resource (usage: make make-filament NAME=Event)
	docker exec $(PHP_CONTAINER) php artisan make:filament-resource $(NAME) --generate

# =============================================================================
# LARAVEL UTILITIES
# =============================================================================

cache: ## Create all caches
	docker exec $(PHP_CONTAINER) php artisan config:cache
	docker exec $(PHP_CONTAINER) php artisan route:cache
	docker exec $(PHP_CONTAINER) php artisan view:cache

cache-clear: ## Clear all caches
	docker exec $(PHP_CONTAINER) php artisan config:clear
	docker exec $(PHP_CONTAINER) php artisan route:clear
	docker exec $(PHP_CONTAINER) php artisan view:clear
	docker exec $(PHP_CONTAINER) php artisan cache:clear

routes: ## List all routes
	docker exec $(PHP_CONTAINER) php artisan route:list

tinker: ## Open Tinker
	docker exec -it $(PHP_CONTAINER) php artisan tinker

ide-helper: ## Generate IDE helpers
	docker exec $(PHP_CONTAINER) php artisan ide-helper:generate
	docker exec $(PHP_CONTAINER) php artisan ide-helper:models --nowrite
	docker exec $(PHP_CONTAINER) php artisan ide-helper:meta

# =============================================================================
# ELASTICSEARCH
# =============================================================================

es-test: ## Test Elasticsearch connection and send test logs
	docker exec $(PHP_CONTAINER) php artisan elasticsearch:test

es-logs: ## View recent Elasticsearch container logs
	docker logs guildforge_elasticsearch --tail 50

es-health: ## Check Elasticsearch cluster health
	@curl -s http://localhost:9200/_cluster/health?pretty

es-indices: ## List all Elasticsearch indices
	@curl -s http://localhost:9200/_cat/indices?v

# =============================================================================
# KNOWLEDGE BASE
# =============================================================================

knowledge-sync: ## Sync help guides (core + enabled modules) and the search index
	docker exec $(PHP_CONTAINER) php artisan knowledge:sync

knowledge-lint: ## Lint help guides (MODULE=<name>: that module's too)
	docker exec $(PHP_CONTAINER) php artisan knowledge:lint $(if $(MODULE),--module=$(MODULE))

# =============================================================================
# GIT HOOKS
# =============================================================================

hooks: ## Install pre-commit hook
	@mkdir -p .git/hooks
	@printf '#!/bin/sh\nmake pre-commit' > .git/hooks/pre-commit
	@chmod +x .git/hooks/pre-commit
	@echo "Git hooks installed!"

pre-commit: cs phpstan types ## Run pre-commit checks
	@echo "Pre-commit checks passed!"

# =============================================================================
# PRODUCTION LOCAL (prod-local simulation)
# =============================================================================

prod-build: ## Build production image (with cache)
	@echo "Building production image..."
	DOCKER_BUILDKIT=1 $(DOCKER_COMPOSE_PROD) build
	@echo "Production image built!"

prod-build-clean: ## Build production image (no cache)
	@echo "Building production image from scratch..."
	DOCKER_BUILDKIT=1 $(DOCKER_COMPOSE_PROD) build --no-cache
	@echo "Production image built!"

prod-up: ## Start prod-local environment
	@echo "Starting prod-local environment..."
	$(DOCKER_COMPOSE_PROD) up -d
	@echo "Prod-local started!"
	@echo "Application: http://localhost:8000"

prod-down: ## Stop prod-local environment
	@echo "Stopping prod-local environment..."
	$(DOCKER_COMPOSE_PROD) down

prod-logs: ## Tail prod-local logs
	$(DOCKER_COMPOSE_PROD) logs -f

prod-shell: ## Enter prod-local container
	docker exec -it $(PHP_CONTAINER_PROD) sh

prod-fresh: ## Fresh migration in prod-local
	@echo "Running fresh migrations in prod-local..."
	docker exec $(PHP_CONTAINER_PROD) php artisan migrate:fresh --seed --force
	docker exec $(PHP_CONTAINER_PROD) php artisan route:clear
	@echo "Fresh migration complete!"

prod-ps: ## Show prod-local container status
	$(DOCKER_COMPOSE_PROD) ps

prod-update: ## Update prod-local (rebuild + restart, preserves data)
	@echo "Updating prod-local environment..."
	DOCKER_BUILDKIT=1 $(DOCKER_COMPOSE_PROD) build
	$(DOCKER_COMPOSE_PROD) down
	$(DOCKER_COMPOSE_PROD) up -d
	@echo "Prod-local updated!"
	@echo "Application: http://localhost:8000"

prod-reset: ## Full reset prod-local (DELETES database and all volumes)
	@echo "WARNING: This will delete ALL data including the database!"
	@echo "Use 'make prod-update' to update code without data loss."
	@echo ""
	@echo "Resetting prod-local environment..."
	$(DOCKER_COMPOSE_PROD) down -v
	DOCKER_BUILDKIT=1 $(DOCKER_COMPOSE_PROD) build
	$(DOCKER_COMPOSE_PROD) up -d
	@echo "Prod-local reset complete!"
	@echo "Application: http://localhost:8000"
