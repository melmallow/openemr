import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import 'bootstrap/dist/css/bootstrap.min.css';
import App from './App';
import { detectBasePath } from './auth/oidcSettings';
import { EmbeddedAuthBootstrap } from './auth/EmbeddedAuthBootstrap';

// In embedded mode, detect the full base path at runtime (includes webroot prefix,
// e.g. "/openemr/patient-dashboard").  Fall back to Vite's build-time BASE_URL
// for standalone dev-server mode.
const basename = detectBasePath() ?? import.meta.env.BASE_URL?.replace(/\/+$/, '') ?? '';

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <EmbeddedAuthBootstrap>
      <BrowserRouter basename={basename}>
        <App />
      </BrowserRouter>
    </EmbeddedAuthBootstrap>
  </StrictMode>,
);
