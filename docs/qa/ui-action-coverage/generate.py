# Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
"""Validate and regenerate the checked-in assessment using Python's standard library."""

import argparse
import csv
import hashlib
import io
import json
import re
from collections import Counter, defaultdict
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
COPYRIGHT = '<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->'
STATUSES = ('covered', 'partial', 'execution_only', 'missing', 'undefined',
            'blocked', 'excluded', 'not_applicable', 'unknown')


def require(condition, message):
    if not condition:
        raise ValueError(message)


def validate_schema(value, schema, path='$'):
    """Evaluate the Draft 2020-12 keywords used by the bundled schema."""
    supported = {'$schema', '$id', 'title', 'description', 'type', 'enum', 'pattern',
                 'properties', 'required', 'additionalProperties', 'items', 'anyOf'}
    require(not (schema.keys() - supported), f'{path} uses unsupported schema keywords')
    if 'anyOf' in schema:
        for choice in schema['anyOf']:
            try:
                validate_schema(value, choice, path)
                break
            except ValueError:
                continue
        else:
            raise ValueError(f'{path} matches no schema alternative')
    if 'type' in schema:
        kinds = {'object': dict, 'array': list, 'string': str, 'boolean': bool,
                 'integer': int, 'null': type(None)}
        accepted = schema['type']
        accepted = [accepted] if isinstance(accepted, str) else accepted
        require(type(value) in [kinds[t] for t in accepted], f'{path} has invalid type')
    if 'enum' in schema:
        require(value in schema['enum'], f'{path} has invalid enum value')
    if 'pattern' in schema and isinstance(value, str):
        require(re.search(schema['pattern'], value), f'{path} has invalid format')
    if isinstance(value, dict):
        props = schema.get('properties', {})
        require(set(schema.get('required', [])) <= value.keys(), f'{path} has missing fields')
        if schema.get('additionalProperties') is False:
            require(value.keys() <= props.keys(), f'{path} has unexpected fields')
        for key in props.keys() & value.keys():
            validate_schema(value[key], props[key], f'{path}.{key}')
    if 'items' in schema and isinstance(value, list):
        for index, item in enumerate(value):
            validate_schema(item, schema['items'], f'{path}[{index}]')


