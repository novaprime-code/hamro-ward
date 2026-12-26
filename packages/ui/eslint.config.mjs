import reactHooks from 'eslint-plugin-react-hooks';
import tseslint from 'typescript-eslint';

/*
 * Not eslint-config-next, which apps/web uses: its parser resolves out of
 * `next` itself, and a package of primitives has no business depending on the
 * framework that happens to consume it.
 */
export default [
  { ignores: ['node_modules/**'] },
  ...tseslint.configs.recommended,
  reactHooks.configs.flat.recommended,
];
