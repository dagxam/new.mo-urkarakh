#!/usr/bin/env python3
"""One reviewed KHAIB 4.2.1 rollout. No broad deployment, discovery, database or credentials logging."""
from __future__ import annotations
import ftplib
import hashlib
import io
import json
import os
import pathlib
import posixpath
import re
import secrets
import ssl
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from dataclasses import dataclass
from html.parser import HTMLParser

BASE='3d5fe20e37c0c504c916376d620c2eaf0a54459e'
PUSH_PARENT='3bf089ff25967bebbdc302072c89fb6bcf064093'
DOMAIN='new.mo-urkarakh.ru'
MARKER='deploy-version.txt'
KEYPATH='core/license-issuers/khaib-issuer-091d998d8e46cc9384e73608.json'
KEYHASH='a56c24c2c60cace0eb1c8bda736b95b03bf34c80c3cf1c6c8042a4233bdef524'
ISSUER_DIR='core/license-issuers'
MANDATORY={'assets/install.css','core/license-v4.php','core/installer.php','core/license-migration.php',KEYPATH}
ALLOWED=MANDATORY
CONTROL={'.github/workflows/deploy.yml','.github/scripts/deploy-khaib-rollout.py','.github/scripts/test_deploy_khaib_rollout.py','.github/rollouts/khaib-421.json','tests/smoke.php','tests/khaib-421.php'}
CANDIDATES=('.','new.mo-urkarakh.ru','www/new.mo-urkarakh.ru')
WP={'wp-admin','wp-includes','wp-content','wp-config.php','wp-login.php','wp-blog-header.php','wp-load.php'}
MAX_FILE=2*1024*1024
MAX_PAGE=2*1024*1024

class RolloutError(RuntimeError): pass

# Diagnostic output is deliberately categorical. Never stringify credentials, remote paths,
# unknown directory entries, server messages, contents, hashes or FTP endpoint names.
ROLES={'assets/install.css':'CSS','core/installer.php':'INSTALLER','core/license-v4.php':'VERIFIER','core/license-migration.php':'MIGRATION',KEYPATH:'PUBLIC_ISSUER'}
class ProbeError(RolloutError):
    def __init__(self,role,category):
        super().__init__('target identity check failed');self.role=role;self.category=category

# Only exact, application-defined reasons may be mapped. Unknown exception text is discarded.
SAFE_REASON_CODES={
 'FTP file presence not proven':'PRESENT_OR_DENIED',
 'FTP listing/RETR disagreement':'LIST_RETR_DISAGREE',
 'FTP directory uncertain':'DIR_UNCERTAIN',
 'FTP directory listing disagrees':'LIST_CWD_DISAGREE',
 'case-ambiguous destination name':'CASE_AMBIGUOUS',
 'FTP directory changed unexpectedly':'DIRECTORY_REDIRECT',
 'FTP directory listing escaped current directory':'LIST_ESCAPES',
 'FTP listing escaped current directory':'LIST_ESCAPES',
 'FTP cwd restoration failed':'RESTORE_FAILED',
 'remote object too large':'OVER_LIMIT',
 'ambiguous FTP names':'DUPLICATE_NAMES',
 'unexpected FTP list entry':'LIST_NAME_INVALID',
 'invalid FTP listing item':'LIST_NAME_INVALID',
 'invalid FTP listing':'LIST_INVALID',
 'listing outside approved directory roles':'LIST_OUTSIDE_ALLOWLIST',
 'FTP cwd uncertain':'CWD_UNCERTAIN',
 'FTP directory is not exact CMS root':'SIGNATURE_ABSENT',
 'invalid deploy marker':'MARKER_INVALID',
}
def ftp_category(error):
    if isinstance(error,RolloutError):return SAFE_REASON_CODES.get(str(error),'UNVERIFIED')
    if isinstance(error,socket.gaierror):return 'DNS_ERROR'
    if isinstance(error,(TimeoutError,socket.timeout)):return 'TIMEOUT'
    if isinstance(error,ftplib.Error):
        match=re.match(r'^[1-5][0-9]{2}',str(error))
        return 'FTP_'+match.group() if match else 'FTP_ERROR'
    if isinstance(error,(EOFError,OSError)):return 'CONNECTION_ERROR'
    return 'UNVERIFIED'

