<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInApi\Tests\Unit;

use Anibalealvarezs\LinkedInApi\Support\LinkedInErrorClassifier;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class LinkedInErrorClassifierTest extends TestCase
{
    public function testClassifiesRevokedOrExpiredTokenAsFatalAuth(): void
    {
        $request = new Request('GET', 'https://api.linkedin.com/rest/organizationAcls');
        $response = new Response(401, [], json_encode([
            'status' => 401,
            'code' => 'REVOKED_ACCESS_TOKEN',
            'message' => 'The token used in the request has been revoked by the user',
        ]));

        $exception = new RequestException('Unauthorized', $request, $response);
        $result = LinkedInErrorClassifier::classify($exception);

        $this->assertSame('fatal_auth', $result['category']);
        $this->assertFalse($result['should_retry']);
        $this->assertTrue(LinkedInErrorClassifier::isFatalAuth($exception));
    }

    public function testClassifies429WithRetryAfterAsQuota(): void
    {
        $request = new Request('GET', 'https://api.linkedin.com/rest/posts');
        $response = new Response(429, ['Retry-After' => '15'], json_encode([
            'status' => 429,
            'code' => 'TOO_MANY_REQUESTS',
            'message' => 'Member day limit exceeded',
        ]));

        $exception = new RequestException('Too Many Requests', $request, $response);
        $result = LinkedInErrorClassifier::classify($exception);

        $this->assertSame('quota', $result['category']);
        $this->assertTrue($result['should_retry']);
        $this->assertSame(15, $result['retry_after']);
        $this->assertSame(15000, $result['delay_ms']);
        $this->assertTrue(LinkedInErrorClassifier::isQuotaError($exception));
    }

    public function testClassifies503AsRetryable(): void
    {
        $request = new Request('GET', 'https://api.linkedin.com/rest/posts');
        $response = new Response(503, [], json_encode([
            'status' => 503,
            'message' => 'Service Unavailable',
        ]));

        $exception = new RequestException('Service Unavailable', $request, $response);
        $result = LinkedInErrorClassifier::classify($exception);

        $this->assertSame('retryable', $result['category']);
        $this->assertTrue($result['should_retry']);
    }

    public function testClassifies404AsNotFound(): void
    {
        $result = LinkedInErrorClassifier::classify([
            'status' => 404,
            'message' => 'Resource does not exist',
        ]);

        $this->assertSame('not_found', $result['category']);
        $this->assertFalse($result['should_retry']);
    }

    public function testClassifies403PermissionsAsFatalAuth(): void
    {
        $result = LinkedInErrorClassifier::classify([
            'status' => 403,
            'message' => 'Not enough permissions to access: organizationalEntityShareStatistics',
        ]);

        $this->assertSame('fatal_auth', $result['category']);
        $this->assertSame('linkedin_insufficient_permissions', $result['reason']);
    }
}
