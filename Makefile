# Proars CRM - developer shortcuts
# Usage: make test  /  make test-shard N=0  /  make migrate-check  /  make ci-check

CRM_DB_HOST ?= 127.0.0.1
CRM_DB_PORT ?= 3307
CRM_DB_NAME ?= proars_crm_qa
CRM_DB_USER ?= proars_app
CRM_DB_PASS ?= proars_app
CRM_DB_ADMIN_USER ?= root
CRM_DB_ADMIN_PASS ?= root
CRM_TEST_PORT ?= 8099
CRM_SHARD_TOTAL ?= 4
N ?= 0

export CRM_DB_HOST CRM_DB_PORT CRM_DB_NAME CRM_DB_USER CRM_DB_PASS
export CRM_DB_ADMIN_USER CRM_DB_ADMIN_PASS CRM_TEST_PORT

.PHONY: test test-shard migrate-check ci-check

test:
	php crm/tests/run_regression.php

test-shard:
	CRM_SHARD_INDEX=$(N) CRM_SHARD_TOTAL=$(CRM_SHARD_TOTAL) CRM_TEST_PORT=$$(($(CRM_TEST_PORT) + $(N))) php crm/tests/run_regression.php

migrate-check:
	bash scripts/migrate_check.sh

ci-check:
	php scripts/ci_check.php --all
