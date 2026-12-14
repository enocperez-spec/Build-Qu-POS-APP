# QU POS Application Version Tools

QU POS Application Version Tools is a web dashboard for tracking QU POS, Kiosk,
QuBox, QuKDS, and QuORB terminal application versions across stores. It turns
uploaded terminal CSV exports into searchable reports, dashboard metrics,
alerts, and historical comparisons.

![Dashboard screenshot](docs/images/dashboard.png)

## What The App Does

- Uploads QU terminal CSV exports and stores each upload as historical data.
- Automatically treats the newest upload as the current dataset and the previous
  upload as the comparison dataset.
- Generates a dashboard showing POS app terminals, current stable version,
  out-of-date stores, Kiosk versions, QuBox versions, QuKDS versions, QuORB
  versions.
- Provides searchable report tabs for current versions, store version reports,
  alerts, and comparisons.
- Identifies mixed-version stores, stale terminals, stores behind the stable
  version, and version drift.
- Supports store drill-down views with terminal details, versions, terminal
  type, and last-seen data.
- Includes user login, two-factor authentication, and role-based access for
  admin, tech, and read-only users.
- Protects accounts with configurable lockouts, independent login rate limits,
  expiring single-use password-reset links, 2FA recovery codes, security
  notifications, and session invalidation after sensitive account changes.
- Includes an Admin-only Settings area for users, role permissions, QU EI API
  logs, configurable API call times, and searchable read-only User Logs with
  filters, sorting, pagination, and CSV or Excel export.
- Includes optional cloud automation templates for exporting terminals from QU
  Admin and importing the CSV into the web app.
- Includes QU EI Store Information synchronization with SQL storage for the
  latest exported store data.
- Handles QU EI release-note popups during cloud Store Information exports so
  scheduled store syncs can continue after login.
- Shows a compact dashboard sync status bar for latest terminal sync, latest
  store sync, and QU EI automation status.
- Lets users click dashboard metric cards to jump directly into matching report
  details and filtered out-of-date stores.
- Keeps dashboard metric card labels, icons, values, and metadata grouped inside
  each card for cleaner alignment.
- Shows stable version adoption on Kiosk, QuBox, QuKDS, and QuORB dashboard
  cards, including usage percentage when reporting data is available.
- Shows store operational status in version drill-down tables when QU EI Store
  Information data is available.
- Includes a protected store-status lookup endpoint for checking the latest QU
  EI operational status by store name or store ID.
- Provides a fleet-level Device Health dashboard calculated from historical CSV
  snapshots, including health trends, down-device counts, and version adoption.
  The fleet dashboard includes only stores with a confirmed Live QU EI status
  and displays the number of excluded stores.
- Provides a dedicated Store Health navigation page for searching stores and
  opening detailed device health scorecards.
- Shows a polished top-right user profile card with role, dashboard last
  updated time, and logout action.

## Release Notes

The current application version is `v008.02`.

Release history is tracked in [docs/FEATURE_RELEASES.md](docs/FEATURE_RELEASES.md).
Every completed request receives the next version number and remains available
as historical release notes.

## Roles

- Admin users can upload CSV files, manage users, assign roles, deactivate users,
  delete users, and delete historical upload records.
- Tech users can upload CSV files and generate reports, but cannot delete
  historical records or manage users.
- Read-only users can view dashboards and reports without changing data.

## Project Layout

- `WebApp/` contains the PHP, HTML, CSS, and JavaScript web application.
- `WebApp/api/` contains authentication, upload, report, user, and database APIs.
- `AppData/CloudAutomation/` contains the optional GitHub Actions and Playwright
  automation template.
- `tools/QuApp.IonosPublisher/` contains the SFTP publishing helper source.

## Configuration

Copy `WebApp/config.example.php` to the server-side config file used by your
deployment process and fill in the database settings outside of GitHub.

Do not commit production passwords, SFTP credentials, import tokens, uploaded
CSVs, generated reports, or local deployment files.

## GitHub CSV Automation

The workflows at `.github/workflows/qu-admin-terminal-export.yml` and
`.github/workflows/qu-admin-store-export.yml` can export terminal and store CSV
data from QU Admin and import it into the web app automatically.

Required GitHub repository secrets:

- `QU_ADMIN_USER`
- `QU_ADMIN_PASS`
- `QU_APP_IMPORT_TOKEN`

The workflow can also be run manually from GitHub Actions with `workflow_dispatch`.

If the QU Admin export fails, the workflow uploads a `qu-admin-export-diagnostics`
artifact with a screenshot, page HTML, and error summary for troubleshooting.

## Validation

Useful local checks:

```powershell
node --check .\WebApp\assets\app.js
Get-ChildItem -Path .\WebApp -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

### Export worker scheduling

Manual retrieval buttons queue real exports instead of recording empty successes. Each workflow polls the protected worker endpoint about every five minutes and runs only when a manual request or saved Eastern-time schedule is due. Success requires a confirmed nonempty CSV import; failed or abandoned runs are reported as failed. GitHub may delay scheduled polling. Public repositories can have scheduled workflows disabled after 60 days without repository activity; monitor Actions and re-enable them when necessary. No QU or GitHub credentials are exposed to the browser.

## QuBox Dashboard

The QuBox Dashboard summarizes all brands from the latest imported terminal data and the existing 30-day device inventory. Live requires presence in the latest snapshot and communication within 48 hours. Store operational status is shown separately. Missing expected QuBoxes are included and labeled. Availability percentages are current Live / total, with co-brand membership counted per brand and fleet totals deduplicated. CSV export includes all filtered rows, not only the current page. Refresh checks saved data every 60 seconds while the page is visible; data collection still depends on successful CSV imports. QU links use only the verified Id column from Store Information, never Store Number. Administrators can manage access in User Roles.

Sidebar order: Dashboard, QuBox Dashboard, Alerts Dashboard, Device Health, Store Health, View Reports, Upload CSV, Settings. Navigation visibility continues to follow existing permission keys. The shared navigation toggle remembers its collapsed state on the device.
