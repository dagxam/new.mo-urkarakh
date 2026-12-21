#!/usr/bin/env python3
"""Mocked FTP / HTTPS tests only. No real network calls or secrets."""
import ftplib
import importlib.util
import pathlib
import posixpath
import sys
import unittest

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
        self.ops=[]; self.fail_rename=None; self.drift_on_fail=None
        for e in entries:
            if e.before is not None:self.files[ROOT+'/'+e.path]=e.before
        self.original=dict(self.files);self.original_dirs=set(self.dirs)
    def resolve(self,path):return posixpath.normpath(path if path.startswith('/') else posixpath.join(self.where,path))
    def pwd(self):return self.where
    def cwd(self,path):
        p=self.resolve(path)
        if p not in self.dirs:raise ftplib.error_perm('550 no directory')
        self.where=p
    def nlst(self,path='.'):
        p=self.resolve(path)
        if p not in self.dirs:raise ftplib.error_perm('550 no directory')
        names=sorted({posixpath.basename(f) for f in set(self.files)|self.dirs if f!=p and posixpath.dirname(f)==p})
        if not names:raise ftplib.error_perm('550 empty directory')
        return names
    def mlsd(self,path='.'):
        p=self.resolve(path)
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
    def __init__(self,ftp):self.ftp=ftp;self.unknown_marker=False;self.fail_new_page=False;self.fail_final_marker=False;self.bad_probe=False;self.stale_page=0;self.stale_marker=0
    def get(self,path,maxbytes):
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
    def setUp(self):self.entries=fixture();self.ftp=FTP(self.entries);self.http=HTTP(self.ftp)
    def assert_original(self):
        self.assertEqual(self.ftp.files,self.ftp.original);self.assertEqual(self.ftp.dirs,self.ftp.original_dirs)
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
