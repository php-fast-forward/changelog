<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\GitHub;

use FastForward\Changelog\GitHub\GitHubClient;
use FastForward\Changelog\GitHub\GitHubFilteredTransportInterface;
use FastForward\Changelog\GitHub\GitPackResponseLimitException;
use Generator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\Chunk\DataChunk;
use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Component\HttpClient\Chunk\FirstChunk;
use Symfony\Component\HttpClient\Chunk\LastChunk;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubClient::class)]
#[CoversClass(GitPackResponseLimitException::class)]
final class FilteredCommitPackTest extends TestCase
{
    /** Symfony reports oversized progress even for a malformed pack or an invalid HTTP response. */
    #[TestWith([200, 'application/x-git-upload-pack-result', 'XX', 'invalid complete pack'])]
    #[TestWith([403, 'application/x-git-upload-pack-result', 'CK', 'HTTP evidence'])]
    #[TestWith([200, 'text/html', 'CK', 'HTTP evidence'])]
    #[TestWith([200, null, 'CK', 'HTTP evidence'])]
    public function testOversizedMalformedPackCannotAuthorizeRetryFromProgress(
        int $status,
        ?string $type,
        string $suffix,
        string $message,
    ): void {
        $http = new MockHttpClient([
            new MockResponse("001e# service=git-upload-pack\n0000HEAD\0filter no-progress\n", [
                'response_headers' => ['content-type: application/x-git-upload-pack-advertisement'],
            ]),
            new MockResponse(["0008NAK\nPA", $suffix, ...array_fill(0, 1024, str_repeat('x', 65_536))], [
                'http_code' => $status,
                'response_headers' => null === $type ? [] : ["Content-Type: {$type}"],
            ]),
            new MockResponse("0008NAK\nPACK" . str_repeat('x', 28), [
                'response_headers' => ['content-type: application/x-git-upload-pack-result'],
            ]),
        ]);
        try {
            (new GitHubClient($http))->filteredCommitPack('owner/project', str_repeat('a', 40));
        } catch (RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertSame(2, $http->getRequestsCount());

            return;
        }
        self::fail('Malformed oversized progress must not authorize a second pack request.');
    }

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
    #[TestWith(['oversized'])]
    #[TestWith(['oversized-split'])]
    #[TestWith(['oversized-single'])]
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

    /** The response budget includes the eight NAK bytes and admits the exact limit without retrying. */
    public function testCompletePackAtWireLimitIsAccepted(): void
    {
        $requests = [];
        $client = $this->clientWithPackResponses($requests, ['exact-limit']);
        $pack = $client->filteredCommitPack('owner/project', str_repeat('a', 40));
        self::assertSame(67_108_864 - 8, strlen($pack));
        self::assertSame('PACK', substr($pack, 0, 4));
        self::assertSame(['GET', 'POST'], array_column($requests, 0));
    }

    /** Existing non-filtering adapters need only getContent and a progress callback. */
    public function testLegacyPackDoesNotRequireStreaming(): void
    {
        $requests = [];
        $client = $this->clientWithPackResponses($requests, ['success']);
        self::assertSame('PACK' . str_repeat('x', 28), $client->commitPack('owner/project', str_repeat('a', 40)));
        self::assertSame(['GET', 'POST'], array_column($requests, 0));
        self::assertStringNotContainsString('filter', $requests[1][2]['body']);
    }

    /** Discovery, legacy downloads and failed protocol evidence must never trigger another transfer. */
    #[TestWith(['discovery', true, 1, 'response limit'])]
    #[TestWith(['progress', false, 2, 'response limit'])]
    #[TestWith(['measured', false, 2, 'response limit'])]
    #[TestWith(['wrapped', false, 2, 'transport failed'])]
    #[TestWith(['oversized', false, 2, 'response limit'])]
    #[TestWith(['verified-progress', false, 2, 'response limit'])]
    #[TestWith(['verified-content-type', false, 2, 'response limit'])]
    #[TestWith(['transport', true, 2, 'transport failed'])]
    #[TestWith(['timeout', true, 2, 'transport failed'])]
    #[TestWith(['missing-last', true, 2, 'transport failed'])]
    #[TestWith(['short', true, 2, 'invalid complete pack'])]
    #[TestWith(['short-prefix', true, 2, 'invalid complete pack'])]
    #[TestWith(['truncated', true, 2, 'Git object acquisition transport failed; details were withheld.'])]
    #[TestWith(['truncated-wrapped', true, 2, 'Git object acquisition transport failed; details were withheld.'])]
    #[TestWith(['http', true, 2, 'HTTP evidence'])]
    #[TestWith(['media', true, 2, 'HTTP evidence'])]
    #[TestWith(['missing-media', true, 2, 'HTTP evidence'])]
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
    #[TestWith(['oversized', 'Git object acquisition exceeded its response limit.'])]
    #[TestWith(['http', 'Git object acquisition HTTP evidence could not be verified.'])]
    #[TestWith(['transport', 'Git object acquisition transport failed; details were withheld.'])]
    #[TestWith(['framing', 'Git object acquisition received an invalid complete pack response.'])]
    public function testSecondFailureStopsAcquisition(string $failure, string $message): void
    {
        $requests = [];
        $client = $this->clientWithPackResponses($requests, ['oversized-single', $failure]);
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
     * Preserves discovery and unfiltered callbacks, and makes filtered POST bodies available only via stream().
     *
     * @param list<array{string,string,array}> $requests Ordered requests captured without network access.
     * @param list<string>                     $results  Responses in POST order, or discovery for a failing advertisement.
     */
    private function clientWithPackResponses(array &$requests, array $results): GitHubClient
    {
        $http = $this->createStub(HttpClientInterface::class);
        $mode = '';
        $filtered = false;
        $http->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (
            &$requests,
            &$mode,
            &$filtered,
            $results
        ): ResponseInterface {
            $requests[] = [$method, $url, $options];
            $discovery = 'GET' === $method;
            $post = count($requests) - 2;
            $mode = $discovery ? ('discovery' === $results[0] ? 'discovery' : 'ok') : ($results[$post] ?? 'success');
            $filtered = !$discovery && str_contains($options['body'], " filter\n");
            if (!$filtered) {
                self::assertArrayNotHasKey('buffer', $options);
                self::reportProgress($mode, $options['on_progress']);
            }
            $response = $this->createMock(ResponseInterface::class);
            $media = 'application/x-git-upload-pack-' . ($discovery ? 'advertisement' : 'result');
            $headers = ['content-type' => ['media' === $mode ? 'text/html' : $media]];
            $response->method('getStatusCode')->willReturn('http' === $mode ? 403 : 200);
            $response->method('getHeaders')->willReturn('missing-media' === $mode ? [] : $headers);
            if (!in_array($mode, ['ok', 'success', 'exact-limit'], true)) {
                $response->expects(self::once())->method('cancel');
            }
            if (!$filtered) {
                $bytes = $discovery ? "001e# service=git-upload-pack\n0000HEAD\0filter no-progress\n"
                    : str_pad("0008NAK\nPACK", 'oversized' === $mode ? 67_108_865 : 40, 'x');
                $response->expects(self::once())->method('getContent')->with(false)->willReturn($bytes);

                return $response;
            }
            self::assertFalse($options['buffer']);
            $response->expects(self::never())->method('getContent');

            return $response;
        });
        $http->method('stream')->willReturnCallback(static function (ResponseInterface $response) use (
            &$mode,
            &$filtered
        ): ResponseStream {
            self::assertTrue($filtered, 'Discovery and legacy adapters must not require streaming.');
            self::assertNotContains($mode, ['http', 'media', 'missing-media']);

            return new ResponseStream(self::chunks($response, $mode));
        });

        return new GitHubClient($http, 'synthetic');
    }

