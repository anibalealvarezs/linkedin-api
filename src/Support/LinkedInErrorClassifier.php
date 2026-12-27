<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInApi\Support;

use Exception;
use GuzzleHttp\Exception\RequestException;

final class LinkedInErrorClassifier
{
    /**
     * Normalize a LinkedIn API error payload or exception.
     *
     * @param mixed $input
     * @return array<string, mixed>
     */
    public static function normalize(mixed $input): array
    {
        $payload = self::extractPayload($input);

        $message = self::normalizeString($payload['message'] ?? null)
            ?? self::normalizeString($payload['error_description'] ?? null)
            ?? self::normalizeString($payload['error'] ?? null)
            ?? self::extractMessageFallback($input);

        return [
            'message' => $message,
            'status' => self::normalizeInt($payload['status'] ?? null) ?? self::extractStatusCode($input),
            'code' => self::normalizeString($payload['code'] ?? null)
                ?? self::normalizeString($payload['serviceErrorCode'] ?? null)
                ?? self::normalizeString($payload['error'] ?? null),
            'retry_after' => self::extractRetryAfterSeconds($input),
            'raw' => $payload,
        ];
    }

    /**
     * Classify a LinkedIn API error into canonical categories:
     * fatal_auth, quota, retryable, not_found, bad_request, unknown.
     *
     * @param mixed $input
     * @return array<string, mixed>
     */
    public static function classify(mixed $input): array
    {
        $normalized = self::normalize($input);
        $message = strtolower((string) ($normalized['message'] ?? ''));
        $status = $normalized['status'];
        $code = strtoupper((string) ($normalized['code'] ?? ''));
        $retryAfter = $normalized['retry_after'];

        // 1. Fatal authentication errors (401, revoked/expired/invalid tokens)
        if (
            $status === 401
            || in_array($code, ['REVOKED_ACCESS_TOKEN', 'EXPIRED_ACCESS_TOKEN', 'INVALID_ACCESS_TOKEN', 'EMPTY_ACCESS_TOKEN', 'INVALID_GRANT', '65600', '65601'], true)
            || str_contains($message, 'revoked')
            || str_contains($message, 'expired access token')
            || str_contains($message, 'invalid access token')
            || str_contains($message, 'empty oauth2 access token')
            || str_contains($message, 'unauthorized')
        ) {
            return [
                'category' => 'fatal_auth',
                'reason' => 'linkedin_auth_invalid',
                'should_retry' => false,
                'delay_ms' => 0,
                'retry_after' => null,
            ];
        }

        // 2. Rate limits / daily quota exceeded (429)
        if (
            $status === 429
            || in_array($code, ['TOO_MANY_REQUESTS', '101'], true)
            || str_contains($message, 'too many requests')
            || str_contains($message, 'rate limit')
            || str_contains($message, 'throttle')
            || str_contains($message, 'day limit')
            || str_contains($message, 'quota')
        ) {
            $delayMs = $retryAfter !== null ? max(1000, $retryAfter * 1000) : 5000;

            return [
                'category' => 'quota',
                'reason' => 'linkedin_rate_limit',
                'should_retry' => true,
                'delay_ms' => $delayMs,
                'retry_after' => $retryAfter,
            ];
        }

        // 3. Not found (404)
        if (
            $status === 404
            || str_contains($message, 'not found')
            || str_contains($message, 'resource does not exist')
        ) {
            return [
                'category' => 'not_found',
                'reason' => 'linkedin_resource_not_found',
                'should_retry' => false,
                'delay_ms' => 0,
                'retry_after' => null,
            ];
        }

        // 4. Transient server errors (5xx) or cURL transport failures
        $retryableErrnos = [16, 18, 28, 35, 52, 56, 92];
        $isRetryableErrno = $input instanceof RequestException
            && in_array((int) ($input->getHandlerContext()['errno'] ?? 0), $retryableErrnos, true);

        if (
            ($status !== null && $status >= 500 && $status < 600)
            || $isRetryableErrno
            || preg_match('/curl error (16|18|28|35|52|56|92)\b|transfer closed|connection reset|unexpected eof|http\/2 stream|service unavailable|bad gateway|gateway timeout/i', $message) === 1
        ) {
            return [
                'category' => 'retryable',
                'reason' => 'linkedin_transient_error',
                'should_retry' => true,
                'delay_ms' => 2000,
                'retry_after' => $retryAfter,
            ];
        }

        // 5. Permission / Bad Request (400 / 403)
        if ($status === 403 || str_contains($message, 'not enough permissions') || str_contains($message, 'access denied')) {
            return [
                'category' => 'fatal_auth',
                'reason' => 'linkedin_insufficient_permissions',
                'should_retry' => false,
                'delay_ms' => 0,
                'retry_after' => null,
            ];
        }

        if ($status === 400) {
            return [
                'category' => 'bad_request',
                'reason' => 'linkedin_bad_request',
                'should_retry' => false,
                'delay_ms' => 0,
                'retry_after' => null,
            ];
        }

        return [
            'category' => 'unknown',
            'reason' => 'linkedin_unknown',
            'should_retry' => false,
            'delay_ms' => 0,
            'retry_after' => null,
        ];
    }

