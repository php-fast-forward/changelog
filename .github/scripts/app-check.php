<?php

declare(strict_types=1);

namespace FastForward\Changelog\Workflow\AppCheck;

use RuntimeException;
use Throwable;

// Published v0.8.0 at 6818baabbd85b4ca6ea5df38d5e3b2f1d8d381ae.
const PHAR_SHA256 = '016bf105fbba5fc712641b094f6f7be692f8af93bea0f33ad9a28732901b4f96';
const SETTINGS = [
    'fragment-directory', 'changelog-file', 'locale', 'tag-prefix', 'source', 'generated-files',
    'resolve-pull-requests', 'managed-branch', 'automation-actor', 'waiver-label', 'maintenance-label',
];

/** Send a bearer token only to the intended HTTPS endpoint. Never log response bodies or follow redirects. */
function request(string $url, string $token, ?array $payload = null): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_MAXFILESIZE => 65536,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
    ]);
    if (null !== $payload) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode((object) $payload, JSON_THROW_ON_ERROR));
    }
    $body = curl_exec($curl);
    if (false === $body) {
        throw new RuntimeException('Request failed.');
    }

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
}

/** Allow for a lost dispatch response (10s), reconciliation (2+4+8+16s) and scheduler latency. */
function claimRetryDelay(string $operation, int $code, int $retry): ?int
{
    return 'claim' === $operation && 409 === $code ? ([1, 2, 4, 8, 16, 16, 16][$retry] ?? null) : null;
}

/** Obtain fresh OIDC proof for each operation. A run can start before GitHub returns its ID to the Worker. */
function post(string $origin, string $job, string $operation, array $payload): array
{
    $issuer = getenv('ACTIONS_ID_TOKEN_REQUEST_URL') . '&audience=' . rawurlencode($origin);
    [$code, $body] = request($issuer, (string) getenv('ACTIONS_ID_TOKEN_REQUEST_TOKEN'));
    $jwt = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['value'] ?? null;
    if (200 !== $code || !is_string($jwt) || '' === $jwt) {
        throw new RuntimeException('Cannot obtain workflow identity.');
    }
    for ($retry = 0; ; ++$retry) {
        [$code, $body] = request($origin . '/jobs/' . $job . '/' . $operation, $jwt, $payload);
        if ('claim' !== $operation && $code >= 200 && $code < 300) {
            return [];
        }
        if ('claim' === $operation && 200 === $code) {
            return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        }
        $delay = claimRetryDelay($operation, $code, $retry);
        if (null === $delay) {
            throw new RuntimeException('Worker refused this operation.');
        }
        sleep($delay);
    }
}

/** Execute a fixed argument vector with no shell, runner credentials, command files or inherited Git configuration. */
function process(array $args, string $directory, array $env = []): array
{
    $env += [
        'PATH' => getenv('PATH'),
        'TMPDIR' => sys_get_temp_dir(),
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GIT_CONFIG_GLOBAL' => '/dev/null',
        'GIT_TERMINAL_PROMPT' => '0',
    ];
    $child = proc_open(
        $args,
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $directory,
        $env,
    );
    if (!is_resource($child)) {
        throw new RuntimeException('Could not start validator process.');
    }
    $output = stream_get_contents($pipes[1], 1048577);
    fclose($pipes[1]);
    $exit = proc_close($child);
    if (false === $output || strlen($output) > 1048576) {
        throw new RuntimeException('Unexpected process output.');
    }

    return [$exit, trim($output)];
}

/** Fetch the public base repository's PR ref, including fork contributions, into a new checkout without a token. */
function checkout(string $directory, string $remote, array $claim): void
{
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create an isolated checkout.');
    }
    $git = static function (string ...$args) use ($directory): string {
        [$status, $output] = process(['git', '-c', 'core.hooksPath=/dev/null', ...$args], $directory);
        if (0 !== $status) {
            throw new RuntimeException('Cannot establish contribution evidence.');
        }

        return $output;
    };
    $git('init', '--quiet');
    $git('remote', 'add', 'origin', $remote);
    $git('fetch', '--quiet', '--no-recurse-submodules', '--tags', 'origin', $claim['base'], 'refs/pull/' . $claim['pr'] . '/head:refs/remotes/origin/pr');
    $git('cat-file', '-e', $claim['base'] . '^{commit}');
    $git('checkout', '--quiet', '--detach', 'refs/remotes/origin/pr');
    if ($git('rev-parse', 'HEAD') !== $claim['head']) {
        throw new RuntimeException('The PR revision changed.');
    }
}

