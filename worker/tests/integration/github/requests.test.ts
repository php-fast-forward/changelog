import { expect, it } from 'vitest';

it('supports the redirect mode used by GitHub requests in workerd', () => {
  const request = new Request('https://api.github.com/', { redirect: 'error' });
  expect(request.redirect).toBe('error');
});
