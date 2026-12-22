'use strict';
// Run through Review-LocalStaging.ps1. No HTTP listener, saved profile or browser credentials.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {performance} = require('node:perf_hooks');
const [lab, runtime, operation] = process.argv.slice(2);
let browser, timer;
let stage = 'validation';

async function main() {
  assert.match(lab, /^XLipaLab-[a-f0-9]{32}$/);
  assert.match(runtime, /^run-[a-f0-9]{32}$/);
  assert.ok(['Review','CheckReview'].includes(operation));
  const checking = operation === 'CheckReview';
  const scripts = path.join(process.env.LOCALAPPDATA, lab, 'scripts');
  const root = path.join(scripts, '.staging', runtime);
  const {runtimeContext, PHP_OPTIONS} = require(path.join(scripts,'r26-four-worker-proxy.cjs'));
  const {client, token} = require(path.join(scripts,'Test-R27-Acceptance.cjs'));
  const plan = runtimeContext(runtime);
  const origin = 'http://127.0.0.2:18762';
  assert.equal(plan.origin, origin);
  assert.equal(plan.phase, 'p10');
  const php = (file,...args) => JSON.parse(execFileSync(path.join(process.env.USERPROFILE,'.config/herd/bin/php85/php.exe'),
    [...PHP_OPTIONS,path.join(scripts,file),...args],{encoding:'utf8',stdio:['ignore','pipe','pipe'],timeout:90000}));
  const fixture = php('r27-acceptance-fixtures.php',runtime,'verify');
  for (const field of ['runtime','generation','release','store']) assert.deepEqual(fixture[field],plan[field]);
  const merchant = fixture.merchant;
  assert.match(merchant,/^[A-Za-z0-9]{26}$/);
  const base = '/merchants/'+merchant;
  const roles = [
    ['Merchant','merchant',base+'/dashboard'],
    ['Chief Admin','chief_admin','/admin/chief'],
    ['Staff Admin','admin','/admin/staff']
  ];
  const sessions = [];
  for (const [label,role,home] of roles) {
    stage = label+' sign-in';
    const actors = plan.actors.filter(a => a.role===role && (role!=='merchant' ||
      (a.actor===fixture.actor && a.merchant===merchant)));
    assert.equal(actors.length,1);
    const actor = actors[0];
    const file = path.join(root,'account-'+actor.actor+'.json');
    assert.equal(fs.realpathSync.native(file).toLowerCase(),file.toLowerCase());
    assert.equal(fs.lstatSync(file).nlink,1);
    const {email,password,actor:id,merchant:scope} = JSON.parse(fs.readFileSync(file,'utf8'));
    assert.equal(id,actor.actor);
    assert.equal(scope,actor.merchant);
    assert.match(email,/^[a-z0-9-]+@example\.test$/);
    const session = client();
    const csrf = token(await session.request('/xlipasignin.html'));
    assert.equal((await session.request('/login',{_token:csrf,email,password})).status,302);
    const pages = new Map([[home,['Dashboard']],['/account',['Account']]]);
    if (role==='merchant') {
      pages.set(base+'/onboarding/complete',['Business profile']);
      pages.set(base+'/verification',['Verification','onboarding.verification.read']);
      pages.set(base+'/applications/integrated',['Application','onboarding.application.read']);
      pages.set(base+'/reports',['Reports and analytics','r27.reports.read']);
      pages.set(base+'/notifications',['Notifications','r27.notifications.read']);
    } else if (role==='chief_admin') {
      pages.set('/admin/reports',['Chief reports','r27.chief.reports.read']);
      for (const [index,app] of plan.applications.entries()) {
        assert.match(app,/^[A-Za-z0-9]{26}$/);
        pages.set('/admin/applications/'+app+'/decision',['Application '+(index+1),'decision',app]);
      }
    }
    sessions.push({label,home,email,session,pages});
  }
  stage = 'private browser launch';
  const {chromium} = require(path.join(process.env.USERPROFILE,'.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'));
  browser = await chromium.launch({channel:'chrome',headless:checking,chromiumSandbox:true,
    args:['--disable-background-networking','--disable-sync','--disable-component-update','--no-first-run']});
  const end = Math.min(Date.now()+3600000,plan.expires*1000,fixture.expires*1000);
  const duration = end-Date.now();
  assert.ok(duration>0);
  const stop = performance.now()+duration;
  const open = () => Date.now()<end && performance.now()<stop;
  timer = setInterval(()=>{if(!open()) browser.close().catch(()=>{});},500);
  const expiry = new Date(end).toLocaleString('en-GB',{timeZone:'Africa/Nairobi'});
  const menu = origin+'/owner-review';
  let windows = 0;
  const prepared = [];
  // Share three slots across windows. Reserve one server slot for health checks.
  let active = 0;
  const queue = [];
  async function boundedRead(read) {
    if (active === 3) await new Promise(resolve=>queue.push(resolve));
    else active++;
    try {
      assert.ok(open());
      return await read();
    } finally {
      if (queue.length) queue.shift()();
      else active--;
    }
  }
  for (const {label,home,email,session,pages} of sessions) {
    stage = label+' browser';
    const context = await browser.newContext({javaScriptEnabled:false,serviceWorkers:'block',acceptDownloads:false,viewport:null});
    const notice = (route,status,body) => route.fulfill({status,contentType:'text/html; charset=utf-8',
      headers:{'Cache-Control':'no-store','Content-Security-Policy':"default-src 'none'; form-action 'none'; base-uri 'none'"},
      body:'<!doctype html><title>'+label+' | XLipa review</title><h1>'+label+'</h1>'+body});
    const links = [...pages].map(([url,[name]])=>'<li><p><a href="'+url+'">'+name+'</a></p></li>').join('');
    await context.route('**/*',async route=>{
      const request = route.request();
      try {
        const url = new URL(request.url());
        if (!open() || request.method()!=='GET' || url.origin!==origin || url.username || url.password || url.search)
          return await route.abort();
        if (url.href===menu) return await notice(route,200,'<p>Fictional read-only review until '+expiry+' EAT. Use Back to return here.</p><ul>'+links+'</ul>');
        const resource = url.pathname;
        const asset = /^\/assets\/[a-zA-Z0-9_./-]+\.(css|png|jpe?g|svg|webp|woff2?|ico)$/.test(resource)
          && !resource.includes('..') && !resource.includes('//') && ['image','stylesheet','font'].includes(request.resourceType());
        if (!asset && (!request.isNavigationRequest() || !pages.has(resource)))
          return await notice(route,403,'<p>Outside this read-only session. Use Back.</p>');
        if (!asset) {
          const [,action,application] = pages.get(resource);
          if (action==='decision') php('staging-control.php','grant-decision-read',runtime,email,application);
          else if (action?.startsWith('onboarding.')) php('staging-control.php','grant-workflow',runtime,email,action);
          else if (action) php('p10-control.php',runtime,'grant',email,JSON.stringify({merchant,action,resource,method:'GET',input:[],ttl:300}));
        }
        if (!open()) return await route.abort();
        const result = await boundedRead(()=>(asset ? client() : session).request(resource));
        if (!open()) return await route.abort();
        if (result.status!==200) return await notice(route,result.status>=400?result.status:403,
          '<p>Page unavailable (HTTP '+result.status+'). Use Back.</p>');
        const headers = {'cache-control':'private, no-store','referrer-policy':'no-referrer','x-content-type-options':'nosniff'};
        if (!asset) {
          assert.equal(result.headers['x-xlipa-staging'],'fictional-r21');
          assert.match(result.headers['content-type'],/^text\/html/);
          headers['content-security-policy']="default-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; form-action 'none'; frame-ancestors 'none'; base-uri 'self'";
        }
        await route.fulfill({status:200,headers,contentType:result.headers['content-type'],body:result.body});
      } catch {
        await notice(route,503,'<p>Read unavailable. Use Back.</p>').catch(()=>{});
      }
    });
    const page = await context.newPage();
    windows++;
    page.once('close',()=>{if(--windows===0) browser.close().catch(()=>{});});
    await page.goto(menu);
    prepared.push({page,label,home,pages});
  }
  if (checking) {
    const failed = [];
    for (const {page,label,pages} of prepared) {
      for (const [url,[name]] of pages) {
        stage=label+' '+name;
        const response = await page.goto(origin+url,{timeout:90000,waitUntil:'load'});
        console.log(stage,response.status());
        if(response.status() !== 200) failed.push(stage);
      }
      assert.equal((await page.goto(origin+'/logout')).status(),403);
      assert.equal((await page.context().cookies()).length,0);
    }
    stage = 'page verification '+failed.join(', ');
    assert.equal(failed.length,0);
    return;
  }
  console.log('Three read-only windows open until '+expiry+' EAT. Close all three to finish early.');
  await new Promise(resolve=>browser.once('disconnected',resolve));
}
main().catch(()=>{console.error('Review stopped during '+stage+'. No automatic retry.');process.exitCode=1;})
  .finally(async()=>{clearInterval(timer);if(browser)await browser.close().catch(()=>{});});
