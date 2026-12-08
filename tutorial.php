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
  <p>Rows summarize the patron and case reference, institution, item, case type, partner library, current status, next action, assigned staff, and creation or update time. Open a case from its case reference. The copy icon beside the case/patron information copies a shareable permalink URL; a brief confirmation appears when the URL is copied. You can also copy it from the icon next to the item title on the case page.</p>
  <p>Select <strong>New case</strong> to open a claim. Use the queue’s active and closed views to return to work that is due or review past outcomes.</p>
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
  <p>The case page organizes work into Search 1 through Search 4 and Final Resolution. The left timeline shows each step’s result, date, and whether it includes a partner search request. Select an available step to view its details without losing your place on the page. Locked future steps become available as the case progresses.</p>
  <h3>Record a staff search</h3>
  <ol>
    <li>Open the current step and choose the search outcome. Record <strong>Not found</strong> to continue to the next step, or <strong>Item found</strong> when the item is located.</li>
    <li>Record where staff looked and any useful notes. Set or adjust the due date for the next action.</li>
    <li>Save the search. The timeline records the result and date, and the next step becomes available as appropriate.</li>
  </ol>
  <p>Before closing a case as found, the tracker checks the item’s live Alma status against the patron on the claim. Review any status warning in Alma. If Alma shows the item checked out to another patron, the staff case page displays that patron’s barcode and institution; those details are not shown on public pages.</p>
  <p>When a search step records <strong>Item found</strong> and the case is resolved, the timeline marks that step with a green check and hides later searches that were never needed. The <strong>Where to look next</strong> panel summarizes the current step and its status; it is replaced by the <strong>Case closed</strong> panel when the case is closed.</p>
  <p>Use <strong>Edit</strong> on a saved search to revise its notes or due date. Editing notes does not change the result or send email. Changes that affect a partner request are handled by the request withdrawal workflow below.</p>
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
  <p>After sending, the status becomes <strong>Request Sent · Awaiting Response</strong>. The initial response deadline is one week from sending. Once a partner verifies a mailbox and opens the case page, the status changes to <strong>Request Under Review</strong>. Their first update can report <strong>Searching</strong>, <strong>Found</strong>, or <strong>Not found</strong>. A received result remains for the case owner to review and record in the case workflow; it does not silently close the claim.</p>
  <p>A <strong>Searching</strong> or <strong>Not found</strong> report extends the displayed reply deadline by one week. A <strong>Found</strong> report clears that deadline. The case owner receives an email when a partner submits an update. Review the partner’s reported location and note, then decide whether to continue searching, record the result, or take another action.</p>
  {{partner-send}}
  <h3>Withdraw a request</h3>
  <ol>
    <li>On the current requested search step, choose <strong>Edit</strong>. The edit form includes the partner request withdrawal control.</li>
    <li>Add an optional note for the partner correspondence and submit <strong>Withdraw partner search request</strong>.</li>
  </ol>
  <p>Withdrawing revokes active response links, records the withdrawal in partner correspondence, and emails the partner contacts if a request was sent. The email says their help is no longer required at this time. The case stays on the same search step, and the partner request mode is removed. This withdrawal process does not ask you to select a search outcome. You can later send a new request from the current step if needed.</p>
  <p><strong>Revoke response links</strong> is a separate control for invalidating active links while managing the request. Review its warning before confirming. Revoking links does not itself advance the search sequence.</p>
  {{partner-withdraw}}
</section>

<section class="card tutorial-section" id="correspondence">
  <h2>Email and correspondence history</h2>
  <p>The case page’s partner request panel shows its current status, the partner library, the latest response, the request date, and the response deadline where applicable. Expand <strong>Earlier correspondence</strong> to see prior requests, replies, notes, and delivery history. The section is collapsed by default to keep the current action clear.</p>
  <p>The case’s <strong>Activity history</strong> records broader case events, such as assignments, search updates, email outcomes, and internal notes. It is also collapsed by default. Use both histories when checking what was sent, what the partner reported, and when the case changed.</p>
  {{correspondence}}
  <p>Partner email messages include a case link and explain why the recipient is receiving the message, what to check, how to verify their work email, and how to report updates. The link is for tracking and viewing the record; no staff account is needed. Save the email and use its case-specific response link to return. Response links expire after 30 days or when the case closes. Each address has its own link.</p>
  <p>When a case closes after partner correspondence, the partner contacts are emailed a thank-you for their assistance. Reopening a case can send a brief notice if partner notifications are enabled, but it does not send a new search request or create an awaiting-response state. The partner is contacted again only if a new request is sent.</p>
</section>

<section class="card tutorial-section" id="shared-pages">
  <h2>Shareable pages: permalink and partner response page</h2>
  <h3>Read-only case permalink</h3>
  <p>Copy the permalink from the icon beside the case/patron in the queue or from the icon next to the item title on the case page. The icon copies the URL and confirms when it succeeds. Share it only with people who need the case information. No account is needed to view it.</p>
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
  <p>After verification, the page can be revisited through the same email link to send multiple updates while the case remains open. The correspondence history is at the bottom of the page and collapsed by default. When the case is closed, response links are no longer active.</p>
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
  <p>Record an item-found result to close as found. If the final search is not found, complete Final Resolution and close as not found. Review the planned changes and email recipients on the confirmation screen before confirming. The closed card shows the final resolution and closing date, uses a green success treatment, and offers <strong>Reopen case</strong>. If partner correspondence exists, the partner contacts receive a thank-you email when the case closes.</p>
  {{close}}
  <h3>Reopen a case</h3>
  <p>Select <strong>Reopen case</strong>, review the planned changes and recipients, then confirm. The case returns to the first unfinished search. Reopening does not write a new Alma note and does not send a search request. If partner email notifications are enabled, partners are told only that the case reopened and that they will be contacted if their help is needed. No “awaiting response” state is created by reopening.</p>
  {{reopen}}
