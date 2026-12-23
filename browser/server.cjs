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
process.argv.splice(2, Infinity, '--isolated', '--output-dir', output, '--allowed-origins', origin.origin,
    '--executable-path', chromium.executablePath(), '--codegen', 'none');
require('./node_modules/@playwright/mcp/cli.js');
