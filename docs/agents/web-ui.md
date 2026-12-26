<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Web UI interaction guidelines

Apply these rules when implementing or reviewing Web views and interactions.
Keep the server-rendered application shell and use single-page application
principles for work within it. Follow the [Brand identity guide](brand-identity.md)
for visual design and [ADR-0011](../adr/0011-keep-server-side-rendering-with-an-auto-escaping-renderer.md)
for rendering architecture. Verify the affected route and binder in source
before applying accepted routing or rendering migration targets.

After recovery-code sign-in, keep the shell warning and Security guidance
until the session ends or the server confirms issuance of new recovery
codes. Session rotation and proof expiry can remove actions while the
warning remains. The warning grants no permission to change an authenticator.

In **Preferences → Security**, recovery-code regeneration uses the
same credential verification form as **Disable authenticator** when the current
Web session needs fresh proof. Each verification dialog describes its own
operation and consequences. Keep the invalidation confirmation before the
verification prompt. Clear both credential fields on submission, allow another attempt
after rejected verification, and return focus to **Regenerate recovery codes**
on cancellation. Show newly issued codes once in the Security panel and
remove them on dismissal or departure. Use the same display for enrollment and
regeneration. Explain secure storage and provide a user-initiated copy action.
Keep the codes selectable and announce copy success or manual-copy instructions
without announcing the codes themselves. If the result is unconfirmed, explain
that the previous set may already be invalid and let the user retry from
Security. Use the existing sign-in transition when the Web session expires.

The mandatory enrollment completion page shares the Security recovery-code
list. The native response containing codes is script-free and offers manual
selection. Continue to sysPass navigates to the application after the server
has activated the authenticator and completed pending sign-in.

Use the shared Security subsection heading, credential field and wrapping action
row for QR setup. Keep the PNG's built-in quiet zone and use native required and
pattern validation for the six-digit text field. Inline setup currently requires
scanning the QR code. A manual setup option would address that accessibility
limitation and needs its own review of secret handling.

In **Access Management → API Authorizations**, keep the User and Action selectors
searchable and labelled. Fit the editable selectors and the **New Link** Account
selector within their dialog form at narrow widths. Keep the authorization
lists in the dialog's layout so subsequent controls remain reachable. At
600 CSS pixels and below, the open **New Link** Account list stays in the form
layout and moves Notify down.
Escape first closes the open list. Closing the dialog
returns focus to its launcher. Submit token passwords using the existing request
encryption and clear the Password field as soon as the request is prepared.
A rejected save keeps the non-secret draft so the user can correct it and re-enter
the password. Use the shared labelled Cancel and primary Save buttons. Announce
progress locally and disable Save and dismissal until the request settles.
Focus the local error summary when the server rejects the save.
Keep the token's one-time reveal on a confirmed save response.

In **Access Management → Profiles**, use the named header Close button and
return focus to the launcher on dismissal, including **New Profile**. Use
the shared labelled **Cancel** and primary **Save** buttons in Create and
Edit. Announce pending progress locally and disable Save until the request
settles. On rejection, focus the error summary and keep the draft. On confirmed
success, refresh the Profiles results with the last submitted filter and page. In
**New User**, show the required Name message after Save attempts validation.
If Options is active, reveal User so the browser can focus Name. Preserve the
rest of the draft, and clear the message when Name becomes valid.

**New User**, **Edit User** and **Password Change** use the shared primary style
for their labelled **Save** buttons.

In **View User**, show an em dash as a placeholder for an empty read-only
Email. Leave its value empty. In **Details**, preserve zero **Logins** and
show **Last login** as stored. **User master password updated (UTC)** refers
to the selected user's timestamp. Show an em dash for **Used in** only when
the usage lookup succeeds with no references.

In **View User → Options**, show **Yes** or **No** beside Application Admin,
Accounts Admin and Disabled where those flags are visible. These values
describe the stored flags. **Edit User** retains the editable switches for
authorized users.

In **Access Management → Users**, keep the row's **Security actions**
popover within the viewport. The action buttons fill its content width
with zero inline margins so the labels fit without horizontal scrolling.

In **View Profile**, show **Yes** or **No** for each stored profile permission
in its existing category. Effective access also depends on the action, the
user's administrator flags and any account-level ACL. **Edit Profile**
retains the permission switches. After a profile change, the next ordinary
authenticated Web request uses the currently assigned profile and its stored
permissions. Withdrawing **View Password** takes effect without a browser
reload or a new login. Existing administrator overrides still apply.

