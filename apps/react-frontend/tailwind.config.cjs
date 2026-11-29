const path = require('path');
const frontendConfig = require('../frontend/tailwind.config.cjs');

module.exports = {
  ...frontendConfig,
  content: [
    path.join(__dirname, './index.html'),
    path.join(__dirname, './src/**/*.{ts,tsx,html}'),
    path.join(__dirname, '../frontend/src/**/*.{ts,tsx,html}'),
    path.join(__dirname, '../../libraries/**/*.{ts,tsx,html}'),
  ],
};
