<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Authenticator effective state at migration

This source investigation supports [the migration plan](totp-plugin-retirement.md). It compares immutable local Git objects for Authenticator v2.0.3, v2.1.0 and v2.2.2 and sysPass 3.0.1 and 3.2.11. It does not reconstruct the runtime history of an individual installation, and no historical Web requests were run.

## User state and runtime loading

On `login.finish`, the Authenticator [v2.0.3](https://github.com/sysPass/plugin-Authenticator/blob/37138e0b3af26e7c126de1649028ceb3b897df9b/src/lib/Plugin.php), [v2.1.0](https://github.com/sysPass/plugin-Authenticator/blob/f69efc6aed418c326a75f23defa1063bfcb04511/src/lib/Plugin.php) and [v2.2.2](https://github.com/sysPass/plugin-Authenticator/blob/0749480963ed107ab22da3df34f0533efa9e975e/src/lib/Plugin.php) observers check the current User's data. If data exists and `isTwofaEnabled()` is true, they set the session's authentication-completed flag false and redirect to the challenge; otherwise they set it true. In v2.0.3 the data comes from the plugin-level array; in the later versions `loadData()` fetches the User's row, catches exceptions and reports them. This behavior applies only if the observer was actually attached and the event executed; a flag or row by itself does not prove a prior login was challenged.

Normal enablement requires a valid code, stores `twofaEnabled=true`, and creates recovery codes; normal disablement deletes User data in the inspected [v2.2.2 controller](https://github.com/sysPass/plugin-Authenticator/blob/0749480963ed107ab22da3df34f0533efa9e975e/src/lib/Controllers/AuthenticatorController.php). Do not assume disabled data can never exist, or that an absent row proves no enrollment: legacy blobs, interrupted upgrades and modified installs require the reconciliation rules in the migration plan. A data-load exception also does not prove intentional disablement; migration must fail closed on unreadable data rather than mimic a runtime error path.

## Global state is configuration, not conclusive runtime evidence

The historical sysPass 3.2.11 [PluginManager](https://github.com/sysPass/sysPass/blob/9d0e169d2163897238877fb65130db47fe1ddcfa/lib/SP/Plugin/PluginManager.php) ordinarily loads a discovered plugin when its database `enabled` flag is 1. Missing plugin files prevent discovery; compatibility checking can disable an incompatible plugin; failed loading can prevent observer attachment. The stored `available` flag is updated from discovery and can be stale. These facts mean even `enabled=1` is not proof of an actual past challenge.

There is an additional exceptional path: if the plugin is discovered on disk and its stored `available` value is 0, `loadPlugins()` sets availability to true and calls `load()` independently of the `enabled` test. `initPlugin()` records a disabled plugin but returns true, and `load()` attaches it. Newly discovered plugins are also registered disabled and loaded in that pass. The 3.2.11 [event dispatcher](https://github.com/sysPass/sysPass/blob/9d0e169d2163897238877fb65130db47fe1ddcfa/lib/SP/Core/Events/EventDispatcherBase.php) invokes attached observers by event subscription without checking the database flag there. Thus source inspection indicates that a disabled plugin could receive the login event on an availability transition; this is not evidence that it did so in any particular deployment. The legacy 3.0.1 [manager](https://github.com/sysPass/sysPass/blob/5dcc45032609b7e1682cde7201c02f3ad8aee100/lib/SP/Plugin/PluginManager.php) has a similar load-on-availability path, but its disabled loader does not load the plugin-level data, so outcomes must not be generalized across releases.

## Migration mapping candidate

The accepted decision preserves the plugin's effective enabled state and requires mandatory policy to challenge even inactive preserved enrollments. Use the persisted enabled flag as the intended configured state after validating the plugin identity and source ownership; do not use historical attachment exceptions or `available` as an automatic override. This is a proposed implementation mapping for the accepted decision, not proof of runtime enforcement before cutover:

| Global `enabled` | Authoritative User enrollment | Proposed core outcome with mandatory policy off |
| --- | --- | --- |
| 1 | `twofaEnabled=true`, valid | Preserve enrollment active; require its second factor. |
| 0 | `twofaEnabled=true`, valid | Preserve enrollment inactive; require proof of possession to activate. |
| 0 or 1 | `twofaEnabled=false`, valid | Preserve enrollment inactive; require proof of possession to activate. |
| 0 or 1 | No authoritative enrollment | Do not create an enrollment; apply normal optional/mandatory policy. |
| Missing global record with a validated, genuinely empty legacy inventory | None | Follow the verified no-data migration path; absence alone is not proof that inventory is empty. |
| Missing global state with retained enrollment data, invalid or ambiguous global state, or unreadable/conflicting User source | Any | Stop or use the separately approved operator resolution; do not guess from files or `available`. |

With mandatory policy enabled, the accepted decision requires challenge of preserved inactive enrollments and restricted enrollment for Users without one. Preserve disabled User account status independently. Do not convert an unreadable enrollment into the no-enrollment row. Keep the plugin's global enabled flag separate from the later installation-wide mandatory TOTP policy: one is a migration input and the other is an administration choice.

Test all table rows, both global flags with User active/inactive and missing data, optional and mandatory policy, activation proof, global flag missing or malformed, missing files and stale availability, plugin compatibility and loader failure, plus duplicate/conflicting sources and disabled Users. Include a staged 3.2 upgrade and controlled legacy requests for exceptional loading if preserving historical runtime outcomes is important; the table above intentionally describes target behavior, not proof that source flags uniquely reconstruct past enforcement. Require maintainer review of the mapping and existing accepted ADR before implementation.