In **New Group** and **Edit Group**, use the shared labelled **Cancel** and
primary **Save** buttons. Disable Save while a request is pending. A rejected
save keeps the draft available for correction and retry.

In **View Group**, Name and Description are read-only. **Users** lists explicit
group members. **Used by** includes both primary-group references and explicit
members. Show the asterisk legend when the usage list has a marked entry.

## Reuse existing theme components

In Category, Client and Tag Create and Edit, use the shared labelled
**Cancel** and primary **Save** buttons. Announce pending progress locally,
disable Save and dismissal until the request settles, and focus the error
message while preserving the draft on rejection. A confirmed save refreshes the originating
manager search. When opened from the account editor, the existing selector
refresh keeps the account draft and its selections.

In Client Create and Edit, place the visibility guidance next to the Global
switch and associate it with the checkbox. Global and unassigned clients can
appear in account selectors for all users. Other clients are visible to users
who can access one of their accounts. Account permissions still apply.

The generic error page uses a named region with a heading, a short explanation
and a link to the application entry point. If rendering this route fails, its
HTTP 500 response discards partial layout output and serves a standalone
document with translated guidance and native browser styles. The normal page
uses the active theme, and the `StandaloneErrorPage` presenter owns the
emergency HTML.

1. **Find a shipped reference.** Prefer a shared component for the same
   interaction in the active theme. Otherwise, look for a comparable control
   on the same screen, then on a similar screen. If no suitable reference
   exists, use the theme's existing components and layout conventions and
   document the choice.
2. **Reuse the full pattern.** Use shipped templates as the source of truth
   for structure, styling, layout and initialization. Preserve the affected
   control's semantics, accessibility, validation and behavior.
3. **Verify the result in the browser.** Compare the changed control with its
   reference at desktop and narrow widths. Check alignment, spacing, keyboard
   focus and applicable validation states. If the region is replaced
   asynchronously, check the control again after replacement. Record the
   reference or chosen theme conventions and the checks performed in the
   handoff.

## Input fields and keyboard focus

Sign-in, password-reset request and password-reset completion share the
authentication brand partial, compact card styles and footer. Completion
keeps both password labels visible above their fields and offers a Back to
sign in link below Change. Both the new password and its confirmation use
`autocomplete="new-password"` so password managers can fill them together.
The request form shows field errors
after a submission attempt and displays request progress and feedback inside
the card. A completed application response shows the same conditional
confirmation for eligible and ineligible requests. If the currently focused
control disappears, focus moves to the “Request submitted” heading, which is
described by the confirmation text. The primary “Back to sign in” link is next
in the tab order. If focus is already on a control that stays visible, the
status region announces the confirmation while focus stays in place. A
transport failure leaves the entered values available for retry. The email
link opens a separate password-entry page.

Input fields must preserve the original MDL underlined geometry and animated
indigo focus indicator. Do not add a redundant outline enclosing the field.
Keyboard navigation must remain accessible: keep a clearly visible focus
indicator with sufficient contrast, preserve logical tab order, and ensure the
indicator remains visible when reduced motion is requested. Other controls must
also retain a visible keyboard focus indicator appropriate to their geometry.
Verify focus and validation states at narrow widths and zoom, including after
asynchronous replacement.

Use the MDL underline for the code field in the TOTP sign-in challenge, recovery
code sign-in, and inline and required enrollment. Keep labels visible and the
shared sign-in field suitable for authenticator and recovery codes. Keep
the pending sign-in challenge script-free, including any additional unlock
fields. Pending sessions can load stylesheets but cannot load application
scripts. The standalone enrollment form renders and accepts native input without JavaScript.

On account forms, Tab and Shift+Tab move between **Linked Account** and
the adjacent controls. Skip the dropdown's clear link because the list
closes as focus leaves the input. Escape dismisses the list and Enter
selects the highlighted account. Both leave visible focus on the input
with the list closed. Down Arrow reopens the list. Backspace clears a
selection when the search text is empty. The dropdown header also clears
it by pointer.

In Configuration, Tab and Shift+Tab move between the affected selectors and
their adjacent controls. These selectors are **Language** and **Events** in
General, **Allowed MIME types** in Accounts, and **Security** in Mail.
Skip the dropdown list and the Mail clear link during sequential navigation.
Escape dismisses the dropdown. Enter selects the highlighted option and
closes the dropdown. Both leave focus on the input. Preserve pointer
selection and clearing, and let Tab create a pending entry in controls
that already support it.

