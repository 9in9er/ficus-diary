import React from 'react';
import ReactDOM from 'react-dom/client';
import './index.css';
import { captureAction } from './sql/action';

// Scrub one-time proof before mounting components or loading backend modules.
captureAction(window);
const App = require('./sql/SqlApp').default;

const root = ReactDOM.createRoot(document.getElementById('root'));
root.render(<App />);
