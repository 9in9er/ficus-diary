'use strict';
// Loopback HTTPS gateway. Browser cookies retain Secure/__Host and exact Origin.
const https = require('node:https'), http = require('node:http'), fs = require('node:fs'), path = require('node:path');
function localTarget(value) {
  const target = new URL(value);
  if (target.protocol !== 'http:' || target.hostname !== '127.0.0.1' || target.pathname !== '/' || target.search || target.username || target.password) throw new Error('Loopback target required');
  return target;
}
function createGateway({ key, cert, api, frontend, directory, port = 3443 }) {
  api = localTarget(api); frontend = frontend ? localTarget(frontend) : null;
  const root = path.resolve(directory || '.tools/sql-build');
  if (!frontend && !fs.readFileSync(path.join(root, 'index.html'), 'utf8').includes('content="sql-local"')) throw new Error('SQL build required');
  const server = https.createServer({ key, cert }, (req, res) => {
    if (!req.url.startsWith('/') || req.url.startsWith('//') || req.url.includes('\\')) { res.writeHead(400); res.end(); return; }
    if (req.headers.host !== `localhost:${port}`) { res.writeHead(421); res.end(); return; }
    res.setHeader('Referrer-Policy', 'no-referrer'); res.setHeader('X-Content-Type-Options', 'nosniff'); res.setHeader('Cache-Control', 'no-store');
    const apiRoute = /^\/api\/v1(?:\/|\?|$)/.test(req.url);
    if (req.url.startsWith('/api') && !apiRoute) { res.writeHead(404); res.end(); return; }
    const target = apiRoute ? api : frontend;
    if (target) {
      const upstream = http.request(new URL(req.url, target), { method: req.method, headers: { ...req.headers, host: target.host } }, incoming => {
        if (!apiRoute && /text\/html/.test(incoming.headers['content-type'] || '')) {
          const chunks = []; let size = 0;
          incoming.on('data', chunk => { size += chunk.length; if (size > 1048576) { incoming.destroy(); res.destroy(); } else chunks.push(chunk); });
          incoming.on('end', () => {
            const html = Buffer.concat(chunks);
            if (!html.toString().includes('content="sql-local"')) { res.writeHead(503); res.end('Explicit SQL frontend required'); return; }
            res.writeHead(incoming.statusCode, incoming.headers); res.end(html);
          }); return;
        }
        res.writeHead(incoming.statusCode, incoming.headers);
        incoming.on('aborted', () => res.destroy()); incoming.pipe(res);
      });
      upstream.on('error', () => { if (!res.headersSent) { res.writeHead(503, { 'Content-Type': 'application/json' }); res.end(JSON.stringify({ error: { code: 'backend_unavailable' } })); } else res.destroy(); });
      req.on('aborted', () => upstream.destroy());
      res.on('close', () => { if (!res.writableFinished) upstream.destroy(); });
      req.pipe(upstream); return;
    }
    if (!['GET', 'HEAD'].includes(req.method)) { res.writeHead(405); res.end(); return; }
    let name;
    try { name = decodeURIComponent(new URL(req.url, 'https://localhost').pathname); } catch { res.writeHead(400); res.end(); return; }
    let file = path.resolve(root, '.' + name);
    if (!file.startsWith(root + path.sep)) file = path.join(root, 'index.html');
    if (!fs.existsSync(file) || !fs.statSync(file).isFile()) file = path.join(root, 'index.html');
    const mime = { '.woff2': 'font/woff2', '.html': 'text/html; charset=utf-8', '.js': 'application/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.json': 'application/json' };
    res.setHeader('Content-Type', mime[path.extname(file)] || 'application/octet-stream');
    res.setHeader('Content-Security-Policy', "default-src 'self'; connect-src 'self'; img-src 'self' data: blob: https:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'");
    if (req.method === 'HEAD') res.end(); else fs.createReadStream(file).pipe(res);
  });
  // CRA hot reload stays on the same local HTTPS origin.
  server.on('upgrade', (req, socket, head) => {
    if (!frontend || req.url !== '/ws' || req.headers.host !== `localhost:${port}` || req.headers.origin !== `https://localhost:${port}`) { socket.destroy(); return; }
    const upstream = http.request(new URL('/ws', frontend), { headers: { ...req.headers, host: frontend.host } });
    upstream.on('upgrade', (response, connection, first) => {
      socket.write('HTTP/1.1 101 Switching Protocols\r\n' + Object.entries(response.headers).map(([name, value]) => `${name}: ${value}\r\n`).join('') + '\r\n');
      if (first.length) socket.write(first); if (head.length) connection.write(head);
      connection.on('error', () => socket.destroy()); socket.on('error', () => connection.destroy()); connection.pipe(socket); socket.pipe(connection);
    });
    upstream.on('error', () => socket.destroy()); upstream.end();
  });
  return server;
}
module.exports = { createGateway, localTarget };
if (require.main === module) {
  const port = Number(process.env.FICUS_LOCAL_HTTPS_PORT || 3443);
  const server = createGateway({ key: fs.readFileSync(process.env.FICUS_LOCAL_TLS_KEY), cert: fs.readFileSync(process.env.FICUS_LOCAL_TLS_CERT), api: process.env.FICUS_LOCAL_PHP || 'http://127.0.0.1:8086', frontend: process.env.FICUS_LOCAL_CRA, port });
  server.listen(port, '127.0.0.1', () => console.log(`SQL local: https://localhost:${port}`));
}