    /**
     * Delivers real wire bytes and detects reads beyond the first provable framing or size failure.
     *
     * @return Generator<ResponseInterface,DataChunk|ErrorChunk>
     */
    private static function chunks(ResponseInterface $response, string $mode): Generator
    {
        yield $response => new FirstChunk();
        if ('oversized-single' === $mode) {
            yield $response => new DataChunk(0, str_pad("0008NAK\nPACK", 67_108_865, 'x'));
            self::fail('An oversized first chunk must cancel the response.');
        }
        yield $response => new DataChunk(0, '0008N');
        if ('short-prefix' === $mode) {
            yield $response => new LastChunk(5);

            return;
        }
        yield $response => new DataChunk(5, "AK\nPA");
        if ('oversized-framing' === $mode || 'oversized-split' === $mode) {
            $suffix = 'oversized-framing' === $mode ? 'XX' : 'CK';
            yield $response => new DataChunk(10, str_pad($suffix, 67_108_855, 'x'));
            self::fail('The prefix must be classified before retrying or reading another chunk.');
        }
        if ('framing' === $mode) {
            yield $response => new DataChunk(10, 'XX');
            self::fail('A malformed pack must be cancelled immediately.');
        }
        yield $response => new DataChunk(10, 'CK');
        if ('timeout' === $mode) {
            yield $response => new ErrorChunk(12, 'synthetic timeout');
            self::fail('Reading must stop at the failed chunk.');
        }
        if ('truncated' === $mode || 'truncated-wrapped' === $mode) {
            $cause = 'truncated-wrapped' === $mode ? new GitPackResponseLimitException() : null;

            throw new TransportException('synthetic truncated response', 0, $cause);
        }
        if ('transport' === $mode) {
            throw new TransportException('Git object acquisition exceeded its response limit.');
        }
        if ('oversized' === $mode || 'exact-limit' === $mode) {
            $block = str_repeat('x', 65_536);
            for ($offset = 12; $offset + 65_536 <= 67_108_864; $offset += 65_536) {
                yield $response => new DataChunk($offset, $block);
            }
            yield $response => new DataChunk($offset, substr($block, 12));
            if ('oversized' === $mode) {
                yield $response => new DataChunk(67_108_864, 'x');
                self::fail('Reading must stop at the first excess byte.');
            }
            yield $response => new LastChunk(67_108_864);

            return;
        }
        $data = str_repeat('x', 'short' === $mode ? 27 : 28);
        yield $response => new DataChunk(12, $data);
        if ('missing-last' === $mode) {
            return;
        }
        yield $response => new LastChunk(12 + strlen($data));
    }

    /** Preserves the progress cap of discovery and legacy adapters, including wrapped transport failures. */
    private static function reportProgress(string $mode, callable $progress): void
    {
        $media = 'application/x-git-upload-pack-result';
        $event = match ($mode) {
            'success' => [67_108_864],
            'progress', 'discovery', 'wrapped' => [67_108_865],
            'measured' => [67_108_865, 67_108_865, ['size_download' => 67_108_865]],
            'verified-progress' => [67_108_865, 0, ['http_code' => 200, 'response_headers' => [
                "Content-Type: {$media}",
            ]]],
            'verified-content-type' => [67_108_865, 0, ['http_code' => 200, 'content_type' => $media]],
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
        self::assertSame('success', $mode, 'Oversized progress must interrupt the transfer.');
    }
}
