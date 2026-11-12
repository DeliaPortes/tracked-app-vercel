# TrackEd Laravel API

This is the new Laravel API workspace. It is intentionally separate from the
existing PHP API in `../backend`; the current app continues using the PHP API
until the Laravel endpoints are migrated and verified.

## Requirements

- PHP 8.3 or later with `openssl`, `sodium`, `mbstring`, `fileinfo`, and
  `pdo_mysql`
- Composer 2
- A MySQL database created for this Laravel instance. The existing PHP API
  uses a hosted MySQL service, but this Laravel API must use a separate,
  initially empty database.

## Prepare a separate hosted MySQL database

1. In the MySQL provider console, create a **new database/schema** named
   `tracked_app_laravel`. Do not reuse the existing `tracked_app` schema.
2. Confirm that the Laravel hosting environment can connect to the database:
   allow its outbound connection if the provider uses an IP allowlist.
3. Keep the database host, port, name, username, password, and TLS CA
   certificate private. Do not send them in chat or commit them to Git.

## Local setup

1. Install the PHP dependencies:

   ```sh
   composer install
   ```

2. Copy `.env.example` to `.env` if `.env` does not already exist.
3. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`
   to the new database connection values in `.env`. Keep
   `DB_DATABASE=tracked_app_laravel` if that is the schema name you created.
   For a hosted database that requires TLS, save its CA certificate outside
   the repository and set `MYSQL_ATTR_SSL_CA` to that local certificate path.
4. Generate an application key and apply the Laravel migrations:

   ```sh
   php artisan key:generate
   php artisan migrate
   ```

5. Start the API:

   ```sh
   php artisan serve
   ```

6. Check `http://127.0.0.1:8000/api/` and
   `http://127.0.0.1:8000/api/health`.

The health endpoint runs a small database query and returns HTTP `503` without
exposing connection details if MySQL is unavailable.

## Email-verified password reset

