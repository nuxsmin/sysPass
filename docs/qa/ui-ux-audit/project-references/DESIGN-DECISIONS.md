# Design decisions and review continuity

Revision: 2026-12-06 (updated following explicit maintainer approval of the MDL input standard). This is a conservative register reconstructed from excerpts; do not infer acceptance or completion from a screenshot submission.

| Area | Status | Decision / follow-up |
|---|---|---|
| Application style | Preference | Minimalism is a differentiator; avoid excessive UI artifacts and duplicated content. |
| Sign-in | Established / preference | Approved logo above form; centered stacked asset supported by repository. Preserve security behavior. Exact size refinements need comparison with latest implementation. |
| Main shell and account details | Preference | Use existing Account details view as a comparison for input styling and density. |
| Configuration icons | Preference | Use MDL icon font instead of Bootstrap icons in configuration surfaces. |
| Application input geometry and focus | Established (approved 2026-12-06); implementation unverified | Preserve original MDL underlined text-field geometry and animated indigo focus underline application-wide. Remove redundant enclosing focus outlines where the component-specific indicator is accessible. Use shared theme/component styling; preserve keyboard focus, validation and justified specialized controls. Supersedes the previous open configuration input geometry decision. |
| Import Accounts | Historical visual concern not reproduced; source/runtime unverified; Detailed captures support preserving the reworked section composition, including the Information report separator. This is positive visual evidence, not independent implementation acceptance. G09 does not establish a new heading defect. | Earlier missing-icon and immediate bottom-rule concern was not reproduced in S142-L/D (G09). Preserve the captured compact leading-icon heading. Verify actual MDL icon font and shared templates. No heading redesign is supported by current visual evidence. |
| Wiki configuration | Requested; unverified | Merge with Accounts configuration; verify routing, settings persistence and permissions.; Batch 09 shows eight tabs and no separate Wiki tab; lower Accounts content is not captured. The requested merge remains unverified. Inspect complete settings, route, authorization and persisted readback before marking implemented (G09, WP-UI-06) |
| Information and Import Accounts | Reported review activity | Reworked screenshots were submitted; full prior acceptance criteria and approval state unavailable. |
| User 2FA status | Established repository description | Dedicated status column; keep administrative properties separate and security actions compact. Verify current code.; S032-L/D shows the dedicated textual 2FA column; S077-L/D and S086-L/D do not. Capture configuration and revision are unknown. Reconcile eligibility, feature policy and current implementation before restoration. Do not duplicate the column (B06A-01, WP-TOTP-02). |
| TOTP self-service | Established repository guidance | Reuse credential proof and recovery-code presentation; operation-specific text, retry, focus, one-time reveal and clearing. |
| Forced TOTP setup | Established repository guidance | Share recovery-code list, preserve script-free response and server-confirmed sign-in continuation. |
| Sign-out | Open historical review | Five-second intermediate redirect was reviewed; final decision not available. Verify current transition before recommending changes. |
| Website | Reported | Showcase default Account details, revised integrations diagrams, production toolbar absent and theme checks reported in prior conversation; not independently verified. |
| Donations | Proposed | Consider public Open Collective link and clearer donor/backer presentation; verify public URL, do not expose dashboard link. |

## Approved input standard — verification boundary
The Users and Accesses search field is the visual reference for the preferred MDL focus treatment. Screenshots of account search, Account Details and General configuration showed an additional enclosing focus outline alongside the underline. The exact CSS cause, implementation and accessibility verification remain outstanding; approval establishes the target, not evidence that it is shipped. See BRAND-IDENTITY.md and UI-UX-REVIEW.md for requirements and verification.

The cumulative review supports static underlined geometry on many comparable controls, including Users and Accesses search and Account Details. Boxed verification-code fields in S033/S034/S037/S042 remain deviations to inspect; different selector dark focus samples require computed-style verification. The earlier enclosing-focus concern is historical, not an application-wide confirmed current defect. Preserve accessible specialized controls and the approved MDL standard (G02, WP-A11Y-01).

## Sources
- Explicit maintainer approval: application-wide MDL input focus standard (Dec 6, 2026).
- Conversation excerpts: Assess brand identity (Nov 21), App review (Nov 22), Define sysPass Design Baseline (Dec 4), Configuration Review Summary (Dec 6), Web review (Nov 27).
- [Brand guide](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/brand-identity.md), [Web UI](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/web-ui.md), [UI inventory](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/ui-interaction-inventory.md).

Before promoting an open or reported item, obtain the full handover, explicit maintainer decision or relevant source/test evidence. Do not treat this register as a task backlog that must all be implemented.
