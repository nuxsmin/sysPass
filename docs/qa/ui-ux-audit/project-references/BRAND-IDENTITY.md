# Brand identity

Status: Established repository guidance and maintainer-approved input styling standard (2026-12-06); verify current assets and implementation before use.

Canonical reference: [Brand identity guide](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/brand-identity.md).

Use approved Logo A v1.0.1 assets. The mark combines an outline lock, radial six-arm asterisk and two-tone sysPass wordmark. Never recreate or decorate it. Select the supplied horizontal, stacked, symbol, reversed or favicon asset appropriate to context. Use the centered stacked asset on sign-in where space permits. Preserve proportions and minimum clear space (24% of symbol width).

## Visual direction
Calm, minimalist, functional, technically precise. Use neutral work surfaces, indigo for primary actions and selected states, and semantic colors for status. Avoid gratuitous decoration, duplicate branding and competing accents. Use theme tokens, not ad hoc colors.

| Primitive | Value |
|---|---|
| Core indigo | #3949AB |
| Heritage indigo | #5C6BC0 |
| Ink | #263544 |
| Slate | #526977 |
| Mist | #E8EAF6 |
| White | #FFFFFF |

Use local fonts and existing icon system; no remote font or CDN dependency. Target WCAG 2.2 AA with tested contrast, visible focus, meaningful names and non-color status cues. Preserve base-URL handling for subpath deployments and asset cache invalidation. Treat reference token values and radii as design guidance; compare actual theme components before imposing new geometry. Application dark-theme targets must not be described as shipped without verification; website theme status is separate.

Conversation preference (Dec 6 configuration review): use existing MDL icon font rather than Bootstrap icons for the application configuration surfaces. Do not extrapolate this to all external website assets without review.

## Application input geometry and focus
Status: Established maintainer-approved standard, 2026-12-06; implementation not yet verified.

- Preserve the original Material Design Lite (MDL) underlined geometry for comparable text fields, including search, numeric and password inputs and textareas where applicable. Use the existing Users and Accesses search field as the visual reference for focus treatment.
- Preserve the MDL animated focus underline using the appropriate theme token (core indigo #3949AB in the reference light theme; 2px focus underline). Respect reduced-motion preferences.
- Do not introduce redundant enclosing focus outlines, borders, shadows or rounded input boxes where an accessible component-specific focus indicator is sufficient. Focus must not cause layout shifts.
- Maintain clear keyboard focus, sufficient contrast, semantic validation messages and distinguishable invalid, read-only and disabled states. Preserve appropriate focus indicators in forced-colors mode. Never globally suppress native outlines or :focus-visible.
- Preserve appropriate focus rings for buttons, links, switches, checkboxes, tabs and other controls. Retain justified specialized control geometry and behavior; assess custom selects and autocomplete controls where the same styling is applicable.
- Implement the standard through shared theme/component styling, not per-screen overrides without documented justification. Apply it consistently across application surfaces and supported themes.

This standard takes precedence over generic geometry and radius guidance for comparable MDL fields. Branding complements MDL's established interaction language rather than replacing it. This is an approved design target, not a claim that the repository already implements it.
