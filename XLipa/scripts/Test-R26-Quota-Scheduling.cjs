'use strict';
// Exercise the same injected runner fragment as the private client without
// loading its runtime, credentials, HTTP transport or filesystem writers.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {setTimeout:sleep}=require('node:timers/promises');
const source=fs.readFileSync(path.join(__dirname,'r26-four-worker-acceptance.cjs'),'utf8');
const start=source.indexOf('const burst=async');
const end=source.indexOf('const [first,second,restart]',start);
assert.ok(start>=0&&end>start);
const makeBurst=new Function('read','sleep','saveResult','state','rows','attempt','performance',
  source.slice(start,end)+'return burst;');

async function exercise(total,fail,width=4){
  const active=new Set(),pending=new Set();
  let started=0,peak=0,stopped=false,saved=0;
  const read=async(_,lane,expected)=>{
    const slot=started++;
    assert.equal(expected,200);
    assert.ok(!stopped&&!active.has(lane)&&lane>=0&&lane<4);
    active.add(lane);
    pending.add(slot);
    assert.ok(slot-Math.min(...pending)<4);
    peak=Math.max(peak,active.size);
    try{
      await sleep(slot===0?25:1);
      if(fail&&slot===2){stopped=true;throw Error('simulated failure');}
      return slot;
    }finally{active.delete(lane);pending.delete(slot);}
  };
  let now=0;
  const burst=makeBurst(read,sleep,(_,report)=>{
    assert.equal(active.size,0);
    assert.equal(report.fullQuotaContractPass,false);
    saved++;
  },{runtime:'isolated'},[],'test',{now:()=>now+=321});
  if(fail)await assert.rejects(burst(null,total,width),/simulated failure/);
  else assert.deepEqual(await burst(null,total,width),Array.from({length:total},(_,i)=>i));
  assert.equal(peak,width);
  assert.equal(saved,1);
  assert.equal(started,fail?4:total);
}
(async()=>{
  for(const n of [120,118,117])await exercise(n,false);
  await exercise(117,false,2);
  await exercise(117,false,3);
  await exercise(120,true);
  console.log('PASS: three burst sizes and failure drain');
})().catch(error=>{console.error(error);process.exitCode=1;});
