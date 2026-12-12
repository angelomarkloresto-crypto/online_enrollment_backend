# Render deployment

## Supabase setup

Create these five buckets in **Supabase Dashboard → Storage** and leave each
bucket **private**:

- `student-documents` — `enrollments/{enrollment_id}/...`; up to 10 MB per file.
- `donation-receipts` — `donations/...`; up to 8 MB.
- `on-site-item-images` — `items/...`; up to 5 MB.
- `section-qr-codes` — `sections/{section_id}/...`; up to 5 MB.
- `ocr-temp` — `pending/...`; up to 10 MB.

Do not add public bucket policies. The PHP service uses the Storage REST API and
its server-side service role credential; file reads are proxied by authenticated
PHP endpoints. No public object URLs are stored. Remove abandoned objects from
`ocr-temp` with the scheduled cleanup job described below: successful OCR
uploads are retained for the enrollment submission step, then deleted when that
submission commits. A failed OCR or abandoned submission may leave a temporary
object until the scheduled cleanup runs.

The existing requirements, donation, item-donation, and section columns are
large enough for the `supabase://bucket/object-path` references. For the durable
OCR upload registry, run `ocr_upload_references_migration.sql` once against the
existing Supabase database before deploying the backend code. The base schema
script also creates this table for new databases; no existing upload rows need
to be backfilled.

Existing rows may still reference local `uploads/` files. Those files are not
included in the Render image and will not persist on Render Free. Before
staging with real records, separately transfer any needed legacy files to
private Storage and update their existing references under an approved
maintenance procedure. This project does not rewrite existing records.

Use the already audited `enrollment_php` database role only if it has been
provisioned and verified for this project. Otherwise, stop and confirm that
role's availability before staging; do not silently substitute credentials or
change database grants. Keep the existing encryption and lookup keys unchanged.

## PHP web service

Create a Render **Web Service** with the repository root as the build context
and the root `Dockerfile`. The included start script listens on Render's
provided `PORT`. Configure `/healthz` as the health-check path. Do not mount or
depend on persistent upload storage.

Set these Render environment variable **names**:

- `APP_ENV`
- Either `DATABASE_URL`, or `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`,
  `DB_PASSWORD`; also set `DB_SSLMODE`.
- `CORS_ALLOWED_ORIGINS`
- `SUPABASE_URL`, `SUPABASE_SERVICE_ROLE_KEY`
- `STUDENT_DATA_ENCRYPTION_KEY_B64`, `STUDENT_DATA_LOOKUP_KEY_B64`
- `GEMINI_API_KEY`, `NODE_BINARY`; optionally `GEMINI_MODEL` (defaults to
  `gemini-3.1-flash-lite`)
- `PADDLEOCR_ACCESS_TOKEN` only if the retained temporary PaddleOCR
  connectivity diagnostic still needs to be used; it is not used for OCR
- `PYTHON_AI_API_URL`, `PYTHON_AI_API_TOKEN`
- `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`,
  `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME`, `EMAIL_SCHOOL_NAME`

Set `CORS_ALLOWED_ORIGINS` to a comma-separated list of exact frontend origins,
without paths or trailing slashes. Do not use `*`. Render supplies `PORT`.
Use the existing database credentials and encryption keys; do not generate or
replace them. Never put the service role key, API tokens, database credentials,
or encryption keys in the frontend. Set `GEMINI_API_KEY` only as a private
Render environment variable; the OCR backend sends it to Google's Gemini
Developer API in an HTTP header, never to the frontend or in a URL.

For enrollment confirmation emails, set the SMTP variables as private Render
environment variables. Use a Google App Password for `SMTP_PASSWORD` (not the
Gmail account password); the mailer connects to `smtp.gmail.com` using STARTTLS
on port 587. `SMTP_FROM_EMAIL` must be an address authorized by the Gmail
account in `SMTP_USERNAME`. Do not put these credentials in the repository or
expose them in logs.

The `healthz.php` endpoint checks the PHP/database path and the presence and
shape of existing data-protection keys. It does not expose connection details.

### Temporary PaddleOCR connectivity diagnostic

For a temporary, authenticated outbound-connectivity check, set the Render
environment variable `PADDLEOCR_CONNECTIVITY_DIAGNOSTIC_SECRET` to a
cryptographically random 64-character hexadecimal value (for example, generate
one with `openssl rand -hex 32`). Store it as a Render secret; do not put it in
the repository, configuration files, or logs. Enter it only transiently into
the authenticated client's secure prompt.

Send an HTTPS `POST` with `Authorization: Bearer <secret>` and no request body
to `/ocr/paddleocr_connectivity.php`. The endpoint has no CORS access, rejects
other HTTP methods, and returns only the Node version, destination hostname,
proxy-variable presence, DNS/TCP/TLS phase results, an HTTP status if received,
and allowlisted error codes. Call it from a trusted client using the existing
Render service's public HTTPS hostname; do not enable verbose HTTP logging. Its
Node probe sends an unauthenticated `GET` to
the SDK jobs route; it sends no PaddleOCR token, document, authorization
header, or request body. DNS, TCP, and TLS are checked in sequence; dependent
checks report `status: "skipped"` with `DNS_FAILED` or `TCP_FAILED` when an
earlier phase fails. The HTTP probe is separately attempted and has its own
strict timeout.