def check_probe(role,fn):
    try:return fn()
    except ProbeError:raise
    except (RolloutError,ftplib.Error,EOFError,OSError) as exc:raise ProbeError(role,ftp_category(exc)) from None

def diag(index,role,category):
    # Callers use only fixed ordinal, role and categories declared here or numeric FTP replies.
    print(f'PREFLIGHT CANDIDATE={index} ROLE={role} STATUS={category}',flush=True)


def require(condition,reason):
    if not condition: raise RolloutError(reason)

def sha(data): return hashlib.sha256(data).hexdigest()
def hex40(value): return isinstance(value,str) and re.fullmatch(r'[0-9a-f]{40}',value) is not None
def hex64(value): return isinstance(value,str) and re.fullmatch(r'[0-9a-f]{64}',value) is not None

def strict_json(data):
    def pairs(items):
        d={}
        for k,v in items:
            require(k not in d,'duplicate JSON field');d[k]=v
        return d
    try: return json.loads(data,object_pairs_hook=pairs)
    except (ValueError,TypeError) as e: raise RolloutError('invalid JSON') from None

def git(*args,allow_fail=False):
    p=subprocess.run(['git',*args],stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,check=False)
    if p.returncode and not allow_fail: raise RolloutError('git preflight failed')
    return None if p.returncode else p.stdout

def git_blob(commit,path):
    ident=git('ls-tree',commit,'--',path)
    if ident==b'':return None
    require(re.fullmatch(rb'100(?:644|755) blob [0-9a-f]{40}\t'+re.escape(path.encode())+rb'\n',ident) is not None,'non-regular git object')
    blob=git('show',f'{commit}:{path}');require(len(blob)<=MAX_FILE,'git object too large');return blob

@dataclass(frozen=True)
class Entry:
    path:str; before:bytes|None; after:bytes

def verify_retry_ancestry(head):
    require(git('rev-list','--parents','-n','1',head).decode().split()==[head,PUSH_PARENT],'release must descend directly from failed attempt')
    require(git('rev-list','--parents','-n','1',PUSH_PARENT).decode().split()==[PUSH_PARENT,BASE],'failed attempt must descend directly from deployed base')