`POST /api/auth/forgot-password` sends a six-digit code to the email address
registered on the account. The code expires 10 minutes after the SMTP server
accepts the email and permits at most five verification attempts. Requesting a
new code invalidates any earlier code. Configure a real SMTP mailer;
`MAIL_MAILER=log` does not deliver email. SMTP operations time out after 15
seconds by default (`MAIL_TIMEOUT`). For Gmail, use the sender account's
address for `MAIL_USERNAME` and `MAIL_FROM_ADDRESS`, and a Google App Password
for `MAIL_PASSWORD` (not the account's normal password). The sender can differ
from the TrackEd user's recipient address.

The Render web service entrypoint applies the
`2026_11_03_000000_create_password_reset_verification_codes` migration on
startup. Before deployment, confirm that the service's `DB_DATABASE` points
to the dedicated Laravel schema, not the legacy PHP database.

## Local migration verification (2026-10-29)

The configured local Laravel connection was verified as MySQL and confirmed to
target the separate `tracked_app_laravel` schema. The connection passed `SELECT
1`, Laravel reported all five migrations as applied, and `GET /api/health`
returned HTTP `200` with `{"status":"ok","database":"connected"}`. This verifies
the current local configuration only; it does not verify production hosting or
the mobile app's connection to Laravel.

## API authentication and middleware

- Public authentication endpoints are `POST /api/auth/login`,
  `POST /api/auth/forgot-password`, `POST /api/auth/verify-reset-code`, and
  `POST /api/auth/reset-password`. Authentication endpoints are limited to
  five attempts per minute for each email/IP pair.
- The password reset flow emails a one-time code, verifies it, then accepts
  the returned reset token with the new password. SMTP delivery is direct and
  does not require the queue worker.
- Login returns a Sanctum bearer token. Send it on later requests as
  `Authorization: Bearer <token>`. Tokens expire after seven days by default;
  adjust `SANCTUM_TOKEN_EXPIRATION` in the secret environment if needed.
- `POST /api/auth/logout`, `GET /api/me`, and `PATCH /api/me` require a valid
  bearer token. Logout revokes the current token.
- Register role-protected API routes behind both `auth:sanctum` and the `role`
  middleware, for example:

  ```php
  Route::middleware(['auth:sanctum', 'role:admin'])->group(function () {
      // Admin-only routes
  });
  ```

- CORS is restricted by `TRACKED_CORS_ALLOWED_ORIGINS`; configure the exact
  production app origins in the hosting provider's environment settings.
- API validation failures return HTTP `422` with `error` and `errors` fields.
  Authentication and authorization failures return the legacy-compatible
  `{"error":"..."}` shape.

After local verification, add the same settings to the Laravel hosting
provider's **secret environment variables** and provide the CA certificate
through its supported secure file/secret mechanism. Do not put credentials in
Flutter, JavaScript, Git, screenshots, or chat messages.

## Database safety

Do not point this Laravel app at the existing `tracked_app` database. Its
tables are already managed by the PHP backend, and the Laravel migrations
create a parallel schema. Run migrations only against the new, blank
`tracked_app_laravel` database until a reviewed data migration and cutover plan
is ready. Keep `.env`, CA certificates, and all database credentials out of
source control.

## Academic and communication API deployment

Teachers can post announcements and manage their own assignment/project posts.
Grade entry saves scores and quarter descriptions through the API. These
features require the migrations
`2026_10_31_000000_add_announcement_assignment_and_grade_descriptions` and
`2026_11_12_000003_add_grade_remarks` (for Grade 1 final remarks).
Render startup does not run general pending migrations automatically. Apply
other migrations only after confirming the service targets the separate
`tracked_app_laravel` schema, never the legacy PHP database. The web service
automatically applies the reset-code and Grade 1 remarks migrations; it does
not run unrelated pending migrations or change existing account data.

## Push-notification integration status

The authenticated `POST /api/devices` and owner-only
`DELETE /api/devices/{id}` endpoints store and remove device registrations.
The Flutter Android app initializes Firebase Messaging, requests notification
permission, receives foreground messages, and makes the FCM registration token
available to the bundled web client. It uses the token API because FCM HTTP v1
targets registration tokens; it does not send the Firebase Installation ID.
Device registration is intentionally not activated while the client still
targets the legacy PHP API, which has no `/devices` endpoint.

Laravel now queues an FCM push to a parent's registered devices when it saves
a new failing-grade alert. The message is stored before the push is queued, so
delivery failure does not remove the in-app alert. The worker retries delivery
and records exhausted jobs in Laravel's failed-job store.

Before enabling delivery in the hosted environment:

1. Create a Firebase service account with the Firebase Cloud Messaging Admin
   role for the TrackEd Firebase project.
2. Store its JSON key using the host's secret-file mechanism. Set
   `FIREBASE_CREDENTIALS` to the private file path in the Laravel environment.
   Do not paste the key into chat, commit it, or put it in Flutter or JavaScript.
3. Ensure the hosting PHP runtime has the `sodium` extension and run a Laravel
   queue worker for the `default` queue.
4. After Laravel deployment and client cutover, wire app login, token refresh,
   and logout to the `/devices` endpoints.

Firebase client configuration is local-only and ignored by Git. iOS Firebase
configuration is not yet set up. SMTP delivery still needs a configured mail
provider before email alerts can be sent.

## Render deployment preparation

The `Dockerfile` builds this Laravel API on PHP 8.3 with Apache, `pdo_mysql`,
and `sodium`. The Apache document root is `public/`, and the container listens
on Render's assigned `PORT`. `.dockerignore` excludes local environment files,
dependencies, and the Firebase secret-file names used by this setup.

The deployment repository is
`https://github.com/DeliaPortes/tracked-app-vercel.git`, branch `main`.
Because Laravel is in a monorepo subdirectory, set the Render service's
**Root Directory** to `backend-laravel`. Render resolves the Dockerfile and
build context relative to that directory.

Create two Render services from that GitHub repository and branch:

1. **Web Service**: choose Docker, set the Dockerfile path to
   `Dockerfile`, and use `/api/health` as the health-check
   path. Set `APP_ENV=production`, `APP_DEBUG=false`, `DB_CONNECTION=mysql`,
   `QUEUE_CONNECTION=database`, `MAIL_MAILER=log`, and `APP_KEY` plus the
   MySQL settings in the Render environment. Use a distinct, empty Laravel
   schema; do not point this deployment at the legacy PHP schema.
2. **Background Worker**: choose Docker, use the same Dockerfile, and set the
   start command to
   `php artisan queue:work database --sleep=3 --tries=3 --timeout=80`.
   Give it the same Laravel application key and database settings as the web
   service.
3. Configure the Firebase JSON key as a Render **secret file** named
   `tracked-firebase-service-account.json`. Set
   `FIREBASE_CREDENTIALS=/etc/secrets/tracked-firebase-service-account.json`
   for the worker service. Do not commit the key or paste it into an ordinary
   environment variable.
4. Ensure the hosting PHP image has the `sodium` extension and keep the queue
   worker running. Do not run `php artisan migrate --force` until you have
   confirmed the connection targets the separate, empty Laravel schema.

Render's web and background worker are separate billable services; review the
current plan and price in the Render dashboard before creating either service.
The deployment is not live or connected to Firebase until these dashboard
steps are completed. Do not share the database values, `APP_KEY`, or Firebase
key in chat.
