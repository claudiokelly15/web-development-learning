'use strict';
// Owner-authorized test ingress only. No DNS, redirects, retries, or arbitrary upstreams.
const http=require('node:http'),fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const HOST='127.0.0.2:18762',PORTS=Object.freeze([18763,18764,18765,18766]);
function validate(method,url,rawHeaders,peer,merchant){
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
function dispatch(port,req,body,onResponse,onError,transport=http.request){
  assert.ok(PORTS.includes(port));assert.ok(Buffer.isBuffer(body));
  const outgoing=transport({host:'127.0.0.2',port,method:req.method,path:req.url,headers:forwardHeaders(req.rawHeaders),agent:false,timeout:10000,maxHeaderSize:16384},onResponse);
  outgoing.on('timeout',()=>outgoing.destroy(Error('Owned upstream timeout')));outgoing.on('error',onError);outgoing.end(body);return outgoing;
}
module.exports={validate,forwardHeaders,dispatch,PORTS};
if(require.main===module){
  const runtime=process.argv[2];assert.match(runtime,/^run-[a-f0-9]{32}$/);
  const root=path.join(__dirname,'.staging',runtime);assert.equal(fs.lstatSync(root).isSymbolicLink(),false);
  const merchant=JSON.parse(fs.readFileSync(path.join(root,'browser-acceptance-handoff.json'))).owner.merchant;assert.match(merchant,/^[A-Za-z0-9]{26}$/);
  const log=path.join(root,'multi-proxy-'+process.pid+'.jsonl');let active=0,serial=0,cursor=0;
  const record=value=>fs.appendFileSync(log,JSON.stringify(value)+'\n');
  const server=http.createServer({maxHeaderSize:16384,insecureHTTPParser:false,requestTimeout:15000,headersTimeout:15000},(req,res)=>{
    const id=++serial,start=Date.now();let upstream,done=false,timer;
    const finish=(status,port=null)=>{if(done)return;done=true;clearTimeout(timer);active--;record({id,start,end:Date.now(),status,port});};
    const reject=status=>{res.writeHead(status,{'Content-Type':'application/json','Cache-Control':'no-store','Connection':'close'});res.end('{"status":"test_ingress_denied"}');};
    const denied=validate(req.method,req.url,req.rawHeaders,req.socket.remoteAddress,merchant);
    if(denied){req.resume();reject(denied);record({id,start,end:Date.now(),status:denied,port:null});return;}
    if(active>=4){req.resume();reject(503);record({id,start,end:Date.now(),status:503,port:null});return;}
    active++;const port=PORTS[cursor++%4],chunks=[];let bytes=0;
    timer=setTimeout(()=>{upstream?.destroy();if(!res.headersSent)reject(504);else res.destroy();finish(504,port);},15000);
    res.on('close',()=>{if(!res.writableFinished){upstream?.destroy();finish(499,port);}});
    req.on('aborted',()=>{upstream?.destroy();finish(400,port);});
    req.on('data',chunk=>{bytes+=chunk.length;if(bytes>4096){reject(413);finish(413,port);req.destroy();}else chunks.push(chunk);});
    req.on('end',()=>{
      if(done)return;const body=Buffer.concat(chunks);
      if(body.length!==Number(req.headers['content-length']||0)){reject(400);finish(400,port);return;}
      // Literal numeric host and fixed ports: never resolve client-controlled names.
      upstream=dispatch(port,req,body,response=>{
        const headers={...response.headers};delete headers['transfer-encoding'];delete headers.connection;headers.connection='close';
        res.writeHead(response.statusCode,headers);response.pipe(res);
        response.on('end',()=>finish(response.statusCode,port));response.on('error',()=>{res.destroy();finish(502,port);});
      },()=>{if(!done){if(!res.headersSent)reject(502);else res.destroy();finish(502,port);}});
    });
  });
  server.on('connect',(_req,socket)=>socket.end('HTTP/1.1 405 Method Not Allowed\r\nConnection: close\r\nContent-Length: 0\r\n\r\n'));
  server.on('upgrade',(_req,socket)=>socket.end('HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n'));
  server.on('clientError',(_error,socket)=>{if(socket.writable)socket.end('HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n');});
  server.on('error',()=>{process.stderr.write('Owned test ingress failed.\n');process.exitCode=1;});
  server.listen(18762,'127.0.0.2',()=>record({event:'listening',pid:process.pid,address:'127.0.0.2',port:18762,runtime}));
}
