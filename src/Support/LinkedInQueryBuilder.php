<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInApi\Support;

use InvalidArgumentException;

/**
 * Restli 2.0 query builder and pagination loop guard for LinkedIn REST APIs.
 *
 * LinkedIn's Restli 2.0 protocol requires structural delimiters like `(`, `)`, `:`, `,`
 * to remain unencoded in compound parameters (such as `timeIntervals` and `List(...)`),
 * while URN values inside them MUST be percent-encoded.
 */
final class LinkedInQueryBuilder
{
    public const int MAX_POST_URN_BATCH = 20;

    /**
     * Percent-encode a LinkedIn URN (e.g. `urn:li:organization:123` -> `urn%3Ali%3Aorganization%3A123`).
     */
    public static function encodeUrn(string $urn): string
    {
        $trimmed = trim($urn);
        if ($trimmed === '') {
            throw new InvalidArgumentException('LinkedIn URN cannot be empty.');
        }

        return rawurlencode($trimmed);
    }

    /**
     * Normalize an organization ID or URN into a full `urn:li:organization:{id}` URN.
     */
    public static function normalizeOrganizationUrn(string $organizationIdOrUrn): string
    {
        $trimmed = trim($organizationIdOrUrn);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Organization ID or URN cannot be empty.');
        }

        if (str_starts_with($trimmed, 'urn:li:organization:')) {
            return $trimmed;
        }

        if (str_starts_with($trimmed, 'urn:li:organizationBrand:')) {
            return $trimmed;
        }

        if (!ctype_digit($trimmed)) {
            throw new InvalidArgumentException("Invalid LinkedIn organization identifier: {$organizationIdOrUrn}");
        }

        return 'urn:li:organization:' . $trimmed;
    }

    /**
     * Extract numeric organization ID from a URN or numeric string.
     */
    public static function extractNumericId(string $urnOrId): string
    {
        $trimmed = trim($urnOrId);
        if (preg_match('/(\d+)$/', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        return $trimmed;
    }

    /**
     * Build a Restli 2.0 `List(...)` expression.
     *
     * @param list<string> $items
     */
    public static function buildList(array $items, bool $encodeItems = true): string
    {
        $clean = array_values(array_filter(array_map('trim', $items), static fn (string $v): bool => $v !== ''));
        if ($clean === []) {
            throw new InvalidArgumentException('Restli List cannot be empty.');
        }

        $encoded = $encodeItems
            ? array_map(static fn (string $v): string => rawurlencode($v), $clean)
            : $clean;

        return 'List(' . implode(',', $encoded) . ')';
    }

    /**
     * Build a Restli 2.0 `timeIntervals` parameter:
     * `(timeRange:(start:1704067200000,end:1706745600000),timeGranularityType:DAY)`
     */
    public static function buildTimeIntervals(int $startMs, int $endMs, string $granularity = 'DAY'): string
    {
        if ($startMs < 0 || $endMs < 0) {
            throw new InvalidArgumentException('Time interval timestamps must be non-negative epoch milliseconds.');
        }

        if ($endMs <= $startMs) {
            throw new InvalidArgumentException('Time interval endMs must be strictly greater than startMs.');
        }

        $allowed = ['DAY', 'MONTH'];
        $granularityUpper = strtoupper(trim($granularity));
        if (!in_array($granularityUpper, $allowed, true)) {
            throw new InvalidArgumentException("Unsupported LinkedIn timeGranularityType: {$granularity}");
        }

        return sprintf(
            '(timeRange:(start:%d,end:%d),timeGranularityType:%s)',
            $startMs,
            $endMs,
            $granularityUpper
        );
    }

    /**
     * Build an endpoint string with raw Restli-safe query parameters appended.
     *
     * @param string $endpoint Relative endpoint path (e.g., `organizationalEntityShareStatistics`)
     * @param array<string, string|int|float|null> $rawParams Keys and already-encoded/Restli values
     */
    public static function buildEndpointWithQuery(string $endpoint, array $rawParams): string
    {
        $parts = [];
        foreach ($rawParams as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $parts[] = $key . '=' . (string) $value;
        }

        if ($parts === []) {
            return ltrim($endpoint, '/');
        }

        $separator = str_contains($endpoint, '?') ? '&' : '?';

        return ltrim($endpoint, '/') . $separator . implode('&', $parts);
    }

    /**
     * Update pagination parameters with a mandatory infinite-loop guard.
     *
     * Returns the updated query array, or `null` when pagination should stop
     * (empty page, short page, repeating token, or non-advancing offset).
     *
     * @param array<string, mixed> $currentQuery
     * @param array<string, mixed> $response
     * @return array<string, mixed>|null
     */
    public static function updatePaginationQuery(array $currentQuery, array $response, int $pageSize = 100): ?array
    {
        $elements = $response['elements'] ?? [];
        if (!is_array($elements) || count($elements) === 0) {
            return null;
        }

        // Token-based pagination (if present in metadata)
        $nextPageToken = $response['metadata']['nextPageToken'] ?? null;
        if (is_string($nextPageToken) && $nextPageToken !== '') {
            $prevPageToken = $currentQuery['pageToken'] ?? null;
            if ($nextPageToken === $prevPageToken) {
                return null;
            }

            $nextQuery = $currentQuery;
            $nextQuery['pageToken'] = $nextPageToken;

            return $nextQuery;
        }

        // Offset-based pagination (start / count)
        $count = isset($currentQuery['count']) ? (int) $currentQuery['count'] : $pageSize;
        if ($count <= 0) {
            $count = $pageSize;
        }

        if (count($elements) < $count) {
            return null;
        }

        $prevStart = isset($currentQuery['start']) ? (int) $currentQuery['start'] : 0;
        $nextStart = $prevStart + count($elements);

        // Mandatory infinite loop guard: offset must strictly advance
        if ($nextStart <= $prevStart) {
            return null;
        }

        // Respect total if LinkedIn provides paging.total
        $total = $response['paging']['total'] ?? null;
        if (is_numeric($total) && $nextStart >= (int) $total) {
            return null;
        }

        $nextQuery = $currentQuery;
        $nextQuery['start'] = $nextStart;
        $nextQuery['count'] = $count;

        return $nextQuery;
    }
}