    public static function isFatalAuth(mixed $input): bool
    {
        return self::classify($input)['category'] === 'fatal_auth';
    }

    public static function isQuotaError(mixed $input): bool
    {
        return self::classify($input)['category'] === 'quota';
    }

    public static function isRetryable(mixed $input): bool
    {
        return self::classify($input)['should_retry'] === true;
    }

    /**
     * @param mixed $input
     * @return array<string, mixed>
     */
    private static function extractPayload(mixed $input): array
    {
        if (is_array($input)) {
            return $input;
        }

        if ($input instanceof RequestException) {
            if (!empty($input->getHandlerContext()['errno'])) {
                return [];
            }

            if ($input->hasResponse()) {
                $response = $input->getResponse();
                if ($response->getStatusCode() < 400) {
                    return [];
                }

                $body = $response->getBody();
                $body->rewind();
                $contents = json_decode($body->getContents(), true);
                $body->rewind();

                return is_array($contents) ? $contents : [];
            }

            return [];
        }

        if ($input instanceof Exception) {
            $prev = $input->getPrevious();
            if ($prev instanceof RequestException && $prev->hasResponse()) {
                return self::extractPayload($prev);
            }

            $fromMessage = json_decode($input->getMessage(), true);
            return is_array($fromMessage) ? $fromMessage : [];
        }

        if (is_string($input)) {
            $contents = json_decode($input, true);
            return is_array($contents) ? $contents : [];
        }

        return [];
    }

    private static function extractRetryAfterSeconds(mixed $input): ?int
    {
        if ($input instanceof RequestException && $input->hasResponse()) {
            $header = $input->getResponse()->getHeaderLine('Retry-After');
            if ($header !== '') {
                if (is_numeric($header)) {
                    return max(0, (int) $header);
                }

                $ts = strtotime($header);
                if ($ts !== false) {
                    return max(0, $ts - time());
                }
            }
        }

        if (is_array($input) && isset($input['retry_after']) && is_numeric($input['retry_after'])) {
            return max(0, (int) $input['retry_after']);
        }

        return null;
    }

    private static function extractMessageFallback(mixed $input): ?string
    {
        if ($input instanceof Exception) {
            return $input->getMessage();
        }

        return self::normalizeString($input);
    }

    private static function extractStatusCode(mixed $input): ?int
    {
        if ($input instanceof RequestException) {
            if (!empty($input->getHandlerContext()['errno'])) {
                return null;
            }

            if ($input->hasResponse()) {
                $statusCode = $input->getResponse()->getStatusCode();
                return $statusCode < 400 ? null : $statusCode;
            }

            return null;
        }

        if ($input instanceof Exception && is_numeric($input->getCode()) && (int) $input->getCode() >= 400) {
            return (int) $input->getCode();
        }

        if (is_array($input) && isset($input['status']) && is_numeric($input['status'])) {
            return (int) $input['status'];
        }

        return null;
    }

    private static function normalizeString(mixed $value): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }

        $normalized = trim((string) $value);
        return $normalized === '' ? null : $normalized;
    }

    private static function normalizeInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }
}
