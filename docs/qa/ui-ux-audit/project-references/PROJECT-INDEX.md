# sysPass project knowledge base

Revision: 2026-12-06 | Initial consolidation; conversation-derived details require maintainer validation where marked.

## Purpose and authority
Use the existing ChatGPT Project Master Instructions as the routing layer. These files supplement, not replace, repository guidance. For current behavior inspect the actual revision, configuration and tests; for intended architecture consult accepted ADRs and issue acceptance criteria. For product preferences use explicit maintainer decisions. Flag contradictions rather than silently overriding them. An accepted target is not evidence of deployment.

Status vocabulary: **Established** = explicit project requirement or published repository guidance; **Preference** = explicit design direction; **Proposed** = not yet approved; **Reported** = implementation claimed in a conversation, not independently verified; **Open** = unresolved or awaiting evidence.

## Routing
- BRAND-IDENTITY.md: branding, assets and visual identity.
- UI-UX-REVIEW.md: screenshot review and interactive behavior.
- DESIGN-DECISIONS.md: conversation-derived decisions and open refinements.
- ENGINEERING-STANDARDS.md: application architecture and contribution.
- SOFTWARE-QUALITY.md: testing, action coverage and evidence.
- SECURITY-BASELINE.md: security review and constraints.
- AGENT-PROMPT-STANDARD.md: implementation instructions and handoffs.
- INFRASTRUCTURE.md: distribution, hosting and operations.
- WEBSITE-DOCUMENTATION.md: public communication and documentation.

## Canonical sources
- [Repository index](https://github.com/nuxsmin/sysPass/blob/main/docs/README.md)
- [Contributor and agent guide](https://github.com/nuxsmin/sysPass/blob/main/AGENTS.md)
- [Domain vocabulary](https://github.com/nuxsmin/sysPass/blob/main/CONTEXT.md)
- [Architecture decisions](https://github.com/nuxsmin/sysPass/tree/main/docs/adr)
- [Issue tracker](https://github.com/nuxsmin/sysPass/issues)

## Maintenance
Keep only durable policy here. Keep task status in its own conversation or issue. When repository guidance changes, refresh the corresponding reference, record the inspected commit if available, and remove superseded advice. Never copy transient counts or secrets. This edition uses public main pages retrieved on 2026-12-06; no exact HEAD hash was established. Available conversation context consisted of excerpts, not complete transcripts or original screenshots. No existing project files were returned by the file listing. The contents are an initial baseline, not a fully reconciled historical archive. No repository or Project settings were modified.

Keep cumulative audit evidence and implementation backlog as separate versioned task artifacts; link them from the relevant workstream when approved. Keep review status, implementation approval and verification status distinct. Do not embed transient audit statistics in the knowledge-base policy.
