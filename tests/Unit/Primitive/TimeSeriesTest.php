<?php

declare(strict_types=1);

namespace MageAustralia\AiReports\Tests\Unit\Primitive;

use MageAustralia_AiReports_Model_Primitive_TimeSeries as TimeSeries;
use PHPUnit\Framework\TestCase;

final class TimeSeriesTest extends TestCase
{
    public function testNameAndDefaults(): void
    {
        $p = new TimeSeries();
        $this->assertSame('time_series', $p->getName());
        $this->assertSame(['primary' => 'line_chart'], $p->getDefaultRender());
    }

    public function testArgsSchema(): void
    {
        $schema = (new TimeSeries())->getArgsSchema();
        $this->assertContains('granularity', $schema['required']);
        $this->assertSame(['day', 'week', 'month'], $schema['properties']['granularity']['enum']);
    }

    public function testShapeRowsCastsTypes(): void
    {
        $rows = (new TimeSeries())->shapeRows([
            ['date' => '2026-04-01', 'series_label' => 'Total', 'value' => '12345.67'],
        ]);
        $this->assertSame('2026-04-01', $rows[0]['date']);
        $this->assertSame('Total', $rows[0]['series_label']);
        $this->assertSame(12345.67, $rows[0]['value']);
    }

    public function testArgsSchemaExposesProductSetFilters(): void
    {
        $schema = (new TimeSeries())->getArgsSchema();
        $this->assertArrayHasKey('filters', $schema['properties'], 'primitive must accept the filters arg');
        $this->assertArrayHasKey('brand', $schema['properties']['filters']['properties']);
        $this->assertArrayHasKey('category', $schema['properties']['filters']['properties']);
    }

    /**
     * The regression that produced the "zigzag" YOY chart: month buckets aligned
     * by DAY offset land on month-ends (primaryStart + 24 days), never coinciding
     * with the primary series' month-start buckets. Calendar-index alignment must
     * map the k-th comparison month onto the k-th primary month-start exactly.
     */
    public function testMonthComparisonBucketsLandOnPrimaryMonthStarts(): void
    {
        $ts = new TimeSeries();
        $primaryPeriod    = ['from' => '2025-07-07 00:00:00', 'to' => '2026-07-07 23:59:59'];
        $comparisonPeriod = ['from' => '2024-07-07 00:00:00', 'to' => '2025-07-07 23:59:59'];

        $primary = [
            ['date' => '2025-07-01', 'series_label' => 'Current', 'value' => 100.0],
            ['date' => '2025-08-01', 'series_label' => 'Current', 'value' => 200.0],
            ['date' => '2025-09-01', 'series_label' => 'Current', 'value' => 300.0],
        ];
        $comparison = [
            ['date' => '2024-07-01', 'series_label' => 'Comparison', 'value' => 90.0],
            ['date' => '2024-08-01', 'series_label' => 'Comparison', 'value' => 180.0],
            ['date' => '2024-09-01', 'series_label' => 'Comparison', 'value' => 270.0],
        ];

        $aligned = $ts->alignByBucketIndex($primary, $comparison, $primaryPeriod, $comparisonPeriod, 'month');

        $this->assertSame(['2025-07-01', '2025-08-01', '2025-09-01'], array_column($aligned, 'date'));
        $this->assertSame([90.0, 180.0, 270.0], array_column($aligned, 'value'));
    }

    public function testMonthAlignmentSurvivesGapBuckets(): void
    {
        $ts = new TimeSeries();
        $primaryPeriod    = ['from' => '2025-01-01 00:00:00', 'to' => '2025-06-30 23:59:59'];
        $comparisonPeriod = ['from' => '2024-01-01 00:00:00', 'to' => '2024-06-30 23:59:59'];

        // Comparison is missing Feb + Mar (no sales those months) - Apr must
        // still land on the primary's Apr, not slide into Feb's slot. Index
        // math derives from the window start, not neighbouring rows, so an
        // empty primary row set is also fine.
        $comparison = [
            ['date' => '2024-01-01', 'series_label' => 'Comparison', 'value' => 1.0],
            ['date' => '2024-04-01', 'series_label' => 'Comparison', 'value' => 4.0],
        ];

        $aligned = $ts->alignByBucketIndex([], $comparison, $primaryPeriod, $comparisonPeriod, 'month');
        $this->assertSame(['2025-01-01', '2025-04-01'], array_column($aligned, 'date'));
    }

    public function testWeekAlignmentStepsInWholeWeeks(): void
    {
        $ts = new TimeSeries();
        // Both windows start mid-week; buckets are Mondays.
        $primaryPeriod    = ['from' => '2026-01-07 00:00:00', 'to' => '2026-02-28 23:59:59'];
        $comparisonPeriod = ['from' => '2025-01-08 00:00:00', 'to' => '2025-02-28 23:59:59'];

        $comparison = [
            ['date' => '2025-01-06', 'series_label' => 'Comparison', 'value' => 1.0],
            ['date' => '2025-01-13', 'series_label' => 'Comparison', 'value' => 2.0],
        ];

        $aligned = $ts->alignByBucketIndex([], $comparison, $primaryPeriod, $comparisonPeriod, 'week');
        // Primary base Monday for 2026-01-07 (a Wednesday) is 2026-01-05.
        $this->assertSame(['2026-01-05', '2026-01-12'], array_column($aligned, 'date'));
    }

    public function testDayAlignmentShiftsByDayIndex(): void
    {
        $ts = new TimeSeries();
        $primaryPeriod    = ['from' => '2026-03-10 00:00:00', 'to' => '2026-03-20 23:59:59'];
        $comparisonPeriod = ['from' => '2025-03-10 00:00:00', 'to' => '2025-03-20 23:59:59'];

        $comparison = [
            ['date' => '2025-03-10', 'series_label' => 'Comparison', 'value' => 1.0],
            ['date' => '2025-03-15', 'series_label' => 'Comparison', 'value' => 6.0],
        ];

        $aligned = $ts->alignByBucketIndex([], $comparison, $primaryPeriod, $comparisonPeriod, 'day');
        $this->assertSame(['2026-03-10', '2026-03-15'], array_column($aligned, 'date'));
    }

    public function testPeriodsOverlapDetectsDegenerateComparison(): void
    {
        $primary = ['from' => '2025-07-07 00:00:00', 'to' => '2026-07-07 23:59:59'];

        // The in-the-wild LLM slip: same window shifted one day.
        $sameYear = ['from' => '2025-07-08 00:00:00', 'to' => '2026-07-07 23:59:59'];
        $this->assertTrue(TimeSeries::periodsOverlap($primary, $sameYear));

        $priorYear = ['from' => '2024-07-08 00:00:00', 'to' => '2025-07-06 23:59:59'];
        $this->assertFalse(TimeSeries::periodsOverlap($primary, $priorYear));
    }

    public function testShiftPeriodYears(): void
    {
        $shifted = TimeSeries::shiftPeriodYears(
            ['from' => '2025-07-07 00:00:00', 'to' => '2026-07-07 23:59:59'],
            -1,
        );
        $this->assertSame('2024-07-07 00:00:00', $shifted['from']);
        $this->assertSame('2025-07-07 23:59:59', $shifted['to']);
    }
}
