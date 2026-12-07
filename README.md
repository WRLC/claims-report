# WRLC Claims Tracker

A multi-institution staff tracker for Claims Returned cases. Each staff login is scoped to one member institution. Staff can open cases, look up patrons and item barcodes in that institution's Alma, assign cases, record four spaced searches, coordinate a partner search using a case-specific link, send patron notices by email, and review an audit history. Alma remains authoritative for circulation actions; this app does not check items in or change charges.

## Requirements

- PHP 8.2+ with `curl`, `pdo_mysql`, `mbstring`, and sessions
- MySQL 8 / MariaDB with the included schema
- HTTPS in production
- A mail transfer service for PHP `mail()`

## Local setup

1. Copy `.env.example` to a file outside the repository and set environment variables in the PHP server or test host. Never put secrets in the repository or web root. Configure a distinct Alma API key for each member; request only the API areas and read/write permissions required for user/item lookup and user-note updates.
2. Create the database and set `DB_DSN`, `DB_USER`, and `DB_PASSWORD`.
3. Install tables: `php bin/install.php`.
4. Add member tenants: `php bin/add-institution.php <slug> "Institution Name" <ALMA_CODE> [partner-email]`.
5. Create each initial administrator: `php bin/create-user.php <slug> admin@example.org admin "Staff Name"`.
6. Configure the member slugs and matching `ALMA_KEY_<SLUG>` environment values. For example, slug `gw-law` maps to `ALMA_KEY_GW_LAW`.
7. Run locally with `php -S 127.0.0.1:8080 -t .` and visit `/login.php`.

When upgrading an existing database, apply `migrations/2026-11-16-password-reset-tokens.sql` once before enabling password recovery. Run `php bin/migrate-account-verification.php` once to create the account verification token table and activate all existing accounts; new accounts will remain pending until their email is verified and they set a password. Then run `php bin/migrate-access-levels.php` once before using the new access levels. Before enabling account deletion, apply `migrations/2026-11-12-user-deletion.sql` once so case and activity history is retained with deleted-user references cleared. Existing `staff` and `viewer` accounts become `user`; existing `admin` accounts remain admins. Run `php bin/migrate-email-only.php` once to convert SMS or combined notice preferences to email when an address exists, otherwise to manual / none. Run `php bin/migrate-partner-notifications.php` once to add the partner email notification preference. Apply `migrations/2026-11-13-resource-sharing-contacts.sql` to create the contact table, then `migrations/2026-11-13-resource-sharing-university.sql` to ensure its University field matches the current partner-library vocabulary. Admins can import the Google Sheets CSV from the Admin page.

For the first test-server deployment, keep `ALMA_ENABLE_NOTE_UPDATES=false`; validate read access and the case workflow first. Then enable it only after confirming the institution's note type, API permissions, and update behavior in an Alma sandbox. The updater reads the full patron object, preserves the returned note list, appends a private internal note, and sends the full object back because Alma's user update operation can replace user segments. Test this carefully with representative internal and externally managed patron records before production.

## Credentials and multi-institution boundaries

- API keys, database credentials, and `APP_KEY` belong in server environment variables or a secret manager (for Azure, use App Service settings/Key Vault references).
- The repository contains no institution credentials. Never copy the local `key-checker` configuration into this project.
- User accounts are attached to one institution. `user` accounts manage submissions at their institution, `super_user` accounts manage submissions across institutions, and `admin` accounts manage submissions and user accounts. Only admins can open the Admin page.
- Partner links are random, hashed, and limited to partner search status for one case. They reveal only the item/search fields needed by the lending library.
- Use an approved database and retention policy for patron identifiers, contact data, and case history. Back up and restrict database access independently of the web app.
- Notifications are event-triggered and logged by recipient and delivery status. `mail()` requires a configured host mail service. Failed email attempts are recorded; staff should retry or use a manual message.

## Workflow

Opening a case creates Search 1 and schedules the first due date (default seven days). The member's `search_interval_days` controls the default spacing; staff may adjust a case's due date. Completing a search writes its timestamp and staff member, advances the stage, and records the search notes in Alma without emailing the patron. Patron email is sent when a case opens, closes, or reopens. Search 4 advances to final resolution. “Found” and “Not found” close the case and send the final outcome. CLS/P2P/ILL cases can store a partner library and email address; when partner email notifications are enabled, the partner receives the search request, assigned staff contact details, and a scoped case link. Partners are notified when the assigned staff contact changes. Partner library choices include consortium institutions, CLS, P2P, and ILL. Admins can maintain the Resource Sharing Contact List; selecting a listed library fills the email for the case type, and staff can keep a case-specific email change.

When a checked-out item is selected for a new case, the app checks its Alma item-owning member and, when the loan includes a request ID, reads the linked Alma request and Resource Sharing partner profile. It confirms Local for a home-member item without a Resource Sharing request; CLS for a cross-member item verified as a non-Resource-Sharing circulation loan or Fulfillment Network loan; P2P for the `NCIP_P2P` profile; and ILL for email and named external lending profiles. Generic `NCIP`, `ISO`, and `ISO_18626` profiles are ambiguous in Alma and remain unclassified for staff to choose manually. A failed request lookup also remains unclassified.