In Account permissions, group explicit User and Group assignments by View
and Edit. Explain that ownership, group membership, profile permissions and
privacy also affect access. Show **None assigned** only for confirmed empty
lists. Use **Unavailable** when assigned names cannot be displayed. Respect
the existing visibility checks for assignments and each privacy setting.
Account Details shows stored privacy values as read-only text. Create, Edit
and Copy keep their existing controls and preset rules. Keyboard focus on
**Private for Group** keeps the visible switch and focus outline clear of
the footer.

On Account Details, the Linked Accounts row actions use named buttons for
**Edit Account** and **Account Details**. In the dedicated account password
editor, a rejected save restores focus to **Save** when the submit operation
left focus on the document body. **Back** restores focus to **Edit Account
Password** when the returned account view offers that action.

On Account History, show the selected revision above the tabs so **Account**
and **Details** share the same historical context. Use the date and editor
already shown by the revision selector when available.

In current and historical Details, show **Unavailable** for a missing owner
or main group name and for a missing or zero password date. Preserve names
such as `0`. The account login cannot identify the owner. Keep positive
password timestamps in local time and omit an unset password expiry row.

The current and historical password reveal dialogs wrap long credentials and
provide a keyboard-accessible Close button. Text mode focuses Copy Username
first. Image mode focuses Close and describes the authorized Copy Password
action outside the dialog. Label credential images without including their
values in alternative text. Dismissal restores focus to the reveal button or
the menu button that opened the action.

The account copy form shows **Copy Account** above its tabs. **Back** replays
the prior in-app view when one exists. On direct entry it loads Account Details
for the source. When the returned view offers **Copy Account** for that source,
Back opens its action menu and restores focus to the Copy item. Direct and
in-app entry both load the eligible Linked Account options and select the
source's parent when available.

Copy and Edit use the shared keyboard tab binder for all available panels.
Account, Custom Fields and Permissions keep their inputs inside the account
form. If native validation blocks Save, reveal the tab containing the first
invalid field so the browser can focus it and display its message. Keep all
drafts intact. Edit keeps Files, Details and Links outside that form.

On Copy Account, permission selectors retain a visible focus outline in
forced colors. Long user and group names wrap inside grant chips with room
for the remove control. Check placeholder and disabled chip text in both
themes when changing these styles.

Preset Create and Edit use the shared labelled **Cancel** and primary **Save**
footer. Cancel closes the dialog and restores focus to its opener.

The Account Password Preset Create and Edit dialogs use the shared keyboard tabs
and a keyboard-accessible Close button. Close and confirmed Save return focus to
the preset menu button in Create and the row's Edit action in Edit. Allow one
Save request at a time and refresh only the originating preset grid on success.
Keep the draft on rejection. If the response is lost, keep the draft, refresh the
grid, and tell the user to check Preset Values before trying again.

The Permission Preset dialog uses the shared keyboard tabs. Closing it returns
focus to the preset menu or the edit action that opened it. Name each grant
selector by principal type and grant mode. Keep the scope and score explanation
in Priority help and the Forced behavior beside the switch. On save, accept a
whole-number priority of 0 through 255. A blank priority defaults to 0.
If native validation rejects Priority while the grants tab is active, reveal
General so the browser can focus Priority and show its validation message.
Allow one Save request at a time and retain the draft on rejection. A confirmed
save refreshes the originating preset grid with its last requested filter and
page, including while its tab is hidden. Preserve the active tab, scroll,
unsubmitted search text, focus outside the grid, and navigation history.

The Private Account Preset dialog shares keyboard tabs, focus restoration,
Priority validation and save handling with Permission Preset. Priority accepts
whole numbers from 0 through 255 and defaults to 0 when blank. The Priority help
explains matching scopes and how sysPass picks one preset by score. The Forced
description explains the form defaults and how the selected preset can replace
both account privacy flags on save. The display-only dialog disables the scope,
priority and privacy controls and omits Save.

The Session Timeout Preset shares the preset dialog keyboard tabs, focus
restoration and save handling. Give the address and timeout distinct labels
and show the timeout unit and zero-value help in the Values panel. Explain
how scope and score select one preset before the address check, and describe
the timeout behavior with either Forced setting. When native validation
rejects a value, reveal its tab so the browser can focus the field. View
disables the scope, priority, Forced, address and timeout controls and omits
Save.

