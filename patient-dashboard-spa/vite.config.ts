import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
    proxy: {
      '/apis': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
      '/oauth2': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
      '/public': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
      '/interface': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
      '/controller.php': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
    },
  },
})