def validate(matrix):
    tables = {}
    all_ids = {matrix['metadata']['id']}
    for key, rows in matrix.items():
        if not isinstance(rows, list):
            continue
        tables[key] = {}
        for row in rows:
            identifier = row['id']
            require(identifier not in all_ids, f'Duplicate ID {identifier}')
            all_ids.add(identifier)
            tables[key][identifier] = row

    references = {'interaction_id': 'interactions', 'interaction_ids': 'interactions',
                  'parent_inventory_id': 'interactions', 'binding_id': 'bindings',
                  'binding_ids': 'bindings', 'backend_action_id': 'backend_actions',
                  'backend_action_ids': 'backend_actions', 'scenario_id': 'scenarios',
                  'requirement_ids': 'verification_requirements', 'test_id': 'tests',
                  'test_ids': 'tests', 'evidence_ids': 'evidence', 'gap_ids': 'gaps',
                  'blocking_ids': 'blockers', 'run_id': 'runs', 'run_ids': 'runs'}
    for collection in tables.values():
        for row in collection.values():
            for field, target in references.items():
                value = row.get(field)
                if value is None:
                    continue
                values = value if isinstance(value, list) else [value]
                require(len(values) == len(set(values)), f'{row["id"]} repeats {field}')
                require(set(values) <= tables[target].keys(), f'{row["id"]} has invalid {field}')
            sources = row.get('sources', []) + [row.get(key) for key in ('source', 'locator')]
            for source in filter(None, sources):
                file = ROOT / source['path']
                require(file.is_file() and file.resolve().is_relative_to(ROOT), f'Invalid source {file}')
                if source['line'] is not None:
                    require(0 < source['line'] <= len(file.read_bytes().splitlines()), f'Invalid line in {file}')

    inventory = matrix['metadata']['baseline_inventory']
    source_bytes = (ROOT / inventory['path']).read_bytes()
    require(hashlib.sha256(source_bytes).hexdigest() == inventory['sha256'], 'Baseline inventory changed')
    original_ids = set(re.findall(r'^\| (UI-[A-Z0-9-]+) \|', source_bytes.decode(), re.M))
    retained = {i['parent_inventory_id'] for i in tables['interactions'].values() if i['parent_inventory_id']}
    require(original_ids == retained, 'Original interaction IDs differ from inventory')
    for binding in tables['bindings'].values():
        interaction = tables['interactions'][binding['interaction_id']]
        require(binding['id'] in interaction['binding_ids'], f'Unowned binding {binding["id"]}')
        observation = binding.get('runtime_observation')
        if observation:
            require(binding['observed_at_runtime'] is True and observation['contexts']
                    and observation['count'] > 0
                    and tables['runs'].get(observation['run_id'], {}).get('status') == 'passed',
                    f'Invalid runtime observation {binding["id"]}')
        if binding['observed_at_runtime'] is True:
            require(observation, f'Runtime observation lacks provenance {binding["id"]}')
    for interaction in tables['interactions'].values():
        require(interaction['binding_ids'] or interaction['kind'] == 'retired',
                f'Interaction lacks bindings {interaction["id"]}')
        require(all(tables['bindings'][b]['interaction_id'] == interaction['id']
                    for b in interaction['binding_ids']), f'Unrelated binding {interaction["id"]}')
    for scenario in tables['scenarios'].values():
        if scenario['binding_id']:
            binding = tables['bindings'][scenario['binding_id']]
            require(binding['interaction_id'] == scenario['interaction_id'], 'Inconsistent scenario owner')
            if scenario['backend_action_id']:
                require(scenario['backend_action_id'] in binding['backend_action_ids'], 'Unrelated scenario action')
    keys = set()
    for q in tables['verification_requirements'].values():
        qid = q['id']
        key = (q['scenario_id'], q['layer'], q['assertion'])
        require(key not in keys, f'Duplicate requirement {qid}')
        keys.add(key)
        scenario = tables['scenarios'][q['scenario_id']]
        status = q['assessment_status']
        require(q['applicability'] == scenario['applicability'], f'Inconsistent applicability {qid}')
        if q['applicability'] in ('excluded', 'not_applicable'):
            require(status == q['applicability'] and scenario['rationale'], f'Invalid applicability {qid}')
        require(status not in ('excluded', 'not_applicable') or q['applicability'] == status,
                f'Invalid assessment/applicability combination {qid}')
        require(status not in ('covered', 'partial') or q['applicability'] == 'applicable',
                f'Coverage assigned to uncertain or excluded scenario {qid}')
        if status == 'excluded':
            require(any(e['binding_id'] == scenario['binding_id'] and q['layer'] in e['layers']
                        and e['authority'] == 'docs/adr/0012-ui-interaction-coverage.md'
                        for e in tables['exclusions'].values()), f'Exclusion lacks authority {qid}')
        evidence = [tables['evidence'][key] for key in q['evidence_ids']]
        require(all(qid in e['requirement_ids'] for e in evidence), f'Missing evidence backlink {qid}')
        require(all(qid in tables['tests'][tid]['requirement_ids'] for tid in q['test_ids']),
                f'Missing test backlink {qid}')
        require(all(e['test_id'] in q['test_ids'] for e in evidence if e['test_id']), f'Unrelated evidence {qid}')
        assessment_commit = q.get('assessment_commit', matrix['metadata']['commit'])
        current = [e for e in evidence if e['commit'] == assessment_commit]
        if status in ('covered', 'partial', 'execution_only'):
            require(q['test_ids'] and any(e['type'] == 'source_inspection' and e['assertion_status']
                                          for e in current), f'Assertion evidence missing for {qid}')
        if status == 'missing':
            require(any(e['type'] == 'source_inspection' and e['assertion_status'] == 'scope_reviewed'
                        for e in current), f'Missing assessment lacks a documented source review {qid}')
        if q['execution_status'] == 'passed':
            require(any(e['type'] in ('local_test_execution', 'ci_test_execution')
                        and e['run_id']
                        and tables['runs'][e['run_id']]['commit'] == assessment_commit
                        and (
                            (tables['runs'][e['run_id']]['status'] == 'passed'
                             and tables['runs'][e['run_id']]['exit_code'] == 0)
                            or (e.get('case_execution_status') == 'passed' and e.get('case_titles')
                                and tables['runs'][e['run_id']].get('case_artifact_sha256',
                                    tables['runs'][e['run_id']].get('artifact_sha256')))
                        ) for e in current),
                    f'Passing execution lacks current evidence {qid}')
        require(all(qid in tables['gaps'][g]['requirement_ids'] for g in q['gap_ids']), f'Unrelated gap {qid}')
        require(bool(q['gap_ids']) == (status not in ('covered', 'excluded', 'not_applicable')),
                f'Inconsistent gap status {qid}')
    for key, reverse in [('tests', 'test_ids'), ('evidence', 'evidence_ids'), ('gaps', 'gap_ids')]:
        for row in tables[key].values():
            for qid in row['requirement_ids']:
                require(row['id'] in tables['verification_requirements'][qid][reverse],
                        f'Missing requirement backlink {row["id"]}')
    for record in tables['evidence'].values():
        if record['type'] in ('local_test_execution', 'ci_test_execution'):
            require(record['run_id'] and record['test_id'], f'Unbound execution {record["id"]}')
            if record.get('case_execution_status'):
                require(record['case_execution_status'] in ('passed', 'failed', 'skipped')
                        and record.get('case_titles'), f'Invalid case evidence {record["id"]}')
        if record['type'] == 'historical_reference':
            require(not record['run_id'], f'Historical evidence has a current run {record["id"]}')
    for run in tables['runs'].values():
        if run['status'] == 'passed':
            require(run['exit_code'] == 0 and run['counts'] and run['counts']['failed'] == 0,
                    f'Inconsistent passing run {run["id"]}')
            require(run['counts']['passed'] > 0, f'Passing run has no passing cases {run["id"]}')
        if run['counts']:
            require(all(run['counts'][name] >= 0 for name in ('passed', 'failed', 'skipped')),
                    f'Invalid run counts {run["id"]}')
        for key in ('artifact_sha256', 'case_artifact_sha256', 'inventory_sha256'):
            if key in run:
                require(re.fullmatch('[a-f0-9]{64}', run[key]), f'Invalid artifact hash {run["id"]}')
        for field in ('artifact', 'case_artifact'):
            if not (run.get(field) and run.get(field + '_sha256')):
                continue
            file = ROOT / run[field]
            require(file.resolve().is_relative_to(ROOT), f'Invalid artifact path {run["id"]}')
            if file.is_file():
                require(hashlib.sha256(file.read_bytes()).hexdigest() == run[field + '_sha256'],
                        f'Retained artifact changed {run["id"]}')
    return tables


