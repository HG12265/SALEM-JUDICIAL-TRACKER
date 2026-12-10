-- JUDICIAL TRACK — Initial Database & Least-Privilege Role Setup (DBA Script)
-- Execute manually as PostgreSQL superuser (e.g. psql -U postgres -f database/init_database.sql)
-- IMPORTANT: Replace 'REPLACE_WITH_STRONG_APP_DB_PASSWORD' before executing.

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'judicial_track_app') THEN
        CREATE ROLE judicial_track_app
            WITH LOGIN
            PASSWORD 'REPLACE_WITH_STRONG_APP_DB_PASSWORD'
            NOSUPERUSER
            NOCREATEDB
            NOCREATEROLE
            NOINHERIT
            NOREPLICATION;
    END IF;
END
$$;

-- Create the central database if it does not already exist
SELECT 'CREATE DATABASE judicial_track OWNER judicial_track_app ENCODING ''UTF8'''
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'judicial_track')
\gexec

\connect judicial_track

-- Restrict public schema default access and grant scoped schema ownership/usage
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE, CREATE ON SCHEMA public TO judicial_track_app;

-- Note: After running migrations as schema owner or DBA, you may restrict
-- audit_logs to append-only for runtime queries (SELECT, INSERT only; trigger
-- also blocks UPDATE and DELETE at the database engine level).
