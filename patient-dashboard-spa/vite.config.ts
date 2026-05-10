import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// Use 127.0.0.1 (not "localhost") so Node hits IPv4. On macOS, localhost → ::1 first;
// Docker-published TLS on 9300 often listens on IPv4 only, causing ECONNRESET from Vite's proxy.
//
// Default: HTTPS (development-easy WT_HTTPS_PORT / 9300). Some setups only publish 443→9300 and do not
// expose HTTP on 8300 — proxy must target 9300 there.
//
// Optional: if Docker maps HTTP (WT_HTTP_PORT / 8300 → container :80), set in .env.development:
//   VITE_OPENEMR_PROXY_TARGET=http://127.0.0.1:8300
// to avoid TLS in the Node proxy (can reduce TLSWrap ECONNRESET under bursty /apis traffic).
const openemrDevTarget =
  process.env.VITE_OPENEMR_PROXY_TARGET ?? 'https://127.0.0.1:9300'

// https://vite.dev/config/
export default defineConfig({
  base: process.env.VITE_BASE_PATH || '/',
  plugins: [react()],
  server: {
    port: 5173,
    proxy: {
      '/apis': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/oauth2': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/public': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/interface': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      // Legacy PHP (e.g. add_edit_issue.php) uses Header::setupHeader → /library/js/*.js
      '/library': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/controller.php': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
    },
  },
})
