#!/usr/bin/env python3
import argparse, importlib.util, json, subprocess, sys, unittest
from pathlib import Path
SCRIPT=Path(__file__).with_name('audit_context.py')
parser=argparse.ArgumentParser(); parser.add_argument('--data',required=True,type=Path); args, rest=parser.parse_known_args(); DATA=args.data
spec=importlib.util.spec_from_file_location('audit_context',SCRIPT); mod=importlib.util.module_from_spec(spec); spec.loader.exec_module(mod)
b,m,p,f,s=mod.load(DATA)
class AuditTests(unittest.TestCase):
    def run_cli(self,*a,ok=True):
        r=subprocess.run([sys.executable,str(SCRIPT),'--data',str(DATA),*a],capture_output=True,text=True)
        self.assertEqual(r.returncode==0,ok,r.stderr)
        return json.loads(r.stdout) if ok else r.stderr
    def test_validate(self): self.assertEqual(self.run_cli('validate')['structural_validation'],'passed')
    def test_next(self): self.assertEqual(self.run_cli('next')['candidate']['id'],'WP-SYS-01')
    def test_every_slice(self):
        for k,w in p.items():
            for sl in w['session_slices']:
                self.assertEqual(self.run_cli('package',k,'--slice',sl['id'])['slice']['id'],sl['id'])
    def test_exact_evidence(self):
        r=self.run_cli('evidence','WP-SYS-01','--screens','S003-L','S003-D','--findings','G01')
        self.assertEqual(r['screenshots'],[s['S003-L'],s['S003-D']]); self.assertEqual(r['original_findings'],[f['G01']])
    def test_requirements_pagination(self):
        for k,w in p.items():
            expected=list(mod.requirements(w['verification_requirements']['finding_ids'],w['verification_requirements']['screenshot_ids'],f,s))
            actual=[]; offset=0
            while offset is not None:
                page=self.run_cli('requirements',k,'--offset',str(offset),'--limit','100'); actual.extend(page['requirements']); offset=page['next_offset']
            self.assertEqual(actual,expected)
    def test_reject_out_of_scope(self): self.run_cli('evidence','WP-SYS-01','--screens','S004-L',ok=False)
    def test_reject_ambiguous_slice(self): self.run_cli('package','WP-SEC-09',ok=False)
    def test_reject_unbounded_evidence(self): self.run_cli('evidence','WP-SYS-01',ok=False)
    def test_reject_invalid_page(self): self.run_cli('requirements','WP-SYS-01','--limit','0',ok=False)
if __name__=='__main__': unittest.main(argv=[sys.argv[0],*rest])
