<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Audit consolidation approval

2026-12-09: maintainer approved the consolidation structure, not every individual implementation candidate. Original matrix and initial backlog are copied unchanged; the historical root draft status is retained. Package-level approvals remain unchanged. Project reference snapshots are provided for scoped reading, not automatic replacements for repository rules.

## Profile duplicate submission

On 2026-12-17, the maintainer deferred the duplicate submission finding in
`WP-A11Y-03-01`. The Profile Create probe dispatched two POSTs when Enter
was pressed again while Save was pending. Remediation and regression
verification belong to a follow-up pass. The finding remains open and the
slice remains partial.

## Group layout and scrolling

On 2026-12-17, the maintainer deferred the remaining checks for
`WP-UI-09-01` after the membership, draft recovery, layout and scrolling
verification. Keyboard focus and dismissal, accessible action names,
measured contrast, forced colors, locale comparisons and long member lists
remain open for a follow-up pass. The slice remains partial.

## Supported XML export versions

On 2026-12-17, the maintainer confirmed support for the current and immediately
previous sysPass versions. For the 4.0 checkout, the XML compatibility audit
therefore covers 4.0 and 3.2.11. Observations from earlier 3.2.x releases remain
historical evidence outside the acceptance scope of `WP-SEC-10-03`.

The maintainer confirmed that the remaining visual and locale checks stay
deferred. The slice remains partial and can be revisited when that follow-up
is selected.

## Accessibility and keyboard follow-up

On 2026-12-17, the maintainer deferred accessibility and keyboard work for
the current pass. Keep the affected criteria open for a follow-up pass,
including the remaining checks in `WP-A11Y-01-01`. Continue functional,
recovery and security checks within the approved scope of each slice.
The next current-pass candidate is `WP-UI-08-01` for account history
restoration and authorization.

## Shared administrative empty pager

On 2026-12-17, the maintainer approved the shared zero-result pager correction
in `WP-UI-03-01`, isolated browser checks of empty, filtered, populated and
failed Presets and Tracks reads, and server-side Presets search denial
verification.

## Read-only flag presentation

On 2026-12-18, the maintainer approved textual stored flag values for View
User, View Profile and View Link (`WP-UI-04-01` through `WP-UI-04-03`).
Edit User and Edit Profile retain their switches. New Link retains the
editable Notify switch. The retired Edit Link route continues to return 404.

The maintainer approved isolated verification with synthetic fixtures,
including View Link checks without public visits. The three slices remain
partial for their outstanding authorization, accessibility and historical
evidence checks.

## Narrow Authorization and Public Link selectors

On 2026-12-18, the maintainer approved a scoped correction for the 320 px
dialog overflow in `WP-A11Y-01-02` and a targeted rebuild of the affected
stylesheet with the existing local tools. Verify Create and Edit Authorization
and New Public Link at 320 and 390 CSS pixels in light and dark mode. Keep
the deferred accessibility checks open.

## New Public Link Account dropdown

On 2026-12-18, the maintainer approved a scoped fix for the overlap between
the open Account dropdown and Notify in `WP-A11Y-01-02`. Recheck the long
French list at 320 and 390 CSS pixels in light and dark mode. Verify the
Create and Edit Authorization dialogs at the same widths and in both themes.

## French Account History status

On 2026-12-18, the maintainer approved changing the French **Removed**
status title in `WP-UI-08-01` from **Supprimer** to **Supprimé** and
verifying it in both themes on the disposable fixture. Accessibility
and keyboard checks remain deferred.

## Account History restore refresh

On 2026-12-18, the maintainer approved preserving the submitted History
filter and page after Restore in `WP-UI-08-01`. The maintainer requested an
isolated browser rerun and an independent read confirming that the selected
revision became the live account.

## Account History Delete refresh

On 2026-12-18, the maintainer approved preserving the last submitted History
filter and page after Delete in `WP-UI-08-01`, with isolated browser
verification and independent readback. Accessibility and keyboard checks
remain deferred.

## Account History pager after deleting the last page

On 2026-12-18, the maintainer approved fixing the History pager when bulk
Delete empties the last page in `WP-UI-08-01`. Keep the submitted filter
applied and show a valid page and range. Verify the fix in the isolated
browser fixture with independent readback. Accessibility and keyboard
checks remain deferred.

## Password reset completion

On 2026-12-18, the maintainer approved the compact authentication layout
for the valid reset form in `WP-UI-07-01`, the targeted stylesheet rebuild
and checks in both themes. The isolated browser and MariaDB fixtures were
also approved for this slice.

## Shared toast placement and dismissal

On 2026-12-18, the maintainer approved moving toasts clear of navigation
at all fixed-header shell widths and enlarging the pointer target for
Close in `WP-UI-02-01`. The desktop extension followed reproduction
at 1025 and 1280 CSS pixels.
The approval includes the targeted CSS build and disposable browser run.
Accessibility and keyboard checks remain deferred.

