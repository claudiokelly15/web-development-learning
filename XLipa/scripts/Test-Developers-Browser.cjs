// Owned headless Chrome only; no attachment to an owner's browser or profile.
const fs=require('node:fs'),path=require('node:path'),os=require('node:os'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {spawn,execFileSync}=require('node:child_process');
const origin='http://127.0.0.2:18762',php='C:/Users/hp/.config/herd/bin/php85/php.exe';
const anchor=path.join(__dirname,'.staging'),state=JSON.parse(fs.readFileSync(path.join(anchor,'server.json'))),root=path.join(anchor,state.runtime);
const handoff=JSON.parse(fs.readFileSync(path.join(root,'developer-browser-handoff.json')));
const credentials=id=>JSON.parse(fs.readFileSync(path.join(root,`account-${id}.json`)));
function grant(actor,spec){return JSON.parse(execFileSync(php,['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0',path.join(__dirname,'staging-control.php'),'developer-grant',state.runtime,credentials(actor).email,JSON.stringify({merchant:handoff.merchant,...spec})],{encoding:'utf8',stdio:['ignore','pipe','pipe']}));}
async function main(){
  const chrome=['C:/Program Files/Google/Chrome/Application/chrome.exe','C:/Program Files (x86)/Google/Chrome/Application/chrome.exe'].find(fs.existsSync);assert.ok(chrome);
  const owned=fs.mkdtempSync(path.join(os.tmpdir(),'xlipa-r26-browser-')),profile=path.join(owned,'profile');
  const evidence=path.join(__dirname,'../.recovery','r26-browser-'+Date.now());fs.mkdirSync(evidence);
  const browser=spawn(chrome,['--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check','--disable-background-networking','--disable-component-update','--disable-sync','--remote-debugging-address=127.0.0.1','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{windowsHide:true,stdio:'ignore'});
  let socket;const results=[],blocked=[],navigation=[];
  try{
    const portFile=path.join(profile,'DevToolsActivePort');for(let n=0;n<150&&!fs.existsSync(portFile);n++)await new Promise(r=>setTimeout(r,100));
    const [port,endpoint]=fs.readFileSync(portFile,'utf8').trim().split(/\r?\n/);assert.match(port,/^\d+$/);assert.match(endpoint,/^\/devtools\/browser\/[a-f0-9-]+$/);
    socket=new WebSocket(`ws://127.0.0.1:${port}${endpoint}`);await new Promise((resolve,reject)=>{socket.addEventListener('open',resolve,{once:true});socket.addEventListener('error',reject,{once:true});});
    let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const d=JSON.parse(e.data),p=pending.get(d.id);if(p){pending.delete(d.id);clearTimeout(p.timer);d.error?p.reject(Error(d.error.message)):p.resolve(d.result);}});
    const send=(method,params={},sessionId)=>new Promise((resolve,reject)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);reject(Error(method+' timeout'));},30000);pending.set(id,{resolve,reject,timer});socket.send(JSON.stringify({id,method,params,...(sessionId?{sessionId}:{})}));});
    const version=await send('Browser.getVersion');const {targetId}=await send('Target.createTarget',{url:'about:blank'});const {sessionId}=await send('Target.attachToTarget',{targetId,flatten:true});const command=(method,params={})=>send(method,params,sessionId);
    await command('Page.enable');await command('Network.enable');
    socket.addEventListener('message',e=>{const d=JSON.parse(e.data);if(d.method!=='Fetch.requestPaused')return;const r=d.params.request,u=new URL(r.url);const allow=u.origin===origin&&(['GET','HEAD'].includes(r.method)||(r.method==='POST'&&['/login','/logout'].includes(u.pathname)));if(!allow)blocked.push({origin:u.origin,method:r.method});command(allow?'Fetch.continueRequest':'Fetch.failRequest',allow?{requestId:d.params.requestId}:{requestId:d.params.requestId,errorReason:'BlockedByClient'}).catch(()=>{});});
    await command('Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request'}]});
    const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});assert.ok(!r.exceptionDetails,'Browser evaluation');return r.result.value;};
    async function ready(route){for(let n=0;n<600;n++){const d=await evaluate('({url:location.pathname,ready:document.readyState})');if(d.ready==='complete'&&d.url===route)return;await new Promise(r=>setTimeout(r,100));}throw Error('Local browser navigation timeout '+route);}
    async function navigate(route){await command('Page.navigate',{url:origin+route});await ready(route);}
    async function login(actor){const a=credentials(actor);await command('Network.clearBrowserCookies');await navigate('/xlipasignin.html');await evaluate(`(()=>{document.querySelector('input[name=email]').value=${JSON.stringify(a.email)};document.querySelector('input[name=password]').value=${JSON.stringify(a.password)};document.querySelector('input[name=password]').form.requestSubmit();})()`);await ready('/account');}
    for(const group of [{role:'merchant',actor:handoff.actor,tabs:['api','credentials','qr','buttons','webhooks','docs']},{role:'chief',actor:handoff.chief,tabs:['governance']}]){
      await login(group.actor);
      for(const tab of group.tabs){
        const route=group.role==='chief'?'/admin/developer-products/'+handoff.merchant:`/merchants/${handoff.merchant}/developer-products/${tab}`;
        grant(group.actor,{action:group.role==='chief'?'r26.chief.read':'r26.products.read',resource:route,method:'GET'});await navigate(route);
        for(const [width,height]of [[1440,1000],[768,1024],[390,844]]){
          await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<500});
          const metrics=await evaluate(`(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));const fields=[...document.querySelectorAll('input:not([type=hidden]),textarea,select')];return {path:location.pathname,title:document.title,width:innerWidth,scroll:document.documentElement.scrollWidth,staging:!!document.querySelector('[data-xlipa-staging]'),brokenImages:[...document.images].filter(i=>!i.complete||!i.naturalWidth).length,styles:[...document.querySelectorAll('link[rel=stylesheet]')].every(l=>!!l.sheet),unlabelled:fields.filter(i=>!i.labels?.length&&!i.getAttribute('aria-label')).length,forms:document.forms.length,nav:[...document.querySelectorAll('[aria-label="Developer products"] a')].map(a=>({text:a.textContent.trim(),visible:a.getBoundingClientRect().width>0&&getComputedStyle(a).visibility!=='hidden'})),secret: /xl_test_[a-f0-9-]{36}[.][a-f0-9]{64}/.test(document.body.textContent),qr:document.querySelectorAll('svg[viewBox]').length};})()`);
          const candidates=await evaluate(`document.body.textContent.match(/xl_test_[a-f0-9-]{36}[.][a-f0-9]{64}|[a-f0-9]{64}/g)||[]`);assert.ok(candidates.every(value=>!handoff.secretDigests.includes(crypto.createHash('sha256').update(value).digest('hex'))),'No plaintext API or webhook secret in browser content');metrics.redactionCandidatesChecked=candidates.length;
          assert.equal(metrics.path,route);assert.ok(metrics.staging);assert.ok(metrics.scroll<=width+1,`${tab} overflows ${width}: ${metrics.scroll}`);assert.equal(metrics.brokenImages,0);assert.ok(metrics.styles);assert.equal(metrics.unlabelled,0);assert.equal(metrics.secret,false);
          if(group.role==='merchant'){assert.equal(metrics.nav.length,7);assert.ok(metrics.nav.every(n=>n.visible));assert.ok(await evaluate(`!!document.querySelector('[aria-label="Primary merchant navigation"] a[href$="/developer-products/api"]')`),'Approved sidebar reaches admitted developer products');}else assert.equal(metrics.forms,0);
          if(tab==='qr')assert.ok(metrics.qr>=2,'Reusable and dynamic QR render locally');
          if(tab==='buttons')assert.ok(await evaluate(`[...document.querySelectorAll('pre')].some(e=>e.textContent.includes('noopener noreferrer'))`));
          if(tab==='credentials')assert.ok(metrics.forms>=2,'Credential creation and revocation are ordinary forms');
          await evaluate('window.scrollTo(0,0)');const layout=await command('Page.getLayoutMetrics');const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,clip:{x:0,y:0,width,height:Math.ceil(layout.cssContentSize.height),scale:1}});const filename=`${group.role}-${tab}-${width}.png`;fs.writeFileSync(path.join(evidence,filename),Buffer.from(shot.data,'base64'));
          results.push({role:group.role,tab,width,metrics,screenshot:filename});
        }
        if(process.argv.includes('--closure')){
          await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
          const targets=await evaluate(`(()=>{const nodes=[...document.querySelectorAll('a[href],button,input:not([type=hidden]),select,textarea,summary,[tabindex]')].filter(e=>{if(e.disabled||e.tabIndex<0||!e.getClientRects().length||getComputedStyle(e).visibility==='hidden')return false;for(let parent=e.parentElement;parent;parent=parent.parentElement){if(parent.tagName==='DETAILS'&&!parent.open&&!parent.querySelector(':scope > summary')?.contains(e))return false;}return true;});nodes.forEach((e,i)=>e.dataset.r26FocusIndex=String(i));document.body.tabIndex=-1;document.body.focus();return nodes.map(e=>({tag:e.tagName,type:e.type||'',name:e.name||'',label:e.labels?.[0]?.textContent.trim()||e.getAttribute('aria-label')||e.textContent.trim().slice(0,80),tabIndex:e.tabIndex}));})()`);
          assert.ok(targets.length>1&&targets.length<=80);assert.ok(targets.every(e=>e.tabIndex===0),'No positive tabindex changes natural keyboard order');
          const press=async(key,code,virtual,modifiers=0)=>{await command('Input.dispatchKeyEvent',{type:'keyDown',key,code,windowsVirtualKeyCode:virtual,modifiers});await command('Input.dispatchKeyEvent',{type:'keyUp',key,code,windowsVirtualKeyCode:virtual,modifiers});};
          const steps=[];let interactions=0;
          for(let index=0;index<targets.length;index++){
            await press('Tab','Tab',9);const focus=await evaluate(`(()=>{const e=document.activeElement,s=getComputedStyle(e);return {index:e.dataset.r26FocusIndex,visible:!!e.getClientRects().length,focusVisible:e.matches(':focus-visible'),outline:s.outlineStyle,outlineWidth:s.outlineWidth,shadow:s.boxShadow};})()`);assert.equal(focus.index,String(index),'Forward Tab follows visible DOM order');assert.ok(focus.visible&&focus.focusVisible,'Keyboard focus remains visible');steps.push(focus);
            if(targets[index].type==='checkbox'){const before=await evaluate('document.activeElement.checked');await press(' ','Space',32);assert.equal(await evaluate('document.activeElement.checked'),!before);await press(' ','Space',32);assert.equal(await evaluate('document.activeElement.checked'),before);interactions++;}
            if(targets[index].tag==='SUMMARY'){const before=await evaluate('document.activeElement.parentElement.open');await press(' ','Space',32);assert.equal(await evaluate('document.activeElement.parentElement.open'),!before);await press(' ','Space',32);assert.equal(await evaluate('document.activeElement.parentElement.open'),before);interactions++;}
            if(targets[index].tag==='INPUT'&&['text','url','number'].includes(targets[index].type)){const prior=await evaluate('document.activeElement.value');await evaluate('document.activeElement.select()');await command('Input.insertText',{text:targets[index].type==='url'?'https://receiver.example.test/events':'1796570000000'});assert.ok(await evaluate('document.activeElement.value.length>0'));await evaluate(`document.activeElement.value=${JSON.stringify(prior)}`);interactions++;}
          }
          for(let index=targets.length-2;index>=0;index--){await press('Tab','Tab',9,8);assert.equal(await evaluate('document.activeElement.dataset.r26FocusIndex'),String(index),'Reverse Tab follows the same visible DOM order');}
          let activated=null;if(group.role==='merchant'){const destination=tab==='docs'?'api':'docs',targetRoute=`/merchants/${handoff.merchant}/developer-products/${destination}`;grant(group.actor,{action:'r26.products.read',resource:targetRoute,method:'GET'});await evaluate(`document.querySelector('[aria-label="Developer products"] a[href$="/${destination}"]').focus()`);await press('Enter','Enter',13);await ready(targetRoute);assert.ok(await evaluate('!!document.querySelector("[data-xlipa-staging]")'));activated=destination;await navigate(route);}
          navigation.push({tab,targets,steps,reverseSteps:Math.max(0,targets.length-1),interactions,keyboardNavigationDestination:activated});
        }else{
          await evaluate(`document.querySelector('main')?.focus()`);await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});const focus=await evaluate('({tag:document.activeElement.tagName,text:document.activeElement.textContent.trim().slice(0,80)})');assert.ok(!['BODY','HTML'].includes(focus.tag));navigation.push({tab,focus});
        }
      }
    }
    await login(handoff.staff);const denied='/admin/developer-products/'+handoff.merchant;await navigate(denied);assert.ok(await evaluate('document.body.textContent.includes("admission_denied")||document.body.textContent.includes("request_denied")'));
    fs.writeFileSync(path.join(evidence,'qa.json'),JSON.stringify({status:'PASS',runtime:state.runtime,version,viewportChecks:results.length,results,navigation,blocked,staffDenied:true},null,2));
    fs.writeFileSync(path.join(__dirname,process.argv.includes('--closure')?'../.recovery/r26-closure-browser-summary.json':'../.recovery/r26-browser-summary.json'),JSON.stringify({status:'PASS',evidence,viewportChecks:results.length,screenshots:results.length,keyboardChecks:navigation.length,keyboardSteps:navigation.reduce((total,item)=>total+(item.steps?.length||0)+(item.reverseSteps||0),0),interactions:navigation.reduce((total,item)=>total+(item.interactions||0),0),staffDenied:true},null,2));
    process.stdout.write(JSON.stringify({status:'PASS',evidence,viewportChecks:results.length,keyboardChecks:navigation.length})+'\n');await send('Browser.close');
  }finally{if(socket)socket.close();if(browser.exitCode===null)browser.kill();}
}
main().catch(error=>{process.stderr.write(String(error.stack)+'\n');process.exitCode=1;});
