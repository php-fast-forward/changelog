<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class ReleaseChannelsTest extends WorkflowGuardTestCase
{
    /** Checks release event selection, serialization and the scoped promotion action. */
    public function testOnlyStableReleaseEventsCanMoveChannels(): void
    {
        $repository = self::workflow('repository-changelog');

        $channels = self::workflow('repository-release-channels');
        $channelJob = $channels['jobs']['channel'];
        self::assertTrue(
            ['release' => ['types' => ['published', 'edited']]] === $channels['on']
                && ! isset($repository['jobs']['channels'])
                && 'release-channels' === $channelJob['environment']
                && ['contents' => 'read'] === $channelJob['permissions']
                && 'release-channels-${{ github.repository }}' === $channels['concurrency']['group']
                && false === $channels['concurrency']['cancel-in-progress']
                && str_contains($channelJob['if'], "github.repository == 'php-fast-forward/changelog'")
                && str_contains($channelJob['if'], 'github.event.release.draft == false')
                && str_contains($channelJob['if'], 'github.event.release.prerelease == false'),
            'Channels require a real published stable release event, a trusted repository and a non-cancelling lock.',
        );
        self::assertTrue(
            'Actions-R-Us/actions-tagger@330ddfac760021349fef7ff62b372f2f691c20fb'
                === self::step($channelJob, 'Update The Released Major Branch')['uses']
                && [
                    'token' => '${{ steps.channel-app.outputs.token }}',
                    'prefer_branch_releases' => 'true', 'publish_latest_tag' => '${{ steps.release.outputs.latest }}',
                ] === self::step($channelJob, 'Update The Released Major Branch')['with']
                && [
                    'client-id' => '${{ vars.RELEASE_CHANNEL_APP_CLIENT_ID }}',
                    'private-key' => '${{ secrets.RELEASE_CHANNEL_APP_PRIVATE_KEY }}',
                    'owner' => 'php-fast-forward', 'repositories' => 'changelog',
                    'permission-contents' => 'write', 'permission-workflows' => 'write',
                    'skip-token-revoke' => 'false',
                ] === self::step($channelJob, 'Create The Channel App Token')['with']
                && 3 === count($channelJob['steps'])
                && "steps.release.outputs.promote == 'true'" === self::step(
                    $channelJob,
                    'Create The Channel App Token',
                )['if']
                && "steps.release.outputs.promote == 'true'" === self::step(
                    $channelJob,
                    'Update The Released Major Branch',
                )['if'],
            'The requested Marketplace branch-mode candidate uses the repository-scoped App without restoring a custom updater.',
        );
    }

    /** Runs the real selector with a synthetic tag list and failed or unexpected API calls. */
    public function testChannelSelectionRejectsStaleOrUnverifiedTags(): void
    {
        $channels = self::workflow('repository-release-channels');
        $channelJob = $channels['jobs']['channel'];
        $channelDirectory = $this->workspace();

        $selection = self::step($channelJob, 'Select The Published Release Channels');
        self::assertTrue(
            'actions/github-script@v9.0.0' === $selection['uses'],
            'Release selection uses the existing SDK action.',
        );
        $tags = array_map(static fn(string $name): array => ['name' => $name],
            ['v0.4.1', 'v0.4.2', 'v1.0.0', 'v1.1.0', 'latest']);
        foreach ([
            ['v0.4.2', array_slice($tags, 0, 2), ['promote' => true, 'latest' => true], 0],
            ['v0.4.1', $tags, ['promote' => false, 'latest' => false], 0],
            ['v1.0.0', array_slice($tags, 0, 3), ['promote' => true, 'latest' => true], 0],
            ['v1.0.0', $tags, ['promote' => false, 'latest' => false], 0],
            ['v0.4.3', [...$tags, ['name' => 'v0.4.3']], ['promote' => true, 'latest' => false], 0],
            ['v0', $tags, [], 1], ['v1.0.0-rc1', $tags, [], 1], ["v0.4.2\n", $tags, [], 1],
        ] as [$tag, $catalog, $outputs, $status]) {
            $result = self::script($selection['with']['script'], $channelDirectory, [
                'FF_RELEASE_TAG' => $tag,
            ], ['tags' => $catalog], $status);
            self::assertTrue(
                $outputs === $result['outputs'],
                'Release selection must suppress stale majors and cross-major latest regression.',
            );
        }
        self::script($selection['with']['script'], $channelDirectory, [
            'FF_RELEASE_TAG' => 'v0.4.2', 'FF_FIXTURE_API_FAILURE' => '1',
        ], [], 1);
        $wrongEndpoint = str_replace(
            'github.rest.repos.listTags',
            'github.rest.pulls.get',
            $selection['with']['script'],
            $endpointReplacements,
        );
        self::assertTrue(1 === $endpointReplacements, 'The endpoint mutation must replace the actual tag request.');
        self::script($wrongEndpoint, $channelDirectory, ['FF_RELEASE_TAG' => 'v0.4.2'], ['tags' => $tags], 1);
    }

    /** Checks that staged credentials stay inactive until publication is enabled. */
    public function testChannelPublicationRequiresExplicitActivation(): void
    {
        $repository = self::workflow('repository-changelog');
        $repositoryLifecycle = $repository['jobs']['changelog'];
        $channels = self::workflow('repository-release-channels');
        $channelJob = $channels['jobs']['channel'];
        $channelDirectory = $this->workspace();

        $activation = sprintf(
            "const vars = { RELEASE_CHANNEL_PUBLICATION_ENABLED: process.env.FF_PUBLICATION_ENABLED };\n"
            . "const secrets = { RELEASE_CHANNEL_APP_PRIVATE_KEY: 'synthetic-staged-publisher-key' };\n"
            . "core.setOutput('client-id', %s); core.setOutput('environment', %s); core.setOutput('key-enabled', Boolean(%s));",
            substr($repositoryLifecycle['with']['publish-app-client-id'], 3, -2),
            substr($repositoryLifecycle['with']['publish-environment'], 3, -2),
            substr($repositoryLifecycle['secrets']['publish-app-private-key'], 3, -2),
        );
        foreach (['', 'false', 'true'] as $enabled) {
            $result = self::script($activation, $channelDirectory, ['FF_PUBLICATION_ENABLED' => $enabled], [], 0);
            self::assertTrue(
                ['client-id' => 'true' === $enabled ? 'Iv23liHqRng02H747IYa' : '',
                    'environment' => 'true' === $enabled ? 'release-channels' : '',
                    'key-enabled' => 'true' === $enabled] === $result['outputs'],
                'The publisher App must be opt-in so unstaged credentials cannot break the existing publication route.',
            );
        }
        $channelActivation = "const vars = { RELEASE_CHANNEL_PUBLICATION_ENABLED: process.env.FF_PUBLICATION_ENABLED };\n"
            . "github.repository = 'php-fast-forward/changelog'; github.event = { release: { draft: false, prerelease: false } };\n"
            . "core.setOutput('enabled', Boolean(" . $channelJob['if'] . '));';
        foreach (['', 'false', 'true'] as $enabled) {
            $result = self::script(
                $channelActivation,
                $channelDirectory,
                ['FF_PUBLICATION_ENABLED' => $enabled],
                [],
                0,
            );
            self::assertTrue(
                ['enabled' => 'true' === $enabled] === $result['outputs'],
                'Staged channel credentials must remain inactive until the explicit repository opt-in.',
            );
        }
    }

    /** Evaluates published credential expressions and runs the authentication guard. */
    public function testPublisherCredentialsSelectOneIdentity(): void
    {
        $lifecycle = self::workflow('changelog');
        $auth = self::action('github-auth');
        $publicationWorkflow = self::workflow('changelog-publish');
        $publicationJob = $publicationWorkflow['jobs']['changelog'];
        $channelDirectory = $this->workspace();

        $keyExpression = self::step(
            $publicationJob,
            'Authenticate Trusted GitHub Operations',
        )['with']['app-private-key'];
        $expression = static fn(string $value): string => (string) preg_replace(
            '/\b(inputs|secrets)\.([A-Za-z0-9_-]+)/',
            '$1["$2"]',
            substr($value, 3, -2),
        );
        foreach ([
            ['', '', '', '', 'raw-token', 'staged-key', '', '', 'raw-token', 0],
            ['', '', '', '', '', 'staged-key', '', '', '', 0],
            ['', '', 'explicit-key', '', 'raw-token', 'staged-key', '', 'explicit-key', 'raw-token', 1],
            ['', '', 'explicit-key', '', '', 'staged-key', '', 'explicit-key', '', 1],
            ['legacy-id', '', 'legacy-key', 'unused-publisher-key', '', 'staged-key', 'legacy-id', 'legacy-key', '', 0],
            [
                'legacy-id',
                'publisher-id',
                'legacy-key',
                'publisher-key',
                'raw-token',
                'staged-key',
                'publisher-id',
                'publisher-key',
                '',
                0,
            ],
            ['legacy-id', 'publisher-id', 'legacy-key', '', '', 'staged-key', 'publisher-id', 'staged-key', '', 0],
            ['legacy-id', 'publisher-id', 'legacy-key', '', '', '', 'publisher-id', '', '', 1],
        ] as [$legacyId, $publisherId, $legacyKey, $publisherKey, $token, $environmentKey, $expectedId, $expectedKey, $expectedToken, $status]) {
            $script = 'let inputs = ' . json_encode([
                'app-client-id' => $legacyId, 'publish-app-client-id' => $publisherId],
                JSON_THROW_ON_ERROR,
            )
                . '; let secrets = ' . json_encode([
                    'app-private-key' => $legacyKey, 'publish-app-private-key' => $publisherKey, 'token' => $token],
                    JSON_THROW_ON_ERROR,
                ) . ";\n"
                . 'const id = ' . $expression($lifecycle['jobs']['publish']['with']['app-client-id']) . ";\n"
                . 'const key = ' . $expression($lifecycle['jobs']['publish']['secrets']['app-private-key']) . ";\n"
                . 'const token = ' . $expression($lifecycle['jobs']['publish']['secrets']['token']) . ";\n"
                . 'inputs = { "app-client-id": id }; secrets = { "app-private-key": key, "RELEASE_CHANNEL_APP_PRIVATE_KEY": '
                . json_encode($environmentKey, JSON_THROW_ON_ERROR) . " };\n"
                . 'core.setOutput("id", id); core.setOutput("key", ' . $expression($keyExpression) . '); core.setOutput("token", token);';
            $result = self::script($script, $channelDirectory, [], [], 0)['outputs'];
            self::assertTrue(
                ['id' => $expectedId, 'key' => $expectedKey, 'token' => $expectedToken] === $result,
                'Publication credentials must preserve one selected identity, ignore staged keys in token mode and never borrow a legacy key for a different App.',
            );
            self::guard($auth['runs']['steps'][0]['run'], $channelDirectory, [
                'FF_AUTH_CLIENT_ID' => $result['id'], 'FF_AUTH_PRIVATE_KEY' => $result['key'],
                'FF_AUTH_TOKEN' => $result['token'], 'FF_AUTH_REPOSITORY' => 'owner/repository',
                'FF_AUTH_OPERATION' => 'publish', 'FF_AUTH_READ_ALERTS' => 'false',
                'FF_AUTH_EVENT' => 'pull_request_target', 'FF_AUTH_ACTION' => 'closed',
                'FF_AUTH_MERGED' => 'true', 'FF_AUTH_HEAD_REPOSITORY' => 'owner/repository',
            ], $status);
        }
    }

    /** Checks environment aliases, default publication settings and independent bot identity. */
    public function testPublisherSettingsPreserveTheManagedActor(): void
    {
        $lifecycle = self::workflow('changelog');
        $repository = self::workflow('repository-changelog');
        $repositoryLifecycle = $repository['jobs']['changelog'];
        $publicationWorkflow = self::workflow('changelog-publish');
        $publicationJob = $publicationWorkflow['jobs']['changelog'];

        self::assertTrue(
            1 === preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', 'RELEASE_CHANNEL_APP_PRIVATE_KEY')
                && 0 === preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', 'app-private-key')
                && isset($publicationWorkflow['on']['workflow_call']['secrets']['RELEASE_CHANNEL_APP_PRIVATE_KEY'])
                && "\${{ inputs.publish-app-client-id != '' && secrets.publish-app-private-key || '' }}"
                    === $lifecycle['jobs']['publish']['secrets']['RELEASE_CHANNEL_APP_PRIVATE_KEY']
                && "\${{ secrets.app-private-key || (inputs.app-client-id != '' && secrets.RELEASE_CHANNEL_APP_PRIVATE_KEY) || '' }}"
                    === self::step(
                        $publicationJob,
                        'Authenticate Trusted GitHub Operations',
                    )['with']['app-private-key'],
            'Environment secrets require a valid underscore name forwarded separately from logical workflow-call aliases.',
        );

        self::assertTrue(
            '' === $lifecycle['on']['workflow_call']['inputs']['publish-app-client-id']['default']
                && '' === $lifecycle['on']['workflow_call']['inputs']['publish-environment']['default']
                && '' === $publicationWorkflow['on']['workflow_call']['inputs']['environment']['default']
                && '${{ inputs.environment }}' === $publicationJob['environment']
                && false === $publicationWorkflow['on']['workflow_call']['secrets']['RELEASE_CHANNEL_APP_PRIVATE_KEY']['required']
                && ! isset(self::step(
                    $publicationJob,
                    'Authenticate Trusted GitHub Operations',
                )['with']['automation-actor'])
                && '${{ inputs.automation-actor }}'
                    === self::step($publicationJob, 'Run The Shared Publish Action')['with']['automation-actor']
                && str_contains(
                    $repositoryLifecycle['with']['publish-app-client-id'],
                    'vars.RELEASE_CHANNEL_PUBLICATION_ENABLED',
                )
                && str_contains(
                    $repositoryLifecycle['with']['publish-environment'],
                    'vars.RELEASE_CHANNEL_PUBLICATION_ENABLED',
                ),
            'A separate publisher App must preserve the original managed-PR Bot verification and default consumer behavior.',
        );
    }
}
