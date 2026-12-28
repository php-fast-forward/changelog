import { describe, expect, it } from 'vitest';
import { targets } from '../../../src/settings';

const repo = { installation: 10, repositoryId: 20, repository: 'example/widgets', branch: 'main' };
const configured = (...entries: unknown[]) => targets({ REPOSITORIES: JSON.stringify(entries) });

describe('repository opt-in', () => {
  it('uses the check defaults for a selected repository only', () => {
    expect(configured()).toEqual([]);
    expect(configured(repo)).toEqual([{
      ...repo,
      settings: {
        'fragment-directory': '.changelog', 'changelog-file': 'CHANGELOG.md', locale: 'en',
        'tag-prefix': 'v', source: 'auto', 'generated-files': '[]', 'resolve-pull-requests': 'true',
        'managed-branch': 'changelog/version', 'automation-actor': 'github-actions[bot]',
        'waiver-label': 'changelog-not-required', 'maintenance-label': 'changelog-maintenance',
      },
    }]);
  });

  it('keeps overrides local and normalizes generated paths', () => {
    const overrides = { 'tag-prefix': '', locale: 'pt-BR', 'fragment-directory': 'pkg/.notes',
      'generated-files': '[ "dist/pkg" ]', 'resolve-pull-requests': 'false' };
    const [first, second] = configured({ ...repo, settings: overrides },
      { ...repo, repositoryId: 21, repository: 'example/.github' });
    expect(first.settings).toMatchObject({ ...overrides, 'generated-files': '["dist/pkg"]' });
    expect(second.settings.locale).toBe('en');
  });

  it('rejects malformed or ambiguous configuration without exposing private settings', () => {
    for (const REPOSITORIES of ['{private value', 'null', '{}']) {
      expect(() => targets({ REPOSITORIES })).toThrow(/^Invalid REPOSITORIES configuration$/);
    }
    expect(() => configured(repo, { ...repo, repositoryId: 21, repository: 'EXAMPLE/widgets' })).toThrow();
    expect(() => configured(repo, { ...repo, repository: 'example/other' })).toThrow();
  });

  it.each([
    { installation: '10' }, { repositoryId: 0 }, { repositoryId: 1.5 }, { repository: 'example/..' },
    { branch: '-option' }, { branch: 'main..next' }, { branch: 'tmp/.lock' }, { branch: 'changelog/version' },
    { token: 'untrusted' }, { settings: null }, { settings: [] },
  ])('rejects invalid repository identity or structure %j', override => {
    expect(() => configured({ ...repo, ...override })).toThrow();
  });

  it.each<Record<string, unknown>>([
    { template: 'custom.php' }, { constructor: 'invalid' }, { locale: 'es' }, { source: 'invalid' },
    { 'fragment-directory': '../notes' }, { 'changelog-file': 'C:\\notes' }, { 'changelog-file': '.changelog/log' },
    { 'resolve-pull-requests': false }, { 'resolve-pull-requests': '1' }, { 'tag-prefix': '../' },
    { 'managed-branch': 'tmp.lock' }, { 'automation-actor': 'human' }, { 'waiver-label': 'Changelog-Maintenance' },
    { 'generated-files': '{}' }, { 'generated-files': '["dist/pkg","dist/pkg"]' },
    { 'generated-files': '[".GIT/config"]' }, { 'generated-files': '["CHANGELOG.md"]' },
    { 'generated-files': '["/tmp/out"]' }, { 'generated-files': '[".changelog/new.md"]' },
  ])('rejects unsupported check settings %j', settings => {
    expect(() => configured({ ...repo, settings })).toThrow();
  });
});
