const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const crypto = require('node:crypto');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const anchor = path.join(__dirname, '.staging');
const state = JSON.parse(fs.readFileSync(path.join(anchor, 'server.json')));
const root = path.join(anchor, state.runtime);
const origin = 'http://127.0.0.2:18762';
const php = 'C:/Users/hp/.config/herd/bin/php85/php.exe';
const evidence = [];
function check(value, label) { assert.ok(value, label); evidence.push(label); process.stdout.write(JSON.stringify({check:label,status:'PASS'})+'\n'); }
function control(operation, ...args) {
  return execFileSync(php, ['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0',path.join(__dirname,'staging-control.php'),operation,state.runtime,...args], {encoding:'utf8',stdio:['ignore','pipe','pipe']}).trim();
}
class Browser {
  cookies = new Map();
  async request(url, data, accept = 'application/json') {
    const target = new URL(url, origin); assert.equal(target.origin, origin);
    const body = data ? new URLSearchParams(data).toString() : '';
    const result = await new Promise((resolve,reject) => {
      const req=http.request(target,{method:data?'POST':'GET',headers:{Cookie:[...this.cookies].map(([k,v])=>`${k}=${v}`).join('; '),...(data?{'Content-Type':'application/x-www-form-urlencoded','Content-Length':Buffer.byteLength(body),Origin:origin}:{}),Accept:accept}},res=>{
        let text='';res.setEncoding('utf8');res.on('data',c=>text+=c);res.on('end',()=>resolve({status:res.statusCode,text,headers:res.headers}));
      });req.setTimeout(60000,()=>req.destroy(new Error('Local HTTP timeout')));req.on('error',reject);req.end(body);
    });
    for(const cookie of result.headers['set-cookie']||[]) {const pair=cookie.split(';')[0],i=pair.indexOf('=');this.cookies.set(pair.slice(0,i),pair.slice(i+1));}
    return result;
  }
  async form(url) {
    const response=await this.request(url,undefined,'text/html');assert.equal(response.status,200,`GET ${url}: ${response.text.slice(0,200)}`);
    const token=response.text.match(/name="_token"[^>]*value="([^"]+)"/);assert.ok(token,'Real Laravel CSRF');
    return {response,token:token[1]};
  }
}
function financial(op,...args) {
  return JSON.parse(execFileSync(php,['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0',path.join(__dirname,'financial-control.php'),state.runtime,op,...args],{encoding:'utf8',stdio:['ignore','pipe','pipe']}));
}
function funds(op,...args) {
  return JSON.parse(execFileSync(php,['-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0',path.join(__dirname,'funds-control.php'),state.runtime,op,...args],{encoding:'utf8',stdio:['ignore','pipe','pipe']}));
}
(async()=>{
  const handoff=JSON.parse(fs.readFileSync(path.join(root,'browser-acceptance-handoff.json')));
  const owner=JSON.parse(fs.readFileSync(path.join(root,`account-${handoff.owner.actor}.json`)));
  const merchant=handoff.owner.merchant, base=`/merchants/${merchant}/finances`;
  const browser=new Browser(), login=await browser.form('/xlipasignin.html');
  check((await browser.request('/login',{_token:login.token,email:owner.email,password:owner.password})).status===302,'Ordinary owner login');
  const csrf=(await browser.form('/account')).token;
  const grant=(action,ref='',input={},status='unresolved')=>funds('grant',owner.email,action,ref,JSON.stringify(input),status);
  const post=(route,input={})=>browser.request(route,{_token:csrf,...input});
  async function wallet(){grant('r25.wallet.read');const r=await browser.request(base+'/wallet');assert.equal(r.status,200,r.text);return JSON.parse(r.text).funds;}
  async function detail(record){grant('r25.transaction.read',record);const r=await browser.request(base+'/transactions/'+record);assert.equal(r.status,200,r.text);return JSON.parse(r.text).transaction;}
  async function history(){grant('r25.transactions.read');const r=await browser.request(base+'/transactions');assert.equal(r.status,200,r.text);return JSON.parse(r.text).transactions;}
  async function action(name,ref='',input={},status='unresolved',expected=200){
    const g=grant(name,ref,input,status);const r=await post(g.resource,input);assert.equal(r.status,expected,r.text);return JSON.parse(r.text);
  }
  let position=(await wallet()).position;
  if(process.argv.includes('--inspect-view')) {
    fs.writeFileSync(path.join(root,'funds-view-data.json'),JSON.stringify(await wallet()));
    grant('r25.wallet.read');const html=await browser.request(base+'/wallet',undefined,'text/html');
    fs.writeFileSync(path.join(root,'funds-view-response.html'),html.text);process.stdout.write(JSON.stringify({htmlStatus:html.status})+'\n');return;
  }
  if(process.argv.includes('--after-restart')){
    const prior=JSON.parse(fs.readFileSync(path.join(root,'funds-restart-handoff.json')));
    check(position.reserved_tzs===prior.position.reserved_tzs,'Reservation survives process restart');
    const accepted=fs.readFileSync(path.join(root,'funds-provider',prior.reference+'.accepted.json'));
    check(crypto.createHash('sha256').update(accepted).digest('hex')===prior.acceptanceHash,'Durable provider acceptance survives restart byte-for-byte');
    const repeated=await action('r25.withdrawal.dispatch',prior.reference,{},'unresolved',202);
    check(repeated.status==='pending_reconciliation','Restart never redispatches claimed payout');
    check(crypto.createHash('sha256').update(fs.readFileSync(path.join(root,'funds-provider',prior.reference+'.accepted.json'))).digest('hex')===prior.acceptanceHash,'Repeated dispatch preserves original provider acceptance');
    const terminal=await action('r25.withdrawal.reconcile',prior.reference,{},'confirmed');
    check(terminal.status==='confirmed_fictional_payout','Independent reconciliation completes payout after restart');
    position=(await wallet()).position;
    check(position.completed_fictional_payout_tzs===2500&&position.reserved_tzs===1500&&position.simulated_available_tzs===8500,'Final 12500 = available 8500 + quarantine 1500 + paid 2500');
    check(position.operational_available_tzs===0&&position.reconciliation==='balanced','Operational funds remain zero and ledger balanced');
    const again=await action('r25.withdrawal.reconcile',prior.reference,{},'confirmed');
    check(again.receipt_id===terminal.receipt_id,'Separately admitted repeated reconciliation returns one receipt');
    const transaction=await detail(prior.record);
    check(transaction.settlement_status==='settled_simulated'&&transaction.settled_tzs===12500&&transaction.withdrawable_tzs===null,'Settled transaction stays accurate after pooled reservations and payouts');
    const rows=await history();check(rows.find(r=>r.record_id===prior.record).settlement_journal_id===transaction.settlement_journal_id,'History and detail retain the same verified settlement journal');
    const chief=JSON.parse(fs.readFileSync(path.join(root,`account-${handoff.chief.actor}.json`))),chiefBrowser=new Browser(),chiefLogin=await chiefBrowser.form('/xlipasignin.html');
    check((await chiefBrowser.request('/login',{_token:chiefLogin.token,email:chief.email,password:chief.password})).status===302,'Ordinary Chief login for consistency');
    funds('chief',chief.email,merchant);const chiefRead=await chiefBrowser.request('/admin/finances/'+merchant);assert.equal(chiefRead.status,200,chiefRead.text);const oversight=JSON.parse(chiefRead.text).funds;
    check(JSON.stringify(oversight.position)===JSON.stringify(position)&&oversight.settlements.some(s=>s.id===transaction.settlement_journal_id&&s.source_journal===transaction.journal_id),'Wallet Chief history and detail agree on verified settlement and exact pooled position');
    fs.writeFileSync(path.join(root,'funds-final-acceptance.json'),JSON.stringify({status:'PASS',checks:evidence.length,evidence,position,reference:prior.reference},null,2));
    fs.writeFileSync(path.join(root,'funds-browser-handoff.json'),JSON.stringify({actor:owner.id||handoff.owner.actor,merchant,record:prior.record,chief:handoff.chief.actor}));
    return;
  }
  const initialRows=await history();
  const record=initialRows.find(row=>row.accounting_status==='posted');assert.ok(record);
  if(!process.argv.includes('--resume-settled'))check(record.settlement_status==='unsettled'&&record.settled_at===null&&record.withdrawable_tzs===null,'Confirmed posted transaction awaits its own verified settlement');
  check(initialRows.some(row=>row.status==='failed'&&row.settlement_status==='not_applicable')&&initialRows.some(row=>row.status==='unresolved'&&row.settlement_status==='unresolved'),'Failed and unresolved history rows do not claim settlement');
  if(process.argv.includes('--resume-settled')) {
    check(position.simulated_available_tzs===12500&&position.reserved_tzs===0&&position.completed_fictional_payout_tzs===0,'Recover exactly one completed settlement without replay');
  } else {
  check(position.pending_obligation_tzs===12500&&position.simulated_available_tzs===0,'Confirmed payment alone provides no available funds');
  const forgedGrant=grant('r25.settlement.apply',record.journal_id);
  const proofPath=path.join(root,'funds-proof-'+forgedGrant.command+'.json'), proofBytes=fs.readFileSync(proofPath);
  try {
    const proof=JSON.parse(proofBytes);proof.signature='0'.repeat(64);fs.writeFileSync(proofPath,JSON.stringify(proof));
    check((await post(forgedGrant.resource)).status===401,'Forged independent settlement signature rejected');
  } finally {fs.writeFileSync(proofPath,proofBytes);}
  const settlement=await action('r25.settlement.apply',record.journal_id);
  check(settlement.status==='settled_simulated','Independently signed settlement establishes simulated funds');
  check((await post(base+'/settlements')).status===403,'Consumed settlement command cannot replay');
  }
  const conflict=grant('r25.settlement.apply',record.journal_id);
  check((await post(conflict.resource)).status===409,'Changed settlement evidence for the same source is rejected');
  position=(await wallet()).position;
  check(position.simulated_available_tzs===12500&&position.pending_obligation_tzs===0,'Exactly 12500 available after settlement');
  const settledTransaction=await detail(record.record_id);
  check(settledTransaction.settlement_status==='settled_simulated'&&settledTransaction.settled_tzs===12500&&settledTransaction.settlement_journal_id&&settledTransaction.settled_at>0&&settledTransaction.withdrawable_tzs===null,'Transaction-specific settled amount and evidence replace unproven without inventing availability');
  check((await history()).find(row=>row.record_id===record.record_id).settlement_journal_id===settledTransaction.settlement_journal_id,'Settled history and detail match the exact source journal');
  funds('destination',owner.email,'fictional_r25_destination');
  async function reserve(amount,key){return action('r25.withdrawal.request','',{amount_tzs:String(amount),destination:'fictional_r25_destination',request_key:key});}
  const wrongDestination={amount_tzs:'100',destination:'unapproved_destination',request_key:'r25_bad_destination_001'};
  grant('r25.withdrawal.request','',wrongDestination);check((await post(base+'/withdrawals',wrongDestination)).status===422,'Unapproved payout destination rejected');
  const admittedInput={amount_tzs:'100',destination:'fictional_r25_destination',request_key:'r25_payload_binding_001'};
  grant('r25.withdrawal.request','',admittedInput);check((await post(base+'/withdrawals',{...admittedInput,amount_tzs:'101'})).status===403,'Signed command binds exact withdrawal payload');
  const first=await reserve(2500,'r25_confirmed_request_001');
  check((await reserve(2500,'r25_confirmed_request_001')).reference===first.reference,'Withdrawal business key reserves once');
  const over={amount_tzs:'12500',destination:'fictional_r25_destination',request_key:'r25_overspend_request_001'};
  grant('r25.withdrawal.request','',over);check((await post(base+'/withdrawals',over)).status===409,'Overspend rejected');
  check((await action('r25.withdrawal.dispatch',first.reference)).status==='pending','Durable fictional provider accepts dispatch');
  check((await post(base+`/withdrawals/${first.reference}/dispatch`)).status===403,'Dispatch command replay denied');
  check((await action('r25.payout.event',first.reference,{},'confirmed')).status==='recorded_pending_reconciliation','Callback records evidence without paying');
  position=(await wallet()).position;check(position.completed_fictional_payout_tzs===0&&position.reserved_tzs===2500,'Callback cannot finalize or release reserved funds');
  const failed=await reserve(1000,'r25_failed_request_001');await action('r25.withdrawal.dispatch',failed.reference);await action('r25.payout.event',failed.reference,{},'failed');
  check((await action('r25.withdrawal.reconcile',failed.reference,{},'failed')).status==='failed_reconciled','Independent failure reconciliation releases funds');
  const uncertain=await reserve(1500,'r25_quarantine_request_001');await action('r25.withdrawal.dispatch',uncertain.reference);await action('r25.payout.event',uncertain.reference,{},'unresolved');
  check((await action('r25.withdrawal.reconcile',uncertain.reference,{},'unresolved',202)).status==='unresolved','Unresolved outcome stays quarantined');
  check((await browser.request(`/merchants/${handoff.rejected.merchant}/finances/wallet`)).status===403,'Cross-tenant funds read denied');
  grant('r25.wallet.read');const grants=JSON.parse(fs.readFileSync(path.join(root,'capabilities.json')));control('revoke',grants[`${handoff.owner.actor}|r25.wallet.read|${merchant}`].value.id);
  check((await browser.request(base+'/wallet')).status===403,'Revoked signed funds grant denied');
  position=(await wallet()).position;
  check(position.reserved_tzs===4000&&position.simulated_available_tzs===8500&&position.completed_fictional_payout_tzs===0,'Before restart 12500 = available 8500 + reserved 4000');
  const acceptanceHash=crypto.createHash('sha256').update(fs.readFileSync(path.join(root,'funds-provider',first.reference+'.accepted.json'))).digest('hex');
  fs.writeFileSync(path.join(root,'funds-restart-handoff.json'),JSON.stringify({reference:first.reference,record:record.record_id,position,acceptanceHash}));
  fs.writeFileSync(path.join(root,'funds-before-restart-acceptance.json'),JSON.stringify({status:'PASS',checks:evidence.length,evidence,position},null,2));
})().catch(error=>{process.stderr.write(String(error.stack)+'\n');process.exitCode=1;});