The timeout preset address accepts an IPv4 host, a dotted IPv4 mask, or an
IPv4 CIDR prefix from 0 through 32. The preset stores the address and dotted
mask. After scope and priority selection, a /0 prefix matches any IPv4
client address.

The server accepts whole-number timeouts from 0 through 604800 seconds on
creation and when changing a stored timeout. The server reads it from the
active request method's parameters, like the other preset fields. An omitted
timeout defaults to 0 and inherits the site timeout. Edit can retain the same
out-of-range value already stored for that preset while saving other fields.
The browser allows submitting the displayed legacy value and the server applies
the normal bounds to any replacement.

The Material Blue theme uses the MDL label pseudo-element for standard fields.
For fields with an external or static label, use the shared
`textfield-focus-underline` mixin on the existing field wrapper. Both use the
theme accent and a system highlight in forced colors. Keep composite dropdown
and native select focus indicators on the control users operate.

Custom Field Create and Edit use the shared labelled **Cancel** and primary
**Save** footer. The Custom Field definition dialog keeps Required and
Encrypted independent.
Their descriptions explain supported input validation and encryption on the
next value write. Saving a definition in the same module leaves existing
values in their stored representation. The dialog allows one Save request
at a time and retains the draft after rejection. If a Save cannot be
confirmed, the user is asked to reopen the field and check its saved settings,
even if they already closed the dialog. A confirmed Save refreshes the
originating grid while its screen remains open. The refresh preserves the
selected tab and any reopened draft.

At 320 CSS pixels, keep the Type and Module selectors and both switch
controls inside the Create and Edit dialogs. Check the translated headings,
switch descriptions and Close label alongside the field labels.

For Custom Fields, **Delete Field** and **Delete Selected** open a confirmation
with initial focus on Cancel. Escape and Cancel return focus to the row
action or the selection menu button without reporting an error. Rejection
keeps the filtered rows and selection available. A confirmed deletion
refreshes only that grid using its last submitted search and page. Keep
the progress message and busy state until the refresh finishes. If deletion
removes the last page, return to the last remaining page under that filter.

## Choose the scope of each update

| User interaction | Expected behavior |
| --- | --- |
| Open the application, follow a supported direct link or refresh the browser | Render a complete Page and restore any authorized view state encoded by its URL. |
| Move between screens in the same authenticated shell | Fetch the server-rendered Fragment and replace the main content through the existing navigation and initialization path. |
| Select a tab within a screen | Show an already-rendered panel locally. If the panel needs fresh or deferred data, load it asynchronously inside the panel. |
| Search, sort, filter, paginate, or submit a form within a screen | Update the affected results, form, panel or related controls asynchronously. If success advances the workflow to another screen, navigate within the shell. |
| Enter, leave or rebuild the shell | Navigate to a complete Page when the server establishes or ends the authenticated session, sends the user to a dedicated sign-in or setup page, or must regenerate shell-wide settings such as locale or theme. Use the existing redirect or reload path after the server confirms the transition. |

Use the smallest update that leaves the screen consistent. Reuse the Web request
and view initialization paths, including their session-expiry handling. Keep
authorization and validation on the server for Pages, Fragments and writes.
Initialize widgets and bindings once per inserted region and release any
listeners or requests owned by a removed region.

- **Pending.** Show progress near the affected control or region. Announce loading
  and results through the existing accessible status mechanism or an appropriate
  live region. Prevent duplicate writes while submission is pending. Cancel or
  disregard stale read responses after a newer request or navigation.
- **Success.** Render confirmed server state. Preserve the active tab, unrelated
  edits and applicable filters and scroll position during local updates. Keep
  focus on the initiating control where possible. If it disappears, move focus
  to the corresponding replacement or the next logical control. After
  in-shell navigation to a different screen, identify the new screen by moving
  focus to its heading or main content and updating its title.
- **Failure.** Keep the user in context, clear the busy state and show actionable
  feedback. Preserve the draft where the current security flow permits it.
  Associate field errors with their inputs and direct focus to the error summary
  or first invalid field. Follow the established session-expiry transition when
  the shell is no longer authorized. The shared AJAX error toast displays the
  decoded error description as plain text and uses the localized generic error
  when the server supplies no usable description.
