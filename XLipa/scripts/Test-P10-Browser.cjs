// Prepared browser runner. No owner browser attachment and no runtime provisioning.
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const assert = require('node:assert/strict');
const {spawn, execFileSync} = require('node:child_process');
const runtime = process.argv[2];
assert.match(runtime || '', /^run-[a-f0-9]{32}$/);
assert.equal(process.env.XLIPA_R27_HTTP_APPROVED, runtime, 'Separate owner browser/HTTP authorization required');
const origin = 'http://127.0.0.2:18762';
const root = path.join(__dirname, '.staging', runtime);
assert.ok(fs.existsSync(path.join(root, 'r27-program.json')));
const plan = JSON.parse(fs.readFileSync(path.join(root, 'r27-http-plan.json'), 'utf8'));
assert.match(plan.merchant, /^[A-Za-z0-9]{26}$/);
assert.ok(plan.owner.email.endsWith('@example.test'));
const php = process.env.XLIPA_APPROVED_PHP || 'C:/Users/hp/.config/herd/bin/php85/php.exe';
function grant(actor, action, resource) {
    execFileSync(php, ['-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'allow_url_fopen=0', path.join(__dirname, 'p10-control.php'), runtime, 'grant', actor.email, JSON.stringify({merchant: plan.merchant, action, resource, method: 'GET'})], {stdio: ['ignore', 'pipe', 'pipe']});
}
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
async function main() {
    const chrome = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe'].find(fs.existsSync);
    assert.ok(chrome);
    const owned = fs.mkdtempSync(path.join(os.tmpdir(), 'xlipa-r27-browser-'));
    const profile = path.join(owned, 'profile');
    const evidence = path.join(__dirname, '..', '.recovery', 'r27-browser-' + Date.now());
    fs.mkdirSync(evidence);
    const browser = spawn(chrome, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--disable-background-networking', '--disable-component-update', '--disable-sync', '--remote-debugging-address=127.0.0.1', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], {windowsHide: true, stdio: 'ignore'});
    let socket;
    const errors = [], blocked = [], results = [];
    let phase = 'startup';
    // Never persist request URLs, headers, console text, DOM contents or exception messages.
    const resourceKind = url => {
        try {
            const {pathname} = new URL(url);
            return /favicon/i.test(pathname) ? 'favicon' : /logo/i.test(pathname) ? 'logo' : 'other';
        } catch {return 'unknown';}
    };
    const failedResponses = [];
    try {
        const portFile = path.join(profile, 'DevToolsActivePort');
        for (let i = 0; i < 150 && !fs.existsSync(portFile); i++) await pause(100);
        const [port, endpoint] = fs.readFileSync(portFile, 'utf8').trim().split(/\r?\n/);
        assert.match(port, /^\d+$/);
        assert.match(endpoint, /^\/devtools\/browser\/[a-f0-9-]+$/);
        socket = new WebSocket(`ws://127.0.0.1:${port}${endpoint}`);
        await new Promise((resolve, reject) => {socket.addEventListener('open', resolve, {once: true}); socket.addEventListener('error', reject, {once: true});});
        let serial = 0;
        const pending = new Map();
        socket.addEventListener('message', event => {
            const data = JSON.parse(event.data), item = pending.get(data.id);
            if (item) {pending.delete(data.id); clearTimeout(item.timer); data.error ? item.reject(Error(data.error.message)) : item.resolve(data.result);}
            if (data.method === 'Runtime.exceptionThrown') errors.push({phase,source:'browser exception'});
            if (data.method === 'Log.entryAdded' && data.params.entry.level === 'error') {
                const {source,url} = data.params.entry;
                errors.push({phase,source,kind:resourceKind(url)});
            }
            if (data.method === 'Network.responseReceived' && data.params.response.status >= 400) {
                const {status,url} = data.params.response;
                failedResponses.push({phase,status,type:data.params.type,kind:resourceKind(url)});
            }
        });
        const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
            const id = ++serial, timer = setTimeout(() => {pending.delete(id); reject(Error('CDP timeout'));}, 30000);
            pending.set(id, {resolve, reject, timer});
            socket.send(JSON.stringify({id, method, params, ...(sessionId ? {sessionId} : {})}));
        });
        const {targetId} = await send('Target.createTarget', {url: 'about:blank'});
        const {sessionId} = await send('Target.attachToTarget', {targetId, flatten: true});
        const command = (method, params = {}) => send(method, params, sessionId);
        await command('Page.enable'); await command('Network.enable'); await command('Runtime.enable'); await command('Log.enable');
        socket.addEventListener('message', event => {
            const data = JSON.parse(event.data);
            if (data.method !== 'Fetch.requestPaused') return;
            const request = data.params.request, url = new URL(request.url);
            const allowed = url.origin === origin && (request.method === 'GET' || (request.method === 'POST' && url.pathname === '/login'));
            if (!allowed) blocked.push({phase,local:url.origin === origin,type:data.params.resourceType,kind:resourceKind(request.url)});
            command(allowed ? 'Fetch.continueRequest' : 'Fetch.failRequest', {requestId: data.params.requestId, ...(!allowed ? {errorReason: 'BlockedByClient'} : {})}).catch(() => {});
        });
        await command('Fetch.enable', {patterns: [{urlPattern: '*', requestStage: 'Request'}]});
        async function evaluate(expression) {
            const result = await command('Runtime.evaluate', {expression, awaitPromise: true, returnByValue: true});
            assert.ok(!result.exceptionDetails);
            return result.result.value;
        }
        async function ready(resource) {
            for (let i = 0; i < 300; i++) {
                const state = await evaluate('({path:location.pathname,ready:document.readyState})');
                if (state.path === resource && state.ready === 'complete') return;
                await pause(100);
            }
            throw Error('Navigation timeout');
        }
        async function navigate(resource) {await command('Page.navigate', {url: origin + resource}); await ready(resource);}
        const groups = [{actor: plan.owner, pages: [['r27.reports.read', '/merchants/' + plan.merchant + '/reports'], ['r27.notifications.read', '/merchants/' + plan.merchant + '/notifications']]}];
        if (plan.chief) groups.push({actor: plan.chief, pages: [['r27.chief.reports.read', '/admin/reports']]});
        for (const group of groups) {
            phase = group.actor === plan.owner ? 'merchant login' : 'chief login';
            assert.ok(group.actor.email.endsWith('@example.test'));
            await command('Network.clearBrowserCookies');
            await navigate('/xlipasignin.html');
            await evaluate(`(()=>{document.querySelector('input[name=email]').value=${JSON.stringify(group.actor.email)};document.querySelector('input[name=password]').value=${JSON.stringify(group.actor.password)};document.querySelector('input[name=password]').form.requestSubmit();})()`);
            await ready('/account');
            for (const [action, resource] of group.pages) {
                phase = action;
                grant(group.actor, action, resource);
                await navigate(resource);
                for (const [width, height] of [[1440,1000], [768,1024], [390,844]]) {
                    await command('Emulation.setDeviceMetricsOverride', {width,height,deviceScaleFactor:1,mobile:width < 500});
                    const metrics = await evaluate(`({
                        width:innerWidth,scroll:document.documentElement.scrollWidth,text:document.body.innerText,
                        brokenImages:[...document.images].filter(img => img.complete && !img.naturalWidth).length,
                        oversizedIcons:[...document.querySelectorAll('nav svg, aside svg, [role="navigation"] svg, a svg, button svg')]
                            .filter(svg => svg.getBoundingClientRect().height > 64).length
                    })`);
                    assert.ok(metrics.scroll <= metrics.width + 1, 'No horizontal overflow');
                    assert.ok(!/Independent fictional P10 admission is unavailable|Server Error/.test(metrics.text));
                    assert.ok(!metrics.text.includes(group.actor.password));
                    const shot = await command('Page.captureScreenshot', {format:'png',captureBeyondViewport:false});
                    fs.writeFileSync(path.join(evidence, action + '-' + width + '.png'), Buffer.from(shot.data,'base64'));
                    results.push({action,width,scroll:metrics.scroll,brokenImages:metrics.brokenImages,oversizedIcons:metrics.oversizedIcons});
                }
            }
        }
        phase = 'final assertions';
        assert.deepEqual(errors, []);
        assert.deepEqual(blocked, []);
        assert.deepEqual(failedResponses, []);
        assert.ok(results.every(row => !row.brokenImages && !row.oversizedIcons));
        fs.writeFileSync(path.join(evidence, 'qa.json'), JSON.stringify({runtime, fictional_only:true, results, errors, blocked}, null, 2));
        console.log(JSON.stringify({evidence, checks:results.length, note:'Exports/preferences are covered separately by the bounded HTTP runner; no financial or delivery action is performed'}));
    } catch (error) {
        fs.writeFileSync(path.join(evidence, 'qa-failed.json'),
            JSON.stringify({runtime,fictional_only:true,phase,results,errors,blocked,failedResponses}, null, 2),
            {flag:'wx',mode:0o600});
        throw error;
    } finally {
        if (socket) socket.close();
        browser.kill();
    }
}
main().catch(() => {console.error('P10 browser verification failed; preserve evidence.'); process.exitCode = 1;});
