'use strict';
// Offline review of the two retained measurements from the December quota lab.
// Do not launch the application, open private credential files or emit IDs.
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto');
const assert=require('node:assert/strict');
const runtime='run-cdc580fb4ae9ab5f93a7f6c9b8728679';
const dir=path.join(process.env.LOCALAPPDATA,'XLipaLab-b9bcf21e0b194d41a14f6ea342c5c066','.recovery');
assert.equal(fs.realpathSync.native(dir).toLowerCase(),dir.toLowerCase());
function read(name){
  const file=path.join(dir,name);
  const stat=fs.lstatSync(file);
  assert.ok(stat.isFile()&&!stat.isSymbolicLink()&&stat.nlink===1&&stat.size<2000000);
  return fs.readFileSync(file);
}
function load(type,attempt,digest){
  const suffix=runtime+'-'+attempt;
  const bytes=read('r26-m4-'+type+'-'+suffix+'.json');
  assert.equal(crypto.createHash('sha256').update(bytes).digest('hex'),digest);
  const report=JSON.parse(bytes);
  assert.equal(report.runtime,runtime);
  const journal=read('r26-m4-quota-reads-'+suffix+'.jsonl').toString().trim().split('\n').map(JSON.parse);
  assert.equal(journal.length,report.rows.length);
  assert.deepEqual(journal.map(r=>r.ordinal).sort((a,b)=>a-b),journal.map((_,i)=>i+1));
  report.rows.forEach((r,i)=>{
    const j=journal[i];
    assert.ok(j.start===r.start&&j.status===r.status&&j.end<=r.end&&r.end>=r.start);
    assert.equal(Math.floor(Date.parse(r.serverDate)/60000),r.serverWindow);
  });
  return report;
}
function verify(){
  const pre=JSON.parse(read('r26-m4-preflight.json'));
  const prep=JSON.parse(read('r26-m4-credential-preparation.json'));
  for(const result of [pre,prep])assert.ok(result.status==='PASS'&&result.runtime===runtime);
  assert.equal(pre.credentialsIssued,0);
  const [a,b,c]=prep.credentialIds;
  assert.equal(new Set(prep.credentialIds).size,3);
  const partial=load('quota-progress','ba10bf71-f033-42fb-9c92-46b6b4fe4d8c','cb36c5c981abd3c2389b1e4383a0b8920e04966312dcea733f0a2e32fb2b2d79');
  assert.equal(partial.status,'INCOMPLETE');
  const rows=partial.rows;
  assert.equal(rows.length,365);
  const same=(rs,id,w,status)=>assert.ok(rs.every(r=>r.credential===id&&r.serverWindow===w&&r.status===status));
  const w=rows[0].serverWindow;
  same(rows.slice(0,120),a,w,200);
  same([rows[120]],a,w,429);
  same([rows[121]],b,w,200);
  same([rows[122]],a,w+1,200);
  const race=rows.slice(241,245),v=rows[123].serverWindow;
  assert.ok(v>w+1);
  same(rows.slice(123,241),b,v,200);
  assert.ok(race.every(r=>r.credential===b&&r.serverWindow===v));
  assert.deepEqual(race.map(r=>r.status).sort(),[200,200,429,429]);
  assert.ok(Math.max(...race.map(r=>r.start))<Math.min(...race.map(r=>r.end)));
  const restart=load('restart-only','f4f32593-d184-40a5-84ee-9ae9b917ed4f','6a8109af028023b94cc9ebc4aba6e5e26902335981e0c5a48ebb107e0cd9c7f0');
  assert.ok(restart.restartPass&&restart.status==='PASS'&&!restart.fullQuotaContractPass);
  assert.deepEqual(restart.restartBefore,restart.restartAfter);
  const u=restart.restartBefore.window;
  assert.ok(u>v&&restart.restartBefore.count===2&&restart.restartBefore.credential_id===c);
  assert.equal(restart.rows.length,121);
  same(restart.rows.slice(0,120),c,u,200);
  same([restart.rows[120]],c,u,429);
  assert.equal(restart.browserIdentityAfter429,'Staff unchanged');
  console.log(JSON.stringify({readWindowsVerified:3,selectedResponses:366,failedRestartRetained:true,mutationChecks:'excluded'}));
}
try{verify();}catch(error){console.error('Evidence mismatch',error.stack.split('\n').find(line=>line.includes('at verify ('))||'input check');process.exitCode=1;}
