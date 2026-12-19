// The Quorum tools against the poll page and the scheduled task. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, seed, web} from './mcp-client.mjs';

const project_id = seed.project;
const read = (as, action, args) => call(as, 'quorum_read', action, args);
const write = (as, action, args) => call(as, 'quorum_write', action, args);
const swap = {project_id, title: 'Seed & plant swap', note: 'Bring a list', times: ['2031-01-14T14:00-05:00', '2031-01-15T19:30Z']};
await checkTools('quorum', 'create', swap);

const created = await write('member', 'create', {...swap, request_key: 'swap'});
const poll_id = created.item.id;
assert.deepEqual(created.item.options.map(({start}) => start), ['2031-01-14T19:00:00Z', '2031-01-15T19:30:00Z']);
assert.deepEqual([created.item.organizer, created.item.organizer_zone, created.item.length_minutes], ['member', 'America/New_York', 60]);
assert.deepEqual(await write('member', 'create', {...swap, request_key: 'swap'}), created);
const [early, late] = created.item.options.map(({id}) => id);
await write('member', 'answer', {poll_id, option_id: early, answer: 'maybe'});
const answered = await write('viewer', 'answer', {poll_id, option_id: late, answer: 'yes'});
assert.deepEqual([answered.item.best_option_id, answered.item.my_answers], [late, [{option_id: late, answer: 'yes'}]]);
const seen = (await read('reader', 'get', {poll_id})).item;
assert.deepEqual([seen.my_answers, seen.pending.map(({name}) => name)], [[{option_id: early, answer: 'maybe'}], ['manager']]);
assert.deepEqual((await read('reader', 'list', {project_id})).items.map(({id, answered}) => [id, answered]), [[poll_id, 2]]);
console.log('PASS create with offsets once, answer as two people, read the best time and who is waiting');

const open = await web('member');
const page = () => open({controller: 'QuorumController', action: 'show', plugin: 'Quorum', project_id, poll_id});
const before = await page();
assert.ok(before.includes(swap.title) && before.includes('Tue 14 Jan 2031') && /14:00|2:00 ?pm/i.test(before), 'the page shows the first time in New York');
const scheduled = await write('member', 'schedule', {poll_id, revision: seen.revision, option_id: seen.best_option_id});
const task_id = scheduled.item.task_id;
assert.ok(task_id > 0 && !scheduled.notice, JSON.stringify(scheduled));
assert.match((await write('viewer', 'answer', {poll_id, option_id: early, answer: 'no'})).error, /answers are locked/);
const task = await open({controller: 'TaskViewController', action: 'show', project_id, task_id});
assert.ok(task.includes(swap.title) && task.includes('Wed 15 Jan 2031, 14:30–15:30 (America/New_York)'), 'the task has the time');
const reopened = await write('member', 'reopen', {poll_id, revision: scheduled.item.revision});
const moved = await write('manager', 'schedule', {poll_id, revision: reopened.item.revision, option_id: early});
assert.equal(moved.item.task_id, task_id);
assert.ok((await open({controller: 'TaskViewController', action: 'show', project_id, task_id})).includes('Tue 14 Jan 2031, 14:00–15:00'));
assert.match((await write('member', 'cancel', {poll_id, revision: moved.item.revision})).error, /Reopen the poll/);
const again = await write('member', 'reopen', {poll_id, revision: moved.item.revision});
const updated = await write('member', 'update', {poll_id, revision: again.item.revision, title: 'Plant swap'});
assert.equal(updated.item.note, swap.note);
assert.ok((await page()).includes('Plant swap'));
assert.match((await write('member', 'cancel', {poll_id, revision: 1})).error, /changed since that revision/);
assert.equal((await write('member', 'cancel', {poll_id, revision: updated.item.revision})).item.status, 'cancelled');
console.log('PASS schedule one task, reopen and move it, update, cancel; the pages show the same');

const revision = updated.item.revision + 1;
const manage = {update: {title: 'x'}, schedule: {option_id: early}, cancel: {}, reopen: {}};
assert.deepEqual(await write('viewer', 'create', swap), denied);
for (const as of ['viewer', 'stranger', 'boss']) {
    for (const [action, args] of Object.entries(manage)) assert.deepEqual(await write(as, action, {poll_id, revision, ...args}), denied, as + ' ' + action);
}
for (const as of ['stranger', 'boss']) {
    assert.deepEqual(await write(as, 'create', swap), denied);
    assert.deepEqual(await write(as, 'answer', {poll_id, option_id: early, answer: 'yes'}), denied);
    assert.deepEqual(await read(as, 'get', {poll_id}), denied);
    assert.deepEqual(await read(as, 'list', {project_id}), denied);
}
assert.deepEqual(await read('member', 'get', {poll_id: 99999}), denied);
assert.match((await write('member', 'create', {...swap, times: ['2031-01-14T14:00']})).error, /^times\[0\]: Use a start with its offset/);
assert.equal((await read('member', 'list', {project_id})).items.length, 0);
console.log('PASS a viewer may only answer, a stranger and an app admin are denied, bad values change nothing');
