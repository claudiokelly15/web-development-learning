const topology=operation=>execFileSync('powershell',['-NoProfile','-ExecutionPolicy','Bypass','-File',path.join(__dirname,'R26-Four-Worker.ps1'),'-Operation',operation],{stdio:'ignore'});
const evidencePath=name=>path.join(__dirname,'../.recovery/r26-m4-'+name);
// Warm the shell and its inspection modules outside the measured window.
// Both operations still execute the complete pinned topology script.
async function readyRestart(){
  const script=`
    $ErrorActionPreference='Stop'
    & ./R26-Four-Worker.ps1 -Operation Inspect | Out-Null
    [Console]::WriteLine('ready')
    if ([Console]::ReadLine() -cne 'restart') { exit 2 }
    & ./R26-Four-Worker.ps1 -Operation RestartWorkers | Out-Null
    [Console]::WriteLine('verified')
  `;
  const child=require('node:child_process').spawn('powershell',
    ['-NoProfile','-NonInteractive','-ExecutionPolicy','RemoteSigned','-Command',script],
    {cwd:__dirname,windowsHide:true,stdio:['pipe','pipe','inherit']});
  const lines=require('node:readline').createInterface({input:child.stdout})[Symbol.asyncIterator]();
  // Workers can inherit an open pipe after PowerShell exits. Require its
  // explicit verification record and native exit, then release our reader.
  const exited=new Promise(resolve=>child.once('exit',resolve));
  child.on('error',()=>child.stdout.destroy());
  child.stdin.on('error',()=>child.stdin.destroy());
  try{assert.equal((await lines.next()).value,'ready');}
  catch(error){child.stdin.destroy();throw error;}
  return {
    cancel:()=>{child.stdin.destroy();child.stdout.destroy();},
    run:async()=>{
      child.stdin.end('restart\n');
      assert.equal((await lines.next()).value,'verified');
      assert.equal(await exited,0);
    }
  };
}
function multiState(){const value=JSON.parse(fs.readFileSync(path.join(anchor,'four-worker.json')));assert.equal(value.runtime,state.runtime);assert.equal(value.mode,'workers');assert.equal(value.workers.length,4);return value;}
function snapshotCpu(m){const ids=m.workers.map(w=>{assert.ok(Number.isInteger(w.pid));return w.pid;}).join(',');return JSON.parse(execFileSync('powershell',['-NoProfile','-Command',`@(Get-Process -Id ${ids} | Select-Object Id,CPU) | ConvertTo-Json`],{encoding:'utf8'}));}
function saveResult(name,value){fs.writeFileSync(evidencePath(name+'.json'),JSON.stringify(value,null,2));}
async function rawPreflight(raw){
  return new Promise((resolve,reject)=>{
    const socket=require('node:net').connect({host:'127.0.0.2',port:18762});
    let response='';
    socket.setTimeout(5000,()=>socket.destroy(Error('Preflight timeout')));
    // Keep the connection open while asynchronous route checks finish.
    // A client FIN can close the HTTP socket before the denial is sent.
    socket.on('connect',()=>socket.write(raw));
    socket.on('data',data=>response+=data.toString());
    socket.on('error',reject);
    socket.on('end',()=>{
      const match=response.match(/^HTTP\/1[.]1 ([0-9]{3})/);
      match?resolve(Number(match[1])):reject(Error('Preflight lacked HTTP status'));
    });
  });
}
async function preflight(){
  topology('Inspect');const m=multiState(),proxy=require('./r26-four-worker-proxy.cjs');
  // Enabling custody is a separate one-time operation. A failed probe must
  // never repeat it or overwrite evidence of a partial setup.
  check(control('developer-status').fictional_only===true,'Signed fictional developer program verified');
  check(inspect().credentials.length===0,'Preflight starts with no issued API credentials');
  const headers=['Host','127.0.0.2:18762','Authorization','Bearer synthetic-preflight-sentinel','X-XLipa-Staging','synthetic-admission-sentinel','Idempotency-Key','synthetic-preflight-idempotency','Content-Length','4','Connection','close'];
  assert.equal(proxy.validate('POST',apiBase+'/links',headers,'127.0.0.1',merchant),0);
  const forwarded=proxy.forwardHeaders(headers);for(const key of ['Authorization','X-XLipa-Staging','Idempotency-Key'])assert.equal(forwarded[forwarded.indexOf(key)+1],headers[headers.indexOf(key)+1]);
  const bytes=Buffer.from([0x7b,0x0a,0x7d,0x20]);let captured;proxy.dispatch(18763,{method:'POST',url:apiBase+'/links',rawHeaders:headers},bytes,()=>{},()=>{},options=>{const outgoing=new (require('node:events').EventEmitter)();outgoing.end=value=>{captured={options,body:Buffer.from(value)};};return outgoing;});assert.ok(captured.body.equals(bytes));assert.equal(captured.options.host,'127.0.0.2');assert.equal(captured.options.port,18763);assert.deepEqual(captured.options.headers,forwarded);check(true,'Actual proxy dispatch preserves exact header values and body bytes in intercepted transport');
  const route=apiBase+'/links',cases=[
    ['canonical-host','GET '+route+' HTTP/1.1\r\nHost: localhost:18762\r\nConnection: close\r\n\r\n',403],
    ['alternate-origin','GET '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\nOrigin: https://example.test\r\nConnection: close\r\n\r\n',400],
    ['duplicate-host','GET '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\nHost: 127.0.0.2:18762\r\n\r\n',400],
    ['ambiguous-length','POST '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\nContent-Length: 0\r\nContent-Length: 1\r\n\r\n',400],
    ['transfer-framing','POST '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n',400],
    ['method','DELETE '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\n\r\n',405],
    ['connect','CONNECT 127.0.0.2:18763 HTTP/1.1\r\nHost: 127.0.0.2:18762\r\n\r\n',405],
    ['upgrade','GET '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n\r\n',400],
    ['absolute-target','GET http://127.0.0.2:18762'+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\n\r\n',403],
    ['query','GET '+route+'?token=synthetic HTTP/1.1\r\nHost: 127.0.0.2:18762\r\n\r\n',403],
    ['operational-route','GET /register HTTP/1.1\r\nHost: 127.0.0.2:18762\r\n\r\n',403],
    ['body-limit','POST '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\nContent-Length: 4097\r\n\r\n',413],
    ['header-limit','GET '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\nX-Large: '+'x'.repeat(16400)+'\r\n\r\n',400],
    ['connection-smuggling','GET '+route+' HTTP/1.1\r\nHost: 127.0.0.2:18762\r\nConnection: Authorization\r\n\r\n',400],
    ['cross-merchant','GET '+apiBase.replace(merchant,handoff.rejected.merchant)+'/links HTTP/1.1\r\nHost: 127.0.0.2:18762\r\n\r\n',403],
  ];
  const protocol=[];for(const [name,raw,expected]of cases){const status=await rawPreflight(raw);check(status===expected,'Ingress rejects '+name);protocol.push({name,status});}
  const before=snapshotCpu(m),intervals=await Promise.all(Array.from({length:4},async()=>{const start=Date.now(),r=await request(route);return {start,end:Date.now(),status:r.status};})),after=snapshotCpu(m);
  check(intervals.every(row=>row.status===403),'Four separate workers retain ordinary unsigned-request denial');
  const log=fs.readFileSync(path.join(root,'multi-proxy-'+m.proxy.pid+'.jsonl'),'utf8');assert.ok(!log.includes('synthetic-preflight-sentinel')&&!log.includes('synthetic-admission-sentinel')&&!log.includes('Authorization'));
  const records=log.trim().split('\n').map(JSON.parse).filter(row=>row.port!==undefined&&row.port!==null),last=records.slice(-4);assert.equal(new Set(last.map(row=>row.port)).size,4);
  const overlap=last.some((a,i)=>last.some((b,j)=>i!==j&&a.start<b.end&&b.start<a.end));
  const cpu=after.map(row=>({pid:row.Id,seconds:row.CPU-before.find(prior=>prior.Id===row.Id).CPU}));check(overlap&&cpu.filter(row=>row.seconds>0).length>=2,'Independent worker request intervals overlap and at least two worker CPU counters advance');
  check(inspect().credentials.length===0,'All preflight checks complete before API credential issuance');
  saveResult('preflight',{status:'PASS',runtime:state.runtime,checks:evidence.length,evidence,protocol,intervals,workerIntervals:last,cpu,processes:m,credentialsIssued:0,proxyLogContainsSentinels:false});
}
async function prepare(){
  topology('Inspect');multiState();
  assert.equal(inspect().credentials.length,0,'Prior credential issuance found');
  fs.writeFileSync(path.join(root,'quota-preparation.begin'),String(Date.now()),{flag:'wx',mode:0o600});
  const pre=JSON.parse(fs.readFileSync(evidencePath('preflight.json')));assert.equal(pre.status,'PASS');assert.equal(pre.runtime,state.runtime);
  const browser=new Browser();await browser.login(owner);const staffBrowser=new Browser();await staffBrowser.login(staff);const accountBefore=await staffBrowser.get('/account');check(accountBefore.text.includes(staff.email),'Unrelated browser starts as Staff');
  const issued=[];
  for(let n=0;n<3;n++){
    const input={scopes:['links:read'],expires_at:String(Date.now()+3600000)};
    grant(owner,{action:'r26.credentials.issue',resource:base+'/credentials',method:'POST',input});
    const response=await browser.post(base+'/credentials',{_token:browser.csrf,...input});
    check(response.status===200,'Read-only quota credential '+n+' issued after preflight');
    const credential=JSON.parse(response.text);
    assert.ok(typeof credential.token==='string'&&credential.token.length>0);
    secrets.push(credential.token);
    const admissions=[];
    for(let i=0;i<4;i++){
      const admission=grant(owner,{action:'r26.api.links.read',resource:apiBase+'/links',method:'GET',raw:'',idempotency:'',credential:credential.id});
      assert.equal(JSON.parse(Buffer.from(admission.admission,'base64')).value.command,null);
      admissions.push(admission.admission);
    }
    issued.push({...credential,admissions});
  }
  assert.equal(new Set(issued.map(c=>c.id)).size,3);
  // Private synthetic handoff only, never evidence or proxy log. Lost response semantics unchanged.
  fs.writeFileSync(path.join(root,'multi-quota-private.json'),JSON.stringify({runtime:state.runtime,issued,staffCookies:[...staffBrowser.cookies],staffEmail:staff.email}),{mode:0o600,flag:'wx'});
  saveResult('credential-preparation',{status:'PASS',runtime:state.runtime,checks:evidence.length,evidence,credentialIds:issued.map(c=>c.id),secretValuesInEvidence:false});
}
async function quota(){
  const restartOnly=process.argv[2]==='--restart-only';
  const prepared=JSON.parse(fs.readFileSync(path.join(root,'multi-quota-private.json')));assert.equal(prepared.runtime,state.runtime);for(const c of prepared.issued)secrets.push(c.token);
  topology('Inspect');const m=multiState(),rows=[],cookies=new Map(prepared.staffCookies);
  // A later measurement can outlive the original GET admissions. Obtain fresh
  // read admissions in memory only, never reissue or extend a credential.
  const current=inspect().credentials;
  assert.equal(prepared.issued.length,3);
  assert.equal(new Set(prepared.issued.map(c=>c.id)).size,3);
  for(const c of restartOnly?prepared.issued.slice(2):prepared.issued){
    const existing=current.find(row=>row.id===c.id);
    assert.ok(existing&&existing.merchant_id===merchant&&existing.revoked_at===null&&existing.expires_at>Date.now()+420000);
    assert.deepEqual(JSON.parse(existing.scopes),['links:read']);
    assert.equal(c.admissions.length,4);
    if(c.admissions.some(a=>JSON.parse(Buffer.from(a,'base64')).value.expires*1000<Date.now()+360000)){
      c.admissions=Array.from({length:4},()=>{
        const fresh=grant(owner,{action:'r26.api.links.read',resource:apiBase+'/links',method:'GET',raw:'',idempotency:'',credential:c.id});
        assert.equal(fresh.command,null);
        assert.equal(JSON.parse(Buffer.from(fresh.admission,'base64')).value.command,null);
        return fresh.admission;
      });
    }
  }
  // Keep dispatch order even when a concurrent request fails before a batch completes.
  const attempt=state.runtime+'-'+crypto.randomUUID();
  const journal=evidencePath('quota-reads-'+attempt+'.jsonl');
  fs.writeFileSync(journal,'',{flag:'wx',mode:0o600});
  let sequence=0;
  const read=async(c,index=0,expected)=>{
    const ordinal=++sequence,start=Date.now();
    const record=status=>fs.appendFileSync(journal,JSON.stringify({ordinal,start,end:Date.now(),status})+'\n');
    let r;
    try {
      r=await request(apiBase+'/links',{cookies,headers:{Authorization:'Bearer '+c.token,'X-XLipa-Staging':c.admissions[index%4]}});
    } catch(error) {
      record(null);
      throw error;
    }
    record(r.status);
    const row={credential:c.id,start,end:Date.now(),status:r.status,serverDate:r.headers.date,serverWindow:Math.floor(Date.parse(r.headers.date)/60000)};
    assert.ok(!r.headers['set-cookie']&&!r.headers['access-control-allow-origin']);
    rows.push(row);
    if(expected!==undefined)assert.equal(r.status,expected,'Ordinary quota response');
    return row;
  };
  const align=async()=>{const ms=60000-Date.now()%60000+100;process.stdout.write(JSON.stringify({phase:'fresh-real-minute',milliseconds:ms})+'\n');await sleep(ms);};
  const burst=async(c,total,width=4)=>{
    // One in-flight request per admission. Refill only the lane that finished.
    const result=new Array(total);
    let next=0,failure,nextDispatch=0;
    const inFlight=new Set();
    async function lane(index){
      while(!failure&&next<total){
        // A delayed worker must not be overtaken indefinitely by faster
        // workers competing for the same store. Bound outstanding skew.
        if(inFlight.size&&next-Math.min(...inFlight)>=4){
          await sleep(10);
          continue;
        }
        // Stagger the bulk reads to reduce contention on the accounting
        // transaction. The explicit four-way boundary race stays simultaneous.
        const delay=nextDispatch-performance.now();
        if(delay>0){await sleep(Math.ceil(delay));continue;}
        nextDispatch=performance.now()+(width===2?335:300);
        const slot=next++;
        inFlight.add(slot);
        try{
          const row=await read(c,index,200);
          result[slot]=row;
        }catch(error){failure??=error;}
        finally{inFlight.delete(slot);}
      }
    }
    await Promise.all(Array.from({length:width},(_,i)=>lane(i)));
    saveResult('quota-progress-'+attempt,{status:'INCOMPLETE',runtime:state.runtime,rows,fullQuotaContractPass:false});
    if(failure)throw failure;
    return result;
  };
  const [first,second,restart]=prepared.issued;
  let saturated,independentRow,raced;
  if(!restartOnly){
  await align();const a=await burst(first,120);check(a.every(row=>row.status===200)&&new Set(a.map(row=>row.serverWindow)).size===1,'First 120 ordinary HTTP requests succeed in one exact real server minute');const excess=await read(first,0,429);check(excess.serverWindow===a[0].serverWindow,'First excess request is HTTP 429 within the same minute');let quotaRows=inspect().quota;saturated=quotaRows.find(row=>row.credential_id===first.id);check(saturated.window===a[0].serverWindow&&saturated.count===120,'Durable first credential quota is exactly 120');
  const independent=await read(second,0,200);independentRow=inspect().quota.find(row=>row.credential_id===second.id);check(independent.serverWindow===excess.serverWindow&&independentRow.count===1,'Second credential has independent ordinary HTTP quota state');
  const resetWait=(a[0].serverWindow+1)*60000-Date.now()+100;assert.ok(resetWait>0);await sleep(resetWait);const reset=await read(first,0,200);check(reset.serverWindow===a[0].serverWindow+1&&inspect().quota.find(row=>row.credential_id===first.id).count===1,'Same credential resets only in next real fixed-minute window');
  await align();const b=await burst(second,118);check(b.every(row=>row.status===200)&&new Set(b.map(row=>row.serverWindow)).size===1,'Concurrent accounting fixture reaches 118 through ordinary HTTP only');const race=await Promise.all(Array.from({length:4},(_,i)=>read(second,i)));check(race.filter(row=>row.status===200).length===2&&race.filter(row=>row.status===429).length===2&&race.every(row=>row.serverWindow===b[0].serverWindow),'Four concurrent competitors receive exactly two remaining successes and two 429s');raced=inspect().quota.find(row=>row.credential_id===second.id);check(raced.count===120&&raced.window===b[0].serverWindow,'Concurrent durable accounting stops exactly at 120');
  }
  const restartShell=await readyRestart();
  let before;
  try{
  await align();const beforeReads=await Promise.all([read(restart,0,200),read(restart,1,200)]);before=inspect().quota.find(row=>row.credential_id===restart.id);check(before.count===2&&beforeReads.every(row=>row.serverWindow===before.window),'Restart fixture has exactly two ordinary counted requests');await restartShell.run();
  }finally{restartShell.cancel();}
  const after=inspect().quota.find(row=>row.credential_id===restart.id);check(JSON.stringify(after)===JSON.stringify(before),'Owned four-worker restart preserves exact durable quota bytes');const continued=await read(restart,2,200);check(continued.serverWindow===before.window,'Post-restart request continues the original minute');const rest=await burst(restart,117,2);check(rest.every(row=>row.status===200&&row.serverWindow===before.window),'Remaining 117 requests saturate the same post-restart quota window');const restartExcess=await read(restart,3,429);check(restartExcess.serverWindow===before.window&&inspect().quota.find(row=>row.credential_id===restart.id).count===120,'Post-restart first excess is 429 with durable count 120');
  if(restartOnly||process.argv.includes('--quota-only')){
    const account=await request('/account',{cookies,headers:{Accept:'text/html'}});
    check(account.status===200&&account.text.includes(prepared.staffEmail)&&!account.text.includes(owner.email),'Staff browser identity survives quota exhaustion');
    return saveResult(restartOnly?'restart-only-'+attempt:'quota-only-'+state.runtime,{
      status:'PASS',runtime:state.runtime,checks:evidence.length,evidence,rows,
      saturated,independentRow,raced,restartBefore:before,restartAfter:after,
      browserIdentityAfter429:'Staff unchanged',restartPass:true,quotaReadsPass:!restartOnly,
      mutationChecks:'excluded',fullQuotaContractPass:false
    });
  }
  // Successful bearer POST proves end-to-end exact body/admission/idempotency binding.
  const exactRaw=JSON.stringify({amount_tzs:12500,currency:'TZS',description:'Multi-worker exact-byte handoff'}),exactKey='r26-m4-exact-body-order';const exactAdmission=grant(owner,{action:'r26.api.links.create',resource:apiBase+'/links',method:'POST',raw:exactRaw,idempotency:exactKey,credential:first.id});const exactHeaders={Authorization:'Bearer '+first.token,'X-XLipa-Staging':exactAdmission.admission,'Idempotency-Key':exactKey,'Content-Type':'application/json'};check((await request(apiBase+'/links',{method:'POST',body:exactRaw.replace('12500','1'),headers:exactHeaders})).status===403,'Proxy preserves exact signed payload mismatch denial');check((await request(apiBase+'/links',{method:'POST',body:exactRaw,headers:exactHeaders})).status===200,'Exact body Authorization admission and idempotency bytes reach ordinary controller');check((await request(apiBase+'/links',{method:'POST',body:exactRaw,headers:exactHeaders})).status===403,'Consumed mutation command cannot replay through proxy');
  const mutation=prepared.issued[3],raw=JSON.stringify({amount_tzs:12500,currency:'TZS',description:'Multi-worker byte binding'}),key='r26-m4-byte-binding-order';
  const admission=grant(owner,{action:'r26.api.links.create',resource:apiBase+'/links',method:'POST',raw,idempotency:key,credential:mutation.id});const headers={Authorization:'Bearer '+mutation.token,'X-XLipa-Staging':admission.admission,'Idempotency-Key':key,'Content-Type':'application/json'};
  const scopeDenied=await request(apiBase+'/links',{method:'POST',body:raw,headers});check(scopeDenied.status===403,'Read-only scope cannot mutate through approved proxy');
  const countAfter=inspect().counts;
  const result={status:'PASS',runtime:state.runtime,checks:evidence.length,evidence,rows,saturated,independentRow,raced,restartBefore:before,restartAfter:after,staffCookieDigest:crypto.createHash('sha256').update(JSON.stringify(prepared.staffCookies)).digest('hex'),counts:countAfter,http429CookieIsolation:true,fullQuotaContractPass:true};
  // Recheck the ordinary browser identity after switching back to unchanged single ingress.
  topology('Single');const account=await request('/account',{cookies,headers:{Accept:'text/html'}});check(account.status===200&&account.text.includes(prepared.staffEmail)&&!account.text.includes(owner.email),'HTTP 429 preserves unrelated Staff browser authentication after all worker requests');
  saveResult('quota',{...result,checks:evidence.length,evidence,browserIdentityAfter429:'Staff unchanged'});
}
const modes={'--preflight':preflight,'--prepare-reads':prepare,'--quota-only':quota,'--restart-only':quota};
assert.ok(process.argv.length===3&&Object.hasOwn(modes,process.argv[2]),'Choose one explicit acceptance mode');
modes[process.argv[2]]().catch(error=>{let message=String(error.stack||error);for(const secret of secrets)message=message.split(secret).join('[REDACTED]');process.stderr.write(message+'\n');process.exitCode=1;});