def rows_for(tables):
    interactions = tables['interactions']
    bindings = tables['bindings']
    by_action = defaultdict(list)
    for binding in bindings.values():
        for action in binding['backend_action_ids']:
            by_action[action].append(binding)
    for q in tables['verification_requirements'].values():
        scenario = tables['scenarios'][q['scenario_id']]
        binding = bindings.get(scenario['binding_id'])
        related = [binding] if binding else by_action[scenario['backend_action_id']]
        owners = [interactions[b['interaction_id']] for b in related]
        priority = min((i['priority'] for i in owners if i['priority']), default=None)
        yield {
            'interaction_id': binding['interaction_id'] if binding else None,
            'binding_id': scenario['binding_id'],
            'backend_action_id': scenario['backend_action_id'],
            'scenario_id': scenario['id'],
            'requirement_id': q['id'],
            'module': '/'.join(sorted({i['module'] for i in owners})),
            'scenario_type': scenario['category'],
            'testing_layer': q['layer'],
            'applicability': q['applicability'],
            'priority': priority,
            'assessment_status': q['assessment_status'],
            'execution_status': q['execution_status'],
            'test_ids': ' '.join(q['test_ids']),
            'evidence_ids': ' '.join(q['evidence_ids']),
            'gap_ids': ' '.join(q['gap_ids']),
            'related_interaction_ids': ' '.join(sorted({i['id'] for i in owners})),
            'related_binding_ids': ' '.join(sorted({b['id'] for b in related})),
        }, related


