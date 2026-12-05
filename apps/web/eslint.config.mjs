// ESLint 9 flat config (Next.js 16 removed `next lint`; eslint-config-next 16 requires ESLint >= 9).
// Scope: correctness and security rules only. No formatting rules (Prettier is not used and a repo-wide reformat is out of
// scope). Pre-existing violations are recorded in docs/quality/STATIC_ANALYSIS.md and enforced by a ratchet
// (`npm run lint:eslint` fails on any ERROR and on more warnings than the committed baseline).
import coreWebVitals from 'eslint-config-next/core-web-vitals';
import typescript from 'eslint-config-next/typescript';

export default [
  { ignores: ['.next/**', 'node_modules/**', 'coverage/**', 'playwright-report/**', 'test-results/**', 'public/**', 'next-env.d.ts', 'tsconfig.tsbuildinfo'] },
  ...coreWebVitals,
  ...typescript,
  {
    rules: {
      // Security-relevant
      'no-eval': 'error',
      'no-implied-eval': 'error',
      'no-new-func': 'error',
      'no-script-url': 'error',
      'react/no-danger': 'warn',
      'react/jsx-no-target-blank': 'error',
      // Correctness
      'no-debugger': 'error',
      'no-dupe-keys': 'error',
      'no-unsafe-finally': 'error',
      'no-self-assign': 'error',
      'eqeqeq': ['warn', 'always', { null: 'ignore' }],
      'react-hooks/rules-of-hooks': 'error',
      'react-hooks/exhaustive-deps': 'warn',
      // Pre-existing patterns (recorded as the baseline, not fixed here): reported as warnings and held by the ratchet so
      // that NEW ones fail CI (`--max-warnings`). They are code-quality findings, not defects proven in this review.
      'react-hooks/set-state-in-effect': 'warn',
      'react-hooks/refs': 'warn',
      'react-hooks/purity': 'warn',
      '@typescript-eslint/no-explicit-any': 'warn',
      '@typescript-eslint/no-require-imports': 'warn',
      'prefer-const': 'warn',
      '@next/next/no-html-link-for-pages': 'warn',
      '@next/next/no-location-assign-relative-destination': 'warn',
    },
  },
  {
    // Playwright fixtures name their callback `use`; that is not a React hook.
    files: ['e2e/**'],
    rules: { 'react-hooks/rules-of-hooks': 'off' },
  },
];
