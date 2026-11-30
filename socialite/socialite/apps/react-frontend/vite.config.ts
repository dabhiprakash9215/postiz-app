import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'path';

export default defineConfig({
  plugins: [
    react({
      include: /\.[jt]sx$/,
    }),
  ],
  publicDir: '../frontend/public',
  resolve: {
    alias: {
      '@gitroom/frontend': path.resolve(__dirname, '../frontend/src'),
      '@gitroom/react': path.resolve(__dirname, '../../libraries/react-shared-libraries/src'),
      '@gitroom/helpers': path.resolve(__dirname, '../../libraries/helpers/src'),
      '@gitroom/plugins': path.resolve(__dirname, '../../libraries/plugins/src'),
      '@gitroom/nestjs-libraries': path.resolve(__dirname, '../../libraries/nestjs-libraries/src'),
      'buffer': path.resolve(__dirname, '../../node_modules/buffer/index.js'),
      'next/navigation': path.resolve(__dirname, './src/shims/next-navigation.ts'),
      'next/link': path.resolve(__dirname, './src/shims/next-link.tsx'),
      'next/dynamic': path.resolve(__dirname, './src/shims/next-dynamic.tsx'),
      'next/script': path.resolve(__dirname, './src/shims/next-script.tsx'),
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
    port: 5173,
    proxy: {
      '/api': {
        target: 'http://127.0.0.1:8093',
        changeOrigin: true,
      },
      '/uploads': {
        target: 'http://127.0.0.1:8093',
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