def table(headers, rows):
    def cell(value):
        return str(value if value is not None else '—').replace('|', '&#124;').replace('\n', ' ')
    return '\n'.join('| ' + ' | '.join(map(cell, row)) + ' |'
                     for row in [headers, ['---'] * len(headers), *rows])


def count_metric(label, rows, executed=False):
    counts = Counter(row['assessment_status'] for row in rows)
    denominator = len(rows) - counts['excluded'] - counts['not_applicable']
    numerator = sum(r['assessment_status'] == 'covered' and
                    (not executed or r['execution_status'] == 'passed') for r in rows)
    return [label, numerator, denominator, f'{100 * numerator / denominator:.1f}%' if denominator else None,
            *(counts[s] for s in STATUSES)]


def coverage_label(rows):
    statuses = {r['assessment_status'] for r in rows} - {'not_applicable', 'excluded'}
    if not statuses:
        return 'excluded' if any(r['assessment_status'] == 'excluded' for r in rows) else 'not_applicable'
    if len(statuses) == 1:
        return next(iter(statuses))
    return 'partial' if statuses & {'covered', 'partial'} else ' / '.join(sorted(statuses))


def source_link(source):
    return f'[{source["path"]}:{source["line"]}](../../../{source["path"]}#L{source["line"]})'


