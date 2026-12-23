'use strict';
const fs=require('node:fs'),path=require('node:path'),Module=require('node:module');
const assert=require('node:assert/strict');
assert.ok(process.argv.length===3&&['--preflight','--prepare-reads','--quota-only','--restart-only'].includes(process.argv[2]),'Explicit quota lab mode required');
const anchor=path.join(__dirname,'.staging');
const {runtime}=JSON.parse(fs.readFileSync(path.join(anchor,'server.json'),'utf8'));
const plan=require('./r26-four-worker-proxy.cjs').runtimeContext(runtime);
assert.equal(plan.phase,process.argv[2]==='--preflight'?'onboarding':'quota');
assert.ok(plan.expires>Math.floor(Date.now()/1000)+360,'Insufficient signed time');
const root=path.join(anchor,runtime);
const completed=JSON.parse(fs.readFileSync(path.join(root,'r27-onboarding-complete.json')));
assert.equal(completed.runtime,runtime);
assert.equal(completed.release,plan.release);
assert.deepEqual(completed.handoff,JSON.parse(fs.readFileSync(path.join(root,'browser-acceptance-handoff.json'))));
assert.equal(completed.handoff.owner.merchant,plan.merchants[0]);
for(const [key,role] of [['owner','merchant'],['staff','admin'],['chief','chief_admin'],['rejected','merchant']]){
  const user=completed.handoff[key];
  assert.ok(plan.actors.some(a=>a.actor===user.actor&&a.role===role&&a.merchant===(user.merchant??null)));
}
const file=path.join(__dirname,'Test-Developers.cjs');
const prefix=fs.readFileSync(file,'utf8').split('async function main(){')[0];
const compiled=new Module(file);compiled.filename=file;compiled.paths=Module._nodeModulePaths(__dirname);
compiled._compile(prefix+fs.readFileSync(path.join(__dirname,'r26-four-worker-acceptance.cjs'),'utf8'),file);
