# Render + Supabase Deployment

This PHP application uses the `DATABASE_URL` environment variable.

## 1. Import the PostgreSQL database

1. Create a Supabase project.
2. Open **SQL Editor** in Supabase and run `supabase/schema.sql` to create the tables.
3. Import the data from your private PostgreSQL dump into the new tables. The dump already uses PostgreSQL syntax; it does not need a MySQL-to-PostgreSQL conversion.

The supplied dump contains live personal data and password hashes. Keep it private and do not commit it to this repository. You can also run the complete dump in SQL Editor on a new, empty project instead of running the schema file and importing data separately.

## 2. Important: application database compatibility

The application was written for MySQL and uses `mysqli` plus MySQL-specific SQL features. The PostgreSQL connection adapter in `db_connect.php` does not yet translate all of those features, including schema introspection, advisory locks, and insert-ID handling. As a result, importing the database alone will not make all application pages work with Supabase; the remaining MySQL queries must be ported and tested before production deployment.

## 3. Deploy to Render

1. Push this repository to GitHub.
2. In Render, create a **New > Blueprint** and select this repository.
3. Set `DATABASE_URL` to the Supabase PostgreSQL connection URI in Render's environment settings.
4. Deploy and open the service URL.

The Docker image runs Apache on Render's assigned port. Do not commit the database URI or password.