def render_matrix(matrix, tables, pairs):
    meta = matrix['metadata']
    flat = [r for r, _ in pairs]
    by_binding = defaultdict(list)
    for row, related in pairs:
        for binding in related:
            by_binding[binding['id']].append(row)
    original = sum(i['original'] is not None for i in matrix['interactions'])
    resolved = sum(a['controller'] is not None for a in matrix['backend_actions'])
    discovery = tables['runs']['RUN-UI-DISCOVERY']
    discovery_text = (f'Current discovery passed. {discovery["notes"]}' if discovery['status'] == 'passed'
                      else 'Current runtime observation remains unavailable.')
    parts = [COPYRIGHT, '# UI Action Coverage Matrix',
             f'Checkout `{meta["branch"]}` at `{meta["commit"]}`, assessed {meta["assessed_at"]}.',
             f'Baseline status `{", ".join(meta["working_tree_status"])}`. {meta["local_changes"]}',
             '## Executive summary',
             f'{original} original inventory entries, {len(matrix["interactions"]) - original} additional entries, '
             f'{len(matrix["bindings"])} binding records and {resolved} resolved controller mappings '
             f'out of {len(matrix["backend_actions"])} action records.',
             f'{len(matrix["scenarios"])} scenarios, {len(flat)} verification requirements and '
             f'{len(matrix["tests"])} assertion-mapped test cases.',
             '**PHP integration sufficiency is not demonstrated.** Reviewed tests give scoped evidence for successful writes, '
             'validation and denial. Inspect the MariaDB results separately from the missing, partial and undefined requirements.',
             '**Browser and JavaScript coverage is incomplete.** Reviewed browser tests assert selected actual bindings and '
             'independent reads. Intercepted responses demonstrate client behavior. ' + discovery_text,
             '## Scope and method', meta['scope'],
             'ADR-0012 assigns wire dispatch and UI response to browser workflow tests. ADR-0009 page load provides rendering evidence. '
             'Authorization stays at the backend. Backend requirements apply once per action and appear on all associated binding rows. '
             'The baseline is authoritative for historical wording and priorities, and the JSON retains it separately.',
             'The dispatcher accepts GET and POST and resolves an action controller from the route. The mapped method denotes the UI request. '
             'The ActionResponse JSON envelope includes status, description and data. HTML and callback responses have different contracts. '
             'Client request handling normalizes envelope status before handler callbacks. Inspect the dispatcher and response sources for details. '
             '[Bootstrap](../../../app/modules/web/Bootstrap.php), [ActionResponse](../../../lib/SP/Domain/Common/Dtos/ActionResponse.php), '
             '[request handling](../../../public/js/app-requests.js).',
             'PHPUnit selects the modules and core suites. CI integration depends on the repository integration switch. '
             'Browser workflow uses the explicit WIRING and WRITE selections and a separate reporting-only switch. '
             'A spec name containing `write` does not establish selection. '
             '[PHPUnit](../../../tests/phpunit.xml), [CI](../../../.github/workflows/feature.yaml), '
             '[Playwright selection](../../../tests/ui/src/tiers.mjs), [workflow CI](../../../.github/workflows/ui-workflow-tests.yml).',
             'Invalid input, required fields, boundaries, conflicts, stale state, configuration, infrastructure, transport, warning, '
             'cancellation and follow-up failures need action-specific review. Broad rejection rows group these where the contract or '
             'fixture audit remains unfinished. Unknown entries remain in denominators.',
             '## Coverage metrics',
             'Requirement denominators include all applicable and undetermined candidates in the named group, including unknown and blocked. '
             'Explicit exclusions and justified not-applicable entries are counted separately. Numerators count covered requirements, '
             'with current passing evidence additionally required for the execution row. This measures the catalogued scope.',
             ]
    groups = [('All requirements', flat), ('Execution-verified requirements', flat)]
    for field in ('module', 'priority', 'testing_layer', 'scenario_type'):
        for value in sorted({r[field] for r in flat}, key=lambda v: v or ''):
            groups.append((f'{field} / {value or "unassigned"}', [r for r in flat if r[field] == value]))
    for layer in ('php_http', 'browser_wiring'):
        for scenario in ('success', 'rejection'):
            groups.append((f'{layer} / {scenario}', [r for r in flat if r['testing_layer'] == layer and r['scenario_type'] == scenario]))
    parts.append(table(['Metric', 'Numerator', 'Denominator', 'Rate', *STATUSES],
                       [count_metric(label, rows, label.startswith('Execution')) for label, rows in groups]))
    parts.extend(['## Execution status by testing layer',
                  'A case result establishes execution of the mapped test. Structural status records the strength of its assertions.',
                  table(['Layer', 'Passed', 'Failed', 'Skipped', 'Blocked', 'Not run', 'Unknown'], [
                      [layer, *(sum(r['testing_layer'] == layer and r['execution_status'] == status for r in flat)
                                for status in ('passed', 'failed', 'skipped', 'blocked', 'not_run', 'unknown'))]
                      for layer in sorted({r['testing_layer'] for r in flat})])])
    bindings = matrix['bindings']
    runtime = sum(b['observed_at_runtime'] is True for b in bindings)
    traceable = sum(all(tables['backend_actions'][a]['controller'] for a in b['backend_action_ids'])
                    for b in bindings if b['backend_action_ids'])
    traced_scope = sum(bool(b['backend_action_ids']) for b in bindings)
    full = sum(coverage_label(by_binding[b['id']]) == 'covered' for b in bindings)
    user_bindings = sum(tables['interactions'][b['interaction_id']]['kind'] != 'background' for b in bindings)
    parts.extend([table(['Discovery/traceability metric', 'Numerator', 'Denominator', 'Denominator definition'], [
        ['Original IDs reconciled or carried forward', original, original, 'IDs in original inventory'],
        ['New static entries', len(matrix['interactions']) - original, None, 'Total discoverable actions is unknown'],
        ['Runtime observation', runtime, user_bindings, 'Catalogued non-background bindings conservatively matched by runtime selectors'],
        ['Controller traceability', traceable, traced_scope, 'Catalogued bindings assigned a candidate backend action'],
        ['Full contract', full, len(bindings), 'Catalogued bindings including excluded/background scope'],
    ]), '## Interaction matrix'])
    items = []
    for interaction in matrix['interactions']:
        for bid in interaction['binding_ids'] or [None]:
            binding = tables['bindings'].get(bid)
            entries = by_binding[bid]
            outcomes = []
            for layer, category in [('php', 'success'), ('php', 'failure'), ('ui', 'success'), ('ui', 'failure')]:
                outcomes.append(coverage_label([r for r in entries
                    if ('php' if r['testing_layer'].startswith('php') else 'ui') == layer
                    and (r['scenario_type'] in ('success', 'persistence', 'read_back', 'client_success')) == (category == 'success')]))
            items.append([interaction['id'], interaction['module'],
                f'{bid} · {binding["trigger"]}' if binding else 'Retired',
                ', '.join(binding['backend_action_ids']) if binding else None, *outcomes,
                coverage_label(entries), interaction['priority'], ' '.join(x['gap_ids'] for x in entries if x['gap_ids'])])
    parts.append(table(['Interaction ID', 'Module', 'Binding', 'Backend action', 'PHP success',
                        'PHP failure', 'UI success', 'UI failure', 'Overall', 'Priority', 'Gap IDs'], items))
    parts.extend(['## Assertion evidence', table(['Test ID', 'Source', 'Selection', 'Actual assertions'], [
        (t['id'], source_link(t['locator']), t['selection'], t['assertions']) for t in matrix['tests']]),
        '## Execution', table(['Run', 'Command', 'Status', 'Exit', 'Counts', 'Retained artifact', 'Notes'], [
            (r.get('external_run_id', r['id']), '`'+r['command']+'`', r['status'], r['exit_code'],
             r['counts'], r['artifact'], r['notes']) for r in matrix['runs']]),
        '## Blockers and limits', '\n'.join(f'- **{b["id"]}** {b["description"]}' for b in matrix['blockers']),
        'The audit classifies the catalogued requirements. Full action discovery and mapping across all controller, repository, domain and Playwright tests remain bounded by the reviewed sources and fixtures. '
        'Some trigger splits retain grouped historical wording and require field-level source '
        'verification. Undefined outcomes need contract decisions. Browser scope exclusions are limited to the ADR-defined layers. '
        'Runtime matching is conservative. Test outcomes and fixture roles do not resolve unobserved controls, '
        'additional configuration states or the remaining assertion audit.',
        'The PHP audit includes a literal route and assertion pass across stub-backed Web test files. '
        'Reviewed BodyChecker cases credit response content only. Mapped live database tests separately identify independent read-backs. '
        'A passing suite does not fill a requirement with no mapped assertion.',
        '## Follow-up priorities',
        'P0 work focuses on account edit and delete. Resolve the transport and warning contracts still marked undefined, '
        'then verify each applicable confirmation and binding in its own context. For P1, review stored-state preservation '
        'after real server rejection and independent read-back for critical writes. Keep authorization checks at the backend '
        'and preserve the ADR exclusions for credential and configuration-dependent browser cases.',
        '## Reproduction',
        '```sh\npython3 docs/qa/ui-action-coverage/generate.py\n'
        'python3 docs/qa/ui-action-coverage/generate.py --check\n```',
        'The generator uses Python 3.9 or newer and the standard library. The JSON is the editable assessment. '
        'The schema and semantic checks validate it before any report is written. '
        'The baseline hash guards against silently comparing with a different inventory revision.',
        'See [backlog](backlog.md) for scenario-level gaps and [reconciliation](reconciliation.md) for inventory differences.'])
    return '\n\n'.join(parts) + '\n'


