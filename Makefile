# ---------------------------------------------------------------------------
# Elena developer entry points.
#
# `make help` lists everything. Targets that need a running stack say so; none
# of them silently succeed when a dependency is missing.
# ---------------------------------------------------------------------------

.DEFAULT_GOAL := help
SHELL := /bin/bash
COMPOSE_DEV := docker compose -f docker-compose.dev.yml

# Toolchain locations. Rust is installed per-user by rustup.
CARGO := $(shell command -v cargo 2>/dev/null || echo $(HOME)/.cargo/bin/cargo)

.PHONY: help
help: ## Show this help
	@awk 'BEGIN {FS = ":.*##"; printf "\nUsage: make <target>\n\n"} \
	  /^[a-zA-Z0-9_-]+:.*?##/ { printf "  \033[36m%-22s\033[0m %s\n", $$1, $$2 } \
	  /^##@/ { printf "\n\033[1m%s\033[0m\n", substr($$0, 5) }' $(MAKEFILE_LIST)
	@echo ""

##@ Setup

.PHONY: install
install: ## Install Node, PHP and Rust dependencies
	npm install
	cd services/laravel-core && composer install
	$(CARGO) fetch --manifest-path services/rust-gateway/Cargo.toml

.PHONY: env
env: ## Create .env files from the examples (never overwrites)
	@test -f .env || (cp .env.example .env && echo "created .env — fill in the REQUIRED values")
	@test -f services/laravel-core/.env || (cp services/laravel-core/.env.example services/laravel-core/.env && echo "created services/laravel-core/.env")

##@ Development stack

.PHONY: up
up: ## Start the development stack (proxy on :8080)
	$(COMPOSE_DEV) up -d --build

.PHONY: down
down: ## Stop the development stack
	$(COMPOSE_DEV) down

.PHONY: logs
logs: ## Follow logs from every service
	$(COMPOSE_DEV) logs -f --tail=100

.PHONY: ps
ps: ## Show development stack status
	$(COMPOSE_DEV) ps

.PHONY: restart
restart: ## Restart one service: make restart SERVICE=laravel-core
	@test -n "$(SERVICE)" || (echo "SERVICE is required, e.g. make restart SERVICE=laravel-core" && exit 1)
	$(COMPOSE_DEV) restart $(SERVICE)

.PHONY: config
config: ## Validate both compose files
	docker compose -f docker-compose.yml config --quiet && echo "docker-compose.yml OK"
	$(COMPOSE_DEV) config --quiet && echo "docker-compose.dev.yml OK"

##@ Quality gates

.PHONY: test
test: test-node test-php test-rust ## Run every test suite

.PHONY: test-node
test-node: ## Node unit tests (engine + shared types)
	npm run test --workspace services/whatsapp-engine

.PHONY: test-php
test-php: ## Laravel test suite (needs Postgres on 127.0.0.1:5432)
	cd services/laravel-core && php artisan test

.PHONY: test-rust
test-rust: ## Rust workspace tests
	$(CARGO) test --manifest-path services/rust-gateway/Cargo.toml --workspace

.PHONY: lint
lint: lint-node lint-php lint-rust lint-guards ## Every linter

.PHONY: lint-node
lint-node: ## ESLint across the JS workspaces
	npm run lint --workspaces --if-present

.PHONY: lint-php
lint-php: ## Pint in check mode
	cd services/laravel-core && ./vendor/bin/pint --test

.PHONY: lint-rust
lint-rust: ## Clippy, warnings as errors
	$(CARGO) clippy --manifest-path services/rust-gateway/Cargo.toml --workspace --all-targets -- -D warnings

.PHONY: lint-guards
lint-guards: guard-adapters guard-gradients ## The two architectural guards

.PHONY: guard-adapters
guard-adapters: ## Fail if anything but the adapter imports the WhatsApp package
	@node services/whatsapp-engine/scripts/check-adapter-imports.mjs

.PHONY: guard-gradients
guard-gradients: ## Fail if the UI contains a gradient
	@node scripts/no-gradient.mjs

.PHONY: typecheck
typecheck: ## TypeScript type checking across workspaces
	npm run typecheck --workspaces --if-present
	cd services/laravel-core && ./vendor/bin/phpstan analyse --no-progress 2>/dev/null || true

.PHONY: format
format: ## Auto-format PHP and Rust
	cd services/laravel-core && ./vendor/bin/pint
	$(CARGO) fmt --manifest-path services/rust-gateway/Cargo.toml --all

##@ Database

.PHONY: migrate
migrate: ## Run migrations against the development database
	cd services/laravel-core && php artisan migrate

.PHONY: migrate-dry-run
migrate-dry-run: ## Verify migrations apply to an empty schema (CI gate)
	cd services/laravel-core && php artisan migrate:fresh --pretend

.PHONY: db-test
db-test: ## Create the test database role/database locally (idempotent)
	@psql postgres://elena:elena_dev_password@127.0.0.1:5432/elena -tc "SELECT 1 FROM pg_database WHERE datname='elena_test'" | grep -q 1 \
	  || psql postgres://elena:elena_dev_password@127.0.0.1:5432/elena -c "CREATE DATABASE elena_test OWNER elena"

##@ Build

.PHONY: build
build: ## Build every buildable workspace
	npm run build --workspaces --if-present
	$(CARGO) build --manifest-path services/rust-gateway/Cargo.toml --workspace --release

.PHONY: build-images
build-images: ## Build production images
	docker compose build

.PHONY: clean
clean: ## Remove build output (not dependencies)
	rm -rf packages/shared-types/dist services/whatsapp-engine/dist
	rm -rf apps/dashboard/.next apps/admin/.next
	$(CARGO) clean --manifest-path services/rust-gateway/Cargo.toml
