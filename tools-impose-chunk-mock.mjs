// A stand-in for Google Drive's RESUMABLE upload endpoint, for
// tools-impose-chunk-test.php. It keeps Drive's rules: one session per POST,
// pieces must continue where the session stands, every piece but the last a
// multiple of 256 KiB, 308 + Range while incomplete, 200 + {id} when whole.
// Faults are asked for per session with ?fault=<kind>@<n> on the init URL:
//   drop@n   — the n-th PUT answers 503 and stores nothing
//   keep@n   — the n-th PUT is stored, then answers 503 (the ambiguous failure)
// GET /file/<id> returns {size, sha256} of what a finished session received.
import http from 'http'; import crypto from 'crypto';
const sessions = new Map(), files = new Map();
const srv = http.createServer((req, res) => {
  const u = new URL(req.url, 'http://x'); const chunks = [];
  req.on('data', c => chunks.push(c));
  req.on('end', () => {
    const body = Buffer.concat(chunks);
    if (req.method === 'POST' && u.pathname === '/upload/drive/v3/files') {
      if (!/^Bearer /.test(req.headers.authorization || '')) { res.writeHead(401); return res.end(); }
      const id = crypto.randomBytes(8).toString('hex'); const meta = JSON.parse(body.toString() || '{}');
      const f = (u.searchParams.get('fault') || '').match(/^(drop|keep)@(\d+)$/);
      sessions.set(id, { total: +req.headers['x-upload-content-length'], parts: [], have: 0, puts: 0, meta, fault: f ? { kind: f[1], n: +f[2] } : null });
      res.writeHead(200, { Location: `http://127.0.0.1:${srv.address().port}/session/${id}` }); return res.end();
    }
    const m = u.pathname.match(/^\/session\/(\w+)$/);
    if (req.method === 'PUT' && m) {
      const s = sessions.get(m[1]); if (!s) { res.writeHead(404); return res.end(); }
      const cr = String(req.headers['content-range'] || '');
      const done = () => { const buf = Buffer.concat(s.parts); const fid = 'file_' + m[1]; files.set(fid, { size: buf.length, sha256: crypto.createHash('sha256').update(buf).digest('hex'), name: s.meta.name, parents: s.meta.parents }); res.writeHead(200, { 'Content-Type': 'application/json' }); res.end(JSON.stringify({ id: fid, name: s.meta.name })); };
      const partial = () => { const h = s.have ? { Range: `bytes=0-${s.have - 1}` } : {}; res.writeHead(308, h); res.end(); };
      if (/^bytes \*\/\d+$/.test(cr)) return s.have === s.total ? done() : partial();
      const r = cr.match(/^bytes (\d+)-(\d+)\/(\d+)$/); if (!r) { res.writeHead(400); return res.end('bad range'); }
      const a = +r[1], b = +r[2], t = +r[3]; s.puts++;
      if (t !== s.total || b - a + 1 !== body.length) { res.writeHead(400); return res.end('length'); }
      if (s.fault && s.fault.n === s.puts && s.fault.kind === 'drop') { res.writeHead(503); return res.end(); }
      if (a !== s.have) return partial();                                   // out of step: say where the session stands
      if (b + 1 !== t && body.length % 262144 !== 0) { res.writeHead(400); return res.end('multiple of 256KiB'); }
      s.parts.push(body); s.have += body.length;
      if (s.fault && s.fault.n === s.puts && s.fault.kind === 'keep') { res.writeHead(503); return res.end(); }
      return s.have === s.total ? done() : partial();
    }
    const g = u.pathname.match(/^\/file\/(\w+)$/);
    if (req.method === 'GET' && g) { const f = files.get(g[1]); res.writeHead(f ? 200 : 404, { 'Content-Type': 'application/json' }); return res.end(JSON.stringify(f || {})); }
    res.writeHead(404); res.end();
  });
});
srv.listen(+process.env.PORT || 0, '127.0.0.1', () => console.log('MOCK ' + srv.address().port));
