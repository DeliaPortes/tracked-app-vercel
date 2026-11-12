# TrackEd

TrackEd is a three-tier school application:

- **Presentation:** the original TrackEd HTML/CSS/JavaScript interface hosted
  inside a Flutter Android WebView, with native secure session storage, file
  picking/downloads, and FCM notification handling.
- **Application:** Laravel REST API in `backend-laravel/`. Sanctum authenticates
  requests and server middleware/services enforce role and student access.
- **Data and integrations:** MySQL is accessed by Laravel. FCM and SMTP
  credentials remain on the backend; the mobile app only registers its FCM
  device token.

The Flutter WebView loads its UI from `assets/tracked/` and sends authenticated
API requests to Laravel. The separate `backend/` PHP API remains for the legacy
browser deployment; the Flutter app does not use it.

## Run the Flutter app

Configure the Laravel API URL at build/run time. For a local Laravel server on
port 8000, first expose it to the connected Android device and then launch the
app:

```powershell
& "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe" reverse tcp:8000 tcp:8000
flutter run -d <android-device-id> --dart-define="TRACKED_API_BASE_URL=http://127.0.0.1:8000/api"
```

For a deployed server, replace the local URL with its HTTPS `/api` URL. Pass the
same setting to `flutter build apk` or `flutter build appbundle`; do not include
server secrets or database credentials in Flutter. The app will not silently
fall back to the legacy PHP API if the Laravel URL is missing.

On Windows, Flutter plugins require Developer Mode (or equivalent symlink
support). Enable it in Windows **Settings > System > For developers**, then run
`flutter pub get` before building.

To enable Android push notifications, add the Firebase project's local
`android/app/google-services.json` configuration (it is ignored by Git) and
configure the matching Firebase Admin service account in the Laravel host.
Without Firebase client configuration, sign-in and API-backed screens still
work, but push registration is unavailable.

The native client uses the Laravel endpoints documented in
[`API_CONTRACT.md`](./API_CONTRACT.md). Role-based navigation is a presentation
convenience; Laravel authorization remains the access-control authority.

## Run the Laravel API

Follow [`backend-laravel/README.md`](./backend-laravel/README.md) for PHP
requirements, local setup, MySQL configuration, migrations, and deployment.
Keep Laravel on its separately provisioned database; do not point it at the
legacy PHP database without a reviewed migration.

## Deployment requirements

Before production deployment, the system owner must provide a real privacy contact and verify the ownership or license for `assets/tracked/images/logo.png` and `assets/tracked/images/PSCS.jpg`. These details are intentionally not invented by the application.

The WebView app's Laravel API CORS allowlist is defined in
`backend-laravel/config/cors.php`; keep the local `null` origin for bundled
Flutter assets and configure production origins explicitly. Android permits
cleartext HTTP only for localhost development; deployed APIs must use HTTPS.
The legacy browser client's CORS allowlist is defined separately in
`backend/helpers/response.php`.

## Legacy PHP API deployment

The steps below deploy the legacy PHP API for the existing web client; they do
not deploy the Laravel API used by the native Flutter app. See
`backend-laravel/README.md` for Laravel deployment instructions.

1. Import this GitHub repository into Vercel and keep the project root set to the repository root. `vercel.json` routes `/api/...` requests to the PHP container in `backend/`.
2. Create an Aiven for MySQL service and import the schema/data into its database. Keep the SQL export private if it contains real user data.
3. Set these environment variables in the Vercel project settings:
   - `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` from the Aiven service connection details.
   - `DB_SSL_CA` with the PEM CA certificate from Aiven's connection details, to verify the encrypted database connection.
   - If the host cannot provide environment variables, copy `backend/config/database.local.php.example` to the ignored `backend/config/database.local.php` and fill in the same values there. This matches the existing local override pattern used for Telegram credentials.
4. Deploy and verify `https://<vercel-domain>/api/` returns the legacy TrackEd API status JSON.
5. If maintaining the legacy web client, update `API_BASE` in `assets/tracked/api.js`.

Never commit database credentials, CA/private keys, or database exports to GitHub. Do not set a database password in source code.

## Telegram message notifications

Telegram is available only in the legacy PHP/web client. It is not part of the
Laravel/native app architecture, which uses backend-managed FCM and SMTP. The
legacy PHP client uses Telegram's Bot API as an optional notification channel.

1. Create a bot with Telegram's [@BotFather](https://t.me/BotFather).
2. Set `TRACKED_TELEGRAM_BOT_TOKEN`, `TRACKED_TELEGRAM_BOT_USERNAME`, and `TRACKED_TELEGRAM_WEBHOOK_SECRET` in the PHP server environment. If the host does not support environment variables, copy `backend/config/telegram.local.php.example` to the ignored `backend/config/telegram.local.php` and fill in those three values there. Never commit the private file or put the bot token in Flutter or JavaScript.
3. Register `https://tracked.infinityfree.io/api/messages/telegram-webhook` with Telegram's Bot API `setWebhook` method, passing the same webhook secret as `secret_token`.
4. Apply `backend/migrations/20261013_telegram_messaging.sql` to an existing database. Fresh installs already include the Telegram columns in `backend/database.sql`.
5. Parents sign in, open Messages, choose **Connect Telegram**, then start the bot from the one-time link. Links expire after 10 minutes.

Telegram documents the standard free broadcast allowance as up to 30 messages per second. Paid broadcasts are not used by TrackEd.

## Legacy daily assignments

Teachers can post assignments for their assigned class from **Assignments**. Parents see assignments for their linked child’s class. Apply `backend/migrations/20261013_daily_assignments.sql` to an existing database; fresh installs include the assignments table in `backend/database.sql`.

## Legacy PHP demo accounts

Fresh database installs include the demo teacher accounts for Grades 1–3 and parent accounts linked to the sample students. All demo accounts use `password123`.

To add the Grade 2/3 teacher and parent demo accounts to a database that was already initialized, run `backend/migrations/20261024_demo_login_accounts.sql` once in MySQL Workbench. The migration skips accounts that already exist.

Run focused Flutter checks with `flutter analyze` and `flutter test`.
