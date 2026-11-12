# Create the first production admin without Render Shell

This setup creates one admin account when the Laravel API starts. Use it when
Render Shell is unavailable.

1. Deploy the Laravel API code that includes `InitialAdminSeeder`.
2. In Render, open the Laravel API service's **Environment** settings and add:
   - `TRACKED_INITIAL_ADMIN_NAME`: the administrator's name
   - `TRACKED_INITIAL_ADMIN_EMAIL`: the sign-in email
   - `TRACKED_INITIAL_ADMIN_PASSWORD`: a unique password of at least 12
     characters
3. Save the settings and deploy/restart the service. The account is created
   only if no admin already exists. The seeder will not overwrite an existing
   account.
4. After the deploy succeeds, remove all three `TRACKED_INITIAL_ADMIN_*`
   settings from Render and save.
5. Sign in with that email and password, then create or approve teacher
   accounts in the app.

Keep the password only in Render's private environment settings. Do not commit
it or share it in chat. Do not enable the demo seeder in production.
