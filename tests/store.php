<?php
// Standalone persistence tests: php tests/store.php (pdo_sqlite required).
$pluginRoot = getenv('AGENT_MEMORY_PLUGIN_DIR') ?: __DIR__.'/../AgentMemory';
require $pluginRoot.'/Model/Store.php';
require $pluginRoot.'/Schema/Sqlite.php';

use Kanboard\Plugin\AgentMemory\Model\Store;

$checks = 0;
function check($condition, $message) {
    global $checks;
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
}
function rejects($callback, $message) {
    try { $callback(); } catch (InvalidArgumentException | RuntimeException $e) { check(true, $message); return; }
    throw new RuntimeException('Expected rejection: '.$message);
}
$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('CREATE TABLE tasks (id INTEGER PRIMARY KEY, project_id INTEGER, title TEXT)');
$pdo->exec("INSERT INTO tasks VALUES (1,1,'Task'), (2,1,'Other')");
\Kanboard\Plugin\AgentMemory\Schema\version_1($pdo);
\Kanboard\Plugin\AgentMemory\Schema\version_2($pdo);
\Kanboard\Plugin\AgentMemory\Schema\version_3($pdo);
$store = new Store($pdo);
$task = array('id' => 1, 'project_id' => 1, 'title' => 'Task');
$actor = array('id' => 1, 'name' => 'human', 'type' => 'ai', 'agent' => 'test');
$append = function ($kind, $data, $key, $revision = null) use ($store, $task, $actor) { return $store->append($task, $kind, $data, $key, $actor, $revision); };
check($store->getContext(1)['revision'] === 0, 'empty context');
$first = $append('work_log', array('body' => '調査結果 % _ <script>alert(1)</script>'), 'once');
check($append('work_log', array('body' => '調査結果 % _ <script>alert(1)</script>'), 'once') === $first, 'retry returns original');
rejects(fn() => $append('work_log', array('body' => 'different'), 'once'), 'key conflict');
$correction = $store->change($task, $first['id'], 'edit', array('body' => '修正後の内容'), 1, 'log-correction', $actor);
check($store->entry(1, $first['id']) === $first, 'work log original preserved');
check($correction['id'] === $first['id'], 'work log edit retains ID');
check(count($store->messages(1, 'work_log')['entries']) === 1, 'edit uses one message');
check($store->message(1, $first['id'])['data']['body'] === '修正後の内容', 'current body comes from latest correction');
$edited = $store->change($task, $first['id'], 'edit', array('body' => '編集した内容'), 2, 'edit1', $actor);
check($edited['id'] === $first['id'] && $edited['revision'] === 3, 'edit keeps stable message ID');
check(count($store->messages(1, 'work_log')['entries']) === 1, 'edit creates no visible row');
check($store->entry(1, $first['id']) === $first, 'original append remains immutable after edit');
check($store->change($task, $first['id'], 'edit', array('body' => '編集した内容'), 2, 'edit1', $actor) === $edited, 'edit retry is idempotent');
rejects(fn() => $store->change($task, $first['id'], 'edit', array('body' => '競合'), 2, 'stale-edit', $actor), 'stale edit rejected');
rejects(fn() => $store->change($task, $first['id'], 'edit', array('body' => '衝突'), 3, 'once', $actor), 'append key cannot be reused for edit');
$deleted = $store->change($task, $first['id'], 'delete', null, 3, 'delete1', $actor);
check($deleted['deleted_at'] !== null && !$store->messages(1, 'work_log')['entries'], 'delete removes visible message');
check($store->change($task, $first['id'], 'delete', null, 3, 'delete1', $actor) === $deleted, 'delete retry is idempotent');
check($store->message(1, $first['id']) === null, 'deleted message unavailable to normal reader');
check(count($store->changes(1, $first['id'])['changes']) === 3, 'edits and deletion audit snapshots retained');
check(count($store->taskChanges(1)['changes']) === 3 && !$store->taskChanges(2)['changes'], 'task audit includes deletion and isolates tasks');
$auditPage = $store->taskChanges(1, 0, 2);
$auditNext = $store->taskChanges(1, $auditPage['next_after_id'], 2);
check($auditPage['has_more'] && count($auditNext['changes']) === 1 && $auditNext['changes'][0]['operation'] === 'delete', 'task audit cursor has no gaps or duplicates');
check($store->changes(1, $first['id'])['changes'][1]['before']['data']['body'] === '修正後の内容', 'pre-edit content retained');
rejects(fn() => $append('work_log', array('body' => 'stale correction', 'action' => 'correction', 'supersedes_id' => $first['id']), 'bypass-cas'), 'append cannot bypass edit revision checks');
rejects(fn() => $append('work_log', array('body' => '別の記録'), 'delete1'), 'delete key cannot be reused for append');
rejects(fn() => $store->change($task, $first['id'], 'edit', array('body' => '復活'), 4, 'resurrect', $actor), 'editing deleted message rejected');
check($store->entry(2, $first['id']) === null, 'correction form read scoped to task');
rejects(fn() => $append('work_log', array('body' => 'invalid', 'action' => 'correction'), 'log-no-reference'), 'work log correction requires target');
$a = $append('context', array('status' => 'investigating', 'unresolved' => 'A'), 'ctx1', 0);
$b = $append('context', array('status' => 'verified'), 'ctx2', 1);
check($store->getContext(1)['revision'] === 2, 'revision increments');
check($append('context', array('status' => 'investigating', 'unresolved' => 'A'), 'ctx1', 0) === $a, 'old context retry');
rejects(fn() => $append('context', array('status' => 'stale'), 'ctx3', 0), 'stale context');
check(count($store->entries(1, 'context')['entries']) === 2, 'all context snapshots retained');
$decision = $append('decision', array('decision' => 'SQLite', 'judge' => 'user'), 'decision1');
rejects(fn() => $append('work_log', array('body' => 'invalid', 'action' => 'correction', 'supersedes_id' => $decision['id']), 'cross-kind'), 'work log correction rejects decision reference');
$withdrawal = $append('decision', array('decision' => 'Retract', 'judge' => 'user', 'action' => 'withdrawal', 'supersedes_id' => $decision['id']), 'decision2');
check(count($store->entries(1, 'decision')['entries']) === 2, 'withdrawal appends');
rejects(fn() => $store->append(array('id' => 2, 'project_id' => 1, 'title' => 'Other'), 'decision', array('decision' => 'wrong task', 'judge' => 'user', 'supersedes_id' => $decision['id']), 'cross', $actor), 'cross-task reference');
foreach (array(array('body' => ''), array('body' => 'x', 'unknown' => 'x'), array('body' => str_repeat('x', 65537)), array('body' => "\xFF"), array('body' => "a\0b")) as $i => $data) {
    rejects(fn() => $append('history', $data, 'invalid'.$i), 'input validation');
}
rejects(fn() => $append('decision', array('decision' => 'x', 'judge' => 'u', 'action' => 'correction'), 'badcorrection'), 'correction reference required');
rejects(fn() => $append('decision', array('decision' => 'x', 'judge' => 'u', 'decided_at' => '2026-02-30T00:00:00Z'), 'baddate'), 'date validation');
rejects(fn() => $store->entries(1, '', 0, 101), 'bounded pages');
rejects(fn() => $store->entries(1, '', '0'), 'typed cursor');
check(count($store->entries(1, '', 0, 100, '% _')['entries']) === 1, 'literal search');
check(count($store->entries(1, '', 0, 100, "' OR 1=1 --")['entries']) === 0, 'bound search');
check(count($store->entries(2)['entries']) === 0, 'task isolation');
$page1 = $store->entries(1, '', 0, 2);
$page2 = $store->entries(1, '', $page1['next_after_id'], 2);
check($page1['has_more'] && $page2['entries'][0]['id'] > $page1['next_after_id'], 'cursor pagination');
$before = $pdo->query('SELECT count(*) FROM agent_memory_entries')->fetchColumn();
$pdo->exec("CREATE TRIGGER fail_context BEFORE INSERT ON agent_memory_contexts BEGIN SELECT RAISE(ABORT, 'injected failure'); END");
rejects(fn() => $append('context', array('status' => 'rollback'), 'fail', 2), 'transaction rollback');
check($pdo->query('SELECT count(*) FROM agent_memory_entries')->fetchColumn() === $before && $store->getContext(1)['revision'] === 2, 'no partial snapshot or context');
$pdo->exec('DROP TRIGGER fail_context');
$pdo->exec('DELETE FROM tasks WHERE id=1');
check($pdo->query('SELECT count(*) FROM agent_memory_entries')->fetchColumn() === $before, 'task deletion retains entries');
check($pdo->query('SELECT count(*) FROM agent_memory_entries WHERE task_id IS NULL')->fetchColumn() === $before, 'task deletion detaches entries');
$pdo->exec("INSERT INTO tasks VALUES (1,2,'Reused ID')");
check(!$store->entries(1)['entries'] && $store->getContext(1)['revision'] === 0, 'reused task id isolated');
check(!$store->taskChanges(1)['changes'], 'task audit does not expose records from a deleted task with a reused ID');
rejects(fn() => $append('history', array('body' => 'moved'), 'move'), 'task move race');
$pdo->exec('UPDATE tasks SET project_id=1 WHERE id=1');
rejects(fn() => $append('work_log', array('body' => '調査結果 % _ <script>alert(1)</script>'), 'once'), 'deleted task retry rejected even in same project');
check(!$store->entries(1)['entries'], 'old retry never inserted into reused task');
// Project-wide retrieval. Runs last so the deletion checks above keep their exact counts.
$pdo->exec("INSERT INTO tasks VALUES (3,2,'Project two A'), (4,2,'Project two B'), (5,1,'Project one')");
$taskA = array('id' => 3, 'project_id' => 2, 'title' => 'Project two A');
$taskB = array('id' => 4, 'project_id' => 2, 'title' => 'Project two B');
$taskC = array('id' => 5, 'project_id' => 1, 'title' => 'Project one');
$p1 = $store->append($taskA, 'work_log', array('body' => 'A log'), 'p1', $actor);
$p2 = $store->append($taskB, 'decision', array('decision' => 'B decision', 'judge' => 'user'), 'p2', $actor);
$p3 = $store->append($taskA, 'history', array('body' => 'A history'), 'p3', $actor);
$p4 = $store->append($taskB, 'context', array('status' => 'B context'), 'p4', $actor, 0);
$p5 = $store->append($taskA, 'work_log', array('body' => 'A log 2'), 'p5', $actor);
$other = $store->append($taskC, 'work_log', array('body' => 'project one'), 'p6', $actor);
$stamp = $pdo->prepare('UPDATE agent_memory_entries SET created_at=? WHERE id=?');
foreach (array(array(1000, $p1), array(2000, $p2), array(3000, $p3), array(4000, $p4), array(5000, $p5), array(3000, $other)) as $pair) {
    $stamp->execute(array($pair[0], $pair[1]['id']));
}
$ids = fn($result) => array_map(fn($e) => $e['id'], $result['entries']);
$all = $store->projectEntries(2, '', 0, 100);
check($ids($all) === array($p1['id'], $p2['id'], $p3['id'], $p4['id'], $p5['id']) && !$all['has_more'], 'project entries span tasks in ID order');
check($all['entries'][0]['data'] === array('body' => 'A log') && $all['entries'][0]['created_at'] === 1000 && !isset($all['entries'][0]['payload']), 'project entries decoded like getAgentEntries');
check($ids($store->projectEntries(1, '', 0, 100)) === array($other['id']), 'project isolation and deleted task records excluded');
check($ids($store->projectEntries(2, 'work_log', 0, 100)) === array($p1['id'], $p5['id']), 'kind filter');
check($ids($store->projectEntries(2, 'context', 0, 100)) === array($p4['id']), 'context kind filter');
check($ids($store->projectEntries(2, '', 0, 100, 2000, 4000)) === array($p2['id'], $p3['id']), 'created_from inclusive and created_to exclusive');
check($ids($store->projectEntries(2, '', 0, 100, 4000)) === array($p4['id'], $p5['id']), 'created_from only');
check($ids($store->projectEntries(2, '', 0, 100, 0, 2000)) === array($p1['id']), 'created_to only');
check($ids($store->projectEntries(2, 'work_log', 0, 100, 2000, 6000)) === array($p5['id']), 'kind and range combined');
$seen = array(); $cursor = 0; $pages = 0;
do {
    $page = $store->projectEntries(2, '', $cursor, 2);
    $seen = array_merge($seen, $ids($page));
    $cursor = $page['next_after_id'];
    $pages++;
} while ($page['has_more']);
check($seen === $ids($all) && $pages === 3, 'project cursor has no gaps or duplicates');
$empty = $store->projectEntries(2, '', $cursor, 2);
check(!$empty['entries'] && !$empty['has_more'] && $empty['next_after_id'] === $cursor, 'empty page keeps cursor');
rejects(fn() => $store->projectEntries(2, '', 0, 101), 'project bounded pages');
rejects(fn() => $store->projectEntries(2, '', '0'), 'project typed cursor');
rejects(fn() => $store->projectEntries('2'), 'project typed id');
rejects(fn() => $store->projectEntries(0), 'project id positive');
rejects(fn() => $store->projectEntries(2, 'unknown'), 'project unknown kind');
rejects(fn() => $store->projectEntries(2, '', 0, 50, 3000, 3000), 'empty range rejected');
rejects(fn() => $store->projectEntries(2, '', 0, 50, 4000, 3000), 'reversed range rejected');
rejects(fn() => $store->projectEntries(2, '', 0, 50, -1), 'negative created_from rejected');
$pdo->exec('UPDATE tasks SET project_id=1 WHERE id=3');
check($ids($store->projectEntries(2, '', 0, 100)) === array($p2['id'], $p4['id']), 'moved task leaves old project');
check($ids($store->projectEntries(1, '', 0, 100)) === array($p1['id'], $p3['id'], $p5['id'], $other['id']), 'moved task records follow current project');
$pdo->exec('DELETE FROM tasks WHERE id=4');
check(!$store->projectEntries(2, '', 0, 100)['entries'], 'deleted task records not returned');
echo "PASS: $checks persistence checks\n";
