<?php
require __DIR__.'/src/bootstrap.php';
require_login();
/** Link each locally hosted example to its full-size screenshot. */
function tutorial_screenshots(array $screenshots): string {
  $html='<div class="tutorial-screenshots">';
  foreach ($screenshots as [$slug, $caption, $alt, $width, $height]) {
    $src='assets/tutorial/'.rawurlencode($slug).'.webp';
    $html.='<figure class="tutorial-screenshot"><a href="'.h($src).'" aria-label="'.h('View full-size screenshot: '.$caption).'">'
      .'<img src="'.h($src).'" alt="'.h($alt).'" width="'.(int)$width.'" height="'.(int)$height.'" loading="lazy" decoding="async"></a>'
      .'<figcaption><strong>'.h($caption).'</strong> <a href="'.h($src).'" aria-label="'.h('Open full-size screenshot: '.$caption).'">View full size</a></figcaption></figure>';
  }
  return $html.'</div>';
}
render_start('Claims Tracker tutorial');
echo '<link rel="stylesheet" href="assets/tutorial.css?v=1">';
echo '<div class="page-title tutorial-page-title"><div><p class="eyebrow">Claims Tracker · Guide</p><h1>Claims Tracker tutorial</h1><p class="muted">A guide to opening cases, managing searches, coordinating with partner libraries, and sharing case information.</p></div><a class="button secondary" href="index.php">Return to queue</a></div>';
echo '<p class="tutorial-demo-note">Screenshots use sample cases and fictional contact details. Select an image to view it at full size.</p><nav class="tutorial-index" aria-label="Tutorial contents"><a href="#roles">Access and navigation</a><a href="#queue">Queue</a><a href="#create">Create a case</a><a href="#searches">Search workflow</a><a href="#partner">Partner search requests</a><a href="#correspondence">Email and correspondence</a><a href="#shared-pages">Shared pages</a><a href="#patron">Patron and Alma tools</a><a href="#close-reopen">Close and reopen</a><a href="#admin">Administration</a></nav>';
echo strtr(<<<'HTML'
<section class="card tutorial-section" id="roles">
  <h2>Access and navigation</h2>
  <p>Sign in with your staff account to use the queue and case management tools. Your role and institution control which cases and administrative tools are available.</p>
  <div class="table-wrap"><table><thead><tr><th>Role</th><th>Typical access</th></tr></thead><tbody>
    <tr><th>User</th><td>Work cases available to their institution, update case and patron contacts, record searches, and use partner and patron tools.</td></tr>
    <tr><th>Super user</th><td>Work across institutions, filter the queue, view usage, and manage accounts for their institution.</td></tr>
    <tr><th>Admin</th><td>Manage cases and accounts across institutions, and maintain shared resource sharing contacts.</td></tr>
  </tbody></table></div>
  <p>The header links open About, this Tutorial, the Resource Sharing Contact List, and role-specific administration pages. If you cannot sign in, use the sign-in page’s password reset or account verification instructions.</p>
  {{access}}
</section>

<section class="card tutorial-section" id="queue">
  <h2>Work from the queue</h2>
  <p>The queue opens on active cases. Use <strong>Closed cases</strong> to review resolved cases. Users see cases they can manage; super users and admins can filter the queue by institution or view all institutions.</p>
  <p>Under <strong>Overall status</strong>, a partner badge distinguishes a request awaiting response, a request under review, and a search in progress. Use <strong>Waiting on search team</strong> to see outstanding requests, or <strong>Search team results</strong> to find reports that need staff review. The <strong>Next action</strong> link opens the case.</p>
  <p>Find a case by number, barcode, or title, then open it by selecting its case reference. The copy icon in <strong>Case / Patron</strong> copies a read-only link. Select <strong>New case</strong> to open a claim.</p>
  {{queue}}
</section>

<section class="card tutorial-section" id="create">
  <h2>Create a case</h2>
  {{create-lookup}}
  <ol>
    <li>Choose <strong>New case</strong> and look up the patron using their Alma primary ID.</li>
    <li>Review the patron’s active checked-out items. Select the reported item and confirm its title, barcode, and available item details.</li>
    <li>Confirm the case type: Local, CLS, P2P, or ILL. Use the appropriate partner library or service for the case.</li>
    <li>Assign a case owner if known. Confirm the patron email and whether patron notices should be sent.</li>
    <li>If partner search contact details are known, add the partner library and one or more search team work email addresses, and enable search team email notifications. Contact-list values may prefill these fields. You can edit the case-specific values.</li>
    <li>Review the planned case changes and confirm. Case creation starts the case at Search 1. It does <strong>not</strong> send the partner search request, even when partner email notifications are enabled. Send a request later from the appropriate search step when you are ready.</li>
  </ol>
  <p>The tracker records the case and may add an internal Alma note when note updates are enabled. It does not check in an item or change Alma charges.</p>
  {{create-review}}
</section>

<section class="card tutorial-section" id="searches">
  <h2>Use the Search steps timeline</h2>
  <h3>Read the case overview</h3>
  <p>The case header shows the case type, Open or Closed status, case reference, institution, barcode, item title, and patron. The item details below list the owning library, shelving location, and call number from Alma when available. Use the icon beside the call number to copy it. Select <strong>Permalink</strong> next to the live item status to copy the read-only case link. The Alma check runs when the case page loads.</p>
  {{case-overview}}
  <p><strong>Search steps</strong> shows progress through four searches. The rail marks which step is current, which searches have recorded results, and which include a partner request. Select an available step to review it; future steps unlock as the case progresses.</p>
  <h3>Record a staff search</h3>
  <ol>
    <li>Open the current step and choose a <strong>Search outcome</strong>. In Searches 1–3, choose <strong>Not found — continue searching</strong> when the item is still missing. Choose <strong>Item found</strong> when it is located.</li>
    <li>Mark the <strong>Places checked</strong> and add any useful <strong>Search notes</strong>. Both are optional.</li>
    <li>Select <strong>Save Search</strong> for that step. A continuing search advances the timeline. A closing result opens a preview so you can review the changes before confirming.</li>
  </ol>
  <p>Before closing a case as found, the tracker checks the item’s live Alma status against the patron on the claim. Review any status warning in Alma. If Alma shows the item checked out to another patron, the staff case page displays that patron’s barcode and institution; those details are not shown on public pages.</p>
  <p>When a case closes as found, the <strong>Case closed</strong> summary shows the final result and the timeline marks the successful step with a check. Later searches that were never needed are hidden.</p>
  <p>Use <strong>Edit</strong> or <strong>Edit notes</strong> on a saved search to revise its notes. If it is the current step, the edit form also offers its due date. Editing notes does not change the outcome or send email.</p>
  {{searches}}
</section>

<section class="card tutorial-section" id="partner">
  <h2>Manage partner search requests</h2>
  <p>Partner request settings and contacts are in the <strong>Assigned staff and partner search settings</strong> card. Case type, partner library, search team email addresses, and email notification preference are configured there. Email addresses can be comma-separated; each valid recipient receives an individual response link. Saving assignment or contact settings updates the case but does not send a search request.</p>
  {{partner-settings}}
  <h3>Send a request from a search step</h3>
  <ol>
    <li>Open the current search step when you need help from the search team. A saved but unsent request can appear as <strong>Request not yet sent</strong>.</li>
    <li>Select the button named for the case type, such as <strong>CLS Search Request</strong> or <strong>Local Search Request</strong>.</li>
    <li>In the review overlay, confirm the partner library and recipient addresses. Add an optional note for the partner. This note is included in the email; do not include patron information.</li>
    <li>If you change the contact or note, select <strong>Update email preview</strong>. Review the recipients and email, check the confirmation box, then select <strong>Send request</strong>. Sending saves the contact details and sends the request. The case remains on the same search step.</li>
  </ol>
  <p>Follow the request on the same search step. <strong>Request Sent · Awaiting Response</strong> means the tracker has sent the request and is awaiting confirmation. <strong>Request Under Review</strong> means a recipient verified their work mailbox. If they report <strong>Searching</strong>, wait for their final report. If they report <strong>Found</strong>, verify the item and its check-in in Alma before recording <strong>Item found</strong>. If they report <strong>Not found</strong>, review the places checked and use the appropriate search outcome. A partner report does not close the claim on its own.</p>
  <p>The partner-facing pages show the initial reply deadline one week from sending, in the case institution’s time zone. A <strong>Searching</strong> or <strong>Not found</strong> report adds a week to that displayed deadline; a <strong>Found</strong> report clears it. If a reply comes by phone or email instead, use <strong>Record a reply received by email or phone</strong>. This records the report without closing the case, notifying the patron, or changing Alma.</p>
  {{partner-send}}
  <h3>Withdraw a request</h3>
  <ol>
    <li>On the current requested search step, choose <strong>Edit</strong>. The edit form includes the partner request withdrawal control.</li>
    <li>Add an optional note for the partner correspondence and submit <strong>Withdraw partner search request</strong>.</li>
  </ol>
  <p>Withdrawing revokes active response links and records the withdrawal. If the request was sent, the tracker attempts to email the recorded recipients; check <strong>Save and delivery</strong> for the mail outcome. The case stays on the same step, and no search result is recorded. You can send a new request later if needed.</p>
  <p>When staff record a search outcome on a step with an active partner request, the request is withdrawn and that saved step can show <strong>Partner Search Request - Final Report</strong>. This shows the staff-recorded result and note, who recorded it, and the partner’s quoted note when available.</p>
  <p><strong>Revoke response links</strong> is a separate control for invalidating active links while managing the request. Review its warning before confirming. Revoking links does not itself advance the search sequence.</p>
  {{partner-withdraw}}
</section>

<section class="card tutorial-section" id="correspondence">
  <h2>Email and correspondence history</h2>
  <p>Open the originating search to see the partner library, request status, last send, and <strong>Latest response</strong>. Expand <strong>Earlier correspondence</strong> for the full record. The conversation groups entries as <strong>Case team</strong> or <strong>Partner search team</strong>, with timestamps and notes so you can see who said what.</p>
  <p>Expand <strong>Activity history</strong> below the search steps for broader events such as assignments, search changes, and Alma updates. Check <strong>Save and delivery</strong>, when available, to see whether the mail server accepted a notification. A recorded response or a withdrawn link does not tell you whether someone received an email.</p>
  {{correspondence}}
  <p>The request email names the library and search type, identifies the item, and explains how to use <strong>Report search progress or result</strong>. Save that email if you need to return. Each recipient has their own response link. Links expire after 30 days or can stop working earlier if revoked or the case closes.</p>
  <p>Closing a case may send a thank-you or withdrawal notice, depending on how the search ended. Reopening can send a brief notice if partner notifications are enabled, but it does not send a new search request or leave staff waiting for a response.</p>
</section>

<section class="card tutorial-section" id="shared-pages">
  <h2>Shareable pages: permalink and partner response page</h2>
  <h3>Read-only case permalink</h3>
  <p>Copy the permalink using the icon in the queue’s <strong>Case / Patron</strong> column or the <strong>Permalink</strong> button beside the live Alma status on the case page. A confirmation appears when the link is copied. No account is needed to view it, so share it only with people who need the case information.</p>
  <p>The permalink shows item details, barcode, call number, case type, current status, last update, partner reply deadline when relevant, live Alma item status, and assigned case owner contact information. Its correspondence history is collapsed by default. It is read-only: visitors cannot submit search results or change the case. It does not reveal the other patron’s barcode or institution if Alma reports that the item is checked out to someone else. A permalink can still display a closed case for tracking.</p>
  {{permalink}}
  <h3>Partner search response page</h3>
  <p>The case-specific link in a partner request email opens the non-account response page. It shows the item to locate, current case status, partner reply deadline, case owner contact, and collapsed correspondence history. It is separate from the read-only permalink because verified partner contacts can report search updates there.</p>
  <ol>
    <li>Open the response link from the request email and confirm the case and item details.</li>
    <li>Choose <strong>Email a verification code</strong>. A six-digit code is sent to the work mailbox that received that link; it expires after 10 minutes.</li>
    <li>Enter the code and select <strong>Verify code</strong>. No account or password is required.</li>
    <li>Choose the search result, add an optional note about where the team looked or what they found, and select <strong>Send update</strong>. Do not include patron names, contact details, or account information.</li>
  </ol>
  <p>After verification, use the same email link to send more updates while it is active. Expand <strong>Correspondence history</strong> at the bottom to review prior reports and case messages. A closed case has no active response links.</p>
  {{respond}}
</section>

<section class="card tutorial-section" id="patron">
  <h2>Patron contact and Alma tools</h2>
  <p>Use the patron contact card to update the patron’s email address and notification preference. If patron email notices are enabled, case opening, closure, and reopening can send the configured notices. Verify the address before relying on email delivery.</p>
  <p>The custom note control adds an internal note to Alma when note updates are enabled; it does not send an email. The note includes case and item details. Expand the patron account summary or note history when those tools are available to review account information. Alma remains authoritative for item circulation and charges.</p>
  {{patron}}
</section>

<section class="card tutorial-section" id="close-reopen">
  <h2>Close and reopen cases</h2>
  <h3>Close a case</h3>
  <p>Choose <strong>Item found</strong> to close as found. If Search 4 is unsuccessful, choose <strong>Not found — close case</strong> and select <strong>Save Search 4</strong>. If an older case already shows a separate <strong>Final resolution</strong> step, record the outcome there instead. Review the planned changes and recipients before confirming. The <strong>Case closed</strong> panel shows the outcome, closing date, and any resolution notes. Staff who can edit the case can use <strong>Reopen case</strong> there.</p>
  {{close}}
  <h3>Reopen a case</h3>
  <p>Select <strong>Reopen case</strong>, review the planned changes and recipients, then confirm. The case returns to the first unfinished search, or to <strong>Final resolution</strong> if all four searches already have results. Reopening does not write a new Alma note or send a new search request. If partner email notifications are enabled, the tracker can send a notice that the case reopened; wait to send a new request until help is needed.</p>
  {{reopen}}
</section>

<section class="card tutorial-section" id="admin">
  <h2>Administration and reference tools</h2>
  <h3>Resource Sharing Contact List</h3>
  <p>Open the list from the header to find CLS, P2P, and ILL contacts by institution. Eligible staff can view it; super users can maintain contacts for their institution, and admins can manage the shared list and imports. These entries can prepopulate partner library and email fields, but verify the correct service and recipients for each case.</p>
  <h3>Accounts and roles</h3>
  <p>Admins can find accounts, create accounts, update institution and role, activate or deactivate access, and set replacement passwords. Super users can manage eligible accounts within their institution. New users must complete email verification and password setup before signing in.</p>
  <h3>Usage and case review</h3>
  <p>Super users and admins can filter the dashboard by institution and date range. The date range filters cases by when they were opened, not when they were closed. The found percentage is calculated from closed cases in that selection. Use the queue, search timeline, correspondence, and activity history for individual cases.</p>
  {{admin}}
</section>
<p class="tutorial-return"><a href="index.php">Back to the claims queue</a></p>
HTML
, [
    '{{access}}' => tutorial_screenshots([
        ['access', 'Staff sign-in', 'Sign-in screen with password reset and account request links.', 645, 627],
        ['header', 'Staff navigation', 'The header links to About, Tutorial, and the Resource Sharing Contact List.', 1460, 76],
    ]),
    '{{queue}}' => tutorial_screenshots([
        ['queue', 'Active cases and partner search status', 'The queue shows worklist filters and a separate partner badge beneath the current case status.', 1700, 1029],
    ]),
    '{{create-lookup}}' => tutorial_screenshots([
        ['intake-lookup', 'Start with the Alma primary ID', 'The Find patron form is the first step after choosing New case.', 1460, 285],
        ['intake-loans', 'Choose the checked-out item', 'Select the item title from the matching patron’s loans.', 1460, 645],
    ]),
    '{{create-review}}' => tutorial_screenshots([
        ['intake-workflow', 'Confirm the case type and assignment', 'Workflow and notifications fields include the owner, case type, search team contact, and search email preference.', 1460, 715],
        ['intake-preview', 'Review the opening notice', 'The confirmation lists planned notices and Alma changes before the case is saved.', 1460, 678],
    ]),
    '{{case-overview}}' => tutorial_screenshots([
        ['case-header', 'Case overview and live Alma item check', 'The case title, status, barcode and patron appear above the Alma library, shelving location, call number and Permalink.', 1700, 660],
    ]),
    '{{searches}}' => tutorial_screenshots([
        ['record', 'Record the current search', 'Choose a search outcome, mark where you looked, and add optional notes before saving.', 1700, 1078],
        ['request', 'Search 2 becomes available', 'Search 1 is marked Not found. Search 2 is current; later searches are locked.', 1700, 1078],
    ]),
    '{{partner-settings}}' => tutorial_screenshots([
        ['settings', 'Assigned staff and partner search settings', 'Assignment and partner search settings are saved separately. Case type, library, and email appear below the assignment.', 1172, 1264],
    ]),
    '{{partner-send}}' => tutorial_screenshots([
        ['review', 'Review the search request on the case page', 'The review overlay includes editable team contact, partner-facing note, and email preview.', 1700, 1672],
        ['confirm', 'Confirm and send', 'The confirmation checkbox and Send request button appear below the email preview.', 1700, 757],
        ['tracking', 'Follow the request on the originating search', 'Search 2 shows that the partner is searching and staff should wait for their final report.', 1700, 1194],
        ['found-review', 'Verify a partner report marked Found', 'The open search shows the partner’s reported result and prompts staff to verify the item in Alma.', 1626, 1154],
    ]),
    '{{partner-withdraw}}' => tutorial_screenshots([
        ['withdraw', 'Withdraw a current request', 'Edit the search step to reveal the withdrawal button and optional note to the partner.', 1570, 554],
        ['link-management', 'Manage active response links', 'Request details lists the active recipient, link expiration, and the Revoke response links button.', 1626, 468],
        ['partner-final-report', 'Review a recorded final report', 'The completed step separates the staff-recorded outcome and note from the partner’s quoted report.', 1626, 876],
    ]),
    '{{correspondence}}' => tutorial_screenshots([
        ['correspondence', 'Earlier partner correspondence', 'The expanded conversation labels updates from the case team and the partner search team.', 1626, 738],
        ['activity', 'Case activity history', 'Expand Activity history to see broader events in the case.', 1700, 513],
    ]),
    '{{permalink}}' => tutorial_screenshots([
        ['permalink', 'Read-only tracking view', 'The public permalink shows the item, case progress, case owner, and a tracking-only notice.', 1700, 1104],
        ['public-correspondence', 'Read prior messages on the shared page', 'The expanded Correspondence history distinguishes messages from the case team and the partner search team.', 1700, 573],
    ]),
    '{{respond}}' => tutorial_screenshots([
        ['verify', 'Verify the receiving mailbox', 'The response page offers Email a verification code and Verify code without requiring an account.', 1700, 945],
        ['reply', 'Send the search team’s result', 'The verified form has the search result, optional note, and Send update.', 1700, 950],
    ]),
    '{{patron}}' => tutorial_screenshots([
        ['patron-contact', 'Patron notification and Alma note controls', 'Staff can update email preferences and add a separate internal note to Alma.', 837, 905],
        ['patron-account', 'View the patron account summary', 'The expanded read-only account summary shows Alma account and notes information.', 1460, 341],
    ]),
    '{{close}}' => tutorial_screenshots([
        ['close', 'Review before closing', 'The closure preview lists notice recipients, the outcome, and what will change in Alma.', 1460, 791],
        ['closed', 'Closed case and timeline', 'The Case closed panel summarizes the found result and offers Reopen case. The timeline retains the completed searches.', 1700, 1918],
    ]),
    '{{reopen}}' => tutorial_screenshots([
        ['reopen', 'Review before reopening', 'Reopening has a confirmation screen with notice recipients and planned changes.', 1460, 791],
    ]),
    '{{admin}}' => tutorial_screenshots([
        ['contacts', 'Resource Sharing Contact List', 'The directory organizes contact information by institution and case type.', 1460, 391],
        ['admin', 'User accounts', 'The admin view shows account search, roles, institutions, and account creation.', 1460, 802],
        ['usage', 'Usage dashboard', 'The dashboard summarizes cases and outcomes for the selected institution and date range.', 1700, 1354],
    ]),
]);
render_end();
