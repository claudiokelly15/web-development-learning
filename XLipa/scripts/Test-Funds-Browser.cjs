// Owner-authorized isolated headless CDP acceptance. Never attach to a user's browser/profile.
const fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const {spawn,execFileSync}=require('node:child_process');
const assert=require('node:assert/strict');
const http=require('node:http');
const origin='http://127.0.0.2:18762';
const anchor=path.join(__dirname,'.staging');
const state=JSON.parse(fs.readFileSync(path.join(anchor,'server.json')));
assert.match(state.runtime,/^run-[a-f0-9]{32}$/);
const root=path.join(anchor,state.runtime);
const handoff=JSON.parse(fs.readFileSync(path.join(root,'funds-browser-handoff.json')));
const php='C:/Users/hp/.config/herd/bin/php85/php.exe';
function control(op,...args){return execFileSync(php,['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0',path.join(__dirname,'staging-control.php'),op,state.runtime,...args],{encoding:'utf8',stdio:['ignore','pipe','pipe']}).trim();}
const credentials=actor=>JSON.parse(fs.readFileSync(path.join(root,`account-${actor}.json`)));
async function main(){
  const originDenials=[];
  for(const supplied of [null,'null','https://fictional.example.test']){
    const status=await new Promise((resolve,reject)=>{const req=http.request(origin+'/login',{method:'POST',headers:{'Content-Length':'0',...(supplied===null?{}:{Origin:supplied})}},res=>{res.resume();res.on('end',()=>resolve(res.statusCode));});req.setTimeout(15000,()=>req.destroy(Error('Origin denial timeout')));req.on('error',reject);req.end();});
    assert.equal(status,403,'Missing/null/foreign Origin remains denied');originDenials.push({origin:supplied,status});
  }
  const chrome=['C:/Program Files/Google/Chrome/Application/chrome.exe','C:/Program Files (x86)/Google/Chrome/Application/chrome.exe'].find(fs.existsSync);
  assert.ok(chrome,'Existing installed Chrome required');
  const owned=fs.mkdtempSync(path.join(os.tmpdir(),'xlipa-r25-browser-'));
  const profile=path.join(owned,'profile');
  const evidence=path.join(__dirname,'../.recovery','r25-browser-'+Date.now());fs.mkdirSync(evidence);
  const browser=spawn(chrome,['--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check','--disable-background-networking','--disable-component-update','--disable-sync','--remote-debugging-address=127.0.0.1','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{windowsHide:true,stdio:'ignore'});
  let socket,send,command,browserVersion;const results=[],blocked=[],loginRequests=[],navigation=[];
  try{
    const portFile=path.join(profile,'DevToolsActivePort');
    for(let n=0;n<150&&!fs.existsSync(portFile);n++)await new Promise(r=>setTimeout(r,100));
    const [port,endpoint]=fs.readFileSync(portFile,'utf8').trim().split(/\r?\n/);assert.match(port,/^\d+$/);assert.match(endpoint,/^\/devtools\/browser\/[a-f0-9-]+$/);
    socket=new WebSocket(`ws://127.0.0.1:${port}${endpoint}`);
    await new Promise((resolve,reject)=>{socket.addEventListener('open',resolve,{once:true});socket.addEventListener('error',reject,{once:true});});
    let id=0;const pending=new Map();
    socket.addEventListener('message',event=>{const d=JSON.parse(event.data),p=pending.get(d.id);if(p){pending.delete(d.id);clearTimeout(p.timer);d.error?p.reject(Error(d.error.message)):p.resolve(d.result);}});
    send=(method,params={},sessionId)=>new Promise((resolve,reject)=>{const key=++id;const timer=setTimeout(()=>{pending.delete(key);reject(Error(method+' timeout'));},20000);pending.set(key,{resolve,reject,timer});socket.send(JSON.stringify({id:key,method,params,...(sessionId?{sessionId}:{})}));});
    browserVersion=await send('Browser.getVersion');
    const {targetId}=await send('Target.createTarget',{url:'about:blank'});
    const {sessionId}=await send('Target.attachToTarget',{targetId,flatten:true});
    command=(method,params={})=>send(method,params,sessionId);
    await command('Page.enable');await command('Network.enable');
    socket.addEventListener('message',event=>{
      const d=JSON.parse(event.data);if(d.method!=='Fetch.requestPaused')return;
      const request=d.params.request,url=new URL(request.url);
      if(url.origin===origin&&url.pathname==='/login')loginRequests.push({method:request.method,origin:request.headers.Origin??request.headers.origin??null,referer:request.headers.Referer??null});
      const allowed=url.origin===origin&&(['GET','HEAD'].includes(request.method)||(request.method==='POST'&&['/login','/logout'].includes(url.pathname)));
      if(!allowed)blocked.push({origin:url.origin,method:request.method});
      command(allowed?'Fetch.continueRequest':'Fetch.failRequest',allowed?{requestId:d.params.requestId}:{requestId:d.params.requestId,errorReason:'BlockedByClient'}).catch(()=>{});
    });
    await command('Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request'}]});
    const evaluate=async(expression)=>{const r=await command('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});assert.ok(!r.exceptionDetails,'Browser evaluation succeeds');return r.result.value;};
    async function ready(expected){for(let n=0;n<600;n++){const data=await evaluate('({url:location.href,ready:document.readyState})');if(data.ready==='complete'&&(!expected||data.url===origin+expected))return;await new Promise(r=>setTimeout(r,100));}const diagnostic=await evaluate('({path:location.pathname,origin:location.origin,title:document.title,text:document.body.textContent.slice(0,200),notice:document.querySelector("#notice")?.textContent,valid:document.querySelector("form")?.checkValidity()})');fs.writeFileSync(path.join(evidence,'navigation-diagnostic.json'),JSON.stringify({expected,diagnostic,blocked,loginRequests},null,2));throw Error('Expected local navigation did not complete: '+expected);}
    async function navigate(route){assert.ok(route.startsWith('/'));await command('Page.navigate',{url:origin+route});await ready(route);}
    async function login(actor,verify=false){
      const a=credentials(actor);await command('Network.clearBrowserCookies');await navigate('/xlipasignin.html');
      await evaluate(`(()=>{document.querySelector('input[name=email]').value=${JSON.stringify(a.email)};document.querySelector('input[name=password]').value=${JSON.stringify(a.password)};document.querySelector('input[name=password]').form.requestSubmit();})()`);
      await ready(verify?'/email/verify':'/account');
      if(verify){const link=new URL(control('verify-link',a.email));assert.equal(link.origin,origin);await command('Page.navigate',{url:link.href});await ready('/account');}
      assert.equal(await evaluate('location.origin'),origin);
    }
    const owner=credentials(handoff.actor);
    function funds(op,...args){return JSON.parse(execFileSync(php,['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0',path.join(__dirname,'funds-control.php'),state.runtime,op,...args],{encoding:'utf8',stdio:['ignore','pipe','pipe']}));}
    const base=`/merchants/${handoff.merchant}/finances`;
    const groups=[{role:'merchant',actor:handoff.actor,pages:[base+'/wallet',base+'/transactions',base+'/transactions/'+handoff.record]}, {role:'chief',actor:handoff.chief,pages:['/admin/finances/'+handoff.merchant]}];
    for(const group of groups){
      if(group.role==='customer'){
        const readyAt=fs.statSync(path.join(root,'payment-acceptance.json')).mtimeMs+61000;
        while(Date.now()<readyAt){await new Promise(resolve=>setTimeout(resolve,Math.min(1000,readyAt-Date.now())));}
      }
      if(group.guest){await command('Network.clearBrowserCookies');if(group.cookies){await command('Network.setCookies',{cookies:group.cookies});}}else{await login(group.actor,!!group.draft);}
      if(group.draft){const a=credentials(group.actor);control('prepare-name',a.email,'Fictional Responsive Business');control('grant-workflow',a.email,'onboarding.verification.read');control('grant-workflow',a.email,'onboarding.application.read');}
      for(const route of group.pages){
        if(group.role==='chief') funds('chief',credentials(group.actor).email,handoff.merchant);
        else funds('grant',owner.email,route===base+'/wallet'?'r25.wallet.read':route===base+'/transactions'?'r25.transactions.read':'r25.transaction.read',route.includes('/transactions/')?handoff.record:'','{}');
        await navigate(route);
        for(const [width,height] of [[390,844],[768,1024],[1440,1000]]){
          await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<500});
          const metrics=await evaluate(`(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));const fields=[...document.querySelectorAll('input:not([type=hidden]),textarea,select')];return {url:location.pathname+location.search,width:innerWidth,scroll:document.documentElement.scrollWidth,title:document.title,staging:!!document.querySelector('[data-xlipa-staging]'),brokenImages:[...document.images].filter(i=>!i.complete||!i.naturalWidth).length,styles:[...document.querySelectorAll('link[rel=stylesheet]')].every(l=>!!l.sheet),unlabelled:fields.filter(i=>!i.labels?.length&&!i.getAttribute('aria-label')&&!i.getAttribute('aria-labelledby')).length,sensitive:document.body.textContent.includes('FICTIONAL-ABCDEFGH'),forms:document.forms.length};})()`);
          assert.equal(metrics.url,route);assert.ok(metrics.staging);assert.ok(metrics.scroll<=width+1,`${route}: horizontal overflow ${metrics.scroll} at ${width}`);assert.equal(metrics.brokenImages,0);assert.ok(metrics.styles);assert.equal(metrics.unlabelled,0);assert.equal(metrics.sensitive,false);
          assert.equal(metrics.title,group.role==='chief'?'Fictional financial oversight | XLipa':'Merchant finances | XLipa');
          if(route===base+'/transactions'){
            metrics.history=await evaluate(`(()=>{const region=document.querySelector('.r25-scroll'),table=region.querySelector('table');return {focusable:region.tabIndex===0,headers:[...table.querySelectorAll('th')].map(th=>({text:th.textContent.trim(),width:th.getBoundingClientRect().width,scope:th.scope})),states:[...table.querySelectorAll('tr[data-settlement-state]')].map(tr=>tr.dataset.settlementState),client:region.clientWidth,scroll:region.scrollWidth};})()`);
            assert.ok(metrics.history.focusable);assert.ok(metrics.history.headers.every(h=>h.scope==='col'&&h.width>=90));assert.deepEqual(metrics.history.headers.map(h=>h.text),['Payment reference / created','Amount (TZS)','Payment / accounting','Settlement']);assert.ok(metrics.history.states.includes('settled_simulated'));assert.ok(metrics.history.states.includes('not_applicable'));assert.ok(metrics.history.states.includes('unresolved'));
            if(metrics.history.scroll>metrics.history.client){await evaluate('document.querySelector(".r25-scroll").focus()');await command('Input.dispatchKeyEvent',{type:'keyDown',key:'ArrowRight',code:'ArrowRight',windowsVirtualKeyCode:39});await command('Input.dispatchKeyEvent',{type:'keyUp',key:'ArrowRight',code:'ArrowRight',windowsVirtualKeyCode:39});await new Promise(r=>setTimeout(r,250));metrics.history.keyboardScroll=await evaluate('document.querySelector(".r25-scroll").scrollLeft');assert.ok(metrics.history.keyboardScroll>0);await evaluate('document.querySelector(".r25-scroll").scrollLeft=0');}
          }
          if(route.includes('/finances/transactions/')){metrics.detail=await evaluate('({state:document.querySelector("[data-settlement-state]").dataset.settlementState,text:document.querySelector(".r25-records").textContent,audit:!!document.querySelector(".r25-audit summary")})');assert.equal(metrics.detail.state,'settled_simulated');assert.ok(metrics.detail.text.includes('Settled — fictional funds'));assert.ok(metrics.detail.text.includes('Unavailable — reservations'));assert.ok(metrics.detail.text.includes('EAT'));assert.ok(!metrics.detail.text.includes('unproven'));assert.ok(metrics.detail.audit);}
          if(width===390){await evaluate('document.querySelector(".premium-nav-toggle").focus()');for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:' ',code:'Space',windowsVirtualKeyCode:32});metrics.menu=await evaluate('({checked:document.querySelector(".premium-nav-toggle").checked,visible:getComputedStyle(document.querySelector(".dash-sidebar>.dash-navigation")).display!=="none"})');assert.ok(metrics.menu.checked&&metrics.menu.visible);for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:' ',code:'Space',windowsVirtualKeyCode:32});}
          if(group.role==='confirmed-customer'){assert.equal(await evaluate('document.querySelector("[data-state]")?.dataset.state'),'confirmed');}
          await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});
          metrics.keyboard=await evaluate('({tag:document.activeElement?.tagName,tabIndex:document.activeElement?.tabIndex,role:document.activeElement?.getAttribute("role"),html:document.activeElement?.outerHTML.slice(0,300),focused:document.hasFocus()})');
          fs.writeFileSync(path.join(evidence,'latest-metrics.json'),JSON.stringify({role:group.role,route,width,...metrics},null,2));
          const layout=await command('Page.getLayoutMetrics'),area=layout.cssContentSize||layout.contentSize;
          const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,clip:{x:0,y:0,width,height:area.height,scale:1}});
          const file=`${group.role}-${group.pages.indexOf(route)}-${width}.png`;fs.writeFileSync(path.join(evidence,file),Buffer.from(shot.data,'base64'));
          results.push({role:group.role,route,width,height,...metrics,screenshot:file});
          assert.ok(['A','BUTTON','INPUT','SELECT','TEXTAREA','SUMMARY'].includes(metrics.keyboard.tag)||(metrics.keyboard.role==='region'&&metrics.keyboard.tabIndex===0),JSON.stringify(metrics.keyboard));
        }
      }
      if(group.role==='merchant'){
        funds('grant',owner.email,'r25.transactions.read','','{}');await navigate(base+'/transactions');
        funds('grant',owner.email,'r25.transaction.read',handoff.record,'{}');await evaluate(`document.querySelector('a[href="'+${JSON.stringify(origin+base+'/transactions/'+handoff.record)}+'"]').click()`);await ready(base+'/transactions/'+handoff.record);navigation.push('History reference opens its exact transaction');
        funds('grant',owner.email,'r25.wallet.read','','{}');await evaluate('document.querySelector(".r25-record-nav a").click()');await ready(base+'/wallet');navigation.push('Detail wallet link opens merchant wallet');
      }
    }
    const report={status:'PASS',runtime:state.runtime,origin,browserExecutable:chrome,browserVersion,method:'Owned headless Chrome, fresh temporary profile, ephemeral loopback CDP, exact-origin GET/HEAD and login/logout POST only',pages:groups.reduce((n,g)=>n+g.pages.length,0),viewportChecks:results.length,originDenials,blocked,navigation,results};
    fs.writeFileSync(path.join(evidence,'qa.json'),JSON.stringify(report,null,2));
    fs.writeFileSync(path.join(root,'funds-browser-qa-location.json'),JSON.stringify({evidence,status:'PASS',viewportChecks:results.length}));
    process.stdout.write(JSON.stringify({status:'PASS',pages:report.pages,viewportChecks:results.length,evidence})+'\n');
  }finally{
    if(send&&socket?.readyState===WebSocket.OPEN){await send('Browser.close').catch(()=>{});socket.close();}
    if(browser.exitCode===null)browser.kill();
  }
}
main().catch(error=>{process.stderr.write(String(error)+'\n');process.exitCode=1;});
