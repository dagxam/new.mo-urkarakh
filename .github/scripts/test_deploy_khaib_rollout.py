#!/usr/bin/env python3
"""Mocked FTP / HTTPS tests only. No real network calls or secrets."""
import ftplib
import contextlib
import io
import os
import importlib.util
import pathlib
import posixpath
import sys
import unittest
from unittest import mock

spec=importlib.util.spec_from_file_location('khaib_rollout',pathlib.Path(__file__).with_name('deploy-khaib-rollout.py'))
m=importlib.util.module_from_spec(spec);sys.modules[spec.name]=m;spec.loader.exec_module(m)
m.time.sleep=lambda _:None  # mocked reads: no real delay or network
HEAD='a'*40
ROOT='/www/new.mo-urkarakh.ru'
OLD_INSTALL=b"<?php require_once __DIR__.'/license.php'; // old"
NEW_INSTALL=b"<?php require_once __DIR__.'/license-v4.php'; // new"

def fixture():
    return [m.Entry('assets/install.css',b'old-css',b'new-css'),m.Entry('core/installer.php',OLD_INSTALL,NEW_INSTALL),m.Entry('core/license-v4.php',None,b'new-verifier'),m.Entry('core/license-migration.php',None,b'new-migration'),m.Entry(m.KEYPATH,None,b'public-only-fixture')]

class FTP:
    def __init__(self,entries):
        self.where='/'; self.dirs={'/','/www',ROOT,ROOT+'/core',ROOT+'/assets',ROOT+'/admin','/www/mo-urkarakh.ru'}
        self.files={ROOT+'/index.php':b'CMS', ROOT+'/'+m.MARKER:(m.BASE+'\n').encode(), ROOT+'/core/license.php':b'legacy untouched', ROOT+'/core/license-site.php':b'legacy public untouched','/www/mo-urkarakh.ru/wp-config.php':b'not touched'}
        self.ops=[]; self.fail_rename=None; self.drift_on_fail=None;self.list_calls=[];self.mlsd_unsupported=False;self.nlst_error=False
        for e in entries:
            if e.before is not None:self.files[ROOT+'/'+e.path]=e.before
        self.original=dict(self.files);self.original_dirs=set(self.dirs)
    def resolve(self,path):return posixpath.normpath(path if path.startswith('/') else posixpath.join(self.where,path))
    def pwd(self):return self.where
    def cwd(self,path):
        p=self.resolve(path)
        if p not in self.dirs:raise ftplib.error_perm('550 no directory')
        self.where=p
    def nlst(self,*args):
        assert not args, 'NLST must list current directory, without path arguments'
        p=self.where;self.list_calls.append(('NLST',p))
        if self.nlst_error:raise ftplib.error_perm('550 fixture-secret username /private/path')
        if p not in self.dirs:raise ftplib.error_perm('550 no directory')
        names=sorted({posixpath.basename(f) for f in set(self.files)|self.dirs if f!=p and posixpath.dirname(f)==p})
        if not names:raise ftplib.error_perm('550 empty directory')
        return names
    def mlsd(self,*args):
        assert not args, 'MLSD must list current directory, without path arguments'
        p=self.where;self.list_calls.append(('MLSD',p))
        if self.mlsd_unsupported:raise ftplib.error_perm('502 fixture-secret username /private/path')
        if p not in self.dirs:raise ftplib.error_perm('550 no directory')
        for f in sorted(set(self.files)|self.dirs):
            if f!=p and posixpath.dirname(f)==p:yield posixpath.basename(f),{'type':'dir' if f in self.dirs else 'file'}
    def retrbinary(self,command,cb):
        assert command.startswith('RETR ');p=self.resolve(command[5:]);
        if p not in self.files:raise ftplib.error_perm('550 no file')
        cb(self.files[p])
    def storbinary(self,command,file):
        assert command.startswith('STOR ');p=self.resolve(command[5:]);assert posixpath.dirname(p) in self.dirs
        self.ops.append(('STOR',p));self.files[p]=file.read()
    def rename(self,source,destination):
        a=self.resolve(source);b=self.resolve(destination);self.ops.append(('RENAME',b));assert a in self.files
        if b==self.fail_rename:
            if self.drift_on_fail:self.files[self.drift_on_fail]=b'independent update'
            raise ftplib.error_perm('550 simulated rename failure')
        self.files[b]=self.files.pop(a)
    def delete(self,path):
        p=self.resolve(path);self.ops.append(('DELETE',p));assert p in self.files;del self.files[p]
    def mkd(self,path):
        p=self.resolve(path);self.ops.append(('MKD',p));assert p not in self.dirs and posixpath.dirname(p) in self.dirs;self.dirs.add(p)
    def rmd(self,path):
        p=self.resolve(path);self.ops.append(('RMD',p));assert not any(f!=p and posixpath.dirname(f)==p for f in set(self.files)|self.dirs);self.dirs.remove(p)

