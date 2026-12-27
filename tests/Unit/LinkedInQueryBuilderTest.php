<?php

declare(strict_types=1);

namespace Anibalealvarezs\LinkedInApi\Tests\Unit;

use Anibalealvarezs\LinkedInApi\Support\LinkedInQueryBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LinkedInQueryBuilderTest extends TestCase
{
    public function testNormalizesAndEncodesOrganizationUrns(): void
    {
        $this->assertSame(
            'urn:li:organization:123456',
            LinkedInQueryBuilder::normalizeOrganizationUrn('123456')
        );
        $this->assertSame(
            'urn:li:organization:123456',
            LinkedInQueryBuilder::normalizeOrganizationUrn('urn:li:organization:123456')
        );
        $this->assertSame(
            'urn%3Ali%3Aorganization%3A123456',
            LinkedInQueryBuilder::encodeUrn('urn:li:organization:123456')
        );
        $this->assertSame('123456', LinkedInQueryBuilder::extractNumericId('urn:li:organization:123456'));
    }

    public function testBuildsRestliTimeIntervalsWithoutDoubleEncoding(): void
    {
        $intervals = LinkedInQueryBuilder::buildTimeIntervals(1704067200000, 1706745600000, 'day');

        $this->assertSame(
            '(timeRange:(start:1704067200000,end:1706745600000),timeGranularityType:DAY)',
            $intervals
        );
    }

    public function testRejectsInvalidTimeIntervals(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LinkedInQueryBuilder::buildTimeIntervals(1706745600000, 1704067200000, 'DAY');
    }

    public function testBuildsRestliListForEncodedUrnsAndRawIds(): void
    {
        $encodedList = LinkedInQueryBuilder::buildList(['urn:li:share:111', 'urn:li:share:222'], true);
        $this->assertSame('List(urn%3Ali%3Ashare%3A111,urn%3Ali%3Ashare%3A222)', $encodedList);

        $rawList = LinkedInQueryBuilder::buildList(['111', '222'], false);
        $this->assertSame('List(111,222)', $rawList);
    }

    public function testPaginationLoopGuardStopsOnRepeatingPageToken(): void
    {
        $next = LinkedInQueryBuilder::updatePaginationQuery(
            ['count' => 10, 'pageToken' => 'tok_abc'],
            [
                'elements' => [['id' => '1']],
                'metadata' => ['nextPageToken' => 'tok_abc'],
            ],
            10
        );

        $this->assertNull($next);
    }

    public function testPaginationAdvancesOffsetAndStopsOnShortPage(): void
    {
        $fullElements = array_fill(0, 2, ['id' => 'x']);
        $next = LinkedInQueryBuilder::updatePaginationQuery(
            ['start' => 0, 'count' => 2],
            ['elements' => $fullElements, 'paging' => ['total' => 5]],
            2
        );

        $this->assertSame(['start' => 2, 'count' => 2], $next);

        // Short page terminates pagination
        $end = LinkedInQueryBuilder::updatePaginationQuery(
            ['start' => 2, 'count' => 2],
            ['elements' => [['id' => 'last']]],
            2
        );

        $this->assertNull($end);
    }
}
