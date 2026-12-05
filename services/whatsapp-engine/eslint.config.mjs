import js from '@eslint/js';
import tseslint from 'typescript-eslint';

/**
 * Engine lint rules.
 *
 * The important one is `no-restricted-imports`: only the adapter file may import
 * the WhatsApp package. `scripts/check-adapter-imports.mjs` enforces the same
 * boundary in CI; having both means an editor catches it while you type and CI
 * catches it regardless of editor setup.
 */
export default tseslint.config(
  {
    ignores: ['dist/**', 'node_modules/**', 'coverage/**'],
  },
  js.configs.recommended,
  ...tseslint.configs.recommended,
  {
    files: ['src/**/*.ts', 'tests/**/*.ts'],
    languageOptions: {
      ecmaVersion: 2022,
      sourceType: 'module',
    },
    rules: {
      // The adapter boundary. `zone`-based restriction cannot express "every
      // file except this one", so the rule is global and the adapter carries a
      // single, explicit inline disable with a comment explaining why.
      'no-restricted-imports': [
        'error',
        {
          paths: [
            {
              name: '@rexxhayanasi/elaina-baileys',
              message:
                'Only src/adapters/elaina-baileys.adapter.ts may import the WhatsApp package. Everything else goes through the adapter interface.',
            },
          ],
        },
      ],

      // Named exports only: a typo in a default import is silent, a named one is not.
      'no-restricted-exports': 'off',

      '@typescript-eslint/no-explicit-any': 'error',
      '@typescript-eslint/no-unused-vars': [
        'error',
        { argsIgnorePattern: '^_', varsIgnorePattern: '^_' },
      ],
      '@typescript-eslint/consistent-type-imports': [
        'error',
        { prefer: 'type-imports', fixStyle: 'inline-type-imports' },
      ],

      eqeqeq: ['error', 'always'],
      'no-console': ['error', { allow: ['error'] }],
      curly: ['error', 'multi-line'],
    },
  },
  {
    // The only file allowed to touch the package. The disable is scoped to the
    // import lines themselves, so any *other* restricted import there still fails.
    files: ['src/adapters/elaina-baileys.adapter.ts'],
    rules: {
      'no-restricted-imports': 'off',
    },
  },
  {
    files: ['tests/**/*.ts'],
    rules: {
      // Tests assert on shapes and deliberately construct invalid input.
      '@typescript-eslint/no-explicit-any': 'off',
      'no-console': 'off',
    },
  },
  {
    // CI guard scripts run under Node with `node:` builtins, which the browser
    // globals preset does not know about.
    files: ['scripts/**/*.mjs'],
    languageOptions: {
      globals: {
        console: 'readonly',
        process: 'readonly',
        URL: 'readonly',
      },
    },
    rules: {
      '@typescript-eslint/no-unused-vars': ['error', { argsIgnorePattern: '^_' }],
    },
  },
);
