import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import 'bootstrap/dist/css/bootstrap.min.css';
import App from './App';

// Vite injects import.meta.env.BASE_URL from the `base` config (e.g. "/patient-dashboard/").
// Strip the trailing slash so React Router's basename works correctly.
const basename = import.meta.env.BASE_URL?.replace(/\/+$/, '') || '';

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <BrowserRouter basename={basename}>
      <App />
    </BrowserRouter>
  </StrictMode>,
);
