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

Opening a case creates Search 1 and schedules the first due date (default seven days). The member's `search_interval_days` controls the default spacing; staff may adjust a case's due date. Completing a search writes its timestamp and staff member, advances the stage, and records the search notes in Alma without emailing the patron. Patron email is sent when a case opens, closes, or reopens. Search 4 advances to final resolution. “Found” and “Not found” close the case and send the final outcome. CLS/P2P/ILL cases can store a partner library and email address; when partner email notifications are enabled, the partner receives the search request, assigned staff contact details, and a scoped case link. Partners are notified when the assigned staff contact changes. Partner library choices include consortium institutions, directory-only schools and services. AU Law, CU Law, GW Law, GW HS, GT Law, HU Law and HU HS have separate contact entries from their parent university. Admins can maintain the Resource Sharing Contact List; selecting a library fills its CLS, P2P or ILL email as appropriate. A Local case uses the selected library’s CLS contact. An address is left blank for a separate school if that case type has no saved contact. Staff can edit the address before saving or previewing a request.

When a checked-out item is selected for a new case, the app checks its Alma item-owning member and, when the loan includes a request ID, reads the linked Alma request and Resource Sharing partner profile. It confirms Local for a home-member item without a Resource Sharing request; CLS for a cross-member item verified as a non-Resource-Sharing circulation loan or Fulfillment Network loan; P2P for the `NCIP_P2P` profile; and ILL for email and named external lending profiles. Generic `NCIP`, `ISO`, and `ISO_18626` profiles are ambiguous in Alma and remain unclassified for staff to choose manually. A failed request lookup also remains unclassified.

Partner Library matching uses the returned item-owning member first for CLS, then exact institution names. If an Alma Resource Sharing partner does not use the institution's configured name, provide its verified mapping in `ALMA_PARTNER_INSTITUTION_MAP` as JSON from Alma partner code to this application's institution slug, for example `{"partner-code":"gw"}`. If a partner profile does not identify its workflow, `ALMA_PARTNER_CASE_TYPES` can map the verified Alma partner code to `CLS`, `P2P`, or `ILL`, for example `{"partner-code":"P2P"}`. Keep these mappings in the protected server environment. Partner Email is loaded first from the matched institution's `partner_email` value in the database, then from an email contact on the matched Alma Resource Sharing partner. Configure institution contacts with `bin/add-institution.php` or update the institution record. There are no guessed email addresses. Staff can change the case type, partner library, and email before submission.

### University names

Admins can open **Admin → Universities** to add, rename, remove or restore choices shared by the Resource Sharing Contact List and Partner Library dropdowns. Existing entries, including the law and health-sciences schools, appear automatically. Renaming changes the displayed label without changing the contact or case identity. Removing hides the name for new selections; existing contacts and cases keep their records. Restoring returns the name to the dropdowns.

Active staff institutions cannot be removed through this page. Renaming them also updates their labels in account, case, queue and dashboard institution selectors, but their ID, permissions and Alma configuration do not change. Adding a directory name does not give anyone staff access.

On an existing installation, run `php bin/migrate-university-catalog.php` after deploying the code. The migration creates only the catalog table and is safe to rerun. Fresh installations include the table in `schema.sql`.

### Staff worklist and delivery checks

The queue starts with actionable cases and includes My cases, Due now, Waiting on partner, and Unassigned. Search by case number, barcode, or item title. Case links preserve the queue view, and the case offers the current search action, optional search-location notes, and a Next due case shortcut after saving. The existing Alma check still applies before closing a case as found. An exact barcode match blocks a duplicate active case within the same institution; a prior case for the same patron and barcode can be reviewed or explicitly treated as a separate new claim.

**Where to look next** stays above the four-step search timeline. It shows Alma’s shelving location, call number and search cue until a search is handed off. During the handoff, it shows the search team’s status and the action staff should take. The Alma details remain available underneath. Shelving data is not proof of a physical return; the public case links do not receive this card.

Opening, closing, and reopening a case require a staff-only preview of the intended email recipients and Alma note behavior. An unconfirmed or canceled preview does not change the case or send notices. Confirmations expire after ten minutes and are invalidated if the case changes. Ordinary nonfinal searches keep their existing workflow.

