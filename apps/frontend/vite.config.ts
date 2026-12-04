import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'path';

export default defineConfig({
  plugins: [
    react({
      include: /\.[jt]sx$/,
    }),
  ],
  publicDir: 'public',
  resolve: {
    dedupe: ['react', 'react-dom'],
    alias: {
      '@': path.resolve(__dirname, './src'),
      '@gitroom/react': path.resolve(__dirname, './src/shared/react-shared-libraries/src'),
      '@gitroom/helpers': path.resolve(__dirname, './src/shared/helpers/src'),
      '@gitroom/nestjs-libraries': path.resolve(__dirname, './src/shared/nestjs-libraries/src'),
      'buffer': path.resolve(__dirname, './node_modules/buffer/index.js'),
    },
  },
  css: {
    preprocessorOptions: {
      scss: {
        api: 'modern-compiler',
      },
    },
  },
  server: {
    port: 4200,
    proxy: {
      '/api': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
      '/uploads': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
  },
  build: {
    outDir: 'dist',
    sourcemap: false,
  },
  define: {
    'process.env': {},
  },
});