- **History.** Give destinations users need to bookmark or revisit a supported
  Page URL through the project's route generation. Create a history entry when
  the user moves to a different addressable view and restore its URL-backed state
  on direct load, reload and Back/Forward. Keep local refreshes and transient
  controls out of browser history. Follow the [security guidance](security.md)
  for client state and keep secrets and session material out of URLs and history
  state.

The current checkout's [`getContent`](../../public/js/app-actions.js) replaces
`#content` and initializes the injected view. Its request history backs the
in-app Back control. Verify browser history separately for any new or changed
addressable view.

## Force HTTPS

When Force HTTPS is enabled, the Web router answers plain HTTP with an empty
302 before module initialization and action dispatch. It keeps the original
request path and query and uses the configured Application URL authority when
present. If a reverse proxy strips the configured mount path, the redirect
restores it. With no Application URL, the redirect uses the validated request
authority. A public-link visit is recorded only when the HTTPS request reaches
the public-link handler.

## Public link credential copy

On the public Account Details page, **Copy Password** writes the password only
when the visitor activates the button. After a successful write, the page
reports that the device may retain the password in clipboard history. sysPass
leaves the clipboard contents in place when the visitor re-masks the password
or leaves the page.

## Database error recovery

The database connection and table-check error pages use the shared Back button
and offer Install only on fresh instances. The Web installer redirects an
installed instance's page request to sign-in and rejects its installation
submission with HTTP 403. Back retries the normal application entry point.

## Maintenance page

The public maintenance page uses the shared header and footer. **Try again**
submits an empty native GET form to the current deployment path, clearing the
maintenance route query and entering the normal application flow. The form
can run with JavaScript disabled and carries no previous route or payload.
The [HTTP integration test](../../tests/SP/Modules/Web/Controllers/Error/HttpInitializationRedirectTest.php)
exercises the initialization paths with maintenance enabled and disabled.

The existing maintenance redirect returns HTTP 302 and the status page
returns HTTP 200. Its public layout allows storage but requires revalidation.
Review maintenance signaling (HTTP 503 and cache policy) separately from the
page presentation. The page has no reliable recovery estimate.

