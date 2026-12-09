#!/usr/bin/env python3
"""Read-only bounded context extraction for the consolidated sysPass audit (stdlib)."""
import argparse
import json
from pathlib import Path
import sys

TERMINAL = {'verified', 'no_change_verified'}

def unique(rows):
    out = {r['id']: r for r in rows}
    if len(out) != len(rows):
        raise ValueError('duplicate IDs')
    return out

def load(data):
    b = json.loads((data / 'syspass-ui-implementation-backlog.json').read_text())
    name = b['matrix_file']
    if Path(name).name != name:
        raise ValueError('matrix_file must be a basename')
    m = json.loads((data / name).read_text())
    return b, m, unique(b['work_packages']), unique(m['findings']), unique(m['screenshots'])

def done(p):
    return (p.get('execution_status') in TERMINAL and bool(p.get('implementation_evidence'))
            and all(s.get('status') in TERMINAL for s in p['session_slices'])
            and not p.get('outstanding_blockers'))

def dependencies(p, packages):
    return [d for d in p['dependencies'] if not done(packages[d])]

def selection(p, args):
    f = args.findings if args.findings is not None else p['verification_requirements']['finding_ids']
    s = args.screens if args.screens is not None else p['verification_requirements']['screenshot_ids']
    if not set(f) <= set(p['verification_requirements']['finding_ids']) or not set(s) <= set(p['verification_requirements']['screenshot_ids']):
        raise ValueError('requested evidence outside package')
    return f, s

def requirements(fids, sids, findings, screenshots):
    for fid in fids:
        f = findings[fid]
        for i, t in enumerate(f['verification_requirements']):
            yield {'id': f'finding:{fid}/verification_requirements/{i}', 'text': t}
        for key in ('comparison_evidence', 'cross_batch_evidence'):
            for i, e in enumerate(f.get(key, [])):
                if 'verification' in e:
                    yield {'id': f'finding:{fid}/{key}/{i}/verification', 'text': e['verification']}
    for sid in sids:
        for i, t in enumerate(screenshots[sid]['verification_requirements']):
            yield {'id': f'screenshot:{sid}/verification_requirements/{i}', 'text': t}

def validate(b, m, p, f, s):
    def check(ok, msg):
        if not ok: raise ValueError(msg)
    check(b['schema_version'] == m['schema_version'] == 1, 'unsupported schema')
    check(set(b['execution_order']) == set(p) and len(b['execution_order']) == len(p), 'execution order mismatch')
    rec = m['consolidation']['finding_reconciliation']
    check(set(rec) == set(f), 'finding reconciliation mismatch')
    owners, covered, slices = [], set(), []
    for k, v in p.items():
        owners.extend(v['finding_ids'])
        check(set(v['finding_ids']) == set(v['matrix_references']) == set(v['verification_requirements']['finding_ids']), k+' finding scope mismatch')
        for fid, r in v['matrix_references'].items():
            check(fid in f and rec[fid]['work_package_id'] == k and r['finding_record'] == fid, k+' invalid owner')
            for field in ('original_associated_ids','comparison_ids','cross_batch_ids'):
                check(set(r[field]) <= set(s), k+' invalid screenshot reference')
        ids = v['verification_requirements']['screenshot_ids']
        check(set(ids) <= set(s) and set(v['additional_preservation_screenshot_ids']) <= set(s), k+' invalid verification reference')
        covered.update(ids)
        check(set(v['dependencies']) <= set(p) and k not in v['dependencies'], k+' invalid dependency')
        check(bool(v['session_slices']), k+' empty slices')
        for sl in v['session_slices']:
            slices.append(sl['id']); check(sl['id'].startswith(k+'-'), k+' invalid slice prefix')
        if v.get('execution_status') in TERMINAL:
            check(done(v), k+' terminal status without slice/evidence/blocker resolution')
            check(not dependencies(v,p), k+' terminal status with open dependency')
    check(len(owners)==len(set(owners)) and set(owners)==set(f), 'finding ownership mismatch')
    check(len(slices)==len(set(slices)), 'duplicate slice IDs')
    check(covered==set(s), 'screenshot verification coverage mismatch')
    visiting, visited = set(), set()
    def visit(k):
        check(k not in visiting, 'dependency cycle')
        if k in visited: return
        visiting.add(k)
        for d in p[k]['dependencies']: visit(d)
        visiting.remove(k); visited.add(k)
    for k in p: visit(k)
    return {'structural_validation':'passed','packages':len(p),'findings':len(f),'screenshots':len(s),'slices':len(slices),'application_verification':'not assessed'}

