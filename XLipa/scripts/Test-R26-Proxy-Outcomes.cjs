'use strict';
// Exercise the actual admission callback with synthetic custody and in-memory transports.
const assert = require('node:assert/strict');
const { EventEmitter } = require('node:events');
const merchant = 'A'.repeat(26);
const audit = [], pending = [];
let handle;
const http = {
  createServer(options, callback) {
    handle = callback;
    return Object.assign(new EventEmitter(), { listen() {} });
  },
  request(options, respond) {
    const stream = Object.assign(new EventEmitter(), {
      end() {},
      destroy(error) { if (error) this.emit('error', error); }
    });
    pending.push({ options, respond, stream });
    return stream;
  }
};
const fakeModule = {};
const modules = {
  'node:http': http,
  'node:fs': {
    lstatSync: () => ({ isSymbolicLink: () => false }),
    appendFileSync: (_, line) => audit.push(JSON.parse(line))
  },
  'node:assert/strict': assert, 'node:path': require('node:path'),
  'node:crypto': {}, 'node:child_process': {}
};
const source = require('node:fs').readFileSync(require.resolve('./r26-four-worker-proxy.cjs'), 'utf8');
const marker = 'if(require.main===module){';
assert.equal(source.split(marker).length, 2);
require('node:vm').runInNewContext(source.replace(marker,
  'runtimeContext = () => ({ merchants: [merchantId] });\n' + marker), {
  require: Object.assign(name => { assert.ok(Object.hasOwn(modules, name)); return modules[name]; }, { main: fakeModule }),
  merchantId: merchant, module: fakeModule, __dirname, Buffer,
  process: { argv: ['', '', 'run-' + 'a'.repeat(32)], pid: 42 },
  setTimeout: () => 1, clearTimeout() {}
});

function read() {
  const req = Object.assign(new EventEmitter(), {
    method: 'GET', url: '/fictional-api/v1/merchants/' + merchant + '/links',
    rawHeaders: ['Host', '127.0.0.2:18762'], headers: {},
    socket: { remoteAddress: '127.0.0.1' }, resume() {}
  });
  const res = Object.assign(new EventEmitter(), {
    writeHead(status) { this.status = status; this.headersSent = true; },
    end() { this.writableFinished = true; }
  });
  handle(req, res);
  req.emit('end');
  return res;
}
function complete(index, statusCode) {
  const response = Object.assign(new EventEmitter(), {
    statusCode, headers: {}, pipe(res) { res.end(); }
  });
  pending[index].respond(response);
  response.emit('end');
}
const batch = Array.from({ length: 4 }, read);
assert.deepEqual(pending.map(p => p.options.port), [18763,18764,18765,18766]);
assert.equal(read().status, 503);
assert.equal(audit[0].port, null);
assert.equal(pending.length, 4);
complete(0, 503);
assert.equal(batch[0].status, 503);
assert.equal(audit[1].port, 18763);
const next = read();
assert.equal(pending.length, 5);
assert.equal(read().status, 503);
complete(1, 500);
pending[2].stream.emit('timeout');
complete(3, 200);
complete(4, 429);
assert.deepEqual(batch.map(res => res.status), [503,500,502,200]);
assert.equal(next.status, 429);
assert.equal(pending.length, 5);
assert.deepEqual(audit.filter(row => row.event), [{ id: 3, port: 18765, event: 'upstream-timeout' }]);
assert.deepEqual(audit.filter(row => row.status).map(row => [row.id,row.status,row.port]), [
  [5,503,null],[1,503,18763],[7,503,null],[2,500,18764],[3,502,18765],[4,200,18766],[6,429,18763]
]);
console.log('PASS R2.6 admission and upstream attribution, 7 synthetic reads, 5 fake dispatches');
