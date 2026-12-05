-- Development-only bootstrap for the Postgres container.
--
-- Creates the isolated test database so `make test` works on a fresh volume.
-- The test database is never used by a running service.

CREATE DATABASE elena_test OWNER elena;

-- pgcrypto provides gen_random_uuid(); available as an extension from PG 13+,
-- and the schema relies on it for default ids.
\c elena
CREATE EXTENSION IF NOT EXISTS pgcrypto;
CREATE EXTENSION IF NOT EXISTS citext;
