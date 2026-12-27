<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInApi;

use Anibalealvarezs\ApiSkeleton\Classes\Exceptions\ApiRequestException;
use Anibalealvarezs\ApiSkeleton\Classes\Exceptions\PermanentAuthenticationException;
use Anibalealvarezs\ApiSkeleton\Client;
use Anibalealvarezs\ApiSkeleton\Enums\AuthType;
use Anibalealvarezs\ApiSkeleton\Enums\DelayUnit;
use Anibalealvarezs\LinkedInApi\Support\LinkedInErrorClassifier;
use Anibalealvarezs\LinkedInApi\Support\LinkedInQueryBuilder;
use Exception;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

class LinkedInApi extends Client
{
    public const string DEFAULT_BASE_URL = 'https://api.linkedin.com/rest/';
    public const string AUTH_URL = 'https://www.linkedin.com/oauth/v2/authorization';
    public const string TOKEN_URL = 'https://www.linkedin.com/oauth/v2/accessToken';
    public const string DEFAULT_API_VERSION = '202601';

    protected string $apiVersion;

    /**
     * @param string $clientId
     * @param string $clientSecret
     * @param string $redirectUrl
     * @param string $accessToken
     * @param string $refreshToken
     * @param array<int, string> $scopes
     * @param string $apiVersion LinkedIn-Version header (YYYYMM)
     * @param GuzzleClient|null $guzzleClient
     * @param LoggerInterface|null $logger
     * @param callable|null $tokenRefresherCallback
     * @throws Exception
     */
    public function __construct(
        string $clientId = '',
        string $clientSecret = '',
        string $redirectUrl = '',
        string $accessToken = '',
        string $refreshToken = '',
        array $scopes = ['rw_organization_admin', 'r_organization_social'],
        string $apiVersion = self::DEFAULT_API_VERSION,
        ?GuzzleClient $guzzleClient = null,
        ?LoggerInterface $logger = null,
        mixed $tokenRefresherCallback = null,
    ) {
        $this->apiVersion = $apiVersion;

        $useOAuthV2 = ($clientId !== '' && $clientSecret !== '' && $refreshToken !== '');

        parent::__construct(
            baseUrl: self::DEFAULT_BASE_URL,
            guzzleClient: $guzzleClient,
            authUrl: self::AUTH_URL,
            refreshAuthUrl: self::TOKEN_URL,
            tokenUrl: self::TOKEN_URL,
            redirectUrl: $redirectUrl,
            clientId: $clientId,
            clientSecret: $clientSecret,
            defaultHeaders: $this->buildDefaultRestHeaders($apiVersion),
            refreshToken: $refreshToken,
            refreshTokenHeaders: [
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            scopes: $scopes,
            token: $accessToken,
            authType: $useOAuthV2 ? AuthType::oAuthV2 : AuthType::bearerToken,
            authSettings: [
                'location' => 'header',
                'name' => 'Authorization',
                'headerPrefix' => 'Bearer ',
            ],
            delayHeader: 'Retry-After',
            delayUnit: DelayUnit::second,
            logger: $logger,
            tokenRefresherCallback: $tokenRefresherCallback,
        );
    }

    public function getApiVersion(): string
    {
        return $this->apiVersion;
    }

    public function setApiVersion(string $apiVersion): void
    {
        $this->apiVersion = $apiVersion;
        $this->headers = array_merge($this->headers, $this->buildDefaultRestHeaders($apiVersion));
    }

    /**
     * @return array<string, string>
     */
    public function buildDefaultRestHeaders(?string $apiVersion = null): array
    {
        return [
            'Linkedin-Version' => $apiVersion ?? $this->apiVersion,
            'X-Restli-Protocol-Version' => '2.0.0',
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * Execute a Restli 2.0 GET request and return decoded JSON array.
     *
     * @param string $endpoint Relative endpoint (with Restli-encoded query already attached)
     * @param string $baseUrl Optional override base URL (e.g. `https://api.linkedin.com/v2/`)
     * @param array<string, string> $additionalHeaders
     * @return array<string, mixed>
     * @throws PermanentAuthenticationException
     * @throws ApiRequestException
     * @throws GuzzleException
     * @throws Exception
     */
    public function restGet(string $endpoint, string $baseUrl = '', array $additionalHeaders = []): array
    {
        try {
            $response = $this->performRequest(
                method: 'GET',
                endpoint: $endpoint,
                query: [],
                baseUrl: $baseUrl,
                additionalHeaders: array_merge($this->buildDefaultRestHeaders(), $additionalHeaders),
                allowNewToken: !empty($this->refreshToken),
            );

            $decoded = json_decode($response->getBody()->getContents(), true);

            return is_array($decoded) ? $decoded : [];
        } catch (PermanentAuthenticationException $e) {
            throw $e;
        } catch (Exception $e) {
            $classification = LinkedInErrorClassifier::classify($e);

            if ($classification['category'] === 'fatal_auth') {
                throw new PermanentAuthenticationException(
                    'LinkedIn authentication failed: ' . $e->getMessage(),
                    (int) $e->getCode(),
                    $e
                );
            }

            throw $e;
        }
    }

    /**
     * Fetch OpenID Connect user info for the authenticated LinkedIn member.
     *
     * @return array<string, mixed>
     * @throws GuzzleException
     */
    public function getAuthenticatedUserInfo(): array
    {
        return $this->restGet('userinfo', 'https://api.linkedin.com/v2/');
    }

    /**
     * Discover all organizations where the authenticated member is an approved ADMINISTRATOR.
     *
     * @param callable|null $shouldContinue
     * @param int $pageSize
     * @return list<array<string, mixed>>
     * @throws GuzzleException
     */
    public function getAuthorizedOrganizations(?callable $shouldContinue = null, int $pageSize = 100): array
    {
        $query = [
            'q' => 'roleAssignee',
            'role' => 'ADMINISTRATOR',
            'state' => 'APPROVED',
            'count' => min(100, max(1, $pageSize)),
            'start' => 0,
        ];

        $all = [];
        $pageGuard = 0;

        while ($query !== null && $pageGuard < 50) {
            if ($shouldContinue !== null && !$shouldContinue()) {
                break;
            }
            $pageGuard++;

            $endpoint = LinkedInQueryBuilder::buildEndpointWithQuery('organizationAcls', $query);
            $response = $this->restGet($endpoint);
            $elements = $response['elements'] ?? [];

            if (is_array($elements)) {
                foreach ($elements as $element) {
                    if (is_array($element)) {
                        $all[] = $element;
                    }
                }
            }

            $query = LinkedInQueryBuilder::updatePaginationQuery($query, $response, $pageSize);
        }

        return $all;
    }

    /**
     * Batch-resolve organization metadata (`localizedName`, `vanityName`, `logoV2`, etc.) by numeric IDs.
     *
     * @param list<string|int> $organizationIds
     * @return array<string, array<string, mixed>> Keyed by numeric organization ID
     * @throws GuzzleException
     */
    public function getOrganizationsBatch(array $organizationIds): array
    {
        $cleanIds = array_values(array_unique(array_map(
            static fn (string|int $id): string => LinkedInQueryBuilder::extractNumericId((string) $id),
            $organizationIds
        )));

        if ($cleanIds === []) {
            return [];
        }

        $results = [];
        foreach (array_chunk($cleanIds, 50) as $chunk) {
            $endpoint = LinkedInQueryBuilder::buildEndpointWithQuery('organizations', [
                'ids' => LinkedInQueryBuilder::buildList($chunk, false),
            ]);

            $response = $this->restGet($endpoint);
            $batch = $response['results'] ?? [];
            if (is_array($batch)) {
                foreach ($batch as $id => $orgData) {
                    if (is_array($orgData)) {
                        $results[(string) $id] = $orgData;
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Fetch posts authored by an organization with loop-guarded pagination.
     *
     * @param string $organizationIdOrUrn
     * @param int $count
     * @param int $start
     * @param callable|null $shouldContinue
     * @param int|null $maxPages
     * @return list<array<string, mixed>>
     * @throws GuzzleException
     */
    public function getOrganizationPosts(
        string $organizationIdOrUrn,
        int $count = 100,
        int $start = 0,
        ?callable $shouldContinue = null,
        ?int $maxPages = 20,
    ): array {
        $orgUrn = LinkedInQueryBuilder::normalizeOrganizationUrn($organizationIdOrUrn);
        $pageSize = min(100, max(1, $count));

        $query = [
            'q' => 'author',
            'author' => LinkedInQueryBuilder::encodeUrn($orgUrn),
            'count' => $pageSize,
            'start' => max(0, $start),
        ];

        $posts = [];
        $pages = 0;

        while ($query !== null) {
            if ($shouldContinue !== null && !$shouldContinue()) {
                break;
            }
            if ($maxPages !== null && $pages >= $maxPages) {
                break;
            }
            $pages++;

            $endpoint = LinkedInQueryBuilder::buildEndpointWithQuery('posts', $query);
            $response = $this->restGet($endpoint);
            $elements = $response['elements'] ?? [];

            if (is_array($elements)) {
                foreach ($elements as $el) {
                    if (is_array($el)) {
                        $posts[] = $el;
                    }
                }
            }

            $query = LinkedInQueryBuilder::updatePaginationQuery($query, $response, $pageSize);
        }

        return $posts;
    }

    /**
     * Fetch organization share statistics (time-bound daily/monthly OR lifetime per-post when share/ugcPost URNs provided).
     *
     * @param string $organizationIdOrUrn
     * @param int|null $startMs Epoch milliseconds UTC (null for lifetime)
     * @param int|null $endMs Epoch milliseconds UTC (null for lifetime)
     * @param string $granularity 'DAY' or 'MONTH'
     * @param list<string> $shareUrns Optional `urn:li:share:*` URNs (max 20)
     * @param list<string> $ugcPostUrns Optional `urn:li:ugcPost:*` URNs (max 20)
     * @return list<array<string, mixed>>
     * @throws GuzzleException
     */
    public function getOrganizationShareStatistics(
        string $organizationIdOrUrn,
        ?int $startMs = null,
        ?int $endMs = null,
        string $granularity = 'DAY',
        array $shareUrns = [],
        array $ugcPostUrns = [],
    ): array {
        $orgUrn = LinkedInQueryBuilder::normalizeOrganizationUrn($organizationIdOrUrn);

        $params = [
            'q' => 'organizationalEntity',
            'organizationalEntity' => LinkedInQueryBuilder::encodeUrn($orgUrn),
        ];

        if ($startMs !== null && $endMs !== null) {
            $params['timeIntervals'] = LinkedInQueryBuilder::buildTimeIntervals($startMs, $endMs, $granularity);
        }

        if ($shareUrns !== []) {
            $params['shares'] = LinkedInQueryBuilder::buildList($shareUrns, true);
        }

        if ($ugcPostUrns !== []) {
            $params['ugcPosts'] = LinkedInQueryBuilder::buildList($ugcPostUrns, true);
        }

        $endpoint = LinkedInQueryBuilder::buildEndpointWithQuery('organizationalEntityShareStatistics', $params);
        $response = $this->restGet($endpoint);

        return is_array($response['elements'] ?? null) ? array_values($response['elements']) : [];
    }

    /**
     * Fetch lifetime share statistics for an arbitrary list of post URNs, automatically
     * separating `urn:li:share:*` and `urn:li:ugcPost:*` into batches of up to 20 URNs.
     *
     * @param string $organizationIdOrUrn
     * @param list<string> $postUrns
     * @param callable|null $shouldContinue
     * @return list<array<string, mixed>>
     * @throws GuzzleException
     */
    public function getOrganizationShareStatisticsBatched(
        string $organizationIdOrUrn,
        array $postUrns,
        ?callable $shouldContinue = null,
    ): array {
        $shareUrns = [];
        $ugcPostUrns = [];

        foreach ($postUrns as $urn) {
            $trimmed = trim($urn);
            if (str_starts_with($trimmed, 'urn:li:share:')) {
                $shareUrns[] = $trimmed;
            } elseif (str_starts_with($trimmed, 'urn:li:ugcPost:')) {
                $ugcPostUrns[] = $trimmed;
            }
        }

        $results = [];

        foreach (array_chunk(array_values(array_unique($shareUrns)), LinkedInQueryBuilder::MAX_POST_URN_BATCH) as $batch) {
            if ($shouldContinue !== null && !$shouldContinue()) {
                return $results;
            }
            $elements = $this->getOrganizationShareStatistics($organizationIdOrUrn, shareUrns: $batch);
            foreach ($elements as $el) {
                $results[] = $el;
            }
        }

        foreach (array_chunk(array_values(array_unique($ugcPostUrns)), LinkedInQueryBuilder::MAX_POST_URN_BATCH) as $batch) {
            if ($shouldContinue !== null && !$shouldContinue()) {
                return $results;
            }
            $elements = $this->getOrganizationShareStatistics($organizationIdOrUrn, ugcPostUrns: $batch);
            foreach ($elements as $el) {
                $results[] = $el;
            }
        }

        return $results;
    }

    /**
     * Fetch organization page view & CTA click statistics (daily/monthly time-bound or lifetime).
     *
     * @return list<array<string, mixed>>
     * @throws GuzzleException
     */
    public function getOrganizationPageStatistics(
        string $organizationIdOrUrn,
        ?int $startMs = null,
        ?int $endMs = null,
        string $granularity = 'DAY',
    ): array {
        $orgUrn = LinkedInQueryBuilder::normalizeOrganizationUrn($organizationIdOrUrn);

        $params = [
            'q' => 'organization',
            'organization' => LinkedInQueryBuilder::encodeUrn($orgUrn),
        ];

        if ($startMs !== null && $endMs !== null) {
            $params['timeIntervals'] = LinkedInQueryBuilder::buildTimeIntervals($startMs, $endMs, $granularity);
        }

        $endpoint = LinkedInQueryBuilder::buildEndpointWithQuery('organizationPageStatistics', $params);
        $response = $this->restGet($endpoint);

        return is_array($response['elements'] ?? null) ? array_values($response['elements']) : [];
    }

    /**
     * Fetch organization follower gains (time-bound) or follower demographics (lifetime).
     *
     * @return list<array<string, mixed>>
     * @throws GuzzleException
     */
    public function getOrganizationFollowerStatistics(
        string $organizationIdOrUrn,
        ?int $startMs = null,
        ?int $endMs = null,
        string $granularity = 'DAY',
    ): array {
        $orgUrn = LinkedInQueryBuilder::normalizeOrganizationUrn($organizationIdOrUrn);

        $params = [
            'q' => 'organizationalEntity',
            'organizationalEntity' => LinkedInQueryBuilder::encodeUrn($orgUrn),
        ];

        if ($startMs !== null && $endMs !== null) {
            $params['timeIntervals'] = LinkedInQueryBuilder::buildTimeIntervals($startMs, $endMs, $granularity);
        }

        $endpoint = LinkedInQueryBuilder::buildEndpointWithQuery('organizationalEntityFollowerStatistics', $params);
        $response = $this->restGet($endpoint);

        return is_array($response['elements'] ?? null) ? array_values($response['elements']) : [];
    }

    /**
     * Fetch total current follower count (`firstDegreeSize`) for an organization.
     *
     * @return array<string, mixed>
     * @throws GuzzleException
     */
    public function getOrganizationNetworkSize(string $organizationIdOrUrn): array
    {
        $orgUrn = LinkedInQueryBuilder::normalizeOrganizationUrn($organizationIdOrUrn);
        $encodedUrn = LinkedInQueryBuilder::encodeUrn($orgUrn);

        $endpoint = LinkedInQueryBuilder::buildEndpointWithQuery(
            'networkSizes/' . $encodedUrn,
            ['edgeType' => 'COMPANY_FOLLOWED_BY_MEMBER']
        );

        return $this->restGet($endpoint);
    }
}
