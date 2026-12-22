'use strict';
// Owner-authorized test ingress only. No DNS, redirects, retries, or arbitrary upstreams.
const http=require('node:http'),fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const HOST='127.0.0.2:18762',PORTS=Object.freeze([18763,18764,18765,18766]);
function validateApi(method,url,rawHeaders,peer,merchant){
  if(!['127.0.0.1','127.0.0.2'].includes(peer))return 403;
  const headers=new Map();
  for(let i=0;i<rawHeaders.length;i+=2){const k=rawHeaders[i].toLowerCase(),v=rawHeaders[i+1];if(headers.has(k))return 400;headers.set(k,v);}
  if(headers.get('host')!==HOST)return 403;
  if(['origin','referer','upgrade','transfer-encoding','trailer','expect','proxy-authorization','proxy-connection'].some(k=>headers.has(k)))return 400;
  if(headers.has('connection')&&!['close','keep-alive'].includes(headers.get('connection').toLowerCase()))return 400;
  if(!['GET','POST'].includes(method))return 405;
  if(typeof url!=='string'||!/^\/fictional-api\/v1\/merchants\/[A-Za-z0-9]{26}\/(?:links|payments\/[a-f0-9-]{36})$/.test(url))return 403;
  if(!/^[A-Za-z0-9]{26}$/.test(merchant)||!url.startsWith('/fictional-api/v1/merchants/'+merchant+'/'))return 403;
  if(method==='POST'&&!url.endsWith('/links'))return 405;
  const length=headers.get('content-length');
  if(length!==undefined&&!/^(?:0|[1-9][0-9]*)$/.test(length))return 400;
  if(Number(length||0)>4096)return 413;
  if(method==='GET'&&Number(length||0)!==0)return 400;
  if(method==='POST'&&length===undefined)return 411;
  return 0;
}
function forwardHeaders(raw){const result=[];for(let i=0;i<raw.length;i+=2){if(raw[i].toLowerCase()!=='connection')result.push(raw[i],raw[i+1]);}result.push('Connection','close');return result;}
// Only after full admission. Workflow writes can commit before a slow response arrives.
function extendedDeadline(req){
  // The unfiltered merchant summary verifies the signed financial inventory.
  if(req.method==='GET' && /^\/merchants\/[A-Za-z0-9]{26}\/reports$/.test(req.url))return true;
  return req.method==='POST' && /^\/(?:merchants\/[A-Za-z0-9]{26}\/(?:onboarding\/complete|verification\/(?:contact|request|code|identity)|applications\/integrated\/(?:submit|resolve))|admin\/applications\/[A-Za-z0-9]{26}\/decision)$/.test(req.url);
}
function dispatch(port,req,body,onResponse,onError,transport=http.request){
  assert.ok(PORTS.includes(port));assert.ok(Buffer.isBuffer(body));
  const outgoing=transport({host:'127.0.0.2',port,method:req.method,path:req.url,headers:forwardHeaders(req.rawHeaders),agent:false,timeout:extendedDeadline(req)?20000:10000,maxHeaderSize:16384},onResponse);
  outgoing.once('timeout',()=>outgoing.destroy(Object.assign(Error('Owned upstream timeout'),{code:'XLIPA_UPSTREAM_TIMEOUT'})));
  outgoing.on('error',onError);outgoing.end(body);return outgoing;
}
const crypto=require('node:crypto'),cp=require('node:child_process');
const ORIGIN='http://'+HOST,PHP='C:/Users/hp/.config/herd/bin/php85/php.exe';
const PHP_OPTIONS=['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0','-d','allow_url_include=0','-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,mail,exec,shell_exec,system,passthru,popen,proc_open'];
const ULID=/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i,UUID='[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';
const contexts=new WeakSet();
function plain(file){
  const full=path.resolve(file);assert.equal(fs.realpathSync.native(full).toLowerCase(),full.toLowerCase());
  for(let cursor=full;;cursor=path.dirname(cursor)){const s=fs.lstatSync(cursor);assert.ok(!s.isSymbolicLink()&&(s.isDirectory()||s.nlink===1));if(path.dirname(cursor)===cursor)break;}
  return full;
}
function read(file){plain(file);assert.ok(fs.statSync(file).size<1048576);return JSON.parse(fs.readFileSync(file,'utf8'));}
function verified(envelope,trust){
  assert.deepEqual(Object.keys(envelope),['value','signature']);
  const raw=Buffer.from(trust.public,'base64');assert.equal(raw.length,32);
  const key=crypto.createPublicKey({key:Buffer.concat([Buffer.from('302a300506032b6570032100','hex'),raw]),format:'der',type:'spki'});
  const sig=Buffer.from(envelope.signature,'base64');assert.equal(sig.length,64);assert.equal(sig.toString('base64'),envelope.signature);
  assert.ok(crypto.verify(null,Buffer.from(JSON.stringify(envelope.value)),key,sig));return envelope.value;
}
// Pure verifier for ephemeral isolated fixtures. Main always reads the fixed OS trust anchor.
function verifyPlan(envelope,manifestEnvelope,trust,pins,now=Math.floor(Date.now()/1000)){
  const m=verified(manifestEnvelope,trust),v=verified(envelope,trust);
  assert.deepEqual(Object.keys(v),['namespace','purpose','issuer','runtime','generation','release','origin','store','headers','schemas','pins','id','actors','merchants','applications','phase','issued','expires']);
  assert.equal(v.namespace,'xlipa-fictional-r21');assert.equal(v.purpose,'fictional-r27-ingress-v1');assert.equal(v.issuer,trust.issuer);
  assert.match(v.runtime,/^run-[a-f0-9]{32}$/);assert.equal(v.generation,v.runtime);assert.equal(v.origin,ORIGIN);assert.equal(m.profile,'foundation');
  for(const key of ['namespace','issuer','runtime','generation','release','origin','store','headers','schemas'])assert.deepEqual(v[key],m[key]);
  assert.match(v.release,/^[a-f0-9]{64}$/);assert.match(v.store,/^[a-f0-9]{32}$/);assert.match(v.id,/^[a-f0-9]{32}$/);
  assert.deepEqual(v.pins,pins);assert.ok(Number.isInteger(v.issued)&&Number.isInteger(v.expires)&&v.issued<=now&&v.expires>now&&v.expires<=m.expires&&v.expires-v.issued<=28800);
  assert.ok(m.issued<=now&&m.expires>now&&m.expires-m.issued<=28800);assert.ok(['bootstrap','onboarding','p10','quota'].includes(v.phase));
  assert.ok(Array.isArray(v.merchants)&&v.merchants.length===2&&new Set(v.merchants).size===2);for(const id of v.merchants)assert.match(id,ULID);
  assert.ok(Array.isArray(v.applications)&&v.applications.length<=4&&new Set(v.applications).size===v.applications.length);for(const id of v.applications)assert.match(id,ULID);
  assert.ok(Array.isArray(v.actors)&&v.actors.length===4&&new Set(v.actors.map(a=>a.actor)).size===4);
  for(const a of v.actors){assert.deepEqual(Object.keys(a),['actor','role','merchant']);assert.ok(Number.isSafeInteger(a.actor)&&a.actor>0);assert.ok(['merchant','chief_admin','admin'].includes(a.role));assert.ok(a.role==='merchant'?v.merchants.includes(a.merchant):a.merchant===null);}
  assert.deepEqual(v.actors.map(a=>a.role).sort(),['admin','chief_admin','merchant','merchant']);assert.equal(new Set(v.actors.filter(a=>a.role==='merchant').map(a=>a.merchant)).size,2);
  const result=JSON.parse(JSON.stringify(v));const freeze=value=>{if(value&&typeof value==='object'){for(const child of Object.values(value))freeze(child);Object.freeze(value);}return value;};contexts.add(result);return freeze(result);
}
function runtimeContext(runtime, asynchronous=false){
  assert.match(runtime,/^run-[a-f0-9]{32}$/);const root=plain(path.join(__dirname,'.staging',runtime));
  for(const deny of ['retired','financial-provision.failed','workflow-provision.failed','r27-ingress.revoked'])assert.ok(!fs.existsSync(path.join(root,deny)));
  const trust=read(path.join(__dirname,'.staging','issuer-public.json'));
  const envelope=read(path.join(root,'r27-ingress.json')),manifest=read(path.join(root,'manifest.json'));
  assert.equal(fs.readFileSync(path.join(root,'r27-ingress.json'),'utf8'),JSON.stringify(envelope));
  const pins={};for(const file of ['scripts/r26-four-worker-proxy.cjs','scripts/Start-R27-Ingress.ps1','scripts/R26-Four-Worker.ps1','scripts/staging-control.php','scripts/r27-acceptance-fixtures.php','scripts/Test-R27-Acceptance.cjs'])pins[file]=crypto.createHash('sha256').update(fs.readFileSync(plain(path.join(__dirname,'..',file)))).digest('hex');
  const v=verifyPlan(envelope,manifest,trust,pins);assert.equal(v.runtime,runtime);assert.equal(manifest.value.root,root.replaceAll('\\','/'));
  // Independent PHP current-release, store-identity and revocation validation; no network or business execution.
  const args=[...PHP_OPTIONS,path.join(__dirname,'staging-control.php'),'ingress-status',runtime];
  const options={encoding:'utf8',timeout:10000,maxBuffer:1048576,windowsHide:true,stdio:['ignore','pipe','pipe']};
  const confirm=output=>{assert.deepEqual(JSON.parse(output),envelope.value);return v;};
  if(!asynchronous)return confirm(cp.execFileSync(PHP,args,options));
  return new Promise((resolve,reject)=>{
    cp.execFile(PHP,args,options,(error,stdout)=>error?reject(error):resolve(stdout));
  }).then(confirm);
}
function flat(raw){
  const result=Object.create(null);if(raw==='')return result;
  for(const pair of raw.split('&')){assert.ok(pair!==''&&pair.includes('='));const i=pair.indexOf('=');
    const decode=s=>{assert.ok(!/%(?![a-f0-9]{2})/i.test(s));const value=decodeURIComponent(s.replaceAll('+',' '));assert.ok(!/[\x00-\x1f\x7f]/.test(value));return value;};
    const key=decode(pair.slice(0,i)),value=decode(pair.slice(i+1));assert.match(key,/^[A-Za-z_][A-Za-z0-9_]*$/);assert.ok(!Object.hasOwn(result,key));assert.ok(value.length<=2048);result[key]=value;
  }return result;
}
function fields(input,allowed,required=[]){assert.ok(Object.keys(input).every(k=>allowed.includes(k)));assert.ok(required.every(k=>Object.hasOwn(input,k)));}
function dates(q){
  fields(q,['range','from','to','status','method','source']);const range=q.range??'month';assert.ok(['today','yesterday','week','month','custom'].includes(range));
  for(const k of ['from','to'])if(Object.hasOwn(q,k)&&q[k]!==''){assert.match(q[k],/^\d{4}-\d{2}-\d{2}$/);assert.equal(new Date(q[k]+'T00:00:00Z').toISOString().slice(0,10),q[k]);}
  if(range==='custom'){assert.ok(q.from&&q.to&&q.from>='1970-01-02'&&q.to>=q.from&&(Date.parse(q.to)-Date.parse(q.from))/86400000<366);}else assert.ok(!q.from&&!q.to);
  assert.ok(['','pending','confirmed','failed','unknown'].includes(q.status??''));
  assert.ok(['','unknown','synthetic_mpesa','synthetic_mixx','synthetic_airtel','synthetic_halo','synthetic_bank','synthetic_other'].includes(q.method??''));
  assert.ok(['','facebook','tiktok','instagram','whatsapp','google','youtube','direct','referral','other','unknown'].includes(q.source??''));
}
function webRoute(method,p,q,plan){
  if(plan.phase==='bootstrap'){assert.equal(method,'GET');assert.equal(p,'/staging/status');fields(q,[]);return [];}
  if(plan.phase==='quota'){
    fields(q,[]);
    if(method==='GET'&&['/xlipasignin.html','/account','/staging/status'].includes(p))return [];
    assert.equal(method,'POST');
    if(p==='/login')return ['_token','email','password'];
    assert.equal(p,'/merchants/'+plan.merchants[0]+'/developer-products/credentials');
    return ['_token','scopes[]','expires_at'];
  }
  const commonGet=['/xlipasignin.html','/account','/staging/status','/admin/staff','/admin/chief'];
  if(method==='GET'&&commonGet.includes(p)){fields(q,[]);return [];}
  if(method==='POST'&&['/login','/logout'].includes(p)){fields(q,[]);return p==='/login'?['_token','email','password','remember']:['_token'];}
  let match=p.match(/^\/email\/verify\/([1-9][0-9]*)\/([a-f0-9]{40})$/);
  if(method==='GET'&&match){assert.ok(plan.actors.some(a=>String(a.actor)===match[1]));fields(q,['expires','signature','binding_version'],['expires','signature']);assert.match(q.expires,/^[1-9][0-9]{0,9}$/);assert.match(q.signature,/^[a-f0-9]{64}$/);if(q.binding_version!==undefined)assert.match(q.binding_version,/^(?:0|[1-9][0-9]*)$/);return [];}
  if(method==='GET'&&/^\/assets\/[A-Za-z0-9/_.-]+\.(css|js|png|jpg|jpeg|svg|webp|woff2?|ico)$/.test(p)){assert.ok(!p.includes('..')&&!p.includes('//')&&!p.split('/').slice(1).some(s=>s==='.'||s===''));fields(q,[]);return [];}
  assert.ok(plan.phase!=='bootstrap');
  match=p.match(/^\/admin\/applications\/([^/]+)(\/decision)?$/);
  if(match){assert.match(match[1],ULID);assert.ok(plan.applications.includes(match[1]));fields(q,[]);assert.ok(method==='GET'||(method==='POST'&&match[2]));return method==='POST'?['_token']:[];}
  if(p==='/admin/reports'&&method==='GET'){assert.equal(plan.phase,'p10');fields(q,['format']);if(q.format!==undefined)assert.ok(['csv','pdf'].includes(q.format));return [];}
  match=p.match(/^\/merchants\/([^/]+)\/(.+)$/);assert.ok(match);assert.match(match[1],ULID);assert.ok(plan.merchants.includes(match[1]));const s=match[2];
  if(method==='GET'&&['dashboard','onboarding/complete','verification','applications/integrated'].includes(s)){fields(q,[]);return [];}
  const forms={'onboarding/complete':['_token','command','business_name'],'verification/contact':['_token','phone','context_version','password'],'verification/request':['_token','request_id'],'verification/code':['_token','challenge','code'],'verification/identity':['_token','nin','context_version','password','subject_claim','declaration'],'applications/integrated/submit':['_token'],'applications/integrated/resolve':['_token']};
  if(method==='POST'&&Object.hasOwn(forms,s)){fields(q,[]);return forms[s];}
  assert.equal(plan.phase,'p10');
  if(method==='GET'&&/^reports(?:\/export\/(csv|pdf|xlsx))?$/.test(s)){dates(q);return [];}
  if(method==='GET'&&(s==='notifications'||new RegExp('^(?:documents/(?:payment|settlement)/'+UUID+'|notifications/'+UUID+'/document)$').test(s))){fields(q,[]);return [];}
  if(method==='POST'&&s==='notifications/preferences'){fields(q,[]);return ['_token','mode'];}
  throw Error('Unsupported route');
}
function validate(method,url,rawHeaders,peer,merchant,context,body){
  if(typeof url==='string'&&url.startsWith('/fictional-api/'))return validateApi(method,url,rawHeaders,peer,merchant);
  if(!['127.0.0.1','127.0.0.2'].includes(peer))return 403;
  if(!['GET','POST'].includes(method))return 405;
  try{
    assert.ok(contexts.has(context));assert.ok(context.expires>Math.floor(Date.now()/1000));
    assert.ok(Array.isArray(rawHeaders)&&rawHeaders.length%2===0);const h=new Map();let size=0;
    for(let i=0;i<rawHeaders.length;i+=2){const k=rawHeaders[i],v=rawHeaders[i+1];assert.equal(typeof k,'string');assert.equal(typeof v,'string');assert.match(k,/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/);assert.ok(!/[\x00-\x1f\x7f]/.test(v));assert.ok(!h.has(k.toLowerCase()));h.set(k.toLowerCase(),v);size+=Buffer.byteLength(k+v)+4;}
    if(size>16384)return 431;assert.equal(h.get('host'),HOST);
    assert.ok(!['upgrade','transfer-encoding','trailer','expect','proxy-authorization','proxy-connection'].some(k=>h.has(k)));
    if(h.has('connection'))assert.ok(['close','keep-alive'].includes(h.get('connection').toLowerCase()));
    if(h.has('origin'))assert.equal(h.get('origin'),ORIGIN);
    if(h.has('referer')){const r=h.get('referer');assert.ok(r.startsWith(ORIGIN+'/'));const u=new URL(r);assert.equal(u.origin,ORIGIN);assert.equal(u.username+u.password,'');assert.ok(!/[\\\x00-\x20]/.test(r));}
    assert.ok(typeof url==='string'&&url.startsWith('/')&&!url.startsWith('//')&&!/[\\%#\x00-\x20]/.test(url.split('?')[0])&&!url.includes('#'));const i=url.indexOf('?'),p=i<0?url:url.slice(0,i);assert.ok(!p.includes('//')&&!p.split('/').some(s=>s==='.'||s==='..'));
    const q=flat(i<0?'':url.slice(i+1)),allowed=webRoute(method,p,q,context);
    const length=h.get('content-length');if(length!==undefined)assert.match(length,/^(?:0|[1-9][0-9]*)$/);if(Number(length||0)>4096)return 413;
    if(method==='GET'){assert.equal(Number(length||0),0);assert.ok(!h.has('content-type'));}
    else{if(length===undefined)return 411;assert.equal(h.get('origin'),ORIGIN);assert.ok(['application/x-www-form-urlencoded','application/x-www-form-urlencoded; charset=UTF-8'].includes(h.get('content-type')));}
    if(body!==undefined){
      assert.ok(Buffer.isBuffer(body));assert.equal(body.length,Number(length||0));
      if(method==='POST'){
        const text=new TextDecoder('utf-8',{fatal:true}).decode(body);
        if(context.phase==='quota'&&allowed.includes('scopes[]')){
          // Only the canonical single read scope emitted by the quota runner.
          assert.match(text,/^_token=[A-Za-z0-9]{40}&scopes%5B%5D=links%3Aread&expires_at=[0-9]{13}$/);
        }else{
          const input=flat(text);fields(input,allowed);
          if(p.endsWith('/notifications/preferences'))assert.ok(['individual','daily','weekly','off'].includes(input.mode));
        }
      }
    }
    return 0;
  }catch{return 403;}
}
function admitAndDispatch(port,req,body,merchant,context,onResponse,onError,transport){
  const denied=validate(req.method,req.url,req.rawHeaders,req.peer,merchant,context,body);if(denied)return denied;
  dispatch(port,req,body,onResponse,onError,transport);return 0;
}
function auditRecord(value){const result={};for(const key of ['id','start','end','status','port','event','pid','address','runtime'])if(Object.hasOwn(value,key))result[key]=value[key];return result;}
module.exports={validate,validateApi,forwardHeaders,dispatch,admitAndDispatch,verifyPlan,verifySigned:verified,runtimeContext,webRoute,flat,auditRecord,PORTS,PHP_OPTIONS};
if(require.main===module){
  const runtime=process.argv[2];assert.match(runtime,/^run-[a-f0-9]{32}$/);
  const root=path.join(__dirname,'.staging',runtime);assert.equal(fs.lstatSync(root).isSymbolicLink(),false);
  const initial=runtimeContext(runtime);
  const merchant=initial.merchants[0];assert.match(merchant,/^[A-Za-z0-9]{26}$/);
  const log=path.join(root,'multi-proxy-'+process.pid+'.jsonl');let serial=0;
  const available=[...PORTS];
  const record=value=>fs.appendFileSync(log,JSON.stringify(auditRecord(value))+'\n');
  const server=http.createServer({maxHeaderSize:16384,insecureHTTPParser:false,requestTimeout:15000,headersTimeout:15000},async(req,res)=>{
    const id=++serial,start=Date.now();let upstream,done=false,timer;
    const finish=(status,port=null)=>{if(done)return;done=true;clearTimeout(timer);available.push(worker);record({id,start,end:Date.now(),status,port});};
    const reject=status=>{res.writeHead(status,{'Content-Type':'application/json','Cache-Control':'no-store','Connection':'close'});res.end('{"status":"test_ingress_denied"}');};
    if(!available.length){req.resume();reject(503);record({id,start,end:Date.now(),status:503,port:null});return;}
    const worker=available.shift(),port=worker,chunks=[];let bytes=0;
    const deadline=()=>{if(done)return;finish(504,port);upstream?.destroy();if(!res.headersSent)reject(504);else res.destroy();};
    timer=setTimeout(deadline,15000);
    res.on('close',()=>{if(!res.writableFinished){upstream?.destroy();finish(499,port);}});
    req.on('aborted',()=>{upstream?.destroy();finish(400,port);});
    const web=!req.url.startsWith('/fictional-api/');
    let context;try{if(web)context=await runtimeContext(runtime,true);}catch{}
    if(done)return;
    const denied=validate(req.method,req.url,req.rawHeaders,req.socket.remoteAddress,merchant,context);
    if(denied){req.resume();reject(denied);finish(denied);return;}
    req.on('data',chunk=>{bytes+=chunk.length;if(bytes>4096){reject(413);finish(413,port);req.destroy();}else chunks.push(chunk);});
    req.on('end',async()=>{
      if(done)return;const body=Buffer.concat(chunks);
      if(body.length!==Number(req.headers['content-length']||0)){reject(400);finish(400,port);return;}
      let current;try{if(web)current=await runtimeContext(runtime,true);}catch{}
      if(done)return;
      const bodyDenied=validate(req.method,req.url,req.rawHeaders,req.socket.remoteAddress,merchant,current,body);
      if(bodyDenied){reject(bodyDenied);finish(bodyDenied,port);return;}
      if(extendedDeadline(req)){
        clearTimeout(timer);
        const remaining=25000-(Date.now()-start);
        if(remaining<=0){deadline();return;}
        timer=setTimeout(deadline,remaining);
      }
      // Literal numeric host and fixed ports: never resolve client-controlled names.
      upstream=dispatch(port,req,body,response=>{
        const headers={...response.headers};delete headers['transfer-encoding'];delete headers.connection;headers.connection='close';
        res.writeHead(response.statusCode,headers);response.pipe(res);
        response.on('end',()=>finish(response.statusCode,port));response.on('error',()=>{res.destroy();finish(502,port);});
      },error=>{if(!done){
        if(error?.code==='XLIPA_UPSTREAM_TIMEOUT')record({id,port,event:'upstream-timeout'});
        if(!res.headersSent)reject(502);else res.destroy();finish(502,port);
      }});
    });
  });
  server.on('connect',(_req,socket)=>socket.end('HTTP/1.1 405 Method Not Allowed\r\nConnection: close\r\nContent-Length: 0\r\n\r\n'));
  server.on('upgrade',(_req,socket)=>socket.end('HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n'));
  server.on('clientError',(_error,socket)=>{if(socket.writable)socket.end('HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n');});
  server.on('error',()=>{process.stderr.write('Owned test ingress failed.\n');process.exitCode=1;});
  server.listen(18762,'127.0.0.2',()=>record({event:'listening',pid:process.pid,address:'127.0.0.2',port:18762,runtime}));
}
