'use strict';
// Future explicit acceptance entry. Importing this module never performs I/O or starts a process.
const fs=require('node:fs'),path=require('node:path'),http=require('node:http'),crypto=require('node:crypto'),cp=require('node:child_process'),assert=require('node:assert/strict');
const {runtimeContext,verifySigned,PHP_OPTIONS}=require('./r26-four-worker-proxy.cjs');
const PHP='C:/Users/hp/.config/herd/bin/php85/php.exe',ORIGIN='http://127.0.0.2:18762';
function privateJson(file){const full=path.resolve(file),s=fs.lstatSync(full);assert.ok(s.isFile()&&!s.isSymbolicLink()&&s.nlink===1);assert.equal(fs.realpathSync.native(full).toLowerCase(),full.toLowerCase());return JSON.parse(fs.readFileSync(full,'utf8'));}
function httpDiagnostic(resource,status,body,elapsedMs){return {status,resourceHash:crypto.createHash('sha256').update(resource).digest('hex'),responseHash:crypto.createHash('sha256').update(body).digest('hex'),elapsedMs};}
function client(record=()=>{}){
  const cookies=new Map();
  return {async request(resource,input){
    assert.ok(resource.startsWith('/')&&!resource.startsWith('//'));const target=new URL(resource,ORIGIN);assert.equal(target.origin,ORIGIN);
    const body=input===undefined?null:Buffer.from(new URLSearchParams(input).toString()),start=Date.now();
    return new Promise((resolve,reject)=>{
      const req=http.request(target,{method:body?'POST':'GET',headers:{Accept:'text/html',Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; '),...(body?{Origin:ORIGIN,'Content-Type':'application/x-www-form-urlencoded','Content-Length':body.length}:{})}},res=>{
        const chunks=[];let bytes=0;res.on('data',chunk=>{bytes+=chunk.length;if(bytes>16777216){req.destroy(Error('Artifact limit'));return;}chunks.push(chunk);});res.on('error',reject);res.on('aborted',()=>reject(Error('Uncertain response; no retry')));
        res.on('end',()=>{try{for(const value of res.headers['set-cookie']||[]){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1));}const bytes=Buffer.concat(chunks);record(httpDiagnostic(resource,res.statusCode,bytes,Date.now()-start));resolve({status:res.statusCode,headers:res.headers,body:bytes});}catch(error){reject(error);}});
      });req.setTimeout(30000,()=>req.destroy(Error('Uncertain acceptance timeout; no retry')));req.on('error',reject);req.end(body);
    });}
  };
}
function token(response){assert.equal(response.status,200);const m=response.body.toString().match(/name="_token"[^>]*value="([^"]+)"/);assert.ok(m,'Ordinary CSRF required');return m[1];}
function capture(directory,label,response){
  assert.match(label,/^[a-z0-9-]+$/);assert.equal(response.status,200);assert.match(response.headers['cache-control']||'',/no-store/);assert.equal(response.headers['x-content-type-options'],'nosniff');
  const file=path.join(directory,label+'.bin');fs.writeFileSync(file,response.body,{flag:'wx',mode:0o600});
  const result={file:path.basename(file),bytes:response.body.length,sha256:crypto.createHash('sha256').update(response.body).digest('hex'),status:response.status,headers:{}};
  for(const k of ['content-type','content-disposition','cache-control','content-security-policy','referrer-policy','x-content-type-options','x-robots-tag'])if(response.headers[k]!==undefined)result.headers[k]=response.headers[k];
  fs.writeFileSync(path.join(directory,label+'.json'),JSON.stringify(result,null,2),{flag:'wx',mode:0o600});return result;
}
function requireFixtures(result,plan){
  assert.equal(result.runtime,plan.runtime);assert.equal(result.generation,plan.generation);assert.equal(result.release,plan.release);assert.equal(result.store,plan.store);
  for(const category of ['payment','method','settlement','withdrawal-advice','confirmed-reconciled-payout','payment-notification','withdrawal-notification'])assert.ok(result.categories.includes(category));
  assert.ok([result.confirmed_tzs,result.settled_tzs,result.payout_tzs].every(n=>Number.isSafeInteger(n)&&n>0));assert.ok(result.confirmed_tzs>=result.settled_tzs&&result.settled_tzs>=result.payout_tzs);
  assert.equal(result.documents.length,4);for(const kind of ['payment','settlement','advice','payout'])assert.equal(result.documents.filter(d=>d.kind===kind).length,1);
  for(const d of result.documents)assert.match(d.source,/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/);
}
async function main(runtime,operation,authorization){
  assert.match(runtime||'',/^run-[a-f0-9]{32}$/);assert.ok(['onboarding','http','browser','interruption','replay'].includes(operation));
  let plan=runtimeContext(runtime);assert.equal(authorization,plan.id,'Exact separately approved signed plan required');assert.notEqual(plan.phase,'bootstrap');
  const root=path.join(__dirname,'.staging',runtime);
  function fixtureResult(){
    const checked=JSON.parse(native(PHP,[...PHP_OPTIONS,path.join(__dirname,'r27-acceptance-fixtures.php'),runtime,'verify']));
    const envelope=privateJson(path.join(root,'r27-verified-fixture-result.json'));
    assert.deepEqual(envelope.value,checked);
    assert.equal(checked.actor,owner.actor);assert.equal(checked.merchant,owner.merchant);
    assert.equal(checked.events.length,3);assert.equal(checked.deliveries.length,5);
    assert.deepEqual([checked.confirmed_tzs,checked.settled_tzs,checked.payout_tzs],[12500,12500,2500]);
    const trust=privateJson(path.join(__dirname,'.staging','issuer-public.json'));
    const result=verifySigned(envelope,trust);assert.equal(result.purpose,'fictional-r27-fixture-result-v1');assert.equal(result.plan,plan.id);assert.ok(result.expires>Math.floor(Date.now()/1000)&&result.expires<=plan.expires);requireFixtures(result,plan);return result;
  }
  const nativeLog=path.join(root,'r27-native-'+operation+'-'+crypto.randomBytes(8).toString('hex')+'.jsonl');let serial=0;
  const httpLog=path.join(root,'r27-http-'+operation+'-'+crypto.randomBytes(8).toString('hex')+'.jsonl');
  function native(file,args){
    const record={sequence:++serial,executable:path.basename(file)};
    try{const result=cp.execFileSync(file,args,{encoding:'utf8',timeout:120000,maxBuffer:1048576,stdio:['ignore','pipe','pipe']});fs.appendFileSync(nativeLog,JSON.stringify({...record,exit:0})+'\n',{mode:0o600});return result;}
    catch(error){fs.appendFileSync(nativeLog,JSON.stringify({...record,exit:Number.isInteger(error.status)?error.status:null,signal:error.signal||null,timeout:error.code==='ETIMEDOUT'})+'\n',{mode:0o600});throw Error('Native phase failed or uncertain; preserve evidence');}
  }
  function control(op,...args){return native(PHP,[...PHP_OPTIONS,path.join(__dirname,'staging-control.php'),op,runtime,...args]).trim();}
  function p10(op,...args){return JSON.parse(native(PHP,[...PHP_OPTIONS,path.join(__dirname,'p10-control.php'),runtime,op,...args]));}
  native('powershell.exe',['-NoProfile','-ExecutionPolicy','Bypass','-File',path.join(__dirname,'Start-R27-Ingress.ps1'),'-Operation','Inspect','-Runtime',runtime]);
  const original=JSON.stringify(plan.actors);
  function fresh(){const current=runtimeContext(runtime);assert.equal(JSON.stringify(current.actors),original);assert.equal(current.release,plan.release);plan=current;}
  const actors=plan.actors.map(a=>{const account=privateJson(path.join(root,`account-${a.actor}.json`));assert.equal(account.actor,a.actor);assert.equal(account.merchant,a.merchant);assert.match(account.email,/^[a-z0-9-]+@example\.test$/);return {...a,...account,browser:client(value=>fs.appendFileSync(httpLog,JSON.stringify(value)+'\n',{mode:0o600}))};});
  const owners=actors.filter(a=>a.role==='merchant'),owner=owners[0],other=owners[1],chief=actors.find(a=>a.role==='chief_admin'),staff=actors.find(a=>a.role==='admin');
  async function login(a,verify=false){fresh();let page=await a.browser.request('/xlipasignin.html');assert.equal((await a.browser.request('/login',{_token:token(page),email:a.email,password:a.password})).status,302);
    if(verify){const link=new URL(control('verify-link',a.email));assert.equal(link.origin,ORIGIN);assert.equal((await a.browser.request(link.pathname+link.search)).status,302);}return token(await a.browser.request('/account'));}
  function grant(a,action,resource,input=[]){fresh();return p10('grant',a.email,JSON.stringify({merchant:owner.merchant,action,resource,method:action==='r27.preferences.update'?'POST':'GET',input}));}
  if(operation==='onboarding'){
    assert.equal(plan.phase,'onboarding');for(const a of actors)await login(a,true);
    async function onboard(a,label){
      const base=`/merchants/${a.merchant}`;control('prepare-name',a.email,label);let page=await a.browser.request(base+'/onboarding/complete');const command=page.body.toString().match(/name="command" value="([a-f0-9]{32})"/);assert.ok(command);
      const nameInput={_token:token(page),command:command[1],business_name:label};assert.equal((await a.browser.request(base+'/onboarding/complete',nameInput)).status,200);assert.equal((await a.browser.request(base+'/onboarding/complete',nameInput)).status,403);
      control('grant-workflow',a.email,'onboarding.verification.read');page=await a.browser.request(base+'/verification');const version=()=>page.body.toString().match(/name="context_version" value="([0-9]+)"/)[1];
      control('grant-workflow',a.email,'onboarding.contact');assert.equal((await a.browser.request(base+'/verification/contact',{_token:token(page),context_version:version(),password:a.password,phone:'+255600000000'})).status,302);
      page=await a.browser.request(base+'/verification');const requestId=page.body.toString().match(/name="request_id" value="([a-f0-9-]+)"/)[1];control('grant-workflow',a.email,'onboarding.otp.request');assert.equal((await a.browser.request(base+'/verification/request',{_token:token(page),request_id:requestId})).status,302);
      assert.match(requestId,/^[a-f0-9-]{36}$/);const otp=privateJson(path.join(root,`otp-${requestId}.json`));page=await a.browser.request(base+'/verification');const challenge=page.body.toString().match(/name="challenge" value="([A-Za-z0-9]{26})"/)[1];control('grant-workflow',a.email,'onboarding.otp.verify');assert.equal((await a.browser.request(base+'/verification/code',{_token:token(page),challenge,code:otp.code})).status,302);
      page=await a.browser.request(base+'/verification');control('grant-workflow',a.email,'onboarding.identity');assert.equal((await a.browser.request(base+'/verification/identity',{_token:token(page),context_version:version(),password:a.password,nin:'FICTIONAL-ABCDEFGH',subject_claim:'individual_owner',declaration:'1'})).status,302);
      control('attest-proof',a.email);control('grant-workflow',a.email,'onboarding.application.read');page=await a.browser.request(base+'/applications/integrated');const application=page.body.toString().match(/data-application="([A-Za-z0-9]{26})"/)[1];control('prepare-submission',a.email);assert.equal((await a.browser.request(base+'/applications/integrated/submit',{_token:token(page)})).status,200);return application;
    }
    const application=await onboard(owner,'Fictional R27 Acceptance'),second=await onboard(other,'Fictional R27 Other Tenant');
    control('ingress-plan',JSON.stringify(plan.actors),'onboarding');fresh();
    for(const [app,outcome] of [[application,'approved'],[second,'rejected']]){
      control('grant-decision-read',chief.email,app);
      const page=await chief.browser.request(`/admin/applications/${app}/decision`);
      control('prepare-decision',chief.email,app,...decisionArguments(outcome));
      control('assure-chief',chief.email,app);
      const response=await chief.browser.request(`/admin/applications/${app}/decision`,{_token:token(page)});
      assert.equal(response.status,200);
      assert.equal(JSON.parse(response.body).status,outcome);
    }
    assert.equal((await owner.browser.request(`/merchants/${other.merchant}/onboarding/complete`)).status,404);
    const handoff={owner:{actor:owner.actor,merchant:owner.merchant,application},chief:{actor:chief.actor},staff:{actor:staff.actor},rejected:{actor:other.actor,merchant:other.merchant,application:second}};
    assert.ok(plan.merchants.includes(handoff.owner.merchant)&&plan.applications.includes(application));
    fs.writeFileSync(path.join(root,'browser-acceptance-handoff.json'),JSON.stringify(handoff),{flag:'wx',mode:0o600});
    fs.writeFileSync(path.join(root,'r27-onboarding-complete.json'),JSON.stringify({runtime,release:plan.release,plan:plan.id,handoff}),{flag:'wx',mode:0o600});return;
  }
  assert.equal(plan.phase,'p10');const prior=privateJson(path.join(root,'r27-onboarding-complete.json'));assert.equal(prior.runtime,runtime);assert.equal(prior.release,plan.release);assert.equal(prior.handoff.owner.actor,owner.actor);assert.equal(prior.handoff.owner.merchant,owner.merchant);assert.equal(prior.handoff.chief.actor,chief.actor);
  if(operation==='browser'){
    // The existing browser runner retains its three viewport checks and isolated profile.
    fixtureResult();
    const completed=privateJson(path.join(root,'r27-http-complete.json'));assert.equal(completed.runtime,runtime);assert.equal(completed.release,plan.release);assert.equal(completed.plan,plan.id);
    for(const artifact of completed.artifacts){assert.match(artifact.file,/^[a-z0-9-]+\.bin$/);const file=path.join(root,'r27-private-artifacts',artifact.file);assert.ok(!fs.lstatSync(file).isSymbolicLink());assert.equal(crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex'),artifact.sha256);}
    const saved=process.env.XLIPA_R27_HTTP_APPROVED;try{process.env.XLIPA_R27_HTTP_APPROVED=runtime;native(process.execPath,[path.join(__dirname,'Test-P10-Browser.cjs'),runtime]);}finally{if(saved===undefined)delete process.env.XLIPA_R27_HTTP_APPROVED;else process.env.XLIPA_R27_HTTP_APPROVED=saved;}return;
  }
  const csrf=await login(owner);
  if(operation==='interruption'){
    const resource=`/merchants/${owner.merchant}/notifications/preferences`;const issued=grant(owner,'r27.preferences.update',resource,{mode:'daily'});
    control('ingress-interruption',JSON.stringify({actor:owner.actor,merchant:owner.merchant,action:'r27.preferences.update',resource}));
    const response=await owner.browser.request(resource,{_token:csrf,mode:'daily'});assert.equal(response.status,503);
    assert.equal(fs.readFileSync(path.join(root,`workflow-command-${issued.command}.outcome`),'utf8'),'unresolved');
    fs.writeFileSync(path.join(root,'r27-interruption-evidence.json'),JSON.stringify({runtime,release:plan.release,command:issued.command,resource,status:503}),{flag:'wx',mode:0o600});return;
  }
  if(operation==='replay'){
    const held=privateJson(path.join(root,'r27-interruption-evidence.json'));assert.equal(held.runtime,runtime);assert.equal(held.release,plan.release);
    assert.equal((await owner.browser.request(held.resource,{_token:csrf,mode:'daily'})).status,403);assert.equal(fs.readFileSync(path.join(root,`workflow-command-${held.command}.outcome`),'utf8'),'unresolved');
    const resource=`/merchants/${owner.merchant}/notifications`;grant(owner,'r27.notifications.read',resource);assert.equal((await owner.browser.request(resource)).status,200);return;
  }
  // No empty-report success. A fixture-result verifier must produce this after real service preparation.
  const fixtures=fixtureResult();
  const directory=path.join(root,'r27-private-artifacts');fs.mkdirSync(directory,{mode:0o700});const artifacts=[],base=`/merchants/${owner.merchant}`;
  for(const [action,resource] of [['r27.reports.read',base+'/reports'],['r27.notifications.read',base+'/notifications']]){grant(owner,action,resource);const response=await owner.browser.request(resource);assert.equal(response.status,200);if(action==='r27.reports.read'){assert.ok(response.body.toString().includes('Filtered confirmed payment value: TZS '+new Intl.NumberFormat('en-US').format(fixtures.confirmed_tzs)));assert.ok(response.body.toString().includes('settled simulated tzs: '+fixtures.settled_tzs));assert.ok(response.body.toString().includes('completed fictional payout tzs: '+fixtures.payout_tzs));}assert.equal((await owner.browser.request(resource+'?merchant_id=forged')).status,403);}
  const preference=base+'/notifications/preferences';grant(owner,'r27.preferences.update',preference,{mode:'daily'});assert.equal((await owner.browser.request(preference,{mode:'daily'})).status,419);assert.equal((await owner.browser.request(preference,{_token:csrf,mode:'daily'})).status,302);assert.equal((await owner.browser.request(preference,{_token:csrf,mode:'daily'})).status,403);
  for(const format of ['csv','pdf','xlsx']){const resource=base+'/reports/export/'+format;grant(owner,'r27.reports.export',resource);artifacts.push(capture(directory,'merchant-'+format,await owner.browser.request(resource)));assert.equal((await owner.browser.request(resource)).status,403);}
  for(const document of fixtures.documents){assert.match(document.source,new RegExp('^[a-f0-9-]{36}$'));const notification=['advice','payout'].includes(document.kind);const resource=notification?`${base}/notifications/${document.source}/document`:`${base}/documents/${document.kind}/${document.source}`;grant(owner,notification?'r27.documents.notification':'r27.documents.'+document.kind,resource);artifacts.push(capture(directory,document.kind,await owner.browser.request(resource)));}
  assert.ok([403,404].includes((await owner.browser.request(`/merchants/${other.merchant}/reports`)).status));await login(staff);assert.equal((await staff.browser.request('/admin/reports')).status,403);
  await login(chief);grant(chief,'r27.chief.reports.read','/admin/reports');const chiefReport=await chief.browser.request('/admin/reports');assert.equal(chiefReport.status,200);assert.ok(chiefReport.body.toString().includes('settled simulated tzs: '+fixtures.settled_tzs));assert.ok(chiefReport.body.toString().includes('completed fictional payout tzs: '+fixtures.payout_tzs));
  for(const format of ['csv','pdf']){grant(chief,'r27.chief.reports.export','/admin/reports',{format});artifacts.push(capture(directory,'chief-'+format,await chief.browser.request('/admin/reports?format='+format)));}
  fs.writeFileSync(path.join(directory,'review-required.json'),JSON.stringify({artifacts,requirements:['Inspect every PDF page','Inspect XLSX contents and layout','Inspect CSV escaping','Compare nonempty report totals and fixture categories'],visualReview:'PENDING'}),{flag:'wx',mode:0o600});
  fs.writeFileSync(path.join(root,'r27-http-plan.json'),JSON.stringify({merchant:owner.merchant,owner:{email:owner.email,password:owner.password},chief:{email:chief.email,password:chief.password},documents:fixtures.documents}),{flag:'wx',mode:0o600});
  fs.writeFileSync(path.join(root,'r27-http-complete.json'),JSON.stringify({runtime,release:plan.release,plan:plan.id,artifacts}),{flag:'wx',mode:0o600});
}
function decisionReason(outcome){
  assert.ok(['approved','rejected'].includes(outcome));
  return outcome==='rejected'?['fictional_incomplete_requirements']:[];
}
function decisionArguments(outcome){
  return [outcome,...decisionReason(outcome)];
}
module.exports={client,token,capture,requireFixtures,httpDiagnostic,decisionReason,decisionArguments};
if(require.main===module)main(...process.argv.slice(2)).catch(()=>{process.stderr.write('R27 acceptance stopped; preserve private evidence, do not replay mutations.\n');process.exitCode=1;});