def main():
    ap=argparse.ArgumentParser(description=__doc__)
    ap.add_argument('--data',required=True,type=Path)
    sub=ap.add_subparsers(dest='command',required=True)
    sub.add_parser('validate'); sub.add_parser('next'); sub.add_parser('list')
    for cmd in ('package','evidence','requirements'):
        q=sub.add_parser(cmd); q.add_argument('id'); q.add_argument('--findings',nargs='*'); q.add_argument('--screens',nargs='*')
        if cmd=='package': q.add_argument('--slice')
        if cmd=='evidence': q.add_argument('--prior',action='store_true')
        if cmd=='requirements':
            q.add_argument('--offset',type=int,default=0); q.add_argument('--limit',type=int,default=50)
    a=ap.parse_args(); b,m,p,f,s=load(a.data)
    if a.command=='validate': return validate(b,m,p,f,s)
    if a.command in ('list','next'):
        rows=[]
        for k in b['execution_order']:
            w=p[k]
            if done(w): continue
            blocked=dependencies(w,p)
            row={'id':k,'title':w['title'],'priority':w['priority'],'classification':w['status'],'approval_status':w['approval_status'],'execution_status':w.get('execution_status','not_started'),'open_dependencies':blocked,'open_slices':[{'id':x['id'],'scope':x['scope'],'status':x['status']} for x in w['session_slices'] if x['status'] not in TERMINAL]}
            rows.append(row)
        if a.command=='list': return rows
        eligible=[r for r in rows if not r['open_dependencies'] and r['open_slices'] and r['execution_status'] not in ('blocked','awaiting_approval') and r['open_slices'][0]['status'] not in ('blocked','awaiting_approval')]
        return {'candidate':next(iter(eligible),None),'note':'Suggested only; verify authorization, scope and dependencies. Blocked/approval-waiting work is skipped.'}
    w=p[a.id]; fi,si=selection(w,a)
    if a.command=='requirements':
        if a.offset<0 or not 1<=a.limit<=100: raise ValueError('offset >=0; limit 1..100')
        rs=list(requirements(fi,si,f,s)); end=min(a.offset+a.limit,len(rs))
        return {'package':a.id,'total':len(rs),'offset':a.offset,'next_offset':end if end<len(rs) else None,'requirements':rs[a.offset:end]}
    if a.command=='evidence':
        if a.screens is None or len(si)>12 or len(a.findings or [])>1: raise ValueError('explicit --screens required (0–12 IDs and at most one --findings ID per call)')
        return {'package':a.id,'screenshots':[s[i] for i in si], 'original_findings':[f[i] for i in (a.findings or [])], 'prior_evidence':w['implementation_evidence'] if a.prior else [], 'note':'Historical observations; association is not a defect assertion.'}
    sl=[x for x in w['session_slices'] if x['id']==a.slice] if a.slice else w['session_slices']
    if len(sl)!=1: raise ValueError('select exactly one valid --slice')
    fields=('id','title','objective','priority','status','approval_status','scope','non_goals','approved_requirements','proposed_changes_awaiting_approval','preservation_requirements','source_inspection_requirements','security_constraints','acceptance_criteria','outstanding_blockers','session_boundary')
    return {'package':{k:w[k] for k in fields},'slice':sl[0],'open_dependencies':dependencies(w,p),'prior_evidence_count':len(w['implementation_evidence']),'findings':[{'id':i,'title':f[i]['title'],'observed':f[i].get('observed'),'recommendation':f[i].get('recommendation'),'reconciliation':m['consolidation']['finding_reconciliation'][i],'matrix_references':w['matrix_references'][i]} for i in fi],'screenshot_index':[{'id':i,'state':s[i]['state_path'],'disposition':s[i]['disposition']} for i in si],'common_requirements':b['common_requirements'],'note':'Filter screenshot index with --screens; use requirements for full finding/nested/screenshot checks. Slice scope must be established explicitly.'}

if __name__=='__main__':
    try: print(json.dumps(main(),indent=2,ensure_ascii=False))
    except (ValueError,KeyError,OSError,TypeError) as e:
        print(f'audit_context: {e}',file=sys.stderr); sys.exit(2)
