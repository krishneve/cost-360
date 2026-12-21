-- ============================================================================
-- Cost360 PostgreSQL Customer Database Least-Privilege Permission Strategy
-- File: database/migrations/011_customer_db_permissions.sql
--
-- Purpose:
--   Canonical template executed inside EACH customer database (cust<ID>) by a
--   database owner / PostgreSQL administrator (e.g., postgres) to ensure the
--   application role (cost360_dev) has least-privilege DML & schema access
--   without granting SUPERUSER or changing existing table ownership.
--
-- Note:
--   For automated multi-database auditing, safe partial application, or generating
--   exact per-database SQL across ALL registered customers, run:
--     php database/audit_and_fix_customer_permissions.php --audit
--     php database/audit_and_fix_customer_permissions.php --emit-sql
--     php database/audit_and_fix_customer_permissions.php --apply
-- ============================================================================

-- 1. Database & Public Schema Access (PostgreSQL 15+ requires explicit CREATE on public)
-- Replace <CUST_DB_NAME> and cost360_dev if your .env DB_USER differs:
-- GRANT CONNECT, TEMP ON DATABASE "<CUST_DB_NAME>" TO cost360_dev;
GRANT USAGE, CREATE ON SCHEMA public TO cost360_dev;

-- 2. Existing Customer Tables & Sequences (Least-Privilege DML, no TRUNCATE/TRIGGER/SUPERUSER)
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO cost360_dev;
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO cost360_dev;

-- 3. Future Tables & Sequences (covers tables created by DBA/migrations OR by PHP app)
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO cost360_dev;

ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
    GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO cost360_dev;

ALTER DEFAULT PRIVILEGES FOR ROLE cost360_dev IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO cost360_dev;

ALTER DEFAULT PRIVILEGES FOR ROLE cost360_dev IN SCHEMA public
    GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO cost360_dev;
