<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInApi\Tests\Unit;

use Anibalealvarezs\ApiSkeleton\Classes\Exceptions\PermanentAuthenticationException;
use Anibalealvarezs\LinkedInApi\LinkedInApi;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class LinkedInApiTest extends TestCase
{
    public function testSendsRequiredRestliAndVersionHeadersOnShareStatistics(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'elements' => [
                    [
                        'timeRange' => ['start' => 1704067200000, 'end' => 1704153600000],
                        'totalShareStatistics' => [
                            'impressionCount' => 1250,
                            'uniqueImpressionsCount' => 980,
                            'clickCount' => 45,
                            'likeCount' => 30,
                            'commentCount' => 5,
                            'shareCount' => 4,
                        ],
                    ],
                ],
            ])),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);

        $api = new LinkedInApi(
            accessToken: 'test-access-token',
            apiVersion: '202601',
            guzzleClient: $guzzle
        );

        $stats = $api->getOrganizationShareStatistics('123456', 1704067200000, 1704153600000);

        $this->assertCount(1, $stats);
        $this->assertSame(1250, $stats[0]['totalShareStatistics']['impressionCount']);
        $this->assertCount(1, $history);

        $request = $history[0]['request'];
        $this->assertSame('202601', $request->getHeaderLine('Linkedin-Version'));
        $this->assertSame('2.0.0', $request->getHeaderLine('X-Restli-Protocol-Version'));
        $this->assertSame('Bearer test-access-token', $request->getHeaderLine('Authorization'));
        $this->assertStringContainsString(
            'organizationalEntity=urn%3Ali%3Aorganization%3A123456',
            (string) $request->getUri()
        );
        $this->assertStringContainsString(
            'timeIntervals=(timeRange:(start:1704067200000,end:1704153600000),timeGranularityType:DAY)',
            (string) $request->getUri()
        );
    }

    public function testBatchesShareAndUgcPostUrnsSeparately(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'elements' => [
                    ['share' => 'urn:li:share:1', 'totalShareStatistics' => ['impressionCount' => 100]],
                ],
            ])),
            new Response(200, [], json_encode([
                'elements' => [
                    ['ugcPost' => 'urn:li:ugcPost:2', 'totalShareStatistics' => ['impressionCount' => 250]],
                ],
            ])),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);

        $api = new LinkedInApi(accessToken: 'tok', guzzleClient: $guzzle);

        $stats = $api->getOrganizationShareStatisticsBatched('123456', [
            'urn:li:share:1',
            'urn:li:ugcPost:2',
        ]);

        $this->assertCount(2, $stats);
        $this->assertCount(2, $history);
        $this->assertStringContainsString('shares=List(urn%3Ali%3Ashare%3A1)', (string) $history[0]['request']->getUri());
        $this->assertStringContainsString('ugcPosts=List(urn%3Ali%3AugcPost%3A2)', (string) $history[1]['request']->getUri());
    }

    public function testPaginatesOrganizationPostsAndStopsCleanly(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'elements' => [['id' => 'urn:li:share:1'], ['id' => 'urn:li:share:2']],
                'paging' => ['start' => 0, 'count' => 2, 'total' => 3],
            ])),
            new Response(200, [], json_encode([
                'elements' => [['id' => 'urn:li:share:3']],
                'paging' => ['start' => 2, 'count' => 2, 'total' => 3],
            ])),
        ]);

        $guzzle = new GuzzleClient(['handler' => HandlerStack::create($mock)]);
        $api = new LinkedInApi(accessToken: 'tok', guzzleClient: $guzzle);

        $posts = $api->getOrganizationPosts('123456', count: 2);

        $this->assertCount(3, $posts);
        $this->assertSame('urn:li:share:3', $posts[2]['id']);
    }

    public function testThrowsPermanentAuthenticationExceptionOn401(): void
    {
        $mock = new MockHandler([
            new Response(401, [], json_encode([
                'status' => 401,
                'code' => 'REVOKED_ACCESS_TOKEN',
                'message' => 'The token used in the request has been revoked',
            ])),
        ]);

        $guzzle = new GuzzleClient(['handler' => HandlerStack::create($mock)]);
        $api = new LinkedInApi(accessToken: 'revoked', guzzleClient: $guzzle);

        $this->expectException(PermanentAuthenticationException::class);
        $api->getAuthorizedOrganizations();
    }
}
