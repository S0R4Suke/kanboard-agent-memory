#!/usr/bin/env python3
"""Project-wide record retrieval: filters, pagination and authorization. Isolated 8091 stack only."""
from pathlib import Path
import sys
import time
import uuid
ROOT=Path(__file__).resolve().parent.parent
sys.path.insert(0,str(ROOT/'examples'))
from client import Client
URL='http://127.0.0.1:8091/jsonrpc.php'
api=Client(URL,'admin','admin')
checks=0

def check(value,label):
    global checks
    if not value: raise AssertionError(label)
    checks+=1

def rejects(callback,label):
    try: callback()
    except RuntimeError: check(True,label); return
    raise AssertionError('Expected rejection: '+label)

def ids(result): return [e['id'] for e in result['entries']]

def main():
    check(api.call('getVersion')=='v1.2.55','fixed version')
    suffix=uuid.uuid4().hex[:10]
    project=api.call('createProject',name='Project entries '+suffix)
    first=api.call('createTask',project_id=project,title='First task')
    second=api.call('createTask',project_id=project,title='Second task')
    e1=api.call('appendAgentEntry',task_id=first,kind='work_log',data={'body':'first log'},request_id='e1')
    e2=api.call('appendAgentEntry',task_id=second,kind='decision',data={'decision':'second decision','judge':'user'},request_id='e2')
    time.sleep(1.2)
    e3=api.call('updateAgentContext',task_id=first,context={'status':'first context'},expected_revision=0,request_id='e3')
    e4=api.call('appendAgentEntry',task_id=second,kind='history',data={'body':'second history'},request_id='e4')
    e5=api.call('appendAgentEntry',task_id=first,kind='work_log',data={'body':'first log 2'},request_id='e5')
    expected=[e1['id'],e2['id'],e3['id'],e4['id'],e5['id']]
    split=e3['created_at']
    check(e2['created_at']<split,'batches separated by created_at')
    everything=api.call('getAgentProjectEntries',project_id=project)
    check(ids(everything)==expected and not everything['has_more'] and everything['next_after_id']==e5['id'],'records of two tasks returned together in ID order')
    check({e['task_id'] for e in everything['entries']}=={first,second},'both tasks included')
    check(ids(api.call('getAgentProjectEntries',project_id=project,kind='work_log'))==[e1['id'],e5['id']],'kind filter')
    check(ids(api.call('getAgentProjectEntries',project_id=project,kind='context'))==[e3['id']],'context kind filter')
    check(ids(api.call('getAgentProjectEntries',project_id=project,created_from=split))==[e3['id'],e4['id'],e5['id']],'created_from inclusive')
    check(ids(api.call('getAgentProjectEntries',project_id=project,created_to=split))==[e1['id'],e2['id']],'created_to exclusive')
    check(ids(api.call('getAgentProjectEntries',project_id=project,kind='work_log',created_from=split,created_to=split+3600))==[e5['id']],'kind and range combined')
    seen,cursor,pages=[],0,0
    while True:
        page=api.call('getAgentProjectEntries',project_id=project,after_id=cursor,limit=2)
        seen.extend(ids(page)); pages+=1
        if not page['has_more']: break
        cursor=page['next_after_id']
    check(seen==expected and pages==3,'pagination returns every record once')
    for invalid in [dict(limit=101),dict(after_id='0'),dict(project_id=str(project)),dict(kind='invalid'),dict(created_from=split,created_to=split),dict(created_from=-1)]:
        rejects(lambda invalid=invalid:api.call('getAgentProjectEntries',**{**dict(project_id=project),**invalid}),'invalid arguments')
    rejects(lambda:api.call('getAgentProjectEntries',project_id=99999999),'missing project rejected')
    # Viewer reads its project; a private project without membership is denied.
    username='projviewer'+suffix
    password=uuid.uuid4().hex
    user=api.call('createUser',username=username,password=password)
    check(api.call('addProjectUser',project_id=project,user_id=user,role='project-viewer'),'viewer membership')
    viewer=Client(URL,username,password)
    check(ids(viewer.call('getAgentProjectEntries',project_id=project))==expected,'viewer reads project records')
    private=api.call('createProject',name='Private entries '+suffix,is_private=1)
    hidden=api.call('createTask',project_id=private,title='Hidden')
    api.call('appendAgentEntry',task_id=hidden,kind='work_log',data={'body':'hidden'},request_id='hidden')
    rejects(lambda:viewer.call('getAgentProjectEntries',project_id=private),'non-member private project rejected')
    check(len(api.call('getAgentProjectEntries',project_id=private)['entries'])==1,'member reads private project')
    # Existing per-task methods keep their response shape.
    per_task=api.call('getAgentEntries',task_id=first)
    check(set(per_task)=={'entries','has_more','next_after_id'},'getAgentEntries keys unchanged')
    check(set(per_task['entries'][0])==set(everything['entries'][0]),'project rows have getAgentEntries row keys')
    check(set(api.call('getAgentContext',task_id=first))=={'revision','context','updated_at','entry_id'},'getAgentContext keys unchanged')
    print(f'PASS: {checks} project entry checks')

if __name__=='__main__': main()
