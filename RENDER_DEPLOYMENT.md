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
`ocr-temp` periodically: successful OCR uploads are retained for the enrollment
submission step, then deleted when that submission commits. A failed OCR or
abandoned submission may leave a temporary object behind.

The existing requirements, donation, item-donation, and section columns are
large enough for the `supabase://bucket/object-path` references. No database
migration or schema change is required.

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
- `PADDLEOCR_ACCESS_TOKEN`, `NODE_BINARY`, `STUDENT_OCR_PYTHON`
- `PYTHON_AI_API_URL`, `PYTHON_AI_API_TOKEN`
- `EMAIL_API_KEY`, `EMAIL_FROM_ADDRESS`, `EMAIL_FROM_NAME`, `EMAIL_SCHOOL_NAME`

Set `CORS_ALLOWED_ORIGINS` to a comma-separated list of exact frontend origins,
without paths or trailing slashes. Do not use `*`. Render supplies `PORT`.
Use the existing database credentials and encryption keys; do not generate or
replace them. Never put the service role key, API tokens, database credentials,
or encryption keys in the frontend.

The `healthz.php` endpoint checks the PHP/database path and the presence and
shape of existing data-protection keys. It does not expose connection details.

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
`OPENROUTER_API_KEY` on the Python service. Set the same
`PYTHON_AI_API_TOKEN` only on the PHP service and set
`PYTHON_AI_API_URL` there to the Python service's HTTPS `/chat` URL. The PHP
route forwards authenticated staff/admin identities from server sessions;
client-supplied staff/admin IDs are not trusted.

## Email provider

Approval email uses the Resend HTTPS API. Configure a Resend API key, verify
the sender domain with Resend, and set the sender address/name variables above.
Email delivery has not been tested until valid provider credentials are
configured. The existing email content and approval flow are retained.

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