def parse_checkout(manifest_path):
    # Retry: site is still pinned to BASE, while Git main includes exactly the failed attempt.
    require(os.environ.get('GITHUB_EVENT_NAME')=='push' and os.environ.get('GITHUB_REF')=='refs/heads/main','not an authorized main push')
    head=os.environ.get('GITHUB_SHA');require(hex40(head) and head not in (BASE,PUSH_PARENT),'invalid release commit')
    event_path=os.environ.get('GITHUB_EVENT_PATH');require(isinstance(event_path,str) and event_path,'missing CI event')
    event=strict_json(pathlib.Path(event_path).read_bytes())
    require(isinstance(event,dict) and event.get('ref')=='refs/heads/main' and event.get('before')==PUSH_PARENT and event.get('after')==head and event.get('deleted') is False and event.get('forced') is False,'unexpected push event')
    root=pathlib.Path(git('rev-parse','--show-toplevel').decode().strip()).resolve();require(pathlib.Path.cwd().resolve()==root,'run from checkout root')
    expected_manifest=root/'.github/rollouts/khaib-421.json';require(pathlib.Path(manifest_path).resolve()==expected_manifest and expected_manifest.is_file() and not expected_manifest.is_symlink(),'unexpected manifest path')
    require(git('rev-parse','HEAD').decode().strip()==head and git('status','--porcelain','--untracked-files=no')==b'', 'checkout not exact or clean')
    verify_retry_ancestry(head)
    manifest_bytes=expected_manifest.read_bytes();require(git_blob(head,'.github/rollouts/khaib-421.json')==manifest_bytes,'manifest is not committed in release');m=strict_json(manifest_bytes);require(isinstance(m,dict) and set(m)=={'base_sha','files'} and m['base_sha']==BASE and isinstance(m['files'],list) and 1<=len(m['files'])<=len(ALLOWED),'invalid rollout manifest')
    paths=set();entries=[]
    for rec in m['files']:
        require(isinstance(rec,dict) and set(rec)=={'path','before_sha256','after_sha256'},'invalid manifest record')
        path=rec['path'];before=rec['before_sha256'];after=rec['after_sha256']
        require(isinstance(path,str) and path in ALLOWED and path not in paths and (before is None or hex64(before)) and hex64(after),'path/hash outside approved rollout')
        paths.add(path);src=root/'site'/path
        require(src.is_file() and src.resolve()==src.absolute() and not src.is_symlink(),'non-regular staged site file')
        new=src.read_bytes();require(len(new)<=MAX_FILE and sha(new)==after and git_blob(head,'site/'+path)==new,'staged file hash mismatch')
        old=git_blob(BASE,'site/'+path)
        require((old is None and before is None) or (old is not None and before==sha(old)),'base file hash mismatch')
        require(old!=new,'unchanged rollout entry');entries.append(Entry(path,old,new))
    require(paths==MANDATORY,'rollout must contain exactly the five approved activation files')
    require(sha(next(e.after for e in entries if e.path==KEYPATH))==KEYHASH,'owner public key differs')
    require(all(next(e.before for e in entries if e.path==path) is None for path in (KEYPATH,'core/license-v4.php','core/license-migration.php')),'addition unexpectedly present in baseline')
    require(all(next(e.before for e in entries if e.path==path) is not None for path in ('core/installer.php','assets/install.css')),'existing activation file missing in baseline')
    for preserved in ('site/core/license.php','site/core/license-site.php'):
        tree=git('ls-tree',BASE,'--',preserved)
        require(tree==git('ls-tree',head,'--',preserved),'legacy licensing source changed')
        require(not tree or re.fullmatch(rb'100(?:644|755) blob [0-9a-f]{40}\t'+re.escape(preserved.encode())+rb'\n',tree) is not None,'non-regular preserved file')
    fields=git('diff','--name-status','--no-renames','-z',BASE,head).split(b'\0');require(fields[-1]==b'' and len(fields[:-1])%2==0,'unexpected git diff format')
    changed_site=set()
    for status,path_b in zip(fields[0:-1:2],fields[1:-1:2]):
        try:path=path_b.decode('utf-8')
        except UnicodeError:raise RolloutError('invalid git diff path') from None
        require(status in (b'A',b'M'),'unexpected git deletion/type change')
        if path.startswith('site/'):
            require(path[5:] in paths,'unplanned site file changed');changed_site.add(path[5:])
        else: require(path in CONTROL,'unplanned non-site file changed')
    require(changed_site==paths,'manifest differs from actual git diff')
    return head,entries

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None

class HTTPS:
    def __init__(self):self.opener=urllib.request.build_opener(urllib.request.HTTPSHandler(context=ssl.create_default_context()),NoRedirect())
    def get(self,path,maxbytes):
        require(path in ('/', '/index.php','/'+MARKER) or re.fullmatch(r'/khaib-rollout-[0-9a-f]{32}\.txt',path) is not None,'unexpected HTTPS path')
        url='https://'+DOMAIN+path+'?_rollout='+secrets.token_hex(8)
        req=urllib.request.Request(url,method='GET',headers={'Cache-Control':'no-cache, no-store','Pragma':'no-cache','Accept-Encoding':'identity','User-Agent':'KHAIB-CMS-checked-rollout/1'})
        try:
            with self.opener.open(req,timeout=25) as r:
                require(r.status==200 and r.geturl()==url,'HTTPS target returned nonexact URL/status')
                b=r.read(maxbytes+1);require(len(b)<=maxbytes,'HTTPS response too large');return b
        except RolloutError:raise
        except Exception:raise RolloutError('HTTPS GET failed (no redirects allowed)') from None

