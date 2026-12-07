#!/bin/sh
set -eu

APP_USER="${DB_APP_USER:-erpqu_app}"
APP_PASS="${DB_APP_PASSWORD:-change_me_app_dev_only}"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-EOSQL
    DO \$\$
    BEGIN
        IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '${APP_USER}') THEN
            CREATE ROLE ${APP_USER} WITH
                LOGIN
                NOSUPERUSER
                NOCREATEDB
                NOCREATEROLE
                NOINHERIT
                NOREPLICATION
                NOBYPASSRLS
                PASSWORD '${APP_PASS}';
        END IF;
    END
    \$\$;

    GRANT CONNECT ON DATABASE "${POSTGRES_DB}" TO ${APP_USER};
    ALTER ROLE ${APP_USER} SET search_path TO kernel, master, inventory, sales, pos, procurement, invoicing, accounting, public;
EOSQL
