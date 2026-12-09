#!/usr/bin/env python3
"""Parent task memory lookup through standard 'is a child of' links. Isolated 8091 stack only."""
from pathlib import Path
import sys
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

def main():
    check(api.call('getVersion')=='v1.2.55','fixed version')
    suffix=uuid.uuid4().hex[:10]
    child_of=api.call('getLinkByLabel',label='is a child of')['id']
    relates=api.call('getLinkByLabel',label='relates to')['id']
    project=api.call('createProject',name='Parents '+suffix)
    parent=api.call('createTask',project_id=project,title='Parent task')
    bare=api.call('createTask',project_id=project,title='Parent without context')
    child=api.call('createTask',project_id=project,title='Child task')
    grandchild=api.call('createTask',project_id=project,title='Grandchild task')
    related=api.call('createTask',project_id=project,title='Related task')
    lonely=api.call('createTask',project_id=project,title='No links')
    ctx={'status':'parent status','constraints':'shared rule'}
    api.call('updateAgentContext',task_id=parent,context=ctx,expected_revision=0,request_id='ctx')
    history=api.call('appendAgentEntry',task_id=parent,kind='history',data={'body':'parent history'},request_id='history')
    check(api.call('createTaskLink',task_id=child,opposite_task_id=parent,link_id=child_of)>0,'child link')
    check(api.call('createTaskLink',task_id=child,opposite_task_id=bare,link_id=child_of)>0,'second parent link')
    check(api.call('createTaskLink',task_id=grandchild,opposite_task_id=child,link_id=child_of)>0,'grandchild link')
    check(api.call('createTaskLink',task_id=child,opposite_task_id=related,link_id=relates)>0,'relates link')
    result=api.call('getAgentParents',task_id=child)
    check(set(result)=={'parents'},'response shape')
    found={p['task_id']:p for p in result['parents']}
    check(set(found)=={parent,bare},'only is-a-child-of parents, relates to excluded')
    check(found[parent]['title']=='Parent task' and found[parent]['project_id']==project and found[parent]['project_name']=='Parents '+suffix,'parent identity')
    check(found[parent]['context']==api.call('getAgentContext',task_id=parent),'parent context matches getAgentContext')
    check(found[parent]['context']['context']==ctx and found[parent]['context']['revision']==1,'parent context content')
    check(found[bare]['context']['revision']==0 and found[bare]['context']['context']=={},'parent without context')
    check(api.call('getAgentParents',task_id=lonely)=={'parents':[]},'no links gives empty list')
    check(api.call('getAgentParents',task_id=parent)=={'parents':[]},'parent side is not followed')
    check([p['task_id'] for p in api.call('getAgentParents',task_id=grandchild)['parents']]==[child],'one level only')
    # Viewer: hidden parent omitted, hidden child rejected, returned parent readable by existing methods.
    private=api.call('createProject',name='Private parents '+suffix,is_private=1)
    hidden_parent=api.call('createTask',project_id=private,title='Hidden parent')
    hidden_child=api.call('createTask',project_id=private,title='Hidden child')
    check(api.call('createTaskLink',task_id=child,opposite_task_id=hidden_parent,link_id=child_of)>0,'cross-project parent link')
    check(api.call('createTaskLink',task_id=hidden_child,opposite_task_id=parent,link_id=child_of)>0,'hidden child link')
    username='parentviewer'+suffix
    password=uuid.uuid4().hex
    user=api.call('createUser',username=username,password=password)
    check(api.call('addProjectUser',project_id=project,user_id=user,role='project-viewer'),'viewer membership')
    viewer=Client(URL,username,password)
    check(hidden_parent in {p['task_id'] for p in api.call('getAgentParents',task_id=child)['parents']},'member sees cross-project parent')
    check({p['task_id'] for p in viewer.call('getAgentParents',task_id=child)['parents']}=={parent,bare},'invisible parent omitted')
    rejects(lambda:viewer.call('getAgentParents',task_id=hidden_child),'invisible child rejected')
    rejects(lambda:api.call('getAgentParents',task_id=99999999),'missing task rejected')
    rejects(lambda:api.call('getAgentParents',task_id=str(child)),'typed task id')
    entries=viewer.call('getAgentEntries',task_id=parent,kind='history')['entries']
    check([e['id'] for e in entries]==[history['id']],'parent records readable with getAgentEntries')
    print(f'PASS: {checks} parent lookup checks')

if __name__=='__main__': main()