class Page(HTMLParser):
    def __init__(self,body):
        super().__init__(convert_charrefs=True); self.stack=[];self.visible=[];self.domain=[];self.strong=[];self.code=[];self.buttons=[];self.forms=[];self.hidden=[];self.inputs=[];self.labels=[]
        try:self.feed(body.decode('utf-8'));self.close()
        except Exception:raise RolloutError('activation page is not valid UTF-8 HTML') from None
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag=='input':
            self.inputs.append(a)
            if a.get('name')=='code':self.code.append(a)
            if a.get('type')=='hidden':self.hidden.append(a)
        if tag=='form':self.forms.append(a)
        if tag=='label':self.labels.append(a)
        if tag=='button': self.buttons.append([a,[]])
        if tag not in {'input','img','meta','link','hr','br','area','base','col','embed','param','source','track','wbr'}:self.stack.append((tag,a))
    def handle_startendtag(self,tag,attrs):self.handle_starttag(tag,attrs);self.handle_endtag(tag)
    def handle_endtag(self,tag):
        for i in range(len(self.stack)-1,-1,-1):
            if self.stack[i][0]==tag:self.stack=self.stack[:i];break
    def handle_data(self,data):
        if any(t in ('script','style') for t,_ in self.stack):return
        self.visible.append(data)
        if any(a.get('id')=='activation-domain' for _,a in self.stack):self.domain.append(data)
        if any(t=='strong' for t,_ in self.stack):self.strong.append(data)
        if self.buttons and any(t=='button' for t,_ in self.stack):self.buttons[-1][1].append(data)
    def validate(self,modern):
        v=' '.join(' '.join(self.visible).split());domain=''.join(self.domain).strip();strong=''.join(self.strong).strip()
        require('Активация KHAIB CMS' in v and len(self.code)==1,'activation page/form not present')
        c=self.code[0];require(c.get('type')=='password' and c.get('value','')=='' and 'disabled' not in c,'license input is not empty and usable')
        require(any(f.get('method','').lower()=='post' and f.get('action')=='/index.php' for f in self.forms),'activation form action changed')
        require(any(h.get('name')=='step' and h.get('value')=='1' for h in self.hidden) and any(h.get('name')=='csrf' and re.fullmatch(r'[0-9a-f]{64}',h.get('value','')) for h in self.hidden),'activation CSRF/step missing')
        require(any('Активировать' in ''.join(text) for _,text in self.buttons),'activation button missing')
        if modern:
            require(domain==DOMAIN and c.get('id')=='license-code' and 'KH3' not in v and '3.0' not in v,'new activation UI/domain not exact')
            require('required' in c and 'value' not in c and 'placeholder' not in c and len([i for i in self.inputs if i.get('type')!='hidden'])==1 and any(a.get('for')=='license-code' for a in self.labels),'new activation input is not the reviewed minimal form')
            require(any(a.get('type')=='submit' and 'activate-button' in a.get('class','').split() and ''.join(text).strip()=='Активировать' for a,text in self.buttons),'new exact submit button missing')
        else:require(domain==DOMAIN or strong==DOMAIN or DOMAIN in v,'old activation page host differs')
        return ('modern' if modern else 'old')

def read_checked(http,path,maxbytes,validate):
    # Retry only bounded GETs, never FTP writes. Each HTTPS.get adds a fresh cachebuster.
    for attempt in range(3):
        try:
            data=http.get(path,maxbytes);validate(data);return data
        except (RolloutError,OSError,TimeoutError):
            if attempt==2:raise RolloutError('HTTPS read/verification failed after bounded retries') from None
            time.sleep(0.7*(attempt+1))

def http_exact(http,path,data,limit):
    return read_checked(http,path,limit,lambda actual:require(actual==data,'HTTPS content not as expected'))

def http_page(http,modern):
    return read_checked(http,'/index.php',MAX_PAGE,lambda b:Page(b).validate(modern))

def marker(data):
    require(re.fullmatch(rb'[0-9a-f]{40}(?:\r?\n)?',data) is not None,'invalid deploy marker');return data.strip().decode()

def absent_error(e):return isinstance(e,ftplib.error_perm) and str(e).startswith('550')

def remote_read(ftp,path,limit=MAX_FILE):
    b=bytearray()
    def add(chunk):
        if len(b)+len(chunk)>limit:raise RolloutError('remote object too large')
        b.extend(chunk)
    ftp.retrbinary('RETR '+path,add);return bytes(b)

