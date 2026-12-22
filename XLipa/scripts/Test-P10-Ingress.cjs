'use strict';
// Isolated checkpoint coverage only. Web admission remains blocked on signed bootstrap.
// No main proxy entry, listener, runtime, operational store, or real transport is used.
const assert = require('node:assert/strict');
const {EventEmitter} = require('node:events');
const forbidden=()=>{throw Error('Real transport, listener or subprocess forbidden in isolated suite');};
require('node:http').request=forbidden;
require('node:http').createServer=forbidden;
require('node:net').connect=forbidden;
require('node:net').createConnection=forbidden;
require('node:net').Server.prototype.listen=forbidden;
require('node:child_process').execFileSync=forbidden;
const {validateApi:validate, validate:validateIngress, dispatch, PORTS, forwardHeaders, verifyPlan, admitAndDispatch, auditRecord} = require('./r26-four-worker-proxy.cjs');
const merchant = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const base = `/fictional-api/v1/merchants/${merchant}`;
const headers = ['Host', '127.0.0.2:18762'];
let cases = 0;
function check(label, actual, expected) {
  assert.deepEqual(actual, expected, label);
  cases++;
}
function decision(method, url, extra = [], peer = '127.0.0.1', scope = merchant) {
  return validate(method, url, [...headers, ...extra], peer, scope);
}
for (const peer of ['127.0.0.1', '127.0.0.2']) {
  check('historical list', decision('GET', `${base}/links`, [], peer), 0);
  check('historical payment grammar', decision('GET', `${base}/payments/${'a'.repeat(36)}`, [], peer), 0);
  check('historical create', decision('POST', `${base}/links`, ['Content-Length', '4096'], peer), 0);
}
for (const method of ['HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT']) {
  check(`unsupported ${method}`, decision(method, `${base}/links`), 405);
}
for (const suffix of ['links/', 'links/extra', 'links?x=1', 'links?x=1&%78=2', 'links%2f', '../links', 'payments/not-a-uuid']) {
  check(`historical path ${suffix}`, decision('GET', `${base}/${suffix}`), 403);
}
for (const field of ['Origin', 'Referer', 'Upgrade', 'Transfer-Encoding', 'Trailer', 'Expect', 'Proxy-Authorization', 'Proxy-Connection']) {
  check(`historical forbidden ${field}`, decision('GET', `${base}/links`, [field, 'http://127.0.0.2:18762']), 400);
}
for (const length of ['-1', '+1', '01', '1.0', ' 1', '1,1', '1e3', '']) {
  check(`historical length ${length}`, decision('POST', `${base}/links`, ['Content-Length', length]), 400);
}
check('missing POST length', decision('POST', `${base}/links`), 411);
check('oversize', decision('POST', `${base}/links`, ['Content-Length', '4097']), 413);
check('GET body', decision('GET', `${base}/links`, ['Content-Length', '1']), 400);
check('conflicting framing', decision('POST', `${base}/links`, ['Content-Length', '1', 'Transfer-Encoding', 'chunked']), 400);
check('duplicate header', decision('GET', `${base}/links`, ['Content-Length', '0', 'content-length', '0']), 400);
check('duplicate Host', decision('GET', `${base}/links`, ['host', '127.0.0.2:18762']), 400);
check('foreign peer', decision('GET', `${base}/links`, [], '192.0.2.1'), 403);
check('wrong merchant', decision('GET', `${base}/links`, [], '127.0.0.1', 'B'.repeat(26)), 403);
check('foreign Host', validate('GET', `${base}/links`, ['Host', 'example.test'], '127.0.0.1', merchant), 403);
check('absolute target', decision('GET', `http://127.0.0.2:18762${base}/links`), 403);
check('payment POST', decision('POST', `${base}/payments/${'a'.repeat(36)}`, ['Content-Length', '0']), 405);
const webPaths = [
  '/xlipasignin.html', '/account', '/staging/status', '/admin/staff', '/admin/chief',
  `/merchants/${merchant}/reports`, `/merchants/${merchant}/reports/export/csv`,
  `/merchants/${merchant}/reports/export/pdf`, `/merchants/${merchant}/reports/export/xlsx`,
  `/merchants/${merchant}/notifications`, `/admin/reports`, '/admin/reports?format=pdf',
  `/r27/merchants/${merchant}/notifications/sweep`,
  `/r27/merchants/${merchant}/notifications/deliveries/${'a'.repeat(36)}/attempt`,
  '/assets/app.js', '/assets/../private.json', '/register', '/forgot-password'
];
for (const url of webPaths) check(`checkpoint denial ${url}`, decision('GET', url), 403);
check('login still blocked', decision('POST', '/login', ['Origin', 'http://127.0.0.2:18762', 'Content-Length', '0']), 400);
check('fixed ports', PORTS, [18763, 18764, 18765, 18766]);
check('forward close', forwardHeaders([...headers, 'Connection', 'keep-alive']), [...headers, 'Connection', 'close']);
let calls = 0;
for (const port of PORTS) {
  let errors = 0;
  const outgoing = dispatch(port, {method:'GET', url:`${base}/links`, rawHeaders:headers}, Buffer.alloc(0), () => {}, () => errors++, options => {
    calls++;
    assert.equal(options.host, '127.0.0.2');
    assert.equal(options.port, port);
    assert.equal(options.agent, false);
    const fake = new EventEmitter();
    fake.end = body => assert.equal(body.length, 0);
    fake.destroy = error => fake.emit('error', error);
    return fake;
  });
  outgoing.emit('timeout');
  check(`uncertain upstream ${port} no retry`, errors, 1);
}
check('one dispatch each', calls, 4);
assert.throws(() => dispatch(80, {}, Buffer.alloc(0), () => {}, () => {}, () => { throw Error('must not dispatch'); }));
cases++;
process.stdout.write(JSON.stringify({checkpoint:'PASS',cases,fakeDispatches:calls,listeners:0,networkConnections:0})+'\n');

