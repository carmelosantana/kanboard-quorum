// Calls MCP tools and opens web pages for mcp.mjs. Accounts: manager, member, viewer, stranger, boss (an app
// admin outside the project) and reader (member with a read-only token).
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const [, , origin, file] = process.argv;
export const seed = JSON.parse(readFileSync(file, 'utf8'));
export const denied = {error: 'Access denied'};

async function rpc(as, method, params = {}) {
    const res = await fetch(origin + '/mcp', {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return res.json();
}

/** The tool's result, or {error} with its message. */
export async function call(as, name, action, args = {}) {
    const {result, error} = await rpc(as, 'tools/call', {name, arguments: {action, ...args}});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}

/** Checks that <plugin>_read and <plugin>_write are listed, small enough, and that a read-only token gets only the first. */
export async function checkTools(plugin, writeAction, writeArgs) {
    const list = async as => (await rpc(as, 'tools/list')).result.tools.filter(({name}) => name.startsWith(plugin + '_'));
    assert.deepEqual((await list('reader')).map(({name}) => name), [plugin + '_read']);
    const all = await list('member');
    assert.deepEqual(all.map(({name}) => name).sort(), [plugin + '_read', plugin + '_write']);
    const bytes = all.map(tool => JSON.stringify(tool.inputSchema).length);
    assert.ok(Math.max(...bytes) < 5000, 'schema bytes ' + bytes);
    assert.deepEqual(await call('reader', plugin + '_write', writeAction, writeArgs), {error: 'unknown tool'});
    console.log('PASS a read-only token sees only', plugin + '_read', 'and cannot write; schemas', bytes.join(' and '), 'bytes');
}

/** A signed-in web session, without a browser. Returns a function that gives a page's text. */
export async function web(name) {
    const jar = {};
    const go = async (query, options = {}) => {
        const res = await fetch(origin + '/?' + new URLSearchParams(query), {redirect: 'manual', ...options,
            headers: {Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')}});
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return res;
    };
    const login = await (await go({controller: 'AuthController', action: 'login'})).text();
    const csrf_token = login.match(/name="csrf_token" value="([^"]+)"/)[1];
    const signedIn = await go({controller: 'AuthController', action: 'check'}, {
        method: 'POST', body: new URLSearchParams({csrf_token, username: name, password: seed.users[name].password})
    });
    assert.equal(signedIn.status, 302, name + ' did not sign in');
    return async query => {
        const res = await go(query);
        assert.equal(res.status, 200, JSON.stringify(query));
        return (await res.text()).replace(/<(script|style)[^]*?<\/\1>/g, '').replace(/<[^>]+>/g, ' ').replace(/&#0?39;/g, "'")
            .replace(/&amp;/g, '&').replace(/\s+/g, ' ');
    };
}
