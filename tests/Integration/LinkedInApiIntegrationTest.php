<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInApi\Tests\Integration;

use Anibalealvarezs\LinkedInApi\LinkedInApi;
use PHPUnit\Framework\TestCase;

final class LinkedInApiIntegrationTest extends TestCase
{
    public function testCanFetchAuthorizedOrganizationsWhenCredentialsPresent(): void
    {
        $token = getenv('LINKEDIN_ACCESS_TOKEN') ?: '';
        if ($token === '') {
            $this->markTestSkipped('LINKEDIN_ACCESS_TOKEN environment variable not configured.');
        }

        $api = new LinkedInApi(accessToken: $token);
        $orgs = $api->getAuthorizedOrganizations();

        $this->assertIsArray($orgs);
    }
}