/** Bind the CLI to the approved project and exact base. Settings cannot supply a command, path to a PHP template or target. */
function argumentsFor(array $claim, string $phar): array
{
    if (!preg_match('~\A[A-Za-z0-9-]+/(?!\.{1,2}\z)[A-Za-z0-9_.-]+\z~', $claim['repository'] ?? '')
        || !is_int($claim['pr'] ?? null) || $claim['pr'] < 1
        || !is_int($claim['attempt'] ?? null) || $claim['attempt'] < 1
        || !preg_match('/\A[0-9a-f]{40}\z/', $claim['head'] ?? '')
        || !preg_match('/\A[0-9a-f]{40}\z/', $claim['base'] ?? '')
        || !is_string($claim['token'] ?? null) || '' === $claim['token']
        || !is_array($claim['settings'] ?? null)) {
        throw new RuntimeException('Invalid job assignment.');
    }
    $args = [
        PHP_BINARY, $phar, 'github', 'check', '--no-interaction', '--no-ansi', '--cwd=.', '--template=keep-a-changelog',
        '--repository=' . $claim['repository'],
        '--pull-request=' . $claim['pr'],
        '--since=' . $claim['base'],
    ];
    foreach ($claim['settings'] as $key => $value) {
        if (!in_array($key, SETTINGS, true) || !is_string($value) || preg_match('/[\x00\r\n]/', $value)) {
            throw new RuntimeException('Unsupported job setting.');
        }
        $args[] = '--' . $key . '=' . $value;
    }

    return $args;
}

/** Only the pinned CLI's positive verdict or explicit validation error is conclusive. Never forward raw diagnostics. */
function verdict(int $exit, string $output): array
{
    $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    if (0 === $exit && 'valid' === ($result['status'] ?? null)
        && is_int($result['fragments'] ?? null) && $result['fragments'] >= 0) {
        return ['outcome' => 'valid', 'fragments' => $result['fragments']];
    }
    $prefix = 'Changelog check failed: ';
    if (1 === $exit && str_starts_with($result['error'] ?? '', $prefix . '{')) {
        $errors = json_decode(substr($result['error'], strlen($prefix)), true, flags: JSON_THROW_ON_ERROR);
        if ([] !== $errors && !array_key_exists('@git', $errors)) {
            return ['outcome' => 'invalid'];
        }
    }

    throw new RuntimeException('No conclusive validation result.');
}

/** Claim one assignment, report an exact-revision outcome and fail the central job unless validation succeeded. */
function main(): int
{
    $origin = (string) getenv('CHANGELOG_APP_URL');
    $job = (string) getenv('CHANGELOG_JOB_ID');
    $phar = dirname(__DIR__, 2) . '/runtime/dist/changelog';
    if (!preg_match('~\Ahttps://[a-z0-9.-]+\z~', $origin) || !preg_match('/\A[a-f0-9]{64}\.[a-f0-9]{32}\z/', $job)
        || PHAR_SHA256 !== hash_file('sha256', $phar)) {
        throw new RuntimeException('Invalid executor configuration or release.');
    }
    $claim = post($origin, $job, 'claim', []);
    $args = argumentsFor($claim, $phar);
    try {
        $directory = getenv('RUNNER_TEMP') . '/changelog-' . bin2hex(random_bytes(12));
        checkout($directory, 'https://github.com/' . $claim['repository'] . '.git', $claim);
        $result = verdict(...process($args, $directory, ['FF_CHANGELOG_TOKEN' => $claim['token']]));
    } catch (Throwable) {
        $result = ['outcome' => 'error'];
    }
    post($origin, $job, 'result', $result + [
        'base' => $claim['base'],
        'head' => $claim['head'],
        'attempt' => $claim['attempt'],
    ]);

    return 'valid' === $result['outcome'] ? 0 : 1;
}

if (__FILE__ === realpath($_SERVER['SCRIPT_FILENAME'])) {
    try {
        exit(main());
    } catch (Throwable) {
        fwrite(STDERR, "Changelog App validation could not be completed.\n");
        exit(1);
    }
}
