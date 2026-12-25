# Proars CRM - developer shortcuts
# Usage: make test  /  make test-shard N=0  /  make migrate-check  /  make ci-check

CRM_DB_HOST ?= 127.0.0.1
CRM_DB_PORT ?= 3307
CRM_DB_NAME ?= proars_crm_qa
CRM_DB_USER ?= proars_app
CRM_DB_PASS ?= CUpT_ibbGCoeOlcR5u-8oogsYNvyKTnh
CRM_DB_ADMIN_USER ?= root
CRM_DB_ADMIN_PASS ?= XyZ9!mP2@qW4#eR7$kL5%v8^uI1&o0
CRM_TEST_PORT ?= 8099
CRM_SHARD_TOTAL ?= 4
N ?= 0

export CRM_DB_HOST CRM_DB_PORT CRM_DB_NAME CRM_DB_USER CRM_DB_PASS
export CRM_DB_ADMIN_USER CRM_DB_ADMIN_PASS CRM_TEST_PORT

.PHONY: test test-shard migrate-check ci-check

test:
	bash crm/tests/run_tests.sh

test-shard:
	CRM_SHARD_INDEX=$(N) CRM_SHARD_TOTAL=$(CRM_SHARD_TOTAL) bash crm/tests/run_tests.sh

migrate-check:
<<<<<<< HEAD
	CRM_DB_NAME=proars_crm CRM_DB_HOST=127.0.0.1 CRM_DB_PORT=3307 CRM_DB_USER=proars_app CRM_DB_PASS=proars_app CRM_DB_ADMIN_USER=root CRM_DB_ADMIN_PASS=root \
		bash -c 'set -e; php -r '\''$$s=file_get_contents("crm/sql/proars_crm_schema_fresh.sql"); $$s=preg_replace("/\/\*!\d+\s+DEFINER=[^*]+\*\//i","",$$s); $$s=preg_replace("/DEFINER\s*=\s*[^ ]+/i","",$$s); file_put_contents("/tmp/schema_clean.sql",$$s);'\''; mysql -h 127.0.0.1 -P 3307 -u proars_app -pproars_app proars_crm < /tmp/schema_clean.sql; php crm/sql/run_migration.php --all --skip=migrate_026_email_snooze.sql --skip=migrate_070_purchase_demo_seed.sql --skip=migrate_local_001_missing_tables.sql'

ci-check:
	php scripts/ci_check.php --all
=======
	bash scripts/migrate_check.sh

ci-check:
	php scripts/ci_check.php --all
>>>>>>> 56fd42f (feat: add Makefile and migrate_check.sh for developer convenience)