## Literal zero in account searches

On 2026-12-18, the maintainer approved fixing account searches for the
literal digit `0` and adding permanent regression tests in `WP-UI-03-01`.
The optional wording proposal remains separate.

On 2026-12-18, the maintainer approved disposable MariaDB regression
tests and isolated browser verification for WP-UI-03, including the
fresh vault and the restricted search comparison.

## Tracks Source and action verification

On 2026-12-18, the maintainer approved escaping the Tracks Source column
and adding a focused regression test in `WP-UI-03-01`. The approval also
covers Unlock, cancelling and confirming Clear, and independent readback
on synthetic rows in the disposable browser runner.

## Tracks retention scope

On 2026-12-18, the maintainer excluded deployment-specific Tracks
retention policies and external cleanup schedules from WP-UI-03.
The application’s tracking windows, visibility of older records and
manual Clear action remain in scope.

## Custom field type localization

On 2026-12-18, the maintainer approved localizing known custom field types
in the Item Management grid and the New Field and Edit Field dialogs
for `WP-UI-11-01`. The approval covers translation catalogs, regression
tests and isolated browser verification. Preserve stored values and
numeric identifiers.

## Stacked logo alignment

On 2026-12-18, the maintainer approved matching the reversed wordmark
translation to the primary asset in WP-OPT-01-01, updating cache handling,
adding regression coverage and running isolated browser verification.
Preserve the paths, proportions, colors and light variant.

## Recovery notice navigation

On 2026-12-18, the maintainer approved the in-panel recovery action for
`WP-OPT-05-01` and isolated synthetic browser verification. Preserve the
warning and the existing Open Security action elsewhere. Leave proof lifetime,
remediation eligibility and enrollment status policy unchanged.

On 2026-12-19, the maintainer approved keeping the recovery warning in the
authenticated session until confirmed remediation or session end, including
after proof expiry and rotation. Approval includes tests and disposable
browser probes. Keep proof validity and permissions unchanged. Maintainer
security review is required before merge.

The maintainer also approved correcting the local disable test on
2026-12-19. Assert that code issuance clears acknowledgement, acknowledge
again and verify duplicate-submit prevention in the isolated runner.

## Account and revision metadata

On 2026-12-18, the maintainer approved separate Views and Password
decryptions labels, Account ID and Revision ID labels, and alignment of
historical password expiry with the current account in `WP-OPT-06-01`.
The approval includes isolated synthetic browser verification. Preserve
stored values, counter updates, revision selection and permission checks.

## Metadata follow-up

On 2026-12-19, the maintainer approved the following WP-OPT-06 work.

- **01 · Account and history** — Investigate missing owner, group and password
  dates before proposing any additional display changes.
- **02 · View User** — Show an em dash for empty Email and a successfully read
  empty Used in list. Use **Logins**, **Last login** and **User master password
  updated (UTC)**. Preserve zero, restricted values, errors and Edit behavior.
- **03 · Public links** — Use **Visits (current / limit / lifetime)** in the
  grid. Display an em dash for missing counts and preserve numeric zero in
  the grid and managed details. Preserve counting, renewal and authorization.
- **04 · Configuration** — Use **PHP script owner** with **Unavailable** for
  an empty result and retain demo masking. Use **Failed attempts / limit**,
  **Unavailable** for a missing counter and **Incomplete configuration**
  instead of Active when required metadata is missing. Preserve the limit,
  authentication, expiry and cleanup policies.

Approval includes translations and regression tests for 02–04, the read-only
Python audit helper and isolated synthetic Docker browser checks in both themes
at desktop and narrow widths. Keep changes presentation-only. Extensive locale
and accessibility checks remain deferred.

On 2026-12-19, the maintainer also approved the WP-OPT-06-01 corrections.
Use **Unavailable** for null or empty owner and group names and for null
or zero password dates on both routes. Preserve literal zero names,
positive local timestamps, optional expiry, access checks and stored data.

## Audit toolbar and selection

On 2026-12-19, the maintainer approved WP-OPT-07-01 to remove unused
selection from Event Log and Tracks, clarify the scope of Clear and
suppress the error toast on Cancel. Keep authorization separate for
private review. Preserve event identifiers, descriptions and retention.

On 2026-12-19, the maintainer also approved restoring focus to the
invoking Clear button after pointer cancellation in both grids and
verifying the result in both themes. Authorization remains separate.

## Event Log descriptions

On 2026-12-19, the maintainer approved the WP-OPT-07-01 description
rendering correction, regression tests and isolated browser verification
in light and dark themes. Preserve stored values, raw event identifiers,
demo masking and line layout. Clear authorization remains separate.

## Event Log exception redaction

On 2026-12-19, the maintainer approved storing a NULL description for
new Event Log entries whose source is a Throwable in WP-OPT-07-01.
Preserve historical records and metadata. Approval includes regression
tests and isolated database verification.