The help under **Configuration → General → Site options** describes both ways
to end maintenance. An administrator with configuration permission can turn off
the switch and save from an existing session for the user who holds the
maintenance lock. If that session is unavailable, the server operator can set
`<maintenance>0</maintenance>` in `app/config/config.xml` once the work is
complete, then remove `app/config/.lock` and `app/cache/config.cache` if present.
For a failed configuration save after a mandatory TOTP policy commit, follow
the [TOTP recovery procedure](../operations/offline-totp-restore.md#recovery-if-maintenance-exit-fails-after-policy-commit)
through fresh sign-in and policy readback.

## Implement tabs within one screen

1. Use tabs for related, peer panels where the user needs one panel at a time.
   Use ordinary navigation links for separate destinations. Give tabs short,
   localized labels and use the shared tab rendering and binding path for the
   view. The current starting points are [common tabs](../../app/modules/web/themes/material-blue/views/common/datatabs.inc)
   and [grid tabs](../../app/modules/web/themes/material-blue/views/grid/datatabs-grid.inc).
2. Select exactly one available tab on entry. Use a stable tab key when selection
   must survive reordering, permissions or a supported direct URL. If the
   selection is missing or unavailable, use the first available tab. If none are
   available, show the screen's empty state. Keep tab selectors and IDs scoped
   to their own tab set. Preserve existing Render Contract hooks such as
   `data-tab-route` and `data-tab-index` where callers rely on them.
3. Use `tablist`, `tab` and `tabpanel` roles. Give the tab list an accessible
   name and assign unique IDs across the document. Point each tab's
   `aria-controls` to its panel and the panel's `aria-labelledby` to its tab.
   Keep `aria-selected`, visible styling and panel visibility in sync. Hide
   inactive panels from keyboard and assistive technology. Keep the selected
   appearance distinct from keyboard focus, including at narrow widths.
4. Use roving `tabindex` for one keyboard stop in the tab list, with focus
   entering on the selected tab. Use Left/Right for horizontal tabs and Up/Down
   for vertical tabs with `aria-orientation="vertical"`. Wrap at the ends. For
   panels with noticeable loading latency, arrows move focus and Enter/Space
   selects. For panels shown immediately, selection may follow focus. Tab moves
   into the active panel's content. Make the panel itself focusable when its
   first meaningful content cannot receive focus. Follow the
   [W3C Tabs Pattern](https://www.w3.org/WAI/ARIA/apg/patterns/tabs/).
5. Keep switching local to the tab set. Preserve unsaved input when merely
   switching panels. If an interaction would discard unsaved changes, give the
   user a chance to stay before replacing the content. Keep lazy-load progress
   and retry in the affected panel, and keep late responses from overriding the
   selected tab. After a successful save or delete, keep the current selection
   and refresh the affected content. If the selection becomes unavailable,
   select the fallback before moving focus.

## Contextual help

Use [ContextualHelp::render()](../../app/modules/web/Html/ContextualHelp.php)
for short, optional explanations and compact reference examples. Supply a
document-unique panel ID, the localized field or control label, and localized
plain text. Use the existing Configuration kit helper for Configuration fields.
Its generated description IDs also support `aria-describedby` on inputs.
The renderer escapes every passage and example and supplies a localized
accessible name, `aria-controls`, and `aria-expanded`. Avoid a separate title
or MDL tooltip on the help button.

Keep the 32px help button next to its associated control, label or unit. The
[theme component](../../app/modules/web/themes/material-blue/css/_contextual-help.scss)
uses the Material Icons `help_outline` glyph and semantic surface, text, border,
accent and focus tokens. [The shared binder](../../public/js/app-triggers.js)
delegates activation once per shell, anchors one native manual popover in the
top layer and repositions it after DOM changes, on scroll and on resize. It
closes help on repeated activation, outside activation, Escape, tab changes
and fragment replacement. Moving keyboard focus outside the trigger and panel
dismisses help so it cannot cover the next focused control.
Escape closes help first inside dialogs. Keep focus in its current logical
location and allow scrolling long help from the keyboard.

Keep important behavior, consequences and security warnings visible and
associate them with the relevant control. Keep essential operational
instructions inline. Use documentation links for longer material with a
documented destination. Retain diagnostic disclosures where users explicitly
choose to expand detailed data and keep their summaries stationary. Action
tooltips, status indicators and documentation links serve their own controls.

## Verify affected interactions

Administrative grids show **Results: 0** without a page number or navigation
buttons when a search returns no rows. A submitted filter still shows
**Filter ON**. Populated results retain their range and page navigation.

Event Log and Tracks omit row selection on initial load and after grid
updates. **Clear event log** and **Clear all tracks** open a confirmation
that includes rows hidden by filters. Event Log keeps valid offline TOTP
reset receipts. **Cancel** and Escape close the dialog and return focus
to the Clear button that opened it, without a request or error toast.

Security Manager navigation, Back and tab refreshes omit the legacy action
token. **Unlock** and **Clear all tracks** require POST. Both omit the legacy
token and use the same CSRF header as the grid reads.

**Unlock** acts on a single track. A repeat Unlock request preserves the
stored unlock time and still emits an Unlock event.

A failed **Clear all tracks** shows the localized generic error. Database
diagnostics stay in the server log. Confirming Clear when the Track table is
empty still reports success and records a Clear event.

Event Log descriptions display stored text literally on initial load and
after a search. Preserve demo masking and line breaks for separators, SQL
layout and long lines. Only the presenter supplies line-break markup.

For new Web events, the database log formatter reverses one layer of
`Filter::getString()` on the name when a tag, category, custom field, user
group or user profile is created or edited. For `create.user` and `edit.user`,
including details-only edits, it does this only for the `User` detail.
The same conversion applies when a client is created.
Client edits still record only the client ID.
For example, entering `A & B` records `A & B`, while entering `A &amp; B`
records `A &amp; B`. Keep this conversion out of the grid. Existing rows,
API events and messages sent through other channels retain their spelling.

Web account creation and Copy (both `create.account`), editing (`edit.account`),
revision restoration (`edit.account.restore`) and single deletion
(`delete.account`) read the Account and Client names from storage.
Revision restoration reads both names after the restore. The separate
History Manager event (`restore.accountHistory`) keeps its `Data` detail
unchanged. Both Account and Account Manager read these names before deletion.
Bulk deletion (`delete.account.selection`) records no names.
For each detail separately,
the database formatter reverses one layer only if applying
`Filter::getString()` again reproduces the entire detail. This preserves
mixed text such as `A & B &lt;`. The check runs after `EventMessage` strips
raw tags. Imported and legacy names have no source marker, so a client
detail identical to Web text such as `A &amp; B` follows the Web rule and
appears as `A & B`.

Account Edit uses the same one-layer conversion to prefill Name. The form
submits its original field value so an unchanged Name keeps its stored
bytes when other fields are saved. An explicit rename still follows the
normal name validation and encoding. Copy records the spelling submitted
by its form.

For new Web uploads (`upload.accountFile`), apply the same check separately
to the stored Account and Client names. The upload controller escapes the
File name with `htmlspecialchars(..., ENT_QUOTES)`. The database formatter
reverses that layer once, including apostrophes and double quotes. Type and
Size retain their original formatting.

New Web downloads (`download.accountFile`) apply the same one-layer
conversion to the File detail from storage, so the Event Log and the
downloaded file use the same name.
Successful Web image and text previews (`show.accountFile`) apply the
same conversion to the Event Log's File detail.

**New Notification** and **Edit Notification** use the shared primary style
for their labelled **Save** buttons.

The Web notification form applies `Filter::getString()` to Type, Component
and Description on each save. Undo exactly one layer for display and editing.
A user who types `&lt;` must still see those four characters after each edit.
Use [NotificationMetadata](../../app/modules/web/Presenters/Helpers/NotificationMetadata.php)
for Type and Component in the grid and dialog, and for Component in polling.
It preserves raw labels that the form could not produce. There is no source
marker, so a legacy label identical to encoded Web text follows the Web rule.
Truncate grid values as text before escaping them for HTML.

Use [NotificationDescription](../../app/modules/web/Presenters/Helpers/NotificationDescription.php)
for Description.
Grid and polling summaries strip raw markup stored by the event formatter.
Saving an event through this form stores its visible source as Web text,
so those tags can appear literally in subsequent summaries. Escape all
three full values in the dialog. The browser notification body uses plain text.

Notification View starts at the heading so long descriptions can be read from
the beginning. Scroll to the end of the dialog to reach **Close**.

In **Notifications**, **Dismiss for me** hides a read or unread notice for
the current recipient and removes it from their unread count. Sticky notices
show **Cannot be dismissed** regardless of audience. **Remove for everyone** requires an application
administrator with notification deletion access and applies to all recipients.
Both actions keep history. Use the same scope in the row and selection menu,
confirmation text and confirmation button. Cancel and Escape close silently.
The server checks each selected ID. Show a warning for partial success, refresh
the badge and refresh the results in place with the last submitted filter.
If the page disappears, show the last remaining page. Keep rows in place on
rejection and release pending controls when requests settle.

When notification polls overlap, only the most recently started poll may
update the header and drawer badges, change their tooltips, send a browser
notification or report an error. If it fails, keep the last confirmed state
until a fresh poll succeeds. Session expiry still takes precedence on every
response.

In the account history management grid, **Restore** opens the shared
confirmation dialog for the selected revision. **Cancel** closes the dialog
and leaves the live account unchanged. A successful Restore refreshes the
History and Accounts results in place. Keep the active tab and each grid's
last submitted filter and page. The refreshed History page shows the current
ordering, which can move the selected revision when Restore adds a snapshot.
History Delete refreshes the History results in place with the last submitted
filter and page when the server returns a result. If the last page disappears,
History search returns the last remaining page under the same filter. An
empty result retains the filter and shows **Results: 0**. The active tab and
any unsubmitted search text remain in place.

In **Access Management → Public Links**, each row offers **View Link**,
**Renew Link**, and **Delete Link** according to the user's permissions.
Renew rotates the URL and resets its current visit count. **New Link** remains
available to users with create permission. Enabling **Notify** asks sysPass to
send the link creator an in-app notification on a successful visit.
**View Link** displays the stored **Notify** value as **Yes** or **No**.
**New Link** provides the editable switch and the shared labelled **Cancel**
and primary **Save** footer. Cancel returns focus to the New Link button.
The Public Links grid shows **Visits (current / limit / lifetime)** in
that order. In **View Link**, **Visits** shows the current visit count
and its limit. **Lifetime visits** shows the total across renewals.
In both views, use an em dash for each missing count and preserve zero.
At narrow widths, wrap the Hash and URL values and fit the read-only
Account selector within its metadata row.

Configuration → General, Accounts (including Wiki), LDAP, Mail, Encryption,
Backup, Import accounts and Information share the configuration tab container,
explicit section headings, shared contextual help,
lightweight semantic status labels (`.sp-cfg-status--*` with Material icon +
text, reserving `.sp-status-badge` for operational result logs), operation-specific
labeled buttons without redundant operation icons, Material Icons font glyphs
(`aria-hidden="true"`), and the shared visible secondary Back action.

In Backup, the export guidance describes the optional encryption of account,
category, client and tag records, the always-encrypted account passwords, and
the readable export metadata. A server password mismatch clears both export
password fields and their browser draft while showing the error. Import Accounts
explains that the import password comes from the export and that decrypting the
account passwords requires the source Master Password even when it matches the
destination Master Password. A sysPass XML import reuses matching tags and
creates missing tags before linking them to the imported accounts.

Configuration forms built with [the shared configuration kit](../../app/modules/web/Html/ConfigKit.php)
use CSS Grid label/control rows (`.sp-cfg-row`, stacking automatically on narrow
viewports), switch rows (`.sp-cfg-switch` with proximity/indentation `.sp-cfg-dependents`
grouping without decorative vertical borders or per-row separators), underlined
text/select controls aligned with Account details (`selectize-custom.scss` +
inline `.password-actions`), and content-appropriate width variants (`xs`..`xl`,
`full`). Keep essential switch and security descriptions visible inline
(`.sp-cfg-switch__desc`, `.sp-cfg-notice`). Single-workflow tabs (**General**, **Mail**) place the Back button inside
their primary `.sp-cfg-actions` bar; multi-workflow tabs retain separate operation
groups with one page-level `back-action.inc` row. Accounts and Wiki share the
**Accounts** tab as two sibling forms (`#frmAccounts` and `#frmWiki`) with
independent save boundaries and ACL gates.

Configuration → Information requires General access. The panel shows the
public sysPass release and Language with its contextual help. Keep infrastructure
and security diagnostics out of the response, including hidden markup.
The application log and configuration JSON download routes deny all signed-in
users, including administrators and demo users. The separate Backup tab
continues to require its own permission. Application and database backups stay
on the server. Their download routes also deny all users. Keep Create backup,
the backup timestamp and the separate XML export workflow available.

In Configuration → Encryption,
show **Failed attempts** and **Attempt limit** on separate rows. Preserve
a stored zero and show **Unavailable** for a missing count. Keep the limit
visible in either case. When the status cannot be verified, identify the
missing dates or failed attempt count. Known expiry and exhaustion take
precedence over that warning.

In LDAP, Test Connection uses the saved settings. The Group field accepts a
full group DN or a short name that identifies one group within the configured
search base and group object filter. If multiple groups share a short name,
narrow the search base or group object filter to identify one group.

In Mail, **Send test email** uses the current form without saving it and sends
to the first valid recipient in order. With SMTP authentication enabled, a
masked password reuses the saved password for the same server, port, user and
security mode. Enter the password to test a different SMTP connection.
Use the theme's control border for the idle Recipients underline and muted
text for the enabled Security placeholder. At short viewport heights, the
active Mail panel keeps its own bottom padding and omits the surrounding
shell and tab set spacing. Pressing End with Back focused keeps the button
and its outline inside the scrollport.

Use [Testing](testing.md) for regression coverage and record the actual outcome
of each applicable check in the handoff.

The authenticated fixed-header shell gives the footer its own space below the scrolling
content. When checking keyboard focus at narrow widths or browser zoom, confirm
that the focused control and its focus indicator stay clear of both the header and footer.

- **Navigation and form updates.** Observe whether the action updates a region,
  replaces the main content or navigates to a complete Page. Exercise success
  and failure, pending and duplicate submission, and out-of-order reads where
  applicable. Check direct load, reload and Back/Forward for addressable views.
- **Tabs.** Exercise initial selection, pointer and keyboard switching, and focus
  into the active panel. Verify the accessible names, selected state and hidden
  panels. Check the narrow layout, a missing or unavailable selection, and
  selection and form state after asynchronous success or failure where
  applicable. For deferred panels, switch away while a request is pending.
- **Evidence.** Use manual browser checks for focus, keyboard interaction,
  responsive layout and usability. Use the [UI Smoke Suite](ui-smoke-suite.md)
  for required Page-load Actions and Render Contracts, [UI Workflow Tests](ui-workflow-tests.md)
  for JavaScript-to-backend wiring, and HTTP integration tests for server-side
  authorization and response contracts.