</section>

<section class="card tutorial-section" id="admin">
  <h2>Administration and reference tools</h2>
  <h3>Resource Sharing Contact List</h3>
  <p>Open the list from the header to find CLS, P2P, and ILL contacts by institution. Eligible staff can view it; super users can maintain contacts for their institution, and admins can manage the shared list and imports. These entries can prepopulate partner library and email fields, but verify the correct service and recipients for each case.</p>
  <h3>Accounts and roles</h3>
  <p>Admins can find accounts, create accounts, update institution and role, activate or deactivate access, and set replacement passwords. Super users can manage eligible accounts within their institution. New users must complete email verification and password setup before signing in.</p>
  <h3>Usage and case review</h3>
  <p>Super users and admins can use the usage dashboard for aggregate activity. Use the queue, case timeline, correspondence panels, and activity history for case-level follow-up. If an email or Alma update did not complete, review the recorded notification or activity outcome before trying again.</p>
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
        ['queue', 'Active cases and worklist views', 'Use the queue filters and look up a case by number, barcode, or title.', 1460, 841],
    ]),
    '{{create-lookup}}' => tutorial_screenshots([
        ['intake-lookup', 'Start with the Alma primary ID', 'The Find patron form is the first step after choosing New case.', 1460, 285],
        ['intake-loans', 'Choose the checked-out item', 'Select the item title from the matching patron’s loans.', 1460, 645],
    ]),
    '{{create-review}}' => tutorial_screenshots([
        ['intake-workflow', 'Confirm the case type and assignment', 'Workflow and notifications fields include the owner, case type, search team contact, and search email preference.', 1460, 715],
        ['intake-preview', 'Review the opening notice', 'The confirmation lists planned notices and Alma changes before the case is saved.', 1460, 678],
    ]),
    '{{searches}}' => tutorial_screenshots([
        ['alma', 'Where to look next', 'The card shows an Alma location, call number, and suggested first places to check.', 1460, 350],
        ['record', 'Record the current search', 'The Search 1 form shows the outcome, places checked, optional notes, and the save button.', 1260, 1037],
        ['request', 'Search 2 becomes available', 'The rail shows Search 1 as Not found, Search 2 as current, and future steps locked.', 1460, 396],
    ]),
    '{{partner-settings}}' => tutorial_screenshots([
        ['settings', 'Assigned staff and partner search settings', 'Assignment and partner search settings are saved separately. Case type, library, and email appear below the assignment.', 837, 905],
    ]),
    '{{partner-send}}' => tutorial_screenshots([
        ['review', 'Review the search request on the case page', 'The review overlay includes editable team contact, partner-facing note, and email preview.', 1290, 1066],
        ['confirm', 'Confirm and send', 'The confirmation checkbox and Send request button appear below the email preview.', 1264, 342],
        ['tracking', 'Follow the request on the originating search', 'Where to look next and Search 2 report that the search team is still looking.', 1460, 1091],
    ]),
    '{{partner-withdraw}}' => tutorial_screenshots([
        ['withdraw', 'Withdraw a current request', 'Edit the search step to reveal the withdrawal button and optional note to the partner.', 1185, 372],
        ['link-management', 'Manage active response links', 'Request details shows the last send, recipient, expiration, and Revoke response links.', 1185, 308],
    ]),
    '{{correspondence}}' => tutorial_screenshots([
        ['correspondence', 'Earlier partner correspondence', 'The expanded history lists earlier events, including the sent request and partner mailbox verification.', 1185, 222],
        ['activity', 'Case activity history', 'The expanded staff history records search, partner, and notification events.', 1460, 522],
    ]),
    '{{permalink}}' => tutorial_screenshots([
        ['case-header', 'Copy the read-only link', 'The case header has a copy icon next to the item title.', 1460, 174],
        ['permalink', 'Read-only tracking view', 'The public permalink shows item and case progress, case owner, and a tracking-only notice.', 1460, 935],
    ]),
    '{{respond}}' => tutorial_screenshots([
        ['verify', 'Verify the receiving mailbox', 'The response page offers Email a verification code and Verify code without requiring an account.', 1460, 792],
        ['reply', 'Send the search team’s result', 'The verified form has the search result, optional note, and Send update.', 1460, 797],
    ]),
    '{{patron}}' => tutorial_screenshots([
        ['patron-contact', 'Patron notification and Alma note controls', 'Staff can update email preferences and add a separate internal note to Alma.', 837, 905],
        ['patron-account', 'View the patron account summary', 'The expanded read-only account summary shows Alma account and notes information.', 1460, 341],
    ]),
    '{{close}}' => tutorial_screenshots([
        ['close', 'Review before closing', 'The closure preview lists notice recipients, the outcome, and what will change in Alma.', 1460, 791],
        ['closed', 'Closed case and timeline', 'An item-found case shows its recorded resolution and the Reopen case action.', 1460, 668],
    ]),
    '{{reopen}}' => tutorial_screenshots([
        ['reopen', 'Review before reopening', 'Reopening has a confirmation screen with notice recipients and planned changes.', 1460, 791],
    ]),
    '{{admin}}' => tutorial_screenshots([
        ['contacts', 'Resource Sharing Contact List', 'The directory organizes contact information by institution and case type.', 1460, 391],
        ['admin', 'User accounts', 'The admin view shows account search, roles, institutions, and account creation.', 1460, 802],
        ['usage', 'Usage dashboard', 'The dashboard summarizes cases and outcomes for the selected institution and date range.', 1460, 804],
    ]),
]);
render_end();
