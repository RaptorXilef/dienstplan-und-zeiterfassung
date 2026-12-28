import { defineConfig } from 'vite';
import symfonyPlugin from 'vite-plugin-symfony';

/* if you're using React */
// import react from '@vitejs/plugin-react';

export default defineConfig({
  plugins: [
    /* react(), // if you're using React */
    symfonyPlugin(),
  ],
  server: {
    host: '127.0.0.1',
    port: 5173,
    strictPort: true,
  },
  build: {
    rollupOptions: {
      input: {
        app: './assets/app.ts',
        'print-landscape': './assets/styles/print-landscape.css',
      },
    },
  },
});
