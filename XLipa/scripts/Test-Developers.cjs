// Ordinary loopback HTTP acceptance. Test secrets remain in this process's memory only.
const fs=require('node:fs'),path=require('node:path'),http=require('node:http'),crypto=require('node:crypto');
const {execFileSync}=require('node:child_process');
const assert=require('node:assert/strict');
const origin='http://127.0.0.2:18762',php='C:/Users/hp/.config/herd/bin/php85/php.exe';
const anchor=path.join(__dirname,'.staging'),state=JSON.parse(fs.readFileSync(path.join(anchor,'server.json'))),root=path.join(anchor,state.runtime);
assert.match(state.runtime,/^run-[a-f0-9]{32}$/);assert.ok(path.resolve(root).startsWith(path.resolve(anchor)+path.sep));
const handoff=JSON.parse(fs.readFileSync(path.join(root,'browser-acceptance-handoff.json')));
const account=id=>JSON.parse(fs.readFileSync(path.join(root,`account-${id}.json`)));
const owner=account(handoff.owner.actor),chief=account(handoff.chief.actor),staff=account(handoff.staff.actor);
const merchant=handoff.owner.merchant,base=`/merchants/${merchant}/developer-products`,apiBase=`/fictional-api/v1/merchants/${merchant}`;
const evidence=[],secrets=[];
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
function check(value,label){assert.ok(value,label);evidence.push(label);process.stdout.write(JSON.stringify({check:label,status:'PASS'})+'\n');}
function control(operation,...args){const output=execFileSync(php,['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0','-d','allow_url_include=0',path.join(__dirname,'staging-control.php'),operation,state.runtime,...args],{encoding:'utf8',stdio:['ignore','pipe','pipe']});return operation==='revoke'?output.trim():JSON.parse(output);}
function financial(operation,...args){return JSON.parse(execFileSync(php,['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0',path.join(__dirname,'financial-control.php'),state.runtime,operation,...args],{encoding:'utf8',stdio:['ignore','pipe','pipe']}));}
function grant(a,spec){return control('developer-grant',a.email,JSON.stringify({merchant,...spec}));}
function execute(spec){return control('developer-execute',owner.email,JSON.stringify({merchant,...spec}));}
async function request(route,{method='GET',body='',headers={},cookies}={}){
  const url=new URL(route,origin);assert.equal(url.origin,origin);
  return new Promise((resolve,reject)=>{
    const req=http.request(url,{method,headers:{Accept:'application/json',...(cookies?{Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')}:{}),...(body?{'Content-Length':Buffer.byteLength(body)}:{}),...headers}},res=>{
      let text='';res.setEncoding('utf8');res.on('data',chunk=>text+=chunk);res.on('end',()=>{
        if(cookies){for(const c of res.headers['set-cookie']||[]){const pair=c.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1));}}
        resolve({status:res.statusCode,text,headers:res.headers});
      });
    });req.setTimeout(60000,()=>req.destroy(Error('Fictional HTTP timeout')));req.on('error',reject);req.end(body);
  });
}
function formBody(input){const body=new URLSearchParams();for(const [k,v]of Object.entries(input)){if(Array.isArray(v)){for(const item of v)body.append(k+'[]',item);}else body.append(k,v??'');}return body.toString();}
class Browser{
  cookies=new Map();csrf='';
  async get(route){return request(route,{cookies:this.cookies,headers:{Accept:'text/html'}});}
  async login(a){const page=await this.get('/xlipasignin.html');const token=page.text.match(/name="_token"[^>]*value="([^"]+)"/)[1];const login=await this.post('/login',{_token:token,email:a.email,password:a.password});check(login.status===302,'Ordinary developer '+a.actor+' login');const page2=await this.get('/account');this.csrf=page2.text.match(/name="_token"[^>]*value="([^"]+)"/)[1];}
  async post(route,input,headers={}){return request(route,{method:'POST',body:formBody(input),cookies:this.cookies,headers:{'Content-Type':'application/x-www-form-urlencoded',Origin:origin,...headers}});}
}
function noSecrets(text,label){check(secrets.every(secret=>!text.includes(secret)),label);}
function inspect(){return control('developer-status',merchant);}
async function main(){
  const enabled=fs.existsSync(path.join(root,'developer-program.json'))?{enabled:control('developer-status').fictional_only}:control('developer-enable');check(enabled.enabled,'Independent signed developer program enabled on disposable generation');
  const browser=new Browser();await browser.login(owner);
  const viewGrant=(tab,a=owner)=>grant(a,{action:'r26.products.read',resource:`/merchants/${merchant}/developer-products/${tab}`,method:'GET'});
  const issue=async(scopes=['links:read','links:write','payments:read'],extra={},html=false)=>{
    const input={scopes,expires_at:String(Date.now()+3600000),...extra};grant(owner,{action:'r26.credentials.issue',resource:base+'/credentials',method:'POST',input});
    const result=await browser.post(base+'/credentials',{_token:browser.csrf,...input},html?{Accept:'text/html'}:{});check(result.status===200,'One-time fictional credential issuance HTTP 200');let value;if(html){const token=result.text.match(/xl_test_([a-f0-9-]{36})[.][a-f0-9]{64}/);check(!!token&&result.text.includes('This secret is shown once'),'Ordinary HTML form presents a secret exactly once');value={id:token[1],token:token[0],scopes,expires_at:Number(input.expires_at)};}else value=JSON.parse(result.text);secrets.push(value.token);return value;
  };
  const priorReads=JSON.parse(fs.readFileSync(path.join(root,'capabilities.json')));for(const envelope of Object.values(priorReads)){if(envelope.value?.actor===owner.actor&&envelope.value.action==='r26.products.read'&&envelope.value.resource===base+'/credentials')control('revoke',envelope.value.id);}
  check((await browser.get(base+'/credentials')).status===403,'Approval alone cannot open developer products');
  viewGrant('credentials');const initial=await browser.get(base+'/credentials');check(initial.status===200&&initial.text.includes('API credentials'),'Ordinary owner credential page');
  if(process.argv.includes('--read-smoke')){process.stdout.write(JSON.stringify({status:'PASS',readOnly:true})+'\n');return;}
  check((await browser.post(base+'/credentials',{_token:'invalid'})).status===419,'Credential mutation requires actual Laravel CSRF');
  check((await request(base+'/credentials',{method:'POST'})).status===403,'Browser mutation without Origin denied');
  check((await browser.post(base+'/credentials',{_token:browser.csrf,scopes:['links:read'],expires_at:String(Date.now()+10000)})).status===403,'Credential issuance requires its own command');
  const credential=await issue();
  const metadata=inspect();check(metadata.credentials.some(c=>c.id===credential.id&&!('token' in c)&&!('token_hash' in c)),'Durable diagnostics expose credential metadata only');
  check((await browser.post(base+'/credentials',{_token:browser.csrf,scopes:credential.scopes,expires_at:String(credential.expires_at)})).status===403,'Consumed credential command cannot replay');
  viewGrant('credentials');noSecrets((await browser.get(base+'/credentials')).text,'Subsequent credential page never reveals issued token');
  for(const [label,input]of [['unsupported scope',{scopes:['wallet:write'],expires_at:String(Date.now()+100000)}],['duplicate scopes',{scopes:['links:read','links:read'],expires_at:String(Date.now()+100000)}],['expiry over 90 days',{scopes:['links:read'],expires_at:String(Date.now()+91*86400000)}]]){
    grant(owner,{action:'r26.credentials.issue',resource:base+'/credentials',method:'POST',input});check((await browser.post(base+'/credentials',{_token:browser.csrf,...input})).status===422,label+' rejected by HTTP service');
  }
  const apiGrant=(suffix,method='GET',raw='',idempotency='',cred=credential,extra={})=>grant(owner,{action:suffix.startsWith('/payments/')?'r26.api.payments.read':method==='POST'?'r26.api.links.create':'r26.api.links.read',resource:apiBase+suffix,method,raw,idempotency,credential:cred.id,...extra});
  const apiRequest=(suffix,admission,cred=credential,raw='',key='',extra={})=>request(apiBase+suffix,{method:raw?'POST':'GET',body:raw,headers:{Authorization:'Bearer '+cred.token,'X-XLipa-Staging':admission.admission,...(raw?{'Content-Type':'application/json','Idempotency-Key':key}:{}),...extra}});
  let admission=apiGrant('/links');
  check((await request(apiBase+'/links',{headers:{Authorization:'Bearer '+credential.token}})).status===403,'Bearer alone grants no staging API execution');
  check((await request(apiBase+'/links',{headers:{'X-XLipa-Staging':admission.admission},cookies:browser.cookies})).status===401,'Browser cookie cannot authenticate API');
  let response=await apiRequest('/links',admission);check(response.status===200&&JSON.parse(response.text).api_version==='v1','Scoped bearer authenticates ordinary Laravel HTTP');
  check(!response.headers['set-cookie']&&!response.headers['access-control-allow-origin'],'API emits no session cookie or CORS grant');
  check(response.headers['cache-control'].includes('no-store')&&response.headers['referrer-policy']==='no-referrer','API responses remain private and no-referrer');
  check((await apiRequest('/links',admission,credential,'','',{Origin:origin})).status===422,'Browser Origin rejected on bearer API');
  check((await request(apiBase+'/links?token=forged',{headers:{Authorization:'Bearer '+credential.token,'X-XLipa-Staging':admission.admission}})).status===422,'Query claims and URL tokens rejected');
  const tampered=JSON.parse(Buffer.from(admission.admission,'base64'));tampered.value.actor+=100;
  check((await apiRequest('/links',{admission:Buffer.from(JSON.stringify(tampered)).toString('base64')})).status===403,'Forged signed staging envelope rejected');
  const cross=apiBase.replace(merchant,handoff.rejected.merchant)+'/links';
  check((await request(cross,{headers:{Authorization:'Bearer '+credential.token,'X-XLipa-Staging':admission.admission}})).status===403,'Valid bearer and grant cannot cross merchant boundary');
  const expired=apiGrant('/links','GET','','',credential,{ttl:0});check((await apiRequest('/links',expired)).status===403,'Expired independent API admission denied');
  admission=apiGrant('/links');const revokedValue=JSON.parse(Buffer.from(admission.admission,'base64'));control('revoke',revokedValue.value.id);check((await apiRequest('/links',admission)).status===403,'Revoked independent API admission denied');
  const raw=JSON.stringify({amount_tzs:12500,currency:'TZS',description:'Fictional R26 API checkout'}),key='r26-api-fixed-order-0001';
  admission=apiGrant('/links','POST',raw,key);check((await apiRequest('/links',admission,credential,raw.replace('12500','1'),key)).status===403,'Signed API admission binds exact raw amount and payload');
  admission=apiGrant('/links','POST',raw,key);response=await apiRequest('/links',admission,credential,raw,key);check(response.status===200,'API creates fixed-amount Payment Link through existing service');const link=JSON.parse(response.text).data;
  check((await apiRequest('/links',admission,credential,raw,key)).status===403,'Consumed staging API mutation cannot replay');
  admission=apiGrant('/links','POST',raw,key);response=await apiRequest('/links',admission,credential,raw,key);check(response.status===200&&JSON.parse(response.text).data.id===link.id,'Fresh staging command preserves merchant link idempotency');
  const conflicting=raw.replace('12500','100');admission=apiGrant('/links','POST',conflicting,key);check((await apiRequest('/links',admission,credential,conflicting,key)).status===409,'Conflicting link idempotency rejected');
  const invalid=JSON.stringify({amount_tzs:12.5,currency:'TZS',description:'Fractional'});admission=apiGrant('/links','POST',invalid,'r26-fractional-order-001');check((await apiRequest('/links',admission,credential,invalid,'r26-fractional-order-001')).status===422,'API rejects fractional TZS');
  const malformed='{bad-json';admission=apiGrant('/links','POST',malformed,'r26-malformed-order-001');check((await apiRequest('/links',admission,credential,malformed,'r26-malformed-order-001')).status===422,'Malformed JSON returns bounded validation error');
  const readOnly=await issue(['links:read']);admission=apiGrant('/links','POST',raw,'r26-readonly-order-001',readOnly);check((await apiRequest('/links',admission,readOnly,raw,'r26-readonly-order-001')).status===403,'Read-only bearer cannot create links');
  const rotateInput={scopes:credential.scopes,expires_at:String(Date.now()+3600000),rotate:credential.id};grant(owner,{action:'r26.credentials.issue',resource:base+'/credentials',method:'POST',input:rotateInput});response=await browser.post(base+'/credentials',{_token:browser.csrf,...rotateInput});check(response.status===200,'Ordinary HTTP atomic credential rotation');const rotated=JSON.parse(response.text);secrets.push(rotated.token);
  admission=apiGrant('/links','GET','','',credential);check((await apiRequest('/links',admission,credential)).status===401,'Rotated predecessor immediately denied');
  admission=apiGrant('/links','POST',raw,key,rotated);response=await apiRequest('/links',admission,rotated,raw,key);check(response.status===200&&JSON.parse(response.text).data.id===link.id,'Merchant idempotency survives credential rotation');
  financial('checkout',owner.email,link.public_token);const customer=new Browser(),checkout='/fictional-checkout/'+link.public_token;
  response=await customer.get(checkout);check(response.status===200&&response.text.includes('12,500'),'API-created link enters independently admitted existing Checkout');
  const customerCsrf=response.text.match(/name="_token"[^>]*value="([^"]+)"/)[1],nonce=response.text.match(/name="request_nonce" value="([^"]+)"/)[1];
  response=await customer.post(checkout,{_token:customerCsrf,request_nonce:nonce});check(response.status===200,'Existing guest Checkout dispatches fictional mock only');const attempt=JSON.parse(response.text);
  response=await customer.post(checkout,{_token:customerCsrf,request_nonce:nonce});check(response.status===200&&JSON.parse(response.text).payment_reference===attempt.payment_reference,'Checkout retry retains original provider reference');
  financial('event',owner.email,attempt.payment_reference,'ok','1');response=await browser.post(`/merchants/${merchant}/payment-products/payments/${attempt.payment_reference}/mock-confirmation`,{_token:browser.csrf});check(response.status===200,'API-created link receives independently signed mock confirmation');
  admission=apiGrant('/payments/'+attempt.payment_reference,'GET','','',rotated);response=await apiRequest('/payments/'+attempt.payment_reference,admission,rotated);check(response.status===200&&JSON.parse(response.text).data.status==='confirmed','payments:read reports existing confirmed fictional state');
  const widgets=[];
  for(const kind of ['qr','button']){
    financial('grant',owner.email,'r24.widgets.create',link.id);response=await browser.post(`/merchants/${merchant}/payment-products/links/${link.id}/widgets`,{_token:browser.csrf,kind,mode:'reusable'});check(response.status===200,'Existing R2.4 '+kind+' associates with API-created link');widgets.push(JSON.parse(response.text));
  }
  financial('grant',owner.email,'r24.widgets.read',widgets[0].id);response=await browser.get(`/merchants/${merchant}/payment-products/widgets/${widgets[0].id}`);check(response.status===200&&response.text.includes('<svg'),'Existing scoped widget renders local QR and safe checkout');
  const dynamicRaw=JSON.stringify({amount_tzs:12500,currency:'TZS',description:'Fictional R26 dynamic QR',expires_at:Date.now()+3600000});admission=apiGrant('/links','POST',dynamicRaw,'r26-dynamic-order-0001',rotated);response=await apiRequest('/links',admission,rotated,dynamicRaw,'r26-dynamic-order-0001');check(response.status===200,'API creates expiring dynamic checkout link');const dynamicLink=JSON.parse(response.text).data;
  financial('grant',owner.email,'r24.widgets.create',dynamicLink.id);response=await browser.post(`/merchants/${merchant}/payment-products/links/${dynamicLink.id}/widgets`,{_token:browser.csrf,kind:'qr',mode:'dynamic'});check(response.status===200,'Existing R2.4 dynamic QR is reused');const dynamicWidget=JSON.parse(response.text);
  financial('grant',owner.email,'r24.widgets.create',dynamicLink.id);check((await browser.post(`/merchants/${merchant}/payment-products/links/${dynamicLink.id}/widgets`,{_token:browser.csrf,kind:'button',mode:'reusable'})).status===409,'Dynamic and reusable widget modes cannot mix');
  financial('checkout',owner.email,dynamicLink.public_token);const dynamicCustomer=new Browser(),dynamicPath='/fictional-checkout/'+dynamicLink.public_token;response=await dynamicCustomer.get(dynamicPath);check(response.status===200,'Independent dynamic customer opens direct checkout');const dynamicCsrf=response.text.match(/name="_token"[^>]*value="([^"]+)"/)[1],dynamicNonce=response.text.match(/name="request_nonce" value="([^"]+)"/)[1];response=await dynamicCustomer.post(dynamicPath,{_token:dynamicCsrf,request_nonce:dynamicNonce});check(response.status===200,'Direct checkout reserves global dynamic attempt');const dynamicAttempt=JSON.parse(response.text);
  financial('grant',owner.email,'r24.widgets.read',dynamicWidget.id);check((await browser.get(`/merchants/${merchant}/payment-products/widgets/${dynamicWidget.id}`)).status===410,'Consumed dynamic QR cannot open another checkout attempt');
  const beforeWebhook=inspect().counts;
  const expiring=await issue(['links:read'],{expires_at:String(Date.now()+30000)},true);
  // Management shares its deliberate ten-per-minute owner throttle. Allow its window to expire.
  process.stdout.write(JSON.stringify({phase:'waiting-for-management-window',seconds:61})+'\n');await sleep(61000);
  admission=apiGrant('/links','GET','','',expiring);check((await apiRequest('/links',admission,expiring)).status===401,'Expired bearer cannot authenticate ordinary HTTP');
  const endpointInput={url:'https://receiver.example.test/events'};grant(owner,{action:'r26.webhooks.register',resource:base+'/webhooks',method:'POST',input:endpointInput});response=await browser.post(base+'/webhooks',{_token:browser.csrf,...endpointInput});check(response.status===200,'Owner registers synthetic webhook endpoint over ordinary HTTP');const endpoint=JSON.parse(response.text);secrets.push(endpoint.secret);
  for(const url of ['https://127.0.0.1/events','https://private.example.test/events','https://mixed.example.test/events','https://cgnat.example.test/events','https://ipv6.example.test/events','https://receiver.example.test:444/events','https://user:pass@receiver.example.test/events','https://receiver.example.test/events?token=x']){
    grant(owner,{action:'r26.webhooks.register',resource:base+'/webhooks',method:'POST',input:{url}});check((await browser.post(base+'/webhooks',{_token:browser.csrf,url})).status===422,'SSRF destination rejected: '+url);
  }
  let sweep=execute({action:'r26.webhooks.sweep'});check(sweep.data.length===beforeWebhook.payment_confirmations,'Confirmation sweep creates one immutable delivery for every unswept confirmed fact');const delivery=inspect().deliveries.find(d=>d.payment_reference===attempt.payment_reference);check(!!delivery,'API-created payment is bound to its own webhook delivery');
  check(execute({action:'r26.webhooks.sweep'}).data.length===sweep.data.length,'Repeated confirmation sweep is idempotent');
  assert.throws(()=>execute({action:'r26.webhooks.attempt',delivery:delivery.id,dns_case:'private'}));check(inspect().deliveries.find(d=>d.id===delivery.id).attempts===0,'DNS rebinding rejected before attempt claim');
  let delivered=execute({action:'r26.webhooks.attempt',delivery:delivery.id,response:500}).data;check(delivered.status==='retry'&&delivered.attempts===1,'Fictional non-2xx retains bounded retry');
  check(execute({action:'r26.webhooks.attempt',delivery:delivery.id,response:204}).data.attempts===1,'Retry delay prevents premature second attempt');
  await sleep(2100);assert.throws(()=>execute({action:'r26.webhooks.attempt',delivery:delivery.id,response:204,interrupt:true}));
  check(inspect().deliveries.find(d=>d.id===delivery.id).status==='sending','Lost fictional acknowledgment leaves durable sending lease');
  const recordFiles=fs.readdirSync(root).filter(n=>/^webhook-record-[a-f0-9]{32}\.json$/.test(n));
  const records=recordFiles.map(n=>JSON.parse(fs.readFileSync(path.join(root,n))));check(records.length===2&&records.every(r=>r.fictional_only&&r.signature_verified),'Recorded fictional attempts independently verify exact-body HMAC');
  for(const filename of recordFiles)noSecrets(fs.readFileSync(path.join(root,filename),'utf8'),'Durable webhook recorder contains no plaintext secrets: '+filename);
  check(execute({action:'r26.webhooks.attempt',delivery:delivery.id}).data.attempts===2,'Active delivery lease suppresses duplicate attempt');
  const quota=await issue(['links:read']);
  // Enter a fresh fixed-minute window so the real HTTP quota is tested in one window.
  const wait=60000-Date.now()%60000+100;process.stdout.write(JSON.stringify({phase:'waiting-for-quota-window',milliseconds:wait})+'\n');await sleep(wait);
  const quotaGrant=apiGrant('/links','GET','','',quota);const started=Date.now();let accepted=0,limited=0;
  for(let n=0;n<121;n++){const result=await apiRequest('/links',quotaGrant,quota);if(result.status===200)accepted++;else if(result.status===429)limited++;else throw Error('Unexpected quota HTTP '+result.status);if(n%20===0)process.stdout.write(JSON.stringify({phase:'quota-http-progress',requests:n+1,elapsed_ms:Date.now()-started})+'\n');}
  check(accepted===120&&limited===1,'Real HTTP credential quota accepts 120 then returns 429');check(Date.now()-started<59000,'Quota verification completed within one fixed-minute window');
  const beforeRestart=inspect();
  execFileSync('powershell',['-NoProfile','-ExecutionPolicy','Bypass','-File',path.join(__dirname,'Restart-Developer-Staging.ps1')],{stdio:'ignore'});
  const afterRestart=inspect();check(JSON.stringify(beforeRestart)===JSON.stringify(afterRestart),'Process restart preserves credential, quota, outbox, attempt and financial counts');
  admission=apiGrant('/links','GET','','',rotated);response=await apiRequest('/links',admission,rotated);check(response.status===200,'Scoped API authentication survives process restart');
  const leased=afterRestart.deliveries.find(d=>d.id===delivery.id);if(Date.now()<=leased.next_at){const wait=leased.next_at-Date.now()+100;process.stdout.write(JSON.stringify({phase:'waiting-for-lease-recovery',milliseconds:wait})+'\n');await sleep(wait);}
  delivered=execute({action:'r26.webhooks.attempt',delivery:delivery.id,response:204}).data;check(delivered.status==='delivered'&&delivered.attempts===3,'Expired lease recovers after restart without exceeding three attempts');
  check(execute({action:'r26.webhooks.attempt',delivery:delivery.id}).data.attempts===3,'Delivered webhook cannot dispatch again');
  const finalCounts=inspect().counts;check(finalCounts.ledger_journals===beforeWebhook.ledger_journals&&finalCounts.funds_withdrawals===beforeWebhook.funds_withdrawals,'Webhook configuration and attempts create no financial journal or withdrawal');
  const nextWindow=60000-Date.now()%60000+100;process.stdout.write(JSON.stringify({phase:'waiting-for-quota-reset',milliseconds:nextWindow})+'\n');await sleep(nextWindow);admission=apiGrant('/links','GET','','',quota);check((await apiRequest('/links',admission,quota)).status===200,'Durable credential quota resets in the next fixed-minute window');
  grant(owner,{action:'r26.webhooks.register',resource:base+'/webhooks',method:'POST',input:endpointInput});response=await browser.post(base+'/webhooks',{_token:browser.csrf,...endpointInput});check(response.status===200,'Owner creates separately encrypted replacement endpoint');const replacement=JSON.parse(response.text);secrets.push(replacement.secret);
  check(execute({action:'r26.webhooks.sweep'}).data.length===sweep.data.length,'Replacement endpoint receives no historical event backfill');
  financial('event',owner.email,dynamicAttempt.payment_reference,'ok','1');response=await browser.post(`/merchants/${merchant}/payment-products/payments/${dynamicAttempt.payment_reference}/mock-confirmation`,{_token:browser.csrf});check(response.status===200,'Second independent mock confirmation supplies a new outbox fact');execute({action:'r26.webhooks.sweep'});
  const future=inspect().deliveries.filter(d=>d.payment_reference===dynamicAttempt.payment_reference);check(future.length===2,'Each endpoint enabled at event creation gets one delivery');
  const disableBefore=base+'/webhooks/'+endpoint.id+'/disable';grant(owner,{action:'r26.webhooks.disable',resource:disableBefore,method:'POST',input:{}});check((await browser.post(disableBefore,{_token:browser.csrf})).status===200,'Owner disables predecessor before queued delivery');
  const suppressed=future.find(d=>d.endpoint_id===endpoint.id);delivered=execute({action:'r26.webhooks.attempt',delivery:suppressed.id}).data;check(delivered.status==='disabled'&&delivered.attempts===0,'Disabled predecessor suppresses queued transport entirely');
  const failing=future.find(d=>d.endpoint_id===replacement.id);for(let n=0;n<3;n++){if(n)await sleep(n===1?2100:4100);delivered=execute({action:'r26.webhooks.attempt',delivery:failing.id,response:500}).data;}
  check(delivered.status==='exhausted'&&delivered.attempts===3,'Fictional repeated failures exhaust at three attempts');check(execute({action:'r26.webhooks.attempt',delivery:failing.id,response:204}).data.status==='exhausted','Exhausted delivery has no manual replay bypass');
  const finalPosition=inspect().counts;check(finalPosition.ledger_journals===beforeWebhook.ledger_journals&&finalPosition.funds_withdrawals===beforeWebhook.funds_withdrawals,'Replacement, disabled delivery and exhausted attempts preserve financial counts');
  for(const tab of ['api','credentials','qr','buttons','webhooks','docs']){viewGrant(tab);response=await browser.get(base+'/'+tab);check(response.status===200,'Developer '+tab+' page HTTP acceptance');noSecrets(response.text,'Developer '+tab+' page redacts all secrets');}
  admission=apiGrant('/links','GET','','',rotated);
  for(const filename of ['r26-custody.json','developer-program.json','manifest.json']){
    const target=path.join(root,filename),original=fs.readFileSync(target),originalHash=crypto.createHash('sha256').update(original).digest('hex');
    try{fs.writeFileSync(target,'{}');response=await apiRequest('/links',admission,rotated);check([403,503].includes(response.status),'Tampered '+filename+' denies ordinary HTTP without operational fallback');noSecrets(response.text,'Tampered custody/identity response remains redacted');}finally{fs.writeFileSync(target,original);}
    check(crypto.createHash('sha256').update(fs.readFileSync(target)).digest('hex')===originalHash,'Restored exact private synthetic '+filename+' bytes');
  }
  const custodyPath=path.join(root,'r26-custody.json'),heldPath=path.join(root,'r26-custody.held');assert.ok(!fs.existsSync(heldPath));assert.equal(path.dirname(path.resolve(heldPath)),path.resolve(root));
  fs.renameSync(custodyPath,heldPath);try{response=await apiRequest('/links',admission,rotated);check([403,503].includes(response.status),'Missing synthetic custody key fails closed');}finally{fs.renameSync(heldPath,custodyPath);}
  check((await apiRequest('/links',admission,rotated)).status===200,'Restored independently signed custody and identity recover reads');
  const chiefBrowser=new Browser();await chiefBrowser.login(chief);grant(chief,{action:'r26.chief.read',resource:'/admin/developer-products/'+merchant,method:'GET'});response=await chiefBrowser.get('/admin/developer-products/'+merchant);check(response.status===200&&response.text.includes('Chief developer governance'),'Chief sees independently admitted merchant-scoped governance');noSecrets(response.text,'Chief governance never reveals merchant secrets');check(!response.text.includes('<form'),'Chief governance has no mutation forms');
  check((await chiefBrowser.get('/admin/developer-products/'+handoff.rejected.merchant)).status===403,'Chief grant cannot inspect a different merchant');
  const staffBrowser=new Browser();await staffBrowser.login(staff);check((await staffBrowser.get('/admin/developer-products/'+merchant)).status===403,'Staff denied developer governance');
  check([403,404].includes((await browser.get('/merchants/'+handoff.rejected.merchant+'/developer-products/credentials')).status),'Merchant cannot access another tenant developer screen');
  for(const suffix of ['/payments','/credentials','/webhooks','/refunds','/withdrawals'])check((await request(apiBase+suffix,{method:'POST',headers:{Origin:origin}})).status===403,'Unsupported API capability remains denied: '+suffix);
  const revokePath=base+'/credentials/'+rotated.id+'/revoke';grant(owner,{action:'r26.credentials.revoke',resource:revokePath,method:'POST',input:{}});check((await browser.post(revokePath,{_token:browser.csrf})).status===200,'Owner revokes replacement credential');admission=apiGrant('/links','GET','','',rotated);check((await apiRequest('/links',admission,rotated)).status===401,'Revoked credential cannot authenticate');
  const disablePath=base+'/webhooks/'+endpoint.id+'/disable';grant(owner,{action:'r26.webhooks.disable',resource:disablePath,method:'POST',input:{}});check((await browser.post(disablePath,{_token:browser.csrf})).status===200,'Owner disables fictional webhook destination');
  process.stdout.write(JSON.stringify({phase:'waiting-for-management-throttle-burst',seconds:61})+'\n');await sleep(61000);const denialPaths=[];
  for(let n=0;n<11;n++){const fake='00000000-0000-4000-8000-'+(100+n).toString(16).padStart(12,'0'),route=base+'/credentials/'+fake+'/revoke';grant(owner,{action:'r26.credentials.revoke',resource:route,method:'POST',input:{}});denialPaths.push(route);}
  const managementStart=Date.now();let absent=0,throttled=0;for(const route of denialPaths){const r=await browser.post(route,{_token:browser.csrf});if(r.status===404)absent++;else if(r.status===429)throttled++;else throw Error('Unexpected management throttle HTTP '+r.status);}
  check(absent===10&&throttled===1&&Date.now()-managementStart<60000,'Named owner/merchant throttle permits ten admitted mutations then returns 429');
  const secretDigests=secrets.flatMap(value=>value.startsWith('xl_test_')?[value,value.split('.').pop()]:[value]).map(value=>crypto.createHash('sha256').update(value).digest('hex'));
  fs.writeFileSync(path.join(root,'developer-browser-handoff.json'),JSON.stringify({actor:owner.actor,merchant,chief:chief.actor,staff:staff.actor,link,attempt,widgets,dynamicLink,dynamicWidget,dynamicAttempt,endpointId:endpoint.id,secretDigests}));
  fs.writeFileSync(path.join(__dirname,'../.recovery/r26-http-acceptance.json'),JSON.stringify({status:'PASS',runtime:state.runtime,checks:evidence.length,evidence,counts:inspect().counts},null,2));
  process.stdout.write(JSON.stringify({status:'PASS',checks:evidence.length,runtime:state.runtime})+'\n');
}
main().catch(error=>{let message=String(error.stack||error);for(const secret of secrets)message=message.split(secret).join('[REDACTED]');process.stderr.write(message+'\n');process.exitCode=1;});