def list_names(ftp,path=None):
    # Some FTP servers return a listing of the *path name itself* for NLST('dir'). Enter only
    # explicitly allowed directory roles and list the current directory without any argument.
    require(path is None or path in ('core','assets',ISSUER_DIR),'listing outside approved directory roles')
    previous=ftp.pwd();require(isinstance(previous,str) and previous.startswith('/'),'FTP cwd uncertain')
    changed=path is not None
    try:
        if changed:ftp.cwd(path)
        current=ftp.pwd();require(isinstance(current,str) and current.startswith('/'),'FTP cwd uncertain')
        if changed:
            # Refuse directory alias/redirect outside the known target hierarchy.
            require(posixpath.normpath(current)==posixpath.normpath(posixpath.join(previous,path)),'FTP directory changed unexpectedly')
        # MLSD is preferred for machine-readable names. NLST with no argument is a safe fallback
        # only if it actually succeeds. A 450/550 by itself is never an empty directory proof.
        try:raw=[name for name,facts in ftp.mlsd() if facts.get('type','').lower() not in ('cdir','pdir')]
        except (ftplib.error_perm,ftplib.error_temp) as e:
            if not str(e).startswith(('450','500','501','502','504','550')):raise
            raw=ftp.nlst()
        require(isinstance(raw,list),'invalid FTP listing')
        result=set();fold=set()
        for item in raw:
            require(isinstance(item,str),'invalid FTP listing item')
            value=item.rstrip('/')
            if value in ('','.','..'):continue
            # A bare name, ./name or exact absolute path to the *current* directory is allowed.
            # Reject arbitrary paths and case-folded duplicate/ambiguous names.
            name=posixpath.basename(value);parent=posixpath.dirname(value)
            if parent not in ('','.'):
                require(parent.startswith('/') and posixpath.normpath(parent)==posixpath.normpath(current),'FTP listing escaped current directory')
            require(name not in ('','.','..') and '/' not in name and '\\' not in name and not any(ord(c)<32 or ord(c)==127 for c in name),'unexpected FTP list entry')
            require(name.casefold() not in fold,'ambiguous FTP names');fold.add(name.casefold());result.add(name)
        return result
    finally:
        if changed:
            ftp.cwd(previous)
            require(ftp.pwd()==previous,'FTP cwd restoration failed')

def listed(names,name):
    require(name in names or name.casefold() not in {n.casefold() for n in names},'case-ambiguous destination name')
    return name in names

def probe_dir(ftp,root,path):
    parent,name=posixpath.split(path);names=list_names(ftp,parent or None)
    present=listed(names,name)
    try:
        ftp.cwd(path)
    except ftplib.error_perm as e:
        require(not present and absent_error(e),'FTP directory uncertain');return False
    finally: ftp.cwd(root)
    require(present,'FTP directory listing disagrees');return True

def remote_optional(ftp,path,parent_available=True,limit=MAX_FILE):
    parent,name=posixpath.split(path)
    # Positive listing and explicit RETR must match. A known absent parent is verified by probe_dir.
    present=listed(list_names(ftp,parent or None),name) if parent_available else False
    try: data=remote_read(ftp,path,limit)
    except ftplib.error_perm as e:
        require(not present and absent_error(e),'FTP file presence not proven');return None
    require(present,'FTP listing/RETR disagreement');return data

@dataclass
class Target:
    root:str; old_marker:bytes; before:dict; issuer_dir:bool; replay:bool

def root_guard(ftp):
    names=check_probe('ROOT',lambda:list_names(ftp))
    if not {'index.php','core','assets',MARKER}<=names:raise ProbeError('ROOT','SIGNATURE_ABSENT')
    low={n.lower() for n in names}
    if low&WP or low&{'www','public_html','mo-urkarakh.ru','new.mo-urkarakh.ru'}:raise ProbeError('ROOT','WP_OR_SHARED_ROOT')

