// CRA loads this file only in its Node development server, never in the browser.
const express = require('express');

module.exports = function setupProxy(app) {
  if (process.env.REACT_APP_BACKEND === 'sql-local') return; // HTTPS gateway owns /api/v1.
  const photos = require('../server/photos.cjs');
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