def render_backlog(matrix, tables, pairs):
    by_req = {r['requirement_id']: (r, related) for r, related in pairs}
    tasks = []
    grouped = defaultdict(list)
    for gap in matrix['gaps']:
        row, _ = by_req[gap['requirement_ids'][0]]
        owner = row['binding_id'] or row['backend_action_id'] or gap['id']
        grouped[(owner, row['testing_layer'], gap['category'])].append(gap)
    for (owner, layer, category), gaps in grouped.items():
        requirement_ids = sorted({q for gap in gaps for q in gap['requirement_ids']})
        related_rows = [by_req[qid] for qid in requirement_ids]
        rows = [r for r, _ in related_rows]
        bindings = {b['id']: b for _, items in related_rows for b in items}
        actions = {id_: tables['backend_actions'][id_]
                   for id_ in sorted({r['backend_action_id'] for r in rows if r['backend_action_id']})}
        evidence = sorted({e for r in rows for e in r['evidence_ids'].split()})
        test_files = sorted({tables['tests'][t]['locator']['path'] for r in rows for t in r['test_ids'].split()})
        prod = {s['path'] for b in bindings.values() for s in b['sources']
                if s['path'].startswith(('public/', 'app/', 'lib/'))}
        prod.update(a['source']['path'] for a in actions.values() if a['source'])
        pending_audit = any(r['assessment_status'] == 'unknown' for r in rows)
        approach = 'Inspect the cited binding and existing assertions before adding coverage.' if pending_audit else 'Resolve the exact missing evidence described for this scenario.'
        if category == 'resolve_undefined_contract':
            approach = 'Confirm intended feedback and resulting state with a maintainer before writing a test.'
        descriptions = list(dict.fromkeys(gap['description'] for gap in gaps))
        scenarios = ', '.join(sorted({r['scenario_type'].replace('_', ' ') for r in rows}))
        task_id = f'TASK-{owner}-{layer}-{category}'.upper().replace('_', '-')
        tasks.append(dict(id=task_id, category=category,
                          title=f'{scenarios.capitalize()} for {next(iter(actions.values()))["route"] if actions else owner}',
                          description=' '.join(descriptions),
                          priority=min((r['priority'] for r in rows if r['priority']), default=None),
                          remediation_priority='security_review' if any(gap['security'] for gap in gaps) else 'functional',
                          interaction_ids=sorted({b['interaction_id'] for b in bindings.values()}),
                          binding_ids=sorted(bindings), backend_action_ids=sorted(actions),
                          scenario_ids=sorted({r['scenario_id'] for r in rows}),
                          requirement_ids=requirement_ids, gap_ids=[gap['id'] for gap in gaps],
                          existing_evidence=evidence, missing=' '.join(descriptions), approach=approach,
                          testing_layer=layer, module=rows[0]['module'], production_files=sorted(prod),
                          existing_test_files=test_files,
                          fixtures=['Disposable synthetic state and authorized fixture role'] if layer in ('php_db','browser_wiring','browser_write') else [],
                          dependencies=[], blockers=sorted({b for gap in gaps for b in gap['blocking_ids']}),
                          acceptance_criteria=[*descriptions, 'Record inspectable assertion evidence against each requirement ID.'],
                          verification_commands=['npm run test:js'] if layer == 'javascript' else [],
                          status='needs_audit' if pending_audit else 'open'))
    for blocker in matrix['blockers']:
        tasks.append(dict(id='TASK-'+blocker['id'], category='resolve_environment_blocker',
            title=blocker['description'], description=blocker['description'], priority=None,
            remediation_priority='dependency', interaction_ids=[], binding_ids=[], backend_action_ids=[],
            scenario_ids=[], requirement_ids=[], gap_ids=[], existing_evidence=[], missing=blocker['description'],
            approach='Arrange the documented isolated fixture or runner, then retain current run evidence.',
            testing_layer='environment', module='shared', production_files=[], existing_test_files=[],
            fixtures=['Isolated synthetic fixtures'], dependencies=[], blockers=[blocker['id']],
            acceptance_criteria=['The approved run completes and the sanitized result is recorded against the assessed commit.'],
            verification_commands=[tables['runs'][r]['command'] for r in blocker['run_ids']], status='open'))
    tasks.sort(key=lambda t: (t['priority'] or 'P9', t['remediation_priority'] != 'security_review',
                              not bool(t['blockers']), t['testing_layer'], t['module'], t['id']))
    md = [COPYRIGHT, '# UI Action Coverage Follow-up',
          'Unknown results require an assertion audit before test implementation. Existing tests may close these tasks without a new test. '
          'Each backend requirement is shared across its UI bindings. Priorities reproduce the original ADR inventory where assigned.']
    groups = defaultdict(list)
    for t in tasks:
        groups[(t['priority'] or 'Unassigned', t['remediation_priority'], t['testing_layer'], t['module'])].append(t)
    for group, members in groups.items():
        md.append('## ' + ' / '.join(group))
        for t in members:
            md.append(f'### {t["id"]} · {t["title"]}\n\n{t["approach"]}\n\n'
                      f'{t["description"]}\n\n'
                      f'- Category and status — `{t["category"]}`, `{t["status"]}`\n'
                      f'- Scope — {", ".join(t["binding_ids"]) or "environment"}\n'
                      f'- Traceability — {", ".join(t["requirement_ids"] + t["gap_ids"]) or "—"}\n'
                      f'- Sources — {", ".join(t["production_files"] + t["existing_test_files"]) or "—"}\n'
                      f'- Blockers — {", ".join(t["blockers"]) or "—"}\n'
                      f'- Acceptance — {" ".join(t["acceptance_criteria"])}')
    return tasks, '\n\n'.join(md) + '\n'


