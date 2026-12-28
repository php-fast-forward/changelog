import { cloudflareTest } from '@cloudflare/vitest-plugin';
import { defineConfig } from 'vitest/config';

export default defineConfig({
  test: {
    projects: [
      { test: { name: 'unit', include: ['tests/unit/**/*.test.ts'] } },
      {
        plugins: [cloudflareTest({
          wrangler: { configPath: './wrangler.jsonc' },
          miniflare: {
            bindings: {
              REPOSITORIES: JSON.stringify([
                { installation: 1, repositoryId: 42, repository: 'example/widgets', branch: 'main' },
                { installation: 1, repositoryId: 43, repository: 'example/tools', branch: 'main' },
              ]),
              EXECUTOR_SHA: 'a'.repeat(40),
              WEBHOOK_SECRET: 'test-only',
            },
          },
        })],
        test: { name: 'integration', include: ['tests/integration/**/*.test.ts'] },
      },
    ],
  },
});
