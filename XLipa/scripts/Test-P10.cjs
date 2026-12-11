// Prepared acceptance runner. Requires separate owner authorization; never provisions a runtime.
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');

const origin = 'http://127.0.0.2:18762';
const runtime = process.argv[2];
assert.match(runtime || '', /^run-[a-f0-9]{32}$/);
assert.equal(process.env.XLIPA_R27_HTTP_APPROVED, runtime, 'Separate owner HTTP authorization required');
const root = path.join(__dirname, '.staging', runtime);
assert.ok(fs.existsSync(path.join(root, 'r27-program.json')), 'Pre-approved P10 program must already exist');
const plan = JSON.parse(fs.readFileSync(path.join(root, 'r27-http-plan.json'), 'utf8'));
assert.match(plan.merchant, /^[A-Za-z0-9]{26}$/);
assert.ok(plan.owner.email.endsWith('@example.test'));
const php = process.env.XLIPA_APPROVED_PHP || 'C:/Users/hp/.config/herd/bin/php85/php.exe';
const results = [];
function grant(actor, action, resource, input = {}) {
    const spec = {merchant: plan.merchant, action, resource, method: action === 'r27.preferences.update' ? 'POST' : 'GET'};
    if (Object.keys(input).length) spec.input = input;
    return JSON.parse(execFileSync(php, ['-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'allow_url_fopen=0', path.join(__dirname, 'p10-control.php'), runtime, 'grant', actor.email, JSON.stringify(spec)], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe']}));
}
function client() {
    const cookies = new Map();
    async function request(resource, input) {
        assert.ok(resource.startsWith('/') && !resource.startsWith('//'));
        const url = new URL(resource, origin);
        assert.equal(url.origin, origin);
        const body = input ? new URLSearchParams(input).toString() : '';
        return new Promise((resolve, reject) => {
            const req = http.request(url, {method: input ? 'POST' : 'GET', headers: {Accept: 'text/html', Cookie: [...cookies].map(([k,v]) => `${k}=${v}`).join('; '), ...(input ? {Origin: origin, 'Content-Type': 'application/x-www-form-urlencoded', 'Content-Length': Buffer.byteLength(body)} : {})}}, res => {
                const chunks = [];
                res.on('data', chunk => chunks.push(chunk));
                res.on('end', () => {
                    for (const cookie of res.headers['set-cookie'] || []) {
                        const pair = cookie.split(';')[0], equal = pair.indexOf('=');
                        cookies.set(pair.slice(0, equal), pair.slice(equal + 1));
                    }
                    resolve({status: res.statusCode, body: Buffer.concat(chunks), headers: res.headers});
                });
            });
            req.setTimeout(30000, () => req.destroy(Error('P10 timeout; do not replay mutations')));
            req.on('error', reject);
            req.end(body);
        });
    }
    return {request};
}
async function login(browser, actor) {
    const page = await browser.request('/xlipasignin.html');
    const token = page.body.toString().match(/name="_token"[^>]*value="([^"]+)"/);
    assert.ok(token, 'Ordinary login CSRF');
    const response = await browser.request('/login', {_token: token[1], email: actor.email, password: actor.password});
    assert.equal(response.status, 302);
    const account = await browser.request('/account');
    return account.body.toString().match(/name="_token"[^>]*value="([^"]+)"/)[1];
}
async function main() {
    const owner = client(), base = '/merchants/' + plan.merchant;
    const csrf = await login(owner, plan.owner);
    for (const [action, resource] of [['r27.reports.read', base + '/reports'], ['r27.notifications.read', base + '/notifications']]) {
        grant(plan.owner, action, resource);
        const response = await owner.request(resource);
        assert.equal(response.status, 200);
        assert.match(response.headers['cache-control'], /no-store/);
        assert.equal((await owner.request(resource + '?merchant_id=forged')).status, 403);
        results.push({action, status: 200});
    }
    const preference = base + '/notifications/preferences';
    grant(plan.owner, 'r27.preferences.update', preference, {mode: 'daily'});
    assert.equal((await owner.request(preference, {mode: 'daily'})).status, 419);
    assert.equal((await owner.request(preference, {_token: csrf, mode: 'daily'})).status, 302);
    assert.equal((await owner.request(preference, {_token: csrf, mode: 'daily'})).status, 403);
    results.push({action: 'r27.preferences.update', csrf: 419, replay: 403});
    for (const format of ['csv', 'pdf', 'xlsx']) {
        const resource = base + '/reports/export/' + format;
        grant(plan.owner, 'r27.reports.export', resource);
        const response = await owner.request(resource);
        assert.equal(response.status, 200);
        assert.ok(response.body.length > 20);
        if (format === 'pdf') assert.ok(response.body.subarray(0, 8).equals(Buffer.from('%PDF-1.4')));
        if (format === 'xlsx') assert.equal(response.body.subarray(0, 2).toString(), 'PK');
        assert.equal((await owner.request(resource)).status, 403);
        results.push({action: 'r27.reports.export', format, replay: 403});
    }
    for (const document of plan.documents || []) {
        assert.match(document.source, /^[a-f0-9-]{36}$/);
        assert.ok(['payment', 'settlement', 'notification'].includes(document.kind));
        const resource = document.kind === 'notification' ? `${base}/notifications/${document.source}/document` : `${base}/documents/${document.kind}/${document.source}`;
        const action = 'r27.documents.' + document.kind;
        grant(plan.owner, action, resource);
        const first = await owner.request(resource);
        assert.equal(first.status, 200);
        assert.ok(first.body.subarray(0, 8).equals(Buffer.from('%PDF-1.4')));
        assert.equal((await owner.request(resource)).status, 403);
        grant(plan.owner, action, resource);
        assert.deepEqual((await owner.request(resource)).body, first.body);
        results.push({action, stableContent: true, replay: 403});
    }
    if (plan.chief) {
        assert.ok(plan.chief.email.endsWith('@example.test'));
        const chief = client();
        await login(chief, plan.chief);
        for (const format of [null, 'csv', 'pdf']) {
            const input = format ? {format} : {};
            grant(plan.chief, format ? 'r27.chief.reports.export' : 'r27.chief.reports.read', '/admin/reports', input);
            const response = await chief.request('/admin/reports' + (format ? '?format=' + format : ''));
            assert.equal(response.status, 200);
            assert.ok(!response.body.toString().includes(plan.owner.email), 'Chief contact redaction');
        }
    }
    console.log(JSON.stringify({runtime, fictional_only: true, results, note: 'No provisioning, financial mutation, sweep, delivery or load burst was performed by this runner'}));
}
main().catch(() => {console.error('P10 acceptance failed or unresolved; retain server/command evidence and do not automatically replay.'); process.exitCode = 1;});
