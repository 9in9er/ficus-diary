import React from 'react';
import ReactDOM from 'react-dom/client';
import './index.css';
import { captureAction } from './sql/action';

// Scrub one-time proof before mounting components or loading backend modules.
if (process.env.REACT_APP_BACKEND === 'sql-local') captureAction(window);
else delete window.__ficusActionFragment;
const mode = process.env.REACT_APP_BACKEND || 'firebase';
if (!['firebase', 'sql-local'].includes(mode)) throw new Error('Unknown backend mode');
const App = process.env.REACT_APP_BACKEND === 'sql-local' ? require('./sql/SqlApp').default : require('./App').default;

const root = ReactDOM.createRoot(document.getElementById('root'));
root.render(
  mode === 'sql-local' ? <App /> : <React.StrictMode><App /></React.StrictMode>
);