class HTTP:
    def __init__(self,ftp):self.ftp=ftp;self.unknown_marker=False;self.fail_new_page=False;self.fail_final_marker=False;self.bad_probe=False;self.stale_page=0;self.stale_marker=0;self.requests=[]
    def get(self,path,maxbytes):
        self.requests.append(path)
        if path=='/'+m.MARKER:
            b=self.ftp.files[ROOT+path]
            if self.unknown_marker:return b'b'*40+b'\n'
            if self.stale_marker and b==(HEAD+'\n').encode():self.stale_marker-=1;return (m.BASE+'\n').encode()
            if self.fail_final_marker and b==(HEAD+'\n').encode():return b'c'*40+b'\n'
            return b
        if path.startswith('/khaib-rollout-'):
            return b'wrong' if self.bad_probe else self.ftp.files[ROOT+path]
        if path!='/index.php':raise AssertionError(path)
        new=self.ftp.files[ROOT+'/core/installer.php']==NEW_INSTALL
        if new and self.stale_page:self.stale_page-=1;return b'<html>stale</html>'
        if new and self.fail_new_page:return b'<html>broken</html>'
        common='<h1>Активация KHAIB CMS</h1><form action="/index.php" method="post"><input type="hidden" name="step" value="1"><input type="hidden" name="csrf" value="'+('a'*64)+'">'
        if new: body='<div><strong id="activation-domain">'+m.DOMAIN+'</strong></div><label for="license-code">Лицензионный ключ</label><input id="license-code" type="password" name="code" required><button type="submit" class="activate-button">Активировать</button>'
        else:body='<strong>'+m.DOMAIN+'</strong><p>Генератор KHAIB 3.0</p><input type="password" name="code" placeholder="KH3.…"><button>Активировать →</button>'
        return (common+body+'</form>').encode()

