# UI/UX review methodology

Status: Reconstructed working methodology from project instructions and available review excerpts; exact historic master prompt unavailable.

Read [Web interaction guidelines](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/web-ui.md), [Brand identity](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/brand-identity.md), BRAND-IDENTITY.md and DESIGN-DECISIONS.md. Focus on the submitted surface; use comparable existing screens as the baseline.

## Interactive review
1. Identify screen, task, user role and relevant states. Separate visible evidence from assumptions about source or behavior.
2. Evaluate hierarchy, density, whitespace, alignment, typography, controls, iconography, labels, feedback and consistency. Prefer removal of needless artifacts to restyling them.
3. Evaluate navigation, task completion, error recovery, accessibility, responsive behavior and security implications. A screenshot cannot prove keyboard operation, contrast across states, server authorization or persistence.
4. Identify what already works and preserve it. Classify issues as blocking, necessary refinement, optional or no change. Avoid reopening approved decisions absent evidence.
5. Return a clear assessment and prioritized changes. For actionable screenshot follow-ups, provide a self-contained agent-ready prompt following AGENT-PROMPT-STANDARD.md; do not generate a separate YAML report merely for the review unless requested. When no changes are needed, say so.

## Shared patterns
Prefer current shared theme controls and layout over screen-specific widgets. Use the same input geometry, labels, action hierarchy and section treatment for comparable screens. Minimize redundant containers, borders, badges, helper labels and repeated icons; do not remove useful separation or accessibility cues indiscriminately. Keep status distinct from actions; compact tables should accommodate long localized values and multiple properties.

Use the repository's existing fragment navigation and local panel updates. Preserve draft state and focus where safe; handle pending, confirmed, failed and stale responses. Tabs require accessible keyboard operation and selected/hidden states. Avoid full-page reloads for local changes unless the existing security or shell transition requires them.

## Mandatory input styling review
Apply the maintainer-approved MDL input standard (2026-12-06) in BRAND-IDENTITY.md and DESIGN-DECISIONS.md. Compare comparable fields against the Users and Accesses search field as the focus reference. Check original underlined geometry, animated theme-token indigo focus underline, stable dimensions and absence of redundant enclosing focus outlines or shadows. Treat deviations as necessary shared-component refinements unless a specialized control or accessibility need justifies a different treatment. Preserve validation, keyboard focus and focus rings for other control types; never recommend globally disabling focus indicators. Inspect computed styles and the actual CSS cascade before attributing a regression to a specific selector.

## Verification
Compare with named shared reference at desktop and narrow viewport; exercise keyboard, focus, validation, zoom and localized/long content. Check async reinsertion and duplicate submission, failures, permissions and sensitive flows where applicable. Require browser evidence and relevant regression tests, not screenshot-only claims. Do not use real credentials in artifacts.

For input styling changes, exercise mouse, keyboard and programmatic focus/autofocus, Tab and Shift+Tab, empty/populated, valid/invalid and read-only/disabled states, dynamic fragment initialization, supported themes, forced colors and reduced motion. Verify indicator visibility and contrast, no layout shift, and preservation of behavior. Capture before-and-after browser evidence for the affected surfaces and the reference field; run relevant regression tests and report actual outcomes. Distinguish approved design from verified implementation.

During cumulative consolidation, distinguish affected observations, positive comparisons, historical candidates and contract uncertainties. Screenshot disposition is immutable historical evidence unless a documented correction is approved. Implementation priority and runtime verification are separate. Initial-viewport clipping requires scroll-end reproduction before a reachability defect is asserted. Redaction masks are not measurements of hidden elements. Preserve approved design targets without treating static comparisons as runtime verification.