After diagnosis, remove `ocr/paddleocr_connectivity.php`,
`ocr/paddleocr_connectivity_probe.mjs`, `config/paddleocr_connectivity.php`,
`tests/paddleocr_connectivity_auth_test.php`, and
`tests/paddleocr_connectivity_test.mjs` and
`tests/paddleocr_connectivity_deployment_path_test.php` from the repository,
remove the three diagnostic-file checks from the Dockerfile, remove
`PADDLEOCR_CONNECTIVITY_DIAGNOSTIC_SECRET` from the Render service, and redeploy
the service. Do not leave this temporary endpoint or its secret configured.

### OCR temporary-upload cleanup Cron Job

Create a Render **Cron Job** from the same backend repository and branch, using
the repository root as the build context and the root `Dockerfile`. Set its
command to:

```sh
php /var/www/html/scripts/cleanup_ocr_temp.php --delete
```

Schedule it daily (Render schedules use UTC). Before enabling deletion, run
`php /var/www/html/scripts/cleanup_ocr_temp.php` from the Cron Job shell or
temporarily use that as the job command; without `--delete`, it only lists and
counts eligible objects. The cleanup uses the same server-side Supabase Storage
API authentication as the PHP service, lists only `ocr-temp/pending/`, and
deletes only validated generated object names whose Storage `created_at` is
older than 24 hours. It does not require database, OCR, email, or frontend
environment variables.

Set only these Supabase environment variables on the Cron Job, using the
existing values from the PHP service:

- `SUPABASE_URL`
- `SUPABASE_SECRET_KEY`, or `SUPABASE_SERVICE_ROLE_KEY` if using the legacy
  key variable

`SUPABASE_SECRET_KEY` takes precedence when both key variables are configured.
Keep the key in Render's secret environment-variable store; never put it in the
command, repository, or logs. A failed listing or deletion exits unsuccessfully
and does not report cleanup as complete.

Before enabling staging traffic, provision an administrator through an
approved trusted process. `admin_register.php` is disabled when
`APP_ENV=production`, so public requests cannot claim the initial administrator
account. Do not enable a non-production environment on Render to bypass this
protection.

### One-time initial administrator provisioning

The CLI-only `scripts/provision_first_admin.php` tool is included in the PHP
image; Apache denies HTTP access to `/scripts/`. From an authorized Render Shell
for the PHP service, run:

```sh
php /var/www/html/scripts/provision_first_admin.php
```

Keep `APP_ENV=production`. The tool accepts no arguments, requires an
interactive terminal, prompts for the administrator email and a hidden
password twice, and requires a password of 15 to 72 bytes. It acquires a
transaction-scoped PostgreSQL table lock, refuses if any admin row exists, and
inserts only the first admin using a `PASSWORD_DEFAULT` hash. It cannot reset
or add administrators after the first. Run it only once, do not pipe input to
it, and never put passwords in shell history or command arguments. If the
database role cannot take the lock or insert the row, stop and use an approved
database-operator process; do not alter grants or bypass the production
registration restriction.

## Python chatbot service

Create a separate Render **Web Service** using the repository root as its
build context and `ai/python/Dockerfile` as its Dockerfile. Configure
`/healthz` as its health-check path. Set `PYTHON_AI_API_TOKEN` and
`OPENAI_API_KEY` on the Python service. Optionally set `OPENAI_MODEL`
(defaults to `gpt-4o-mini`). Set the same
`PYTHON_AI_API_TOKEN` only on the PHP service and set
`PYTHON_AI_API_URL` there to the Python service's HTTPS `/chat` URL. The PHP
route forwards authenticated staff/admin identities from server sessions;
client-supplied staff/admin IDs are not trusted.

## Email provider

Approval email uses PHPMailer with authenticated Gmail SMTP over STARTTLS.
Set the SMTP variables listed above as private Render environment variables.
Use a Google App Password for `SMTP_PASSWORD`; the Gmail account password is
not accepted. The SMTP username and authorized sender address must match the
Gmail account configuration. Email delivery requires a controlled test after
the Render secrets are configured.

## Frontend on Vercel

The React/Vite project is not present in this workspace. Set the Vercel
environment variable `VITE_API_BASE_URL` to the Render PHP API base URL, then
use it in the frontend's API client (the actual frontend filename cannot be
identified here). Browser requests that use PHP sessions must include
credentials (`credentials: "include"`). Use the returned `qr_code_url`,
`receipt_image_url`, and `item_image_url`; requirement files must be fetched
from their authenticated PHP viewing routes. Do not construct public Supabase
URLs or add Supabase service-role credentials to Vite variables.

The backend permits credentialed CORS only for exact configured origins and
rejects requests carrying an unconfigured `Origin`. It sets production PHP
session cookies to `Secure`/`SameSite=None`. For browsers
that block third-party cookies, use frontend and API custom domains on the
same registrable domain.

## Deploy without changing the database

Do not run `init_database.php`, `database_setup.sql`, or
`online_enrollment_supabase_migration.sql`. The current application expects the
already-migrated 19-table schema. Confirm the dedicated DB role, private
buckets, environment variables, legacy file handling, and Vercel API client
before enabling staging traffic.