class RolloutTests(unittest.TestCase):
    def setUp(self):
        self.entries=fixture();self.ftp=FTP(self.entries);self.http=HTTP(self.ftp)
        self.output=io.StringIO();self.capture=contextlib.redirect_stdout(self.output);self.capture.__enter__();self.addCleanup(self.capture.__exit__,None,None,None)
    def assert_original(self):
        self.assertEqual(self.ftp.files,self.ftp.original);self.assertEqual(self.ftp.dirs,self.ftp.original_dirs)
    def test_retry_ancestry_pinned(self):
        def line(*commits):return (' '.join(commits)+'\n').encode()
        for responses,accepted in (([line(HEAD,m.PUSH_PARENT),line(m.PUSH_PARENT,m.BASE)],True),([line(HEAD,m.BASE)],False),([line(HEAD,m.PUSH_PARENT,'b'*40)],False),([line(HEAD,m.PUSH_PARENT),line(m.PUSH_PARENT,'b'*40)],False),([line(HEAD,m.PUSH_PARENT),line(m.PUSH_PARENT)],False)):
            with self.subTest(responses=responses),mock.patch.object(m,'git',side_effect=responses):
                if accepted:m.verify_retry_ancestry(HEAD)
                else:
                    with self.assertRaises(m.RolloutError):m.verify_retry_ancestry(HEAD)

    def test_readonly_preflight_no_write_or_nonce(self):
        target=m.preflight(self.ftp,self.http,self.entries,HEAD)
        self.assertEqual(target.root,ROOT);self.assertEqual(self.ftp.ops,[]);self.assert_original()
        self.assertTrue(all(not path.startswith('/khaib-rollout-') for path in self.http.requests))
        self.assertIn('PREFLIGHT VERIFIED: read-only',self.output.getvalue())
    def test_current_directory_mlsd_and_restore(self):
        self.ftp.cwd(ROOT)
        self.assertIn('installer.php',m.list_names(self.ftp,'core'))
        self.assertEqual(self.ftp.pwd(),ROOT)
        self.assertIn(('MLSD',ROOT+'/core'),self.ftp.list_calls)
    def test_current_directory_nlst_fallback_and_restore(self):
        self.ftp.cwd(ROOT);self.ftp.mlsd_unsupported=True
        self.assertIn('installer.php',m.list_names(self.ftp,'core'))
        self.assertIn(('NLST',ROOT+'/core'),self.ftp.list_calls);self.assertEqual(self.ftp.pwd(),ROOT)
    def test_listing_failure_restores_cwd_and_no_absence_assumption(self):
        self.ftp.cwd(ROOT);self.ftp.mlsd_unsupported=True;self.ftp.nlst_error=True
        with self.assertRaises(ftplib.Error):m.list_names(self.ftp,'core')
        self.assertEqual(self.ftp.pwd(),ROOT)
        with self.assertRaises(m.RolloutError):m.preflight(self.ftp,self.http,self.entries,HEAD)
        self.assertEqual(self.ftp.ops,[])
        self.assertNotIn('fixture-secret',self.output.getvalue());self.assertNotIn('/private/path',self.output.getvalue())
    def test_preflight_ambiguous_two_matching_roots_no_write(self):
        second='/new.mo-urkarakh.ru'
        self.ftp.dirs.update(second+path[len(ROOT):] for path in list(self.ftp.dirs) if path==ROOT or path.startswith(ROOT+'/'))
        self.ftp.files.update({second+path[len(ROOT):]:b for path,b in list(self.ftp.files.items()) if path.startswith(ROOT+'/')})
        with self.assertRaisesRegex(m.RolloutError,'no unique'):m.preflight(self.ftp,self.http,self.entries,HEAD)
        self.assertIn('PREFLIGHT TARGET MULTIPLE',self.output.getvalue());self.assertEqual(self.ftp.ops,[])
    def test_preflight_source_drift_has_fixed_role_category(self):
        self.ftp.files[ROOT+'/assets/install.css']=b'remote changed'
        with self.assertRaises(m.RolloutError):m.preflight(self.ftp,self.http,self.entries,HEAD)
        self.assertIn('ROLE=CSS STATUS=SOURCE_DRIFT',self.output.getvalue());self.assertIn('PREFLIGHT TARGET ZERO',self.output.getvalue());self.assertNotIn(ROOT,self.output.getvalue());self.assertEqual(self.ftp.ops,[])
    def test_preflight_missing_old_file_fixed_role(self):
        del self.ftp.files[ROOT+'/core/installer.php']
        with self.assertRaises(m.RolloutError):m.preflight(self.ftp,self.http,self.entries,HEAD)
        self.assertIn('ROLE=INSTALLER STATUS=MISSING_EXPECTED_FILE',self.output.getvalue());self.assertEqual(self.ftp.ops,[])
    def test_preflight_uncertain_empty_dir_not_absent(self):
        self.ftp.dirs.add(ROOT+'/'+m.ISSUER_DIR);self.ftp.mlsd_unsupported=True
        with self.assertRaises(m.RolloutError):m.preflight(self.ftp,self.http,self.entries,HEAD)
        self.assertIn('ROLE=ISSUER_DIRECTORY STATUS=FTP_550',self.output.getvalue());self.assertEqual(self.ftp.ops,[])
    def test_internal_reason_codes_not_raw_messages(self):
        expected={'FTP file presence not proven':'PRESENT_OR_DENIED','FTP listing/RETR disagreement':'LIST_RETR_DISAGREE','FTP directory uncertain':'DIR_UNCERTAIN','FTP directory listing disagrees':'LIST_CWD_DISAGREE','case-ambiguous destination name':'CASE_AMBIGUOUS','FTP directory changed unexpectedly':'DIRECTORY_REDIRECT','FTP cwd restoration failed':'RESTORE_FAILED','remote object too large':'OVER_LIMIT','FTP listing escaped current directory':'LIST_ESCAPES','ambiguous FTP names':'DUPLICATE_NAMES'}
        for reason,code in expected.items():self.assertEqual(m.ftp_category(m.RolloutError(reason)),code)
        self.assertEqual(m.ftp_category(m.RolloutError('private fixture path')),'UNVERIFIED')
        self.assertEqual(m.ftp_category(ftplib.error_perm('550 private fixture path')),'FTP_550')
    def test_main_mode_guards_and_ordinary_ftp_preflight(self):
        with mock.patch.object(m,'parse_checkout') as parse,mock.patch.object(m.ftplib,'FTP') as ftp_factory:
            with self.assertRaises(m.RolloutError):m.main(['script','bad-mode','manifest'])
            parse.assert_not_called();ftp_factory.assert_not_called()
        with mock.patch.object(m,'parse_checkout',return_value=(HEAD,self.entries)),mock.patch.object(m,'HTTPS',return_value=self.http),mock.patch.object(m.ftplib,'FTP',return_value=self.ftp) as factory,mock.patch.dict(os.environ,{'FTP_SERVER':'fixture.invalid','FTP_USERNAME':'fixture-user','FTP_PASSWORD':'fixture-password'}):
            with mock.patch.object(self.ftp,'connect',create=True) as connect,mock.patch.object(self.ftp,'login',create=True) as login,mock.patch.object(self.ftp,'set_pasv',create=True) as passive,mock.patch.object(self.ftp,'quit',create=True):
                m.main(['script','--preflight','.github/rollouts/khaib-421.json']);factory.assert_called_once_with(timeout=40);connect.assert_called_once_with('fixture.invalid',21,timeout=40);login.assert_called_once_with('fixture-user','fixture-password');passive.assert_called_once_with(True)
        self.assertEqual(self.ftp.ops,[])
    def test_success_and_replay(self):
        m.rollout(self.ftp,self.http,self.entries,HEAD)
        for e in self.entries:self.assertEqual(self.ftp.files[ROOT+'/'+e.path],e.after)
        self.assertEqual(self.ftp.files[ROOT+'/'+m.MARKER],(HEAD+'\n').encode())
        self.assertEqual(self.ftp.files[ROOT+'/core/license.php'],self.ftp.original[ROOT+'/core/license.php'])
        self.assertEqual(self.ftp.files[ROOT+'/core/license-site.php'],self.ftp.original[ROOT+'/core/license-site.php'])
        self.assertEqual(self.ftp.files['/www/mo-urkarakh.ru/wp-config.php'],self.ftp.original['/www/mo-urkarakh.ru/wp-config.php'])
        changes=[path for op,path in self.ftp.ops if op=='RENAME'];self.assertEqual(changes[-2:],[ROOT+'/core/installer.php',ROOT+'/'+m.MARKER])
        before_ops=list(self.ftp.ops);m.rollout(self.ftp,self.http,self.entries,HEAD);self.assertEqual(before_ops,self.ftp.ops)
    def test_transient_https_staleness_only_reads_retry(self):
        self.http.stale_page=1;self.http.stale_marker=1
        m.rollout(self.ftp,self.http,self.entries,HEAD)
        renames=[p for op,p in self.ftp.ops if op=='RENAME']
        for entry in self.entries:self.assertEqual(renames.count(ROOT+'/'+entry.path),1)
        self.assertEqual(renames.count(ROOT+'/'+m.MARKER),1)
    def test_bad_preflight_source_no_write(self):
        self.ftp.files[ROOT+'/assets/install.css']=b'not reviewed'
        with self.assertRaises(m.RolloutError):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assertEqual(self.ftp.ops,[])
    def test_unknown_https_marker_no_write(self):
        self.http.unknown_marker=True
        with self.assertRaises(m.RolloutError):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assertEqual(self.ftp.ops,[])
    def test_wp_marker_no_write(self):
        self.ftp.files[ROOT+'/wp-config.php']=b'fixture'
        with self.assertRaises(m.RolloutError):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assertEqual(self.ftp.ops,[])
    def test_wrong_ownership_nonce_no_persistent_write(self):
        self.http.bad_probe=True
        with self.assertRaisesRegex(m.RolloutError,'prior activation files/marker restored'):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assert_original()
    def test_new_page_failure_rollback(self):
        self.http.fail_new_page=True
        with self.assertRaisesRegex(m.RolloutError,'prior activation files/marker restored'):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assert_original()
    def test_final_marker_failure_rollback(self):
        self.http.fail_final_marker=True
        with self.assertRaisesRegex(m.RolloutError,'prior activation files/marker restored'):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assert_original()
    def test_rename_failure_preserves_existing_destination(self):
        self.ftp.fail_rename=ROOT+'/assets/install.css'
        with self.assertRaisesRegex(m.RolloutError,'prior activation files/marker restored'):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assert_original();self.assertNotIn(('DELETE',ROOT+'/assets/install.css'),self.ftp.ops)
    def test_concurrent_drift_not_overwritten(self):
        self.ftp.fail_rename=ROOT+'/core/installer.php';self.ftp.drift_on_fail=ROOT+'/assets/install.css'
        with self.assertRaisesRegex(m.RolloutError,'rollback incomplete'):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assertEqual(self.ftp.files[ROOT+'/assets/install.css'],b'independent update')
        self.assertEqual(self.ftp.files[ROOT+'/core/installer.php'],OLD_INSTALL)
    def test_concurrent_marker_drift_does_not_restore_live_paths(self):
        self.ftp.fail_rename=ROOT+'/core/installer.php';self.ftp.drift_on_fail=ROOT+'/'+m.MARKER
        with self.assertRaisesRegex(m.RolloutError,'rollback incomplete'):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assertEqual(self.ftp.files[ROOT+'/'+m.MARKER],b'independent update')
        self.assertEqual(self.ftp.files[ROOT+'/assets/install.css'],b'new-css')
        self.assertEqual(self.ftp.files[ROOT+'/core/installer.php'],OLD_INSTALL)
    def test_other_issuer_refused_before_writes(self):
        self.ftp.dirs.add(ROOT+'/'+m.ISSUER_DIR);self.ftp.files[ROOT+'/'+m.ISSUER_DIR+'/khaib-issuer-'+('f'*24)+'.json']=b'unknown public'
        with self.assertRaises(m.RolloutError):m.rollout(self.ftp,self.http,self.entries,HEAD)
        self.assertEqual(self.ftp.ops,[])
    def test_page_rejects_placeholder_value_extra_input(self):
        self.ftp.files[ROOT+'/core/installer.php']=NEW_INSTALL;body=self.http.get('/index.php',10000)
        for altered in (body.replace(b'name="code"',b'name="code" value=""'),body.replace(b'name="code"',b'name="code" placeholder="KH4"'),body.replace(b' required',b''),body.replace(b'</form>',b'<input name="extra"></form>')):
            with self.assertRaises(m.RolloutError):m.Page(altered).validate(True)
    def test_redirect_handler_never_follows(self):
        self.assertIsNone(m.NoRedirect().redirect_request(None,None,None,None,None,'https://other.invalid'))

if __name__=='__main__':unittest.main(verbosity=2)