def verify_candidate(ftp,root,expected_marker,entries,head,index):
    root_guard(ftp);diag(index,'ROOT','MATCH')
    ftp_marker=check_probe('MARKER',lambda:remote_read(ftp,MARKER,128))
    if ftp_marker!=expected_marker:raise ProbeError('MARKER','HTTP_FTP_MISMATCH')
    current=check_probe('MARKER',lambda:marker(ftp_marker));replay=current==head
    if not replay and current!=BASE:raise ProbeError('MARKER','UNEXPECTED_VERSION')
    diag(index,'MARKER','MATCH')
    has_issuers=check_probe('ISSUER_DIRECTORY',lambda:probe_dir(ftp,root,ISSUER_DIR))
    if has_issuers:
        names=check_probe('ISSUER_DIRECTORY',lambda:list_names(ftp,ISSUER_DIR))
        if any(n.lower().startswith('khaib-issuer-') and n.lower().endswith('.json') and n!=posixpath.basename(KEYPATH) for n in names):raise ProbeError('ISSUER_DIRECTORY','OTHER_ISSUER')
    diag(index,'ISSUER_DIRECTORY','PRESENT' if has_issuers else 'ABSENT_CONFIRMED')
    prior={}
    for entry in entries:
        role=ROLES[entry.path];expected=entry.after if replay else entry.before
        data=check_probe(role,lambda:remote_optional(ftp,entry.path,has_issuers if entry.path.startswith(ISSUER_DIR+'/') else True))
        if data!=expected:
            category='UNEXPECTED_PRESENT' if expected is None else 'MISSING_EXPECTED_FILE' if data is None else 'SOURCE_DRIFT'
            raise ProbeError(role,category)
        prior[entry.path]=data;diag(index,role,'MATCH' if data is not None else 'ABSENT_CONFIRMED')
    return Target(root,ftp_marker,prior,has_issuers,replay)

def find_target(ftp,http,entries,head):
    try:http_marker=read_checked(http,'/'+MARKER,128,lambda b:require(marker(b) in (BASE,head),'HTTPS target marker is not reviewed base/head'))
    except RolloutError:raise RolloutError('PREFLIGHT HTTPS_MARKER UNVERIFIED') from None
    print('PREFLIGHT HTTPS_MARKER MATCH',flush=True)
    initial=check_probe('LOGIN_ROOT',lambda:ftp.pwd());require(isinstance(initial,str) and initial.startswith('/'),'FTP login root uncertain')
    accepted={}
    for index,cand in enumerate(CANDIDATES,1):
        try:
            check_probe('CANDIDATE',lambda:ftp.cwd(initial))
            if cand!='.':check_probe('CANDIDATE',lambda:ftp.cwd(cand))
            root=check_probe('CANDIDATE',lambda:ftp.pwd())
            if not isinstance(root,str) or not root.startswith('/'):raise ProbeError('CANDIDATE','UNVERIFIED')
            # The only candidate roots are the three fixed paths relative to initial. An alias
            # unexpectedly landing elsewhere is not evidence that the site belongs here.
            if posixpath.normpath(root)!=posixpath.normpath(posixpath.join(initial,cand)):raise ProbeError('CANDIDATE','DIRECTORY_REDIRECT')
            if root in accepted:diag(index,'CANDIDATE','DUPLICATE_ALIAS');continue
            accepted[root]=verify_candidate(ftp,root,http_marker,entries,head,index)
            diag(index,'CANDIDATE','VERIFIED')
        except ProbeError as exc:diag(index,exc.role,exc.category)
        except (RolloutError,ftplib.Error,EOFError,OSError) as exc:diag(index,'CANDIDATE',ftp_category(exc))
    if len(accepted)!=1:
        print('PREFLIGHT TARGET '+('ZERO' if not accepted else 'MULTIPLE'),flush=True)
        raise RolloutError('PREFLIGHT no unique verified FTP CMS root')
    print('PREFLIGHT TARGET UNIQUE',flush=True)
    target=next(iter(accepted.values()));ftp.cwd(target.root);require(ftp.pwd()==target.root,'FTP root changed')
    return target

@dataclass
class Change:
    path:str; before:bytes|None; after:bytes

