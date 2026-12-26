/*
 * eslint-config-next 16 ships native flat configs, so FlatCompat — and the
 * @eslint/eslintrc shim behind it — are no longer needed. They are not merely
 * redundant: loading the 16 configs through the compat layer fails outright,
 * because the eslintrc schema validator cannot serialise a config that
 * references a plugin object circularly.
 *
 * Each import is an array of config objects, so they spread straight in.
 */
import coreWebVitals from 'eslint-config-next/core-web-vitals';
import typescript from 'eslint-config-next/typescript';

const eslintConfig = [
  // Flat config applies `ignores` globally only in a block of its own, and
  // only when it is the sole key — so this stays first and stays bare.
  {
    ignores: ['node_modules/**', '.next/**', 'out/**', 'build/**', 'next-env.d.ts'],
  },
  ...coreWebVitals,
  ...typescript,
];

export default eslintConfig;
