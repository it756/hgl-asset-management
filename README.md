# AssetTrack

Repository name: hgl-asset-management.

A lightweight asset register built with plain PHP and MySQL. It has no framework or Composer dependencies.

## Requirements

- PHP 8.0+ with `pdo_mysql`
- MySQL 5.7.8+ or MariaDB with JSON column support
- Apache (for example, XAMPP)

## Run with XAMPP

1. Copy this folder into `C:\xampp\htdocs\asset_tracking`.
2. Start Apache and MySQL in the XAMPP Control Panel.
3. Open phpMyAdmin at `http://localhost/phpmyadmin`, select **Import**, and import `schema.sql`. The script creates and selects the `asset_tracking` database.
4. If your MySQL credentials differ from the XAMPP defaults, edit `config.php` or set `ASSET_DB_HOST`, `ASSET_DB_PORT`, `ASSET_DB_NAME`, `ASSET_DB_USER`, and `ASSET_DB_PASSWORD` in the PHP environment.
5. Import `migrate_asset_lifecycle.sql` once through phpMyAdmin to enable handover history, lifecycle approvals, maintenance, stocktakes, reports/CSV exports, and People email approval settings.
6. Import `migrate_asset_categories.sql` once through phpMyAdmin to create the category manager and preserve categories already used by assets. New installations also need this migration after `schema.sql`.
7. Import `migrate_asset_page_permissions.sql` once through phpMyAdmin to enable separate role permissions for asset requests and history pages.
8. Import `migrate_report_page_permissions.sql` once through phpMyAdmin to give each report its own role privilege and page.
9. Import `migrate_asset_category_approval.sql` once through phpMyAdmin to enable approval-gated category corrections and role privileges.
10. Import `migrate_department_approval.sql` once through phpMyAdmin to enable approval-gated department creation and location moves with creator/reviewer details.
11. Import `migrate_google_auth.sql` once to add Google sign-in settings and user locations.
12. Import `migrate_google_signup_requests.sql` once after the Google sign-in migration to record new, unapproved Google sign-ins for administrator review.
13. Import `migrate_people_account_handover.sql` once to link People records to accounts and enable custodian handovers.
14. Visit `http://localhost/asset_tracking/setup.php` and create the first administrator. Setup is disabled automatically once a user account exists.
15. From the XAMPP computer, open `http://localhost/asset_tracking/google_setup.php`, create an OAuth 2.0 Web application client in Google Cloud Console, and save its client ID and secret. Add the exact callback URL shown on the setup page to **Authorized redirect URIs** in Google Cloud. The local setup page is disabled after the first save.
16. Sign in with the Google account whose verified email matches the administrator account. Manage Google sign-in and the optional workspace-domain restriction under **Settings**. Add users with their name, email, and role; link each user to a People record in **Settings** so they can view their equipment and receive handover requests. Unknown Google sign-ins appear as pending requests on **User accounts**, where an administrator assigns their role before approving access.
17. Add locations and request departments/outlets, add people and assign each person to a department, configure tag prefixes in **Settings**, create categories in **Asset categories**, then add assets and assign them.

### Upgrading an existing AssetTrack database

Back up the database first. If you have not already upgraded the earlier schema, import `migrate_roles_approvals_prefixes.sql` once through phpMyAdmin. Then, if not already done, import `migrate_departments.sql` once. Import `migrate_location_approvals.sql` once to enable approval-gated location creation and activation/deactivation and grant the built-in Administrator role the reviewer privilege. Import `migrate_asset_lifecycle.sql` once to add the lifecycle fields, workflows, settings, and privileges, then import `migrate_asset_categories.sql`, `migrate_asset_page_permissions.sql`, `migrate_report_page_permissions.sql`, `migrate_asset_category_approval.sql`, `migrate_department_approval.sql`, `migrate_google_auth.sql`, `migrate_google_signup_requests.sql`, and `migrate_people_account_handover.sql`. The Google migration adds a nullable `users.location_id`; existing user records remain valid. Finally replace the old PHP files with this version and sign in again. Existing departments with no known location appear as **Location not set** until you assign them one on the Locations page.

Use a unique, hard-to-guess password of at least 12 characters for the one-time initial administrator setup. Application sign-in uses Google; the password login form and handler are disabled. For a live deployment, serve the site over HTTPS and use a dedicated MySQL account with access only to this database.

## Features

- Asset register with unique asset tags, categories, serial numbers, purchase dates, notes, status, location, and assignee
- Search by tag, asset name, serial number, assigned person, or department; filter the asset register by status and department
- Paginated asset, location, department, people, user, approval, prefix, audit, and asset-request tables
- Asset details with a per-asset change history
- Approval-gated assignment handovers, purchase detail changes, maintenance requests, and asset disposal
- Approval-gated asset category corrections with separate request and reviewer privileges
- Approval-gated department creation and location moves; department names are fixed after approval and creator/approver timestamps remain visible
- Maintenance history with service provider, costs, status, and dates
- Stocktake sessions with per-asset checks and independent completion review
- Separate asset, warranty, maintenance, assignment, and stocktake report pages with individual role privileges and filtered CSV exports
- People email editing controls in Settings, including independent approval and audit history
- Locations with nested departments/outlets, people assigned to departments, and department-aware asset reporting; deactivate entries rather than deleting records referenced by assets
- User-defined roles with per-role privileges and user role assignment
- Independent bad-condition approvals: the requester cannot approve or reject their own request; approval moves the asset to the locked `Bad` status
- Location creation and activation/deactivation requests require approval by another user with the dedicated location-approval privilege
- Configurable asset-tag prefixes with a transaction-locked sequential number allocator
- Interactive dashboard cards, quick asset search, and bad-approval counts
- Fixed header, fast title/synonym menu search with “Found in” context, and green accent theme
- AJAX-enhanced in-app navigation, filters, and management forms with Toastr-style notifications, skeleton loading, and an animated preloader; standard form submissions remain available when JavaScript is disabled
- Append-only application audit history for asset, location, department, people, and user changes
- CSRF-protected forms, prepared SQL statements, password hashing, and escaped HTML output

The built-in Administrator role has every privilege. The built-in Staff role can view and update assets, request bad-condition reviews, and view the audit log. Users with the relevant privileges can create roles, manage accounts and lists, review requests, and configure prefixes. Assign `locations.approve`, `assets.lifecycle_approve`, and `people.approve` to trusted reviewers; requesters cannot approve their own requests. Reports and the audit log support filtered CSV export. Audit events include lifecycle and settings changes; asset details display the latest 50 events for that asset.
