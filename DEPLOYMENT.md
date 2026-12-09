# Render + Supabase Deployment

This PHP application uses the `DATABASE_URL` environment variable.

## 1. Create the Supabase database

1. Create a Supabase project.
2. Open **Settings > Database** and copy the direct PostgreSQL connection URI.
3. Convert the existing MySQL schema and data to PostgreSQL.
4. Run the converted SQL in the Supabase SQL editor.

Do not commit the database URI or password.

## 2. Deploy to Render

1. Push this repository to GitHub.
2. In Render, create a **New > Blueprint** and select this repository.
3. Set `DATABASE_URL` to the Supabase PostgreSQL direct connection URI.
4. Deploy and open the service URL.

The Docker image runs Apache on Render's assigned port.
