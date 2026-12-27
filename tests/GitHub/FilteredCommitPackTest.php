<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\GitHub;

use FastForward\Changelog\GitHub\GitHubClient;
use FastForward\Changelog\GitHub\GitHubFilteredTransportInterface;
use FastForward\Changelog\GitHub\GitPackResponseLimitException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubClient::class)]
#[CoversClass(GitPackResponseLimitException::class)]
final class FilteredCommitPackTest extends TestCase
{
    /** Filtering is negotiated explicitly, has one immutable want, and keeps credentials out of the Git protocol. */
    public function testFilteredPackKeepsCompleteHistoryAndExistingBoundaries(): void
    {
        $sha = str_repeat('a', 40);
        $pack = 'PACK' . str_repeat('x', 28);
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (
            &$calls,
            $sha,
            $pack
        ): MockResponse {
            $calls[] = [$method, $url];
            self::assertSame(0, $options['max_redirects']);
            self::assertSame([
                'Authorization: Basic ' . base64_encode('x-access-token:synthetic')],
                $options['normalized_headers']['authorization'],
            );
            if ('GET' === $method) {
                $body = "001e# service=git-upload-pack\n0000" . $sha . " HEAD\0filter no-progress\n";
                $type = 'advertisement';
            } else {
                $packet = static fn(string $data): string => sprintf('%04x', strlen($data) + 4) . $data;
                self::assertSame(
                    $packet('want ' . $sha . " filter\n") . $packet("filter blob:limit=1048576\n") . "00000009done\n",
                    $options['body'],
                );
                self::assertStringNotContainsString('synthetic', $options['body']);
                self::assertStringNotContainsString('deepen', $options['body']);
                $body = "0008NAK\n" . $pack;
                $type = 'result';
            }

            return new MockResponse($body, ['response_headers' => ['content-type' => 'application/x-git-upload-pack-' . $type]]);
        });
        $client = new GitHubClient($http, 'synthetic');
        self::assertInstanceOf(GitHubFilteredTransportInterface::class, $client);
        self::assertSame($pack, $client->filteredCommitPack('owner/project', $sha));
        self::assertCount(2, $calls);
    }

    /** An absent, empty or misleading capability cannot silently produce a different acquisition mode. */
    #[TestWith([''])]
    #[TestWith(["HEAD\0\n"])]
    #[TestWith(["HEAD\0filter-other no-progress\n"])]
    public function testMissingFilterCapabilityFailsBeforePackRequest(string $capabilities): void
    {
        $requests = 0;
        $http = new MockHttpClient(static function () use (&$requests, $capabilities): MockResponse {
            ++$requests;

            return new MockResponse("001e# service=git-upload-pack\n0000" . $capabilities, ['response_headers' => ['content-type' => 'application/x-git-upload-pack-advertisement']]);
        });
        try {
            (new GitHubClient($http))->filteredCommitPack('owner/project', str_repeat('a', 40));
            self::fail('An unsupported filter must be refused.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('did not advertise native pack filtering', $failure->getMessage());
            self::assertSame(1, $requests);
        }
    }

    /** Retry only the oversized result, keeping the exact want, headers and complete history on both requests. */
    #[TestWith(['progress'])]
    #[TestWith(['measured'])]
    #[TestWith(['verified-progress'])]
    #[TestWith(['verified-content-type'])]
    #[TestWith(['wrapped'])]
    #[TestWith(['content'])]
    public function testOversizedFilteredResultRetriesOnceWithSmallerBlobs(string $failure): void
    {
        $requests = [];
        $client = $this->clientWithPackResponses($requests, [$failure, 'success']);
        $sha = str_repeat('b', 40);
        self::assertSame('PACK' . str_repeat('x', 28), $client->filteredCommitPack('owner/project', $sha));
        self::assertSame(['GET', 'POST', 'POST'], array_column($requests, 0));
        self::assertSame('https://github.com/owner/project.git/git-upload-pack', $requests[1][1]);
        self::assertSame($requests[1][1], $requests[2][1]);
        self::assertSame($requests[1][2]['headers'], $requests[2][2]['headers']);
        self::assertSame(
            'Basic ' . base64_encode('x-access-token:synthetic'),
            $requests[2][2]['headers']['Authorization'],
        );

        $packet = static fn(string $line): string => sprintf('%04x', strlen($line) + 4) . $line;
        foreach ([1 => '1048576', 2 => '65536'] as $index => $limit) {
            self::assertSame(0, $requests[$index][2]['max_redirects']);
            self::assertSame(
                $packet("want {$sha} filter\n") . $packet("filter blob:limit={$limit}\n") . "00000009done\n",
                $requests[$index][2]['body'],
            );
        }
    }

    /** Discovery, legacy downloads and failed protocol evidence must never trigger another transfer. */
    #[TestWith(['discovery', true, 1, 'response limit'])]
    #[TestWith(['progress', false, 2, 'response limit'])]
    #[TestWith(['transport', true, 2, 'transport failed'])]
    #[TestWith(['truncated', true, 2, 'Git object acquisition transport failed; details were withheld.'])]
    #[TestWith(['truncated-wrapped', true, 2, 'Git object acquisition transport failed; details were withheld.'])]
    #[TestWith(['http', true, 2, 'HTTP evidence'])]
    #[TestWith(['media', true, 2, 'HTTP evidence'])]
    #[TestWith(['oversized-http', true, 2, 'HTTP evidence'])]
    #[TestWith(['oversized-http-wrapped', true, 2, 'HTTP evidence'])]
    #[TestWith(['oversized-media', true, 2, 'HTTP evidence'])]
    #[TestWith(['missing-media', true, 2, 'HTTP evidence'])]
    #[TestWith(['wrong-content-type', true, 2, 'HTTP evidence'])]
    #[TestWith(['framing', true, 2, 'invalid complete pack'])]
    #[TestWith(['oversized-framing', true, 2, 'invalid complete pack'])]
    public function testUnqualifiedFailureDoesNotRetry(
        string $failure,
        bool $filtered,
        int $count,
        string $message,
    ): void {
        $requests = [];
        $client = $this->clientWithPackResponses($requests, [$failure]);
        try {
            $filtered
                ? $client->filteredCommitPack('owner/project', str_repeat('a', 40))
                : $client->commitPack('owner/project', str_repeat('a', 40));
        } catch (RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertStringNotContainsString('synthetic', $error->getMessage());
            self::assertCount($count, $requests);

            return;
        }
        self::fail('Unverified acquisition must be refused.');
    }

    /** A second failure remains final and cannot expose the transport exception or authorize an unfiltered pack. */
    #[TestWith(['progress', 'Git object acquisition exceeded its response limit.'])]
    #[TestWith(['wrapped', 'Git object acquisition exceeded its response limit.'])]
    #[TestWith(['transport', 'Git object acquisition transport failed; details were withheld.'])]
    #[TestWith(['framing', 'Git object acquisition received an invalid complete pack response.'])]
    public function testSecondFailureStopsAcquisition(string $failure, string $message): void
    {
        $requests = [];
        $client = $this->clientWithPackResponses($requests, ['progress', $failure]);
        try {
            $client->filteredCommitPack('owner/project', str_repeat('a', 40));
        } catch (RuntimeException $error) {
            self::assertSame($message, $error->getMessage());
            self::assertSame(['GET', 'POST', 'POST'], array_column($requests, 0));

            return;
        }
        self::fail('The last response must also pass every acquisition check.');
    }

    /**
     * Simulates direct and Symfony-wrapped callback failures and an adapter that omits progress.
     *
     * @param list<array{string,string,array}> $requests Ordered requests captured without network access.
     * @param list<string>                     $results  Responses in POST order, or discovery for a failing advertisement.
     */
    private function clientWithPackResponses(array &$requests, array $results): GitHubClient
    {
        $http = $this->createStub(HttpClientInterface::class);
        $http->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (
            &$requests,
            $results
        ): ResponseInterface {
            $requests[] = [$method, $url, $options];
            $discovery = 'GET' === $method;
            $post = count($requests) - 2;
            $mode = $discovery ? ('discovery' === $results[0] ? 'discovery' : 'ok') : ($results[$post] ?? 'success');
            self::reportProgress($mode, $options['on_progress']);
            if ('transport' === $mode) {
                throw new TransportException('Git object acquisition exceeded its response limit.');
            }
            $response = $this->createStub(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn('http' === $mode ? 403 : 200);
            $media = 'application/x-git-upload-pack-' . ($discovery ? 'advertisement' : 'result');
            $response->method('getHeaders')->willReturn(['content-type' => ['media' === $mode ? 'text/html' : $media]]);
            $response->method('getContent')->willReturnCallback(static fn(): string => match ($mode) {
                'ok' => "001e# service=git-upload-pack\n0000HEAD\0filter no-progress\n",
                'content' => str_pad("0008NAK\nPACK", 67_108_865, 'x'),
                'oversized-framing' => str_pad("0008NAK\ninvalid", 67_108_865, 'x'),
                'framing' => "0008NAK\ninvalid",
                default => "0008NAK\nPACK" . str_repeat('x', 28),
            });

            return $response;
        });

        return new GitHubClient($http, 'synthetic');
    }

    /** Replays progress before status inspection, including a final advertised length after a short download. */
    private static function reportProgress(string $mode, callable $progress): void
    {
        $media = 'application/x-git-upload-pack-result';
        $event = match ($mode) {
            'success' => [67_108_864],
            'progress', 'discovery', 'wrapped' => [67_108_865],
            'measured' => [67_108_865, 67_108_865, ['size_download' => 67_108_865]],
            'truncated', 'truncated-wrapped' => [109_358_849, 109_358_849, ['size_download' => 8192]],
            'verified-progress' => [67_108_865, 0, ['http_code' => 200, 'response_headers' => [
                "Content-Type: {$media}",
            ]]],
            'verified-content-type' => [67_108_865, 0, ['http_code' => 200, 'content_type' => $media]],
            'missing-media' => [67_108_865, 0, ['http_code' => 200, 'response_headers' => []]],
            'wrong-content-type' => [67_108_865, 0, ['http_code' => 200, 'content_type' => 'text/html']],
            'oversized-http', 'oversized-http-wrapped' => [67_108_865, 0, [
                'http_code' => 403, 'response_headers' => ["content-type: {$media}"],
            ]],
            'oversized-media' => [67_108_865, 0, ['http_code' => 200, 'response_headers' => [
                'content-type: text/html',
            ]]],
            default => null,
        };
        if (null === $event) {
            return;
        }
        try {
            $progress(...$event);
        } catch (RuntimeException $error) {
            if (str_ends_with($mode, 'wrapped')) {
                throw new TransportException('synthetic progress error', 0, $error);
            }

            throw $error;
        }
        if (str_starts_with($mode, 'truncated')) {
            throw new TransportException('synthetic truncated download');
        }
        self::assertSame('success', $mode, 'Oversized progress must interrupt the transfer.');
    }
}