**Existing installations:** before enabling action receipts, apply `migrations/2026-12-07-case-action-receipts.sql` to the Claims Tracker database using your normal migration account. A fresh installation already includes this table in `schema.sql`. Receipts are prospective and do not replay old notices. A case save, Alma note verification, and mail-server handoff are separate outcomes. Retry targets only a known failed operation while its context is still current. A mail handoff is not delivery confirmation. For an interrupted or unknown outcome, verify the destination before doing anything manually. Treat retained failed retry data as case data under the institution's retention policy.

### Partner handoff without a staff account

The case page shows all four steps on a side rail (a compact stepper on phones). Only the current or selected step opens. Saving **Not found** moves to the next scheduled step; a completed step stays available for review. **Edit notes** highlights that step without changing its outcome or current progress, and does not send notices.

For any open Local, CLS, P2P, or ILL case, choose **Request Partner Library Search** in the current search step. Review the actual request email and update the library or work mailboxes on the review page. Use **Update email preview** after changing contact details or adding a partner-facing note. Internal search notes are not added to the request. Check the confirmation box and choose **Send request**. Nothing is saved or sent until confirmation; sending keeps the current step open and the tracker displays replies. Each recipient gets a separate link and verifies their mailbox before reporting **Searching**, **Found**, or **Not found**. **Found** prompts staff to verify before closing; **Not found** lets staff record the outcome and proceed. Staff can also record an email/phone reply in the same card. Earlier replies stay with the step that requested them. Replacing an unsent request does not send a withdrawal notice.

Ordinary case notices and older tracking permalinks remain read-only. The verified form does not show patron data. Verification lasts 30 minutes, codes expire in 10 minutes, and the response link expires after 30 days, upon closure, or when the current step is resolved and staff move forward. Staff can also revoke or replace links. Do not forward the link or code outside the team responsible for the search.

Staff can review results under **Search team results** in the queue. **Found** is a cue to verify, not a case closure. Staff can record an outcome communicated by email or phone; the audit trail distinguishes a staff entry from a verified mailbox result. The handoff itself does not update Alma, contact patrons, or apply fees.

Existing sites must apply `migrations/2026-12-07-partner-handoff.sql` and run `php bin/migrate-partner-search-requested.php` once before sending a partner search request. The migration command is safe to rerun. The feature requires the configured HTTPS `APP_URL`, a strong `APP_KEY` (at least 32 characters), and a working mail relay. Redact query strings for the handoff endpoint from reverse proxy/access logs, treat its requested mailbox and notes according to the normal case retention policy, and test with a lending mailbox before enabling real use. If the verified-link feature is unavailable, new requests ask the recipient to reply and the case page makes the configuration issue visible. The original “permalink” is read-only and cannot submit partner results.

## User accounts

Admins can find accounts by name, email, or institution; look up a staff member by Alma user ID to prefill a new account; assign an institution and access level; change account status; and set replacement passwords. New accounts are pending until the account owner verifies their email and sets a password from the emailed link. Passwords are stored as one-way hashes and cannot be extracted. Super Users can manage account status for their own institution but cannot change Admin accounts.

## Azure Web App

Deploy the PHP application to an Azure App Service configured for PHP 8.2+ and connect it to managed MySQL. Set environment values in App Service Configuration / Key Vault, including `SESSION_SECURE=true`, `APP_URL`, database values, member API credentials, mail relay settings. Run schema installation as a deployment step or from a controlled administrative console. Use HTTPS, restrict database network access, enable backups, and configure centralized logs with secrets and patron contact details excluded. App Service local filesystem storage is not used for case data.

## Notes

- This first implementation uses password-based local staff accounts. An institution may later add SSO (OIDC/SAML) behind the same institution-scoped authorization model.
- Verified response links contain random tokens stored only as hashes, expire after 30 days or when the step or case is resolved, and do not grant staff access.
- Institutional differences such as search intervals, note types, partner messaging, and retention should be agreed by the consortium and configured before rollout.