// The first 73 cases retain the original API checkpoint. Everything below tests the new web branch.
const crypto = require('node:crypto');
const pair = crypto.generateKeyPairSync('ed25519');
const pub = pair.publicKey.export({format:'der',type:'spki'}).subarray(-32).toString('base64');
const trust = {issuer:'isolated-ingress',public:pub};
const now = Math.floor(Date.now()/1000);
const pins = {'scripts/r26-four-worker-proxy.cjs':'a'.repeat(64)};
const merchants = [merchant, '01ARZ3NDEKTSV4RRFFQ69G5FAW'];
const application = '01ARZ3NDEKTSV4RRFFQ69G5FAX';
const manifest = {namespace:'xlipa-fictional-r21',issuer:trust.issuer,runtime:'run-'+'a'.repeat(32),generation:'run-'+'a'.repeat(32),release:'b'.repeat(64),origin:'http://127.0.0.2:18762',store:'c'.repeat(32),headers:{workflow:{application:1,version:1}},schemas:{workflow:'d'.repeat(64)},profile:'foundation',issued:now-1,expires:now+300};
const actors = [{actor:1,role:'merchant',merchant:merchants[0]},{actor:2,role:'merchant',merchant:merchants[1]},{actor:3,role:'chief_admin',merchant:null},{actor:4,role:'admin',merchant:null}];
const plan = {namespace:manifest.namespace,purpose:'fictional-r27-ingress-v1',issuer:manifest.issuer,runtime:manifest.runtime,generation:manifest.generation,release:manifest.release,origin:manifest.origin,store:manifest.store,headers:manifest.headers,schemas:manifest.schemas,pins,id:'e'.repeat(32),actors,merchants,applications:[application],phase:'p10',issued:now-1,expires:now+300};
function sign(v){return {value:v,signature:crypto.sign(null,Buffer.from(JSON.stringify(v)),pair.privateKey).toString('base64')};}
function context(v=plan){return verifyPlan(sign(v),sign(manifest),trust,pins,now);}
const ctx = context();
function web(method,url,input,extra=[],scope=ctx){
  const body=input===undefined?Buffer.alloc(0):Buffer.from(typeof input==='string'?input:new URLSearchParams(input).toString());
  const raw=[...headers,...(method==='POST'?['Origin',manifest.origin,'Content-Type','application/x-www-form-urlencoded','Content-Length',String(body.length)]:[]),...extra];
  return validateIngress(method,url,raw,'127.0.0.1',merchant,scope,body);
}
const mainBase=`/merchants/${merchant}`,source='01234567-89ab-cdef-0123-456789abcdef';
const getRoutes=['/xlipasignin.html','/account','/staging/status','/admin/staff','/admin/chief',`/admin/applications/${application}`,`/admin/applications/${application}/decision`,`${mainBase}/dashboard`,`${mainBase}/onboarding/complete`,`${mainBase}/verification`,`${mainBase}/applications/integrated`,`${mainBase}/reports`,`${mainBase}/notifications`,`${mainBase}/documents/payment/${source}`,`${mainBase}/documents/settlement/${source}`,`${mainBase}/notifications/${source}/document`,'/admin/reports','/assets/css/app.css'];
for(const url of getRoutes)check('approved GET '+url,web('GET',url),0);
for(const format of ['csv','pdf','xlsx'])check('merchant format '+format,web('GET',`${mainBase}/reports/export/${format}`),0);
for(const format of ['csv','pdf'])check('chief format '+format,web('GET','/admin/reports?format='+format),0);
for(const [url,input] of [
  ['/login',{_token:'csrf',email:'owner@example.test',password:'private'}],['/logout',{_token:'csrf'}],
  [`${mainBase}/onboarding/complete`,{_token:'csrf',command:'a'.repeat(32),business_name:'Fictional Business'}],
  [`${mainBase}/verification/contact`,{_token:'csrf',context_version:'0',password:'private',phone:'+255600000000'}],
  [`${mainBase}/verification/request`,{_token:'csrf',request_id:source}],
  [`${mainBase}/verification/code`,{_token:'csrf',challenge:merchant,code:'123456'}],
  [`${mainBase}/verification/identity`,{_token:'csrf',context_version:'0',password:'private',nin:'FICTIONAL-ABCDEFGH',subject_claim:'individual_owner',declaration:'1'}],
  [`${mainBase}/applications/integrated/submit`,{_token:'csrf'}],[`${mainBase}/applications/integrated/resolve`,{_token:'csrf'}],
  [`/admin/applications/${application}/decision`,{_token:'csrf'}],[`${mainBase}/notifications/preferences`,{_token:'csrf',mode:'daily'}]
])check('approved POST '+url,web('POST',url,input),0);
const email='/email/verify/1/'+'a'.repeat(40)+'?expires='+String(now+100)+'&signature='+'b'.repeat(64);
check('signed email',web('GET',email),0);check('email binding version',web('GET',email+'&binding_version=1'),0);
for(const query of ['range=month&from=&to=','range=today','range=yesterday','range=week','range=custom&from=2026-12-01&to=2026-12-12','status=confirmed&method=synthetic_mpesa&source=facebook'])check('exact report query '+query,web('GET',mainBase+'/reports?'+query),0);
for(const url of [
  mainBase+'/reports?range=month&from=2026-12-01',mainBase+'/reports?range=custom&from=&to=',mainBase+'/reports?range=custom&from=2026-02-30&to=2026-12-12',mainBase+'/reports?range=month&range=today',mainBase+'/reports?range=month&%72ange=today',mainBase+'/reports?from[]=a',mainBase+'/reports?from.x=a',mainBase+'/reports?source=bad',mainBase+'/reports?method=bad',mainBase+'/reports?status=bad',mainBase+'/reports?x=1',
  mainBase+'/reports/export/zip',mainBase+'/reports/export/pdf/extra',mainBase+'/documents/payment/bad',mainBase+'/documents/payment/'+source+'/extra',
  '/merchants/'+'Z'.repeat(26)+'/reports','/merchants/01ARZ3NDEKTSV4RRFFQ69G5FAY/reports','/admin/applications/01ARZ3NDEKTSV4RRFFQ69G5FAY/decision',
  '/register','/forgot-password','/provider/callback','/admin/access','/admin/applications',mainBase+'/finances/withdrawals',mainBase+'/payment-products/payments',
  '/assets/../private.css','/assets/%2e%2e/private.css','/assets/a%2fb.css','/assets/config.php','/assets//a.js','/assets/./a.js','/assets/a.js/extra',
  'http://127.0.0.2:18762/account','//127.0.0.2:18762/account','/account/extra','/account#fragment','/account?x=1',
  email+'&signature='+'c'.repeat(64),email+'&%73ignature='+'c'.repeat(64),email+'&extra=1',email.replace('/1/','/999/'),email.replace('a'.repeat(40),'a'.repeat(41)),
  `/r27/merchants/${merchant}/notifications/sweep`,`/r27/merchants/${merchant}/notifications/deliveries/${source}/attempt`
])check('web negative '+url,web('GET',url),403);
for(const input of ['mode=daily&mode=off','mode=daily&%6dode=off','mode[]=daily','mode.x=daily','mode=invalid','mode=daily&merchant_id=forged','mode=%ZZ','mode=%C0%AF','mode=daily&_token=x&_token=y'])check('body ambiguity '+input,web('POST',mainBase+'/notifications/preferences',input),403);
for(const method of ['HEAD','PUT','PATCH','DELETE','OPTIONS'])check('web method '+method,web(method,mainBase+'/reports'),405);
for(const extra of [['Origin','https://example.test'],['Referer','http://example.test/'],['Referer','http://127.0.0.2:18762@evil.test/'],['Host','127.0.0.2:18762'],['Cookie','a=b','cookie','c=d'],['Connection','upgrade'],['Transfer-Encoding','chunked'],['Content-Length','1'],['Bad Header','x'],['X-Test','a\r\nb'],['X-Test','a'.repeat(16385)]]){
  const result=web('GET','/account',undefined,extra);check('malformed headers',result,extra[0]==='X-Test'&&extra[1].length>16384?431:403);
}
check('same origin referer',web('GET','/account',undefined,['Referer',manifest.origin+'/xlipasignin.html']),0);
check('untrusted web peer',validateIngress('GET','/account',headers,'192.0.2.1',merchant,ctx,Buffer.alloc(0)),403);
check('plain object no authority',web('GET','/account',undefined,[],plan),403);
check('missing generation',web('GET','/account',undefined,[],null),403);
check('missing POST framing',validateIngress('POST','/login',[...headers,'Origin',manifest.origin,'Content-Type','application/x-www-form-urlencoded'],'127.0.0.1',merchant,ctx),411);
check('oversized web body',validateIngress('POST','/login',[...headers,'Origin',manifest.origin,'Content-Type','application/x-www-form-urlencoded','Content-Length','4097'],'127.0.0.1',merchant,ctx),413);
check('unsupported content type',validateIngress('POST','/login',[...headers,'Origin',manifest.origin,'Content-Type','application/json','Content-Length','2'],'127.0.0.1',merchant,ctx,Buffer.from('{}')),403);
check('bootstrap only status',web('GET','/account',undefined,[],context({...plan,phase:'bootstrap'})),403);
const quotaContext=context({...plan,phase:'quota'});
const issuePath=mainBase+'/developer-products/credentials';
const issueBody=new URLSearchParams({_token:'a'.repeat(40),'scopes[]':'links:read',expires_at:String(Date.now()+3600000)}).toString();
check('signed quota read credential',web('POST',issuePath,issueBody,[],quotaContext),0);
check('no issuance in P10',web('POST',issuePath,issueBody),403);
check('no cross-tenant quota issuance',web('POST',issuePath.replace(merchant,merchants[1]),issueBody,[],quotaContext),403);
check('quota cannot read reports',web('GET',mainBase+'/reports',undefined,[],quotaContext),403);
for(const invalid of [issueBody+'&scopes%5B%5D=links%3Aread',issueBody.replace('read','write'),issueBody.replace('%5B%5D',''),issueBody+'&x=1']){
  check('reject invalid quota form',web('POST',issuePath,invalid,[],quotaContext),403);
}
check('bootstrap health',web('GET','/staging/status',undefined,[],context({...plan,phase:'bootstrap'})),0);
check('onboarding cannot P10',web('GET',mainBase+'/reports',undefined,[],context({...plan,phase:'onboarding'})),403);
for(const patch of [{purpose:'other'},{runtime:'run-'+'f'.repeat(32)},{generation:'run-'+'f'.repeat(32)},{release:'f'.repeat(64)},{store:'f'.repeat(32)},{issuer:'other'},{origin:'https://example.test'},{expires:now-1},{issued:now+1},{pins:{}},{actors:[]},{merchants:[merchant]},{phase:'operational'},{extra:true}]){
  assert.throws(()=>context({...plan,...patch}),JSON.stringify(patch));cases++;
}
const forged=sign(plan);forged.signature=Buffer.alloc(64).toString('base64');assert.throws(()=>verifyPlan(forged,sign(manifest),trust,pins));cases++;
const freshPair=crypto.generateKeyPairSync('ed25519');assert.throws(()=>verifyPlan(sign(plan),sign(manifest),{...trust,public:freshPair.publicKey.export({format:'der',type:'spki'}).subarray(-32).toString('base64')},pins));cases++;
let dispatched=0;
const transport=()=>{dispatched++;const fake=new EventEmitter();fake.end=()=>{};fake.destroy=e=>fake.emit('error',e);return fake;};
for(const url of [mainBase+'/reports','/register']){
  const code=admitAndDispatch(PORTS[0],{method:'GET',url,rawHeaders:headers,peer:'127.0.0.1'},Buffer.alloc(0),merchant,ctx,()=>{},()=>{},transport);
  check('dispatch decision '+url,code,url==='/register'?403:0);
}
check('no dispatch on rejection',dispatched,1);
const audit=JSON.stringify(auditRecord({id:1,status:403,port:null,password:'SECRET',cookie:'SECRET',grant:'SECRET',body:'SECRET',identity:'SECRET',url:'SECRET'}));
check('sensitive audit redaction',audit.includes('SECRET'),false);
const wrapper=require('./Test-R27-Acceptance.cjs');
check('approval omits reason',wrapper.decisionReason('approved'),[]);
check('rejection supplies fictional reason',wrapper.decisionReason('rejected'),['fictional_incomplete_requirements']);
assert.throws(()=>wrapper.decisionReason('unknown'));cases++;
check('approval control includes outcome',wrapper.decisionArguments('approved'),['approved']);
check('rejection control includes outcome before reason',wrapper.decisionArguments('rejected'),['rejected','fictional_incomplete_requirements']);
assert.throws(()=>wrapper.decisionArguments('unknown'));cases++;
check('wrapper import has no runtime work',typeof wrapper.requireFixtures,'function');
check('HTTP diagnostics redact signed queries and response contents',JSON.stringify(wrapper.httpDiagnostic('/email/verify/1/hash?signature=SECRET',503,Buffer.from('SECRET'),1)).includes('SECRET'),false);
const fixtureResult={runtime:plan.runtime,generation:plan.generation,release:plan.release,store:plan.store,categories:['payment','method','settlement','withdrawal-advice','confirmed-reconciled-payout','payment-notification','withdrawal-notification'],confirmed_tzs:12500,settled_tzs:12500,payout_tzs:2500,documents:['payment','settlement','advice','payout'].map(kind=>({kind,source}))};
wrapper.requireFixtures(fixtureResult,plan);cases++;
for(const patch of [{categories:[]},{documents:[]},{confirmed_tzs:0},{settled_tzs:0},{payout_tzs:0},{release:'wrong'},{store:'wrong'},{generation:'wrong'}]){assert.throws(()=>wrapper.requireFixtures({...fixtureResult,...patch},plan));cases++;}
const fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const temporary=fs.mkdtempSync(path.join(os.tmpdir(),'xlipa-r27-capture-'));
try{
  const response={status:200,headers:{'cache-control':'no-store, private','x-content-type-options':'nosniff','content-type':'application/pdf','set-cookie':['SECRET']},body:Buffer.from('%PDF-1.4 isolated capture')};
  const saved=wrapper.capture(temporary,'fixture-pdf',response);check('artifact bytes',saved.bytes,response.body.length);check('artifact hash',saved.sha256,crypto.createHash('sha256').update(response.body).digest('hex'));
  check('artifact metadata excludes cookies',JSON.stringify(saved).includes('SECRET'),false);
  assert.throws(()=>wrapper.capture(temporary,'fixture-pdf',response));cases++;
  assert.throws(()=>wrapper.capture(temporary,'../escape',response));cases++;
}finally{
  assert.equal(path.dirname(temporary),path.resolve(os.tmpdir()));assert.ok(path.basename(temporary).startsWith('xlipa-r27-capture-'));
  for(const name of fs.readdirSync(temporary)){assert.ok(['fixture-pdf.bin','fixture-pdf.json'].includes(name));fs.unlinkSync(path.join(temporary,name));}fs.rmdirSync(temporary);
}
const submissionPath=`/merchants/${merchant}/applications/integrated/submit`;
const summaryPath='/merchants/'+merchant+'/reports';
for(const [method,url,timeout] of [
  ['GET',summaryPath,20000],['POST',summaryPath,10000],['GET',summaryPath+'?x',10000],
  ['GET',summaryPath+'/export/pdf',10000],['GET','/admin/reports',10000],['GET','/merchants/x/reports',10000],
  ['POST',submissionPath,20000],['GET',submissionPath,10000],['POST',submissionPath+'?x',10000],['POST',base+'/links',10000],
  ['POST','/merchants/'+merchant+'/verification/request',20000],['POST','/admin/applications/'+merchant+'/decision',20000],
  ['POST','/merchants/'+merchant+'/verification/unknown',10000],['POST','/merchants/'+merchant+'/notifications/preferences',10000],
]){
  let attempts=0,errors=[];
  const outgoing=dispatch(PORTS[0],{method,url,rawHeaders:headers},Buffer.alloc(0),forbidden,error=>errors.push(error.code),options=>{
    dispatched++;attempts++;
    check('bounded upstream '+method+url,options.timeout,timeout);
    const fake=new EventEmitter();fake.end=()=>{};fake.destroy=error=>fake.emit('error',error);return fake;
  });
  outgoing.emit('timeout');outgoing.emit('timeout');
  check('timeout never retries '+url,[attempts,errors],[1,['XLIPA_UPSTREAM_TIMEOUT']]);
}
process.stdout.write(JSON.stringify({status:'PASS',cases,historicalCases:73,fakeDispatches:calls+dispatched,listeners:0,networkConnections:0,scope:'API compatibility, web grammar, signed ephemeral generation and fake dispatch; production runtime verifier not invoked'})+'\n');
