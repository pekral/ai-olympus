'use strict';

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require('playwright');
const origin = new URL(process.argv[2]);
if (!['localhost', '127.0.0.1', '[::1]'].includes(origin.hostname) || !['http:', 'https:'].includes(origin.protocol)) {
    throw new Error('Cockpit browser requires a local HTTP(S) origin.');
}
const output = fs.mkdtempSync(path.join(os.tmpdir(), 'cockpit-browser-'));
process.once('exit', () => fs.rmSync(output, {recursive: true, force: true}));

const { createConnection } = require('@playwright/mcp');
const { createInterface } = require('node:readline');
const allowed = new Set(['browser_navigate', 'browser_snapshot', 'browser_click', 'browser_type', 'browser_close']);

function permitted({name, arguments: args = {}}) {
    if (!allowed.has(name) || !args || Object.hasOwn(args, 'filename')) return false;
    if (name !== 'browser_navigate') return true;
    if (typeof args.url !== 'string' || !URL.canParse(args.url)) return false;
    const url = new URL(args.url);
    return url.protocol === origin.protocol && url.origin === origin.origin && !url.username && !url.password;
}

let browser;
const transport = {
    async start() {
        const input = createInterface({input: process.stdin});
        input.on('line', line => {
            let message;
            try {
                message = JSON.parse(line);
            } catch {
                return;
            }
            if (!message || typeof message !== 'object' || Array.isArray(message)) return;
            if (message.method === 'tools/call' && !permitted(message.params ?? {})) {
                return this.send({jsonrpc:'2.0', id:message.id, error:{code:-32602, message:'Tool or argument outside Cockpit scope'}});
            }
            this.onmessage(message);
        });
        input.on('close', () => this.close());
    },
    async send(message) {
        if (Array.isArray(message.result?.tools)) {
            message.result.tools = message.result.tools.filter(tool => allowed.has(tool.name));
            for (const tool of message.result.tools) delete tool.inputSchema.properties?.filename;
        }
        process.stdout.write(JSON.stringify(message) + '\n');
    },
    async close() {
        this.onclose?.();
        await browser?.then(instance => instance.close());
    },
};

createConnection({
    // The factory below supplies a fresh non-persistent context, never a user profile.
    browser: {browserName: 'chromium', isolated: false},
    network: {allowedOrigins: [origin.origin]},
    codegen: 'none', ignoreRoots: true, webmcp: false, outputDir: output,
}, async () => {
    browser ??= chromium.launch({headless: false, chromiumSandbox: true});
    return (await browser).newContext({serviceWorkers: 'block', acceptDownloads: false});
}).then(server => server.connect(transport));