class Transaction:
    def __init__(self,ftp,target):self.ftp=ftp;self.target=target;self.changes=[];self.temps={};self.created_dir=False;self.uncertain_dir=False
    def root(self):require(self.ftp.pwd()==self.target.root,'FTP working directory changed')
    def current(self,path):
        self.root();available=self.target.issuer_dir or self.created_dir or not path.startswith(ISSUER_DIR+'/')
        return remote_optional(self.ftp,path,available)
    def marker_is(self,data):self.root();require(remote_read(self.ftp,MARKER,128)==data,'deployment marker changed concurrently')
    def clean_temp(self,path,data):
        try:
            actual=self.current(path)
            if actual is None:self.temps.pop(path,None);return True
            if actual!=data:return False
            self.ftp.delete(path);require(self.current(path) is None,'temporary file removal failed');self.temps.pop(path,None);return True
        except Exception:return False
    def atomic(self,path,data,before,track=True):
        self.root();require(self.current(path)==before,'destination changed concurrently')
        parent,base=posixpath.split(path);extension=posixpath.splitext(base)[1]
        temp=posixpath.join(parent,'khaib-rollout-tmp-'+secrets.token_hex(16)+extension)
        require(self.current(temp) is None,'temporary name unexpectedly present')
        self.temps[temp]=data
        try:
            self.ftp.storbinary('STOR '+temp,io.BytesIO(data));require(self.current(temp)==data,'temporary upload hash mismatch')
            require(self.current(path)==before,'destination changed during upload')
            # Track *before* RNTO: connection loss may occur after the server committed the rename.
            if track:self.changes.append(Change(path,before,data))
            self.ftp.rename(temp,path)  # No DELE of an old destination, even if RNTO fails.
            require(self.current(path)==data,'installed remote bytes mismatch')
            require(self.current(temp) is None,'rename left unexpected temporary file')
            self.temps.pop(temp,None)
        finally:
            if temp in self.temps:self.clean_temp(temp,data)
    def create_directory(self):
        if self.target.issuer_dir:return
        require(not probe_dir(self.ftp,self.target.root,ISSUER_DIR),'issuer directory appeared concurrently')
        try:self.ftp.mkd(ISSUER_DIR)
        except Exception:
            self.uncertain_dir=True;raise
        self.created_dir=True
        require(probe_dir(self.ftp,self.target.root,ISSUER_DIR),'new issuer directory not verified')
    def ownership_probe(self,http):
        name='khaib-rollout-'+secrets.token_hex(16)+'.txt';payload=secrets.token_hex(32).encode('ascii')+b'\n'
        self.marker_is(self.target.old_marker)
        require(self.current(name) is None,'ownership probe name already present')
        try:
            self.atomic(name,payload,None,track=False)
            http_exact(http,'/'+name,payload,256)
        finally:
            # The nonce path was proved absent and the exact payload is ours. No arbitrary deletion.
            actual=self.current(name)
            if actual is not None:
                require(actual==payload,'unexpected ownership probe drift');self.ftp.delete(name);require(self.current(name) is None,'ownership probe cleanup failed')
    def rollback(self,http):
        ok=not self.uncertain_dir
        # A marker from another deployment is an explicit concurrency signal. Do not edit any
        # active paths even if some bytes happen to equal ours; clean only our verified temp files.
        try:
            actual_marker=remote_read(self.ftp,MARKER,128)
            permitted={self.target.old_marker}|{c.after for c in self.changes if c.path==MARKER}
            if actual_marker not in permitted:
                for path,data in list(self.temps.items()):self.clean_temp(path,data)
                return False
        except Exception:return False
        # Reverse actual commits. A bridge installer may appear twice; reverse intermediate bytes too.
        for c in reversed(self.changes):
            try:
                actual=self.current(c.path)
                if actual==c.before:continue
                if actual!=c.after:ok=False;continue
                if c.before is None:
                    self.ftp.delete(c.path);require(self.current(c.path) is None,'rollback removal failed')
                else:self.atomic(c.path,c.before,c.after,track=False)
            except Exception:ok=False
        for path,data in list(self.temps.items()):
            if not self.clean_temp(path,data):ok=False
        if self.created_dir:
            try:
                if list_names(self.ftp,ISSUER_DIR):ok=False
                else:
                    self.ftp.rmd(ISSUER_DIR);self.created_dir=False
                    if probe_dir(self.ftp,self.target.root,ISSUER_DIR):ok=False
            except Exception:ok=False
        try:
            http_exact(http,'/'+MARKER,self.target.old_marker,128)
            require(remote_read(self.ftp,MARKER,128)==self.target.old_marker,'rollback FTP marker mismatch')
            for path,b in self.target.before.items():require(self.current(path)==b,'rollback file mismatch')
            http_page(http,False)
        except Exception:ok=False
        return ok