def render_reconciliation(matrix):
    rows = [(r['id'], r['classification'], ', '.join(r['interaction_ids']), r['detail'],
             ' '.join(source_link(s) for s in r['sources'])) for r in matrix['reconciliation']]
    discovery = next(r for r in matrix['runs'] if r['id'] == 'RUN-UI-DISCOVERY')
    result = ('Current observations and unmatched dispatch candidates are recorded below.'
              if discovery['status'] == 'passed' else 'A current discovery run is unavailable.')
    return '\n\n'.join([COPYRIGHT, '# Inventory Reconciliation',
        'Original IDs, classifications and priorities are retained in the canonical JSON. Candidate splits preserve the original family. '
        'Discovery source navigates representative admin and restricted pages, then captures target attributes. '
        + result + ' Historical run IDs are recorded separately.',
        table(['ID', 'Classification', 'Interaction', 'Finding', 'Source'], rows),
        '## Controller catalog outside current binding mappings',
        'These controller names remain reachability candidates. Some are internal, follow-up or direct-entry actions. '
        'Unclassified routes are kept outside the UI-action denominator.',
        table(['Route', 'Classification', 'Evidence'], [
            (r['route'], r['classification'], source_link(r['source'])) for r in matrix['unmapped_routes']])]) + '\n'


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--check', action='store_true', help='Verify generated reports match the dataset')
    args = parser.parse_args()
    matrix = json.loads((HERE / 'matrix.json').read_text())
    schema = json.loads((HERE / 'matrix.schema.json').read_text())
    validate_schema(matrix, schema)
    tables = validate(matrix)
    pairs = list(rows_for(tables))
    flat = [row for row, _ in pairs]
    buffer = io.StringIO(newline='')
    writer = csv.DictWriter(buffer, fieldnames=list(flat[0]), lineterminator='\n')
    writer.writeheader()
    writer.writerows(flat)
    tasks, markdown = render_backlog(matrix, tables, pairs)
    outputs = {'matrix.md': render_matrix(matrix, tables, pairs), 'matrix.csv': buffer.getvalue(),
               'backlog.json': json.dumps(tasks, ensure_ascii=False, indent=2) + '\n',
               'backlog.md': markdown, 'reconciliation.md': render_reconciliation(matrix)}
    for path, content in outputs.items():
        file = HERE / path
        if args.check:
            require(file.read_bytes() == content.encode(), f'{path} differs from generated content')
        else:
            file.write_text(content)
    print(f'Validated {len(flat)} requirements and generated/checked {len(outputs)} reports.')


if __name__ == '__main__':
    try:
        main()
    except (ValueError, KeyError, OSError, TypeError) as error:
        raise SystemExit(str(error))
