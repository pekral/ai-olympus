'use strict';

const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { createServer } = require('node:http');
const { createInterface } = require('node:readline');
const path = require('node:path');

const server = createServer((_, response) => {
    response.setHeader('Content-Type', 'text/html');
    response.end('<button onclick="this.textContent=42">Calculate</button>');
});
server.listen(0, '127.0.0.1', async () => {
    const url = 'http://127.0.0.1:' + server.address().port;
    const child = spawn(process.execPath, [path.join(__dirname, 'server.cjs'), url], {stdio: ['pipe', 'pipe', 'inherit']});
    const lines = createInterface({input: child.stdout})[Symbol.asyncIterator]();
    const timeout = setTimeout(() => {
        process.exitCode = 1;
        child.kill();
    }, 30000);
    child.once('exit', code => {
        clearTimeout(timeout);
        assert.equal(code, 0);
    });
    let id = 0;
    async function request(method, params) {
        child.stdin.write(JSON.stringify({jsonrpc:'2.0', id: ++id, method, params}) + '\n');
        for (;;) {
            const line = await lines.next();
            assert.ok(!line.done, 'MCP connection closed');
            const result = JSON.parse(line.value);
            if (result.id !== id) continue;
            assert.equal(result.error, undefined);
            return result.result;
        }
    }
    async function tool(name, args) {
        const result = await request('tools/call', {name, arguments: args});
        const text = result.content.map(part => part.text).join('\n');
        assert.ok(!result.isError, text);
        return text;
    }
    try {
        await request('initialize', {protocolVersion:'2025-06-18', capabilities:{}, clientInfo:{name:'cockpit-test', version:'1'}});
        child.stdin.write('{"jsonrpc":"2.0","method":"notifications/initialized"}\n');
        const { tools } = await request('tools/list', {});
        assert.deepEqual(tools.map(tool => tool.name).sort(), ['browser_click','browser_close','browser_navigate','browser_snapshot','browser_type']);
        await assert.rejects(request('tools/call', {name:'browser_file_upload', arguments:{}}), /outside Cockpit scope/);
        await assert.rejects(request('tools/call', {name:'browser_navigate', arguments:{url:'http://localhost:1'}}), /outside Cockpit scope/);
        await tool('browser_navigate', {url});
        const snapshot = await tool('browser_snapshot', {});
        const ref = snapshot.match(/button "Calculate" \[ref=(\w+)\]/)?.[1];
        assert.ok(ref, snapshot);
        await tool('browser_click', {target:ref});
        assert.match(await tool('browser_snapshot', {}), /button "42"/);
        await tool('browser_close', {});
        console.log('Chromium MCP click passed');
    } finally {
        child.stdin.end();
        server.close();

    }
});