def deployment_order(entries):
    by={e.path:e for e in entries};require(set(by)==MANDATORY and len(by)==len(entries),'unexpected activation rollout set')
    installer=by['core/installer.php']
    old_include=b"require_once __DIR__.'/license.php';";new_include=b"require_once __DIR__.'/license-v4.php';"
    require(installer.after.count(new_include)==1 and old_include not in installer.after,'installer must directly include the new licensing module')
    # Additive dependencies, legacy mapping, CSS first; activate by placing edited installer LAST.
    # The unchanged legacy core/license.php and core/license-site.php are never uploaded.
    return [by[path] for path in ('core/license-v4.php','core/license-migration.php',KEYPATH,'assets/install.css','core/installer.php')]

def preflight(ftp,http,entries,head):
    deployment_order(entries)
    target=find_target(ftp,http,entries,head)
    try:http_page(http,target.replay);http_exact(http,'/'+MARKER,target.old_marker,128)
    except RolloutError:raise RolloutError('PREFLIGHT HTTPS_PAGE_OR_MARKER UNVERIFIED') from None
    require(remote_read(ftp,MARKER,128)==target.old_marker,'PREFLIGHT FTP_MARKER CHANGED')
    print('PREFLIGHT VERIFIED: read-only identity and exact files; no FTP write or nonce.',flush=True)
    return target

def rollout(ftp,http,entries,head):
    ordered=deployment_order(entries)
    target=preflight(ftp,http,entries,head)
    if target.replay:
        print('Rollout already complete; verified exact files and HTTPS activation page.')
        return
    tx=Transaction(ftp,target)
    # Before *any* write, the full target has been matched against the reviewed baseline.
    try:
        tx.ownership_probe(http)
        tx.marker_is(target.old_marker)
        tx.create_directory()
        for entry in ordered:
            tx.marker_is(target.old_marker);tx.atomic(entry.path,entry.after,entry.before)
        for e in entries:require(tx.current(e.path)==e.after,'post-upload file verification failed')
        http_page(http,True)
        # The release becomes visible only after exact source, trust record and activation form pass.
        tx.marker_is(target.old_marker);new_marker=(head+'\n').encode('ascii');tx.atomic(MARKER,new_marker,target.old_marker)
        http_exact(http,'/'+MARKER,new_marker,128)
        http_page(http,True)
        for e in entries:require(tx.current(e.path)==e.after,'final source hash verification failed')
        require(not tx.temps,'temporary upload cleanup incomplete')
        print('Rollout verified: exact activation files, HTTPS public page and release marker.')
    except Exception:
        restored=tx.rollback(http)
        raise RolloutError('rollout failed; prior activation files/marker restored and verified' if restored else 'rollout failed; rollback incomplete or concurrent drift detected; manual review required') from None

def main(argv):
    require(len(argv)==3 and argv[1] in ('--preflight','--deploy'),'exact rollout mode and one reviewed manifest argument required')
    mode=argv[1];head,entries=parse_checkout(argv[2]);http=HTTPS()
    server=os.environ.get('FTP_SERVER');user=os.environ.get('FTP_USERNAME');password=os.environ.get('FTP_PASSWORD')
    require(isinstance(server,str) and re.fullmatch(r'[A-Za-z0-9.-]{1,253}',server) is not None and isinstance(user,str) and user and isinstance(password,str) and password,'FTP credentials missing or invalid endpoint')
    # Preserve the already-authorized ordinary FTP transport, with no protocol fallback/change.
    ftp=ftplib.FTP(timeout=40)
    try:
        try:ftp.connect(server,21,timeout=40)
        except (ftplib.Error,EOFError,OSError) as exc:raise RolloutError('PREFLIGHT FTP_CONNECT '+ftp_category(exc)) from None
        try:ftp.login(user,password)
        except (ftplib.Error,EOFError,OSError) as exc:raise RolloutError('PREFLIGHT FTP_LOGIN '+ftp_category(exc)) from None
        ftp.set_pasv(True)
        if mode=='--preflight':preflight(ftp,http,entries,head)
        else:rollout(ftp,http,entries,head)
    finally:
        try:ftp.quit()
        except Exception:ftp.close()

if __name__=='__main__':
    try:main(sys.argv)
    except RolloutError as e:print('ERROR: '+str(e),file=sys.stderr);sys.exit(1)
    except Exception:print('ERROR: rollout stopped safely; inspect CI status without exposing credentials.',file=sys.stderr);sys.exit(1)
