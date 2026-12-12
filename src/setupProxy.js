// CRA loads this file only in its Node development server, never in the browser.
const express = require('express');
const photos = require('../server/photos.cjs');
const { createProxyMiddleware } = require('http-proxy-middleware');

module.exports = function setupProxy(app, { env = process.env } = {}) {
  // Migrated photos live on REG.RU. Proxy both the authenticated API and its
  // relative signed file URLs so localhost uses the same storage and origin.
  if (env.FICUS_PHOTO_BACKEND !== 'legacy') {
    const target = new URL(env.FICUS_PHOTO_API_ORIGIN || 'https://ficus-diary.ru');
    if (target.username || target.password || target.pathname !== '/' || target.search || target.hash
      || (target.protocol !== 'https:' && !(target.protocol === 'http:'
        && ['localhost', '127.0.0.1', '[::1]'].includes(target.hostname)))) {
      throw new Error('Photo API origin must use HTTPS or a local HTTP server.');
    }
    app.use(createProxyMiddleware(
      (pathname) => pathname === '/api/photos' || pathname === '/api/files', {
        target: target.origin, changeOrigin: true, secure: true,
        logLevel: 'silent', proxyTimeout: 90000,
        onProxyReq(proxyReq) { proxyReq.removeHeader('cookie'); },
        onError(error, req, res) {
          res.writeHead(502, { 'Content-Type': 'application/json; charset=utf-8',
            'Cache-Control': 'private, no-store', 'X-Content-Type-Options': 'nosniff' });
          res.end(JSON.stringify({ error: 'Сервис фотографий временно недоступен. Попробуйте ещё раз.' }));
        },
      },
    ));
    return;
  }
  app.all('/api/photos',
    express.text({ type: 'application/json', limit: '32kb' }),
    photos.createHandler(),
    (error, req, res, next) => {
      res.setHeader('Cache-Control', 'private, no-store');
      res.setHeader('X-Content-Type-Options', 'nosniff');
      res.status(error.status || 400).json({
        error: error.status === 413 ? 'Слишком большой запрос.' : 'Некорректный запрос.',
      });
    });
};