Partner Library matching uses the returned item-owning member first for CLS, then exact institution names. If an Alma Resource Sharing partner does not use the institution's configured name, provide its verified mapping in `ALMA_PARTNER_INSTITUTION_MAP` as JSON from Alma partner code to this application's institution slug, for example `{"partner-code":"gw"}`. If a partner profile does not identify its workflow, `ALMA_PARTNER_CASE_TYPES` can map the verified Alma partner code to `CLS`, `P2P`, or `ILL`, for example `{"partner-code":"P2P"}`. Keep these mappings in the protected server environment. Partner Email is loaded first from the matched institution's `partner_email` value in the database, then from an email contact on the matched Alma Resource Sharing partner. Configure institution contacts with `bin/add-institution.php` or update the institution record. There are no guessed email addresses. Staff can change the case type, partner library, and email before submission.

### Staff worklist and delivery checks

The queue starts with actionable cases and includes My cases, Due now, Waiting on partner, and Unassigned. Search by case number, barcode, or item title. Case links preserve the queue view, and the case offers the current search action, optional search-location notes, and a Next due case shortcut after saving. The existing Alma check still applies before closing a case as found. An exact barcode match blocks a duplicate active case within the same institution; a prior case for the same patron and barcode can be reviewed or explicitly treated as a separate new claim.

Active staff cases also show **Where to look next**, a read-only Alma lookup with the item's owning library, shelving information, call number, and a search cue based on the process status. Shelving data is not a live position or proof of a physical return. Missing fields remain unknown; the public case links do not receive this card or its data.

Opening, closing, and reopening a case require a staff-only preview of the intended email recipients and Alma note behavior. An unconfirmed or canceled preview does not change the case or send notices. Confirmations expire after ten minutes and are invalidated if the case changes. Ordinary nonfinal searches keep their existing workflow.

**Existing installations:** before enabling action receipts, apply `migrations/2026-12-07-case-action-receipts.sql` to the Claims Tracker database using your normal migration account. A fresh installation already includes this table in `schema.sql`. Receipts are prospective and do not replay old notices. A case save, Alma note verification, and mail-server handoff are separate outcomes. Retry targets only a known failed operation while its context is still current. A mail handoff is not delivery confirmation. For an interrupted or unknown outcome, verify the destination before doing anything manually. Treat retained failed retry data as case data under the institution's retention policy.

### Partner handoff without a staff account

For any open case (Local, CLS, P2P, or ILL), choose a saved work mailbox in **Search handoff**. For Local, use your library’s circulation or search team; for other types, use the lending library. Enable search emails in the case settings. Opening or reopening a case with search email enabled sends each saved mailbox its own request and response link; when you explicitly confirm opening or reopening. Changing destinations saves the setting without emailing a search request. On an existing case, choose **Review search request** in the dedicated section to see the destination and message, then **Send search request** to issue the link. Each request asks the recipient to search by title and barcode. Ordinary case notices and older tracking permalinks are read-only; do not use them to report a result. The partner can see the item title/barcode and who to contact; it does not show patron data, staff notes, or case history. In the same browser, the partner requests a verification code delivered only to the originally selected mailbox, then submits **Searching**, **Found**, or **Not found** and an optional note. First-time verification is valid for 30 minutes; codes expire in 10 minutes and have attempt and resend limits. The link expires after 30 days or on closure, and staff can revoke or replace it sooner. Moving to a different partner or mailbox requires a new link. Do not forward the link or code outside the lending staff responsible for the item.

Staff can review results under **Search team results** in the queue. **Found** is a cue to verify, not a case closure. Staff can record an outcome communicated by email or phone; the audit trail distinguishes a staff entry from a verified mailbox result. The handoff itself does not update Alma, contact patrons, or apply fees.

Existing sites must apply `migrations/2026-12-07-partner-handoff.sql` and run `php bin/migrate-partner-search-requested.php` once before saving the “Partner Search Requested” outcome. The migration command is safe to rerun. The feature requires the configured HTTPS `APP_URL`, a strong `APP_KEY` (at least 32 characters), and a working mail relay. Redact query strings for the handoff endpoint from reverse proxy/access logs, treat its requested mailbox and notes according to the normal case retention policy, and test with a lending mailbox before enabling real use. If the verified-link feature is unavailable, new requests ask the recipient to reply and the case page makes the configuration issue visible. The original “permalink” is read-only and cannot submit partner results.

## User accounts

Admins can find accounts by name, email, or institution; look up a staff member by Alma user ID to prefill a new account; assign an institution and access level; change account status; and set replacement passwords. New accounts are pending until the account owner verifies their email and sets a password from the emailed link. Passwords are stored as one-way hashes and cannot be extracted. Super Users can manage account status for their own institution but cannot change Admin accounts.

## Azure Web App

Deploy the PHP application to an Azure App Service configured for PHP 8.2+ and connect it to managed MySQL. Set environment values in App Service Configuration / Key Vault, including `SESSION_SECURE=true`, `APP_URL`, database values, member API credentials, mail relay settings. Run schema installation as a deployment step or from a controlled administrative console. Use HTTPS, restrict database network access, enable backups, and configure centralized logs with secrets and patron contact details excluded. App Service local filesystem storage is not used for case data.

## Notes

- This first implementation uses password-based local staff accounts. An institution may later add SSO (OIDC/SAML) behind the same institution-scoped authorization model.
- Partner links are random bearer links, stored only as hashes, and expire after 90 days or when the case closes. They do not grant access to the staff queue.
- Institutional differences such as search intervals, note types, partner messaging, and retention should be agreed by the consortium and configured before rollout.
