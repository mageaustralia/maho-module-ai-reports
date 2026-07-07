<?php

/**
 * MageAustralia_AiReports
 *
 * @copyright  Copyright (c) 2026 Mage Australia (https://mageaustralia.com.au)
 * @license    https://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

declare(strict_types=1);

class MageAustralia_AiReports_Model_Primitive_TimeSeries implements MageAustralia_AiReports_Model_PrimitiveInterface
{
    #[\Override]
    public function getName(): string
    {
        return 'time_series';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Returns a time-series of a metric over a period at day/week/month granularity. ' .
               'Optional comparison_period produces a second series aligned bucket-by-bucket on the same axis ' .
               '(e.g. compare "last_30_days" vs "year ago" to overlay this-period and prior-period trends). ' .
               'Use for "daily revenue", "weekly orders", trends, period-over-period comparisons.';
    }

    #[\Override]
    public function getArgsSchema(): array
    {
        return [
            'type'                 => 'object',
            'required'             => ['metric', 'period', 'granularity'],
            'additionalProperties' => false,
            'properties'           => [
                'metric'            => ['type' => 'string', 'enum' => ['qty_sold', 'revenue', 'net_revenue', 'order_count', 'aov']],
                'period'            => MageAustralia_AiReports_Model_PeriodNormalizer::schema(),
                'comparison_period' => MageAustralia_AiReports_Model_PeriodNormalizer::schema(),
                'granularity'       => ['type' => 'string', 'enum' => ['day', 'week', 'month']],
                'group_by'          => ['type' => ['string', 'null'], 'enum' => ['product', 'store', null]],
                'store_ids'         => ['type' => ['array', 'null'], 'items' => ['type' => 'integer']],
                'product_ids'       => [
                    'type'        => ['array', 'null'],
                    'items'       => ['type' => 'integer'],
                    'description' => 'Optional list of product IDs to filter results to (for queries about specific products).',
                ],
                'filters'           => MageAustralia_AiReports_Model_FilterResolver::schema(),
            ],
        ];
    }

    #[\Override]
    public function getDefaultRender(): array
    {
        return ['primary' => 'line_chart'];
    }

    /**
     * Drilldown is not applicable to time_series (single-value series, not record aggregations).
     */
    #[\Override]
    public function drill(array $args, array $scopeStoreIds, array $rowKey): ?array
    {
        return null;
    }

    #[\Override]
    public function supportsDrilldown(): bool
    {
        return false;
    }

    #[\Override]
    public function execute(array $args, array $scopeStoreIds): array
    {
        $conn       = Mage::getSingleton('core/resource')->getConnection('core_read');
        $r          = Mage::getSingleton('core/resource');
        $normalizer = Mage::helper('aireports')->newPeriodNormalizer();

        $primaryPeriod = $normalizer->resolve($args['period']);
        $primaryRows   = $this->fetchPeriodRows($conn, $r, $args, $scopeStoreIds, $primaryPeriod, 'Current');
        $primaryShaped = $this->shapeRows($primaryRows);

        if (empty($args['comparison_period'])) {
            return $primaryShaped;
        }

        $comparisonPeriod = $normalizer->resolve($args['comparison_period']);

        // Guard against a degenerate comparison window: if it overlaps the
        // primary period at all, the plan is comparing a window with (mostly)
        // itself - an LLM date-arithmetic slip we have seen in the wild (same
        // year, one day off). The dominant intent behind any comparison is
        // "same window one year earlier", so auto-correct to that and log it.
        if (self::periodsOverlap($primaryPeriod, $comparisonPeriod)) {
            $comparisonPeriod = self::shiftPeriodYears($primaryPeriod, -1);
            Mage::log(
                'AiReports time_series: comparison_period overlapped the primary period - auto-corrected to primary minus 1 year (' . $comparisonPeriod['from'] . ' .. ' . $comparisonPeriod['to'] . ')',
                Mage::LOG_INFO,
                'aireports.log',
            );
        }

        $comparisonRows   = $this->fetchPeriodRows($conn, $r, $args, $scopeStoreIds, $comparisonPeriod, 'Comparison');
        $comparisonShaped = $this->shapeRows($comparisonRows);

        $aligned = $this->alignByBucketIndex($primaryShaped, $comparisonShaped, $primaryPeriod, $comparisonPeriod, (string) $args['granularity']);
        return array_merge($primaryShaped, $aligned);
    }

    /** @param array{from:string,to:string} $a @param array{from:string,to:string} $b */
    public static function periodsOverlap(array $a, array $b): bool
    {
        // Same 'Y-m-d H:i:s' format, so string comparison is chronological.
        return $b['from'] <= $a['to'] && $b['to'] >= $a['from'];
    }

    /**
     * @param array{from:string,to:string} $period
     * @return array{from:string,to:string}
     */
    public static function shiftPeriodYears(array $period, int $years): array
    {
        $shift = static function (string $date) use ($years): string {
            $sign = $years >= 0 ? '+' : '';
            return (new \DateTimeImmutable($date))->modify("{$sign}{$years} years")->format('Y-m-d H:i:s');
        };
        return ['from' => $shift($period['from']), 'to' => $shift($period['to'])];
    }

    /**
     * @param array<string, mixed> $args
     * @param int[]                $scopeStoreIds
     * @param array{from:string,to:string} $period
     * @return array<int, array<string, mixed>>
     */
    private function fetchPeriodRows(
        Maho\Db\Adapter\AdapterInterface $conn,
        Mage_Core_Model_Resource $r,
        array $args,
        array $scopeStoreIds,
        array $period,
        string $seriesLabel,
    ): array {
        $helper = Mage::helper('aireports');
        $tz     = new \DateTimeZone($helper->getStoreTimezone());
        $offset = (new \DateTime('now', $tz))->format('P'); // e.g. '+10:00'

        /** @phpstan-ignore-next-line match.unhandled */
        $bucketExpr = match ($args['granularity']) {
            'day'   => "DATE(CONVERT_TZ(o.created_at, '+00:00', '$offset'))",
            'week'  => "DATE_SUB(DATE(CONVERT_TZ(o.created_at, '+00:00', '$offset')), INTERVAL WEEKDAY(CONVERT_TZ(o.created_at, '+00:00', '$offset')) DAY)",
            'month' => "DATE_FORMAT(CONVERT_TZ(o.created_at, '+00:00', '$offset'), '%Y-%m-01')",
        };

        /** @phpstan-ignore-next-line match.unhandled */
        $valueExpr = match ($args['metric']) {
            'qty_sold'    => 'SUM(oi.qty_ordered)',
            'revenue'     => 'SUM(oi.row_total - oi.discount_amount)',
            'net_revenue' => 'SUM(o.base_total_invoiced - o.base_total_refunded)',
            'order_count' => 'COUNT(DISTINCT o.entity_id)',
            'aov'         => 'SUM(o.grand_total) / NULLIF(COUNT(DISTINCT o.entity_id), 0)',
        };

        // Item-level metrics (qty_sold, revenue) aggregate over order_item rows.
        // Order-level metrics (net_revenue, aov) would be multiplied by N items per
        // order if we joined - so we skip the join unless a product_ids filter forces it.
        $isItemLevel    = in_array($args['metric'], ['qty_sold', 'revenue'], true);
        $needsItemTable = $isItemLevel || !empty($args['product_ids']);

        $select = $conn->select();
        if ($needsItemTable) {
            $select->from(['oi' => $r->getTableName('sales/order_item')], [])
                   ->joinInner(['o' => $r->getTableName('sales/order')], 'o.entity_id = oi.order_id', []);
        } else {
            $select->from(['o' => $r->getTableName('sales/order')], []);
        }

        $select->columns([
            'date'         => new Maho\Db\Expr($bucketExpr),
            'series_label' => new Maho\Db\Expr($conn->quote($seriesLabel)),
            'value'        => new Maho\Db\Expr($valueExpr),
        ])
            ->where('o.created_at >= ?', $period['from'])
            ->where('o.created_at <= ?', $period['to'])
            ->where('o.state NOT IN (?)', ['canceled', 'closed'])
            ->group(new Maho\Db\Expr($bucketExpr))
            ->order('date ASC');

        if (!empty($scopeStoreIds)) {
            $select->where('o.store_id IN (?)', $scopeStoreIds);
        }

        if (!empty($args['product_ids'])) {
            $select->where('oi.product_id IN (?)', $args['product_ids']);
        }

        return $conn->fetchAll($select);
    }

    /**
     * Re-key comparison rows so their dates land EXACTLY on the primary period's
     * bucket dates: the k-th calendar bucket of the comparison window maps to the
     * k-th calendar bucket of the primary window. SQL emits month buckets as
     * month-starts and week buckets as Mondays, so alignment must step in the
     * same calendar units - a naive day-offset shift lands comparison months on
     * month-ENDS (primaryStart + 24 days etc.), the two series then share no
     * x values, and the chart renders each series as spikes-to-zero on the other
     * series' dates. Calendar-index stepping also survives gaps (a bucket with
     * no sales) because the index is computed from the window start, not from
     * the neighbouring rows.
     *
     * @param array<int, array<string, mixed>> $primary
     * @param array<int, array<string, mixed>> $comparison
     * @param array{from:string,to:string} $primaryPeriod
     * @param array{from:string,to:string} $comparisonPeriod
     * @return array<int, array<string, mixed>>
     */
    public function alignByBucketIndex(array $primary, array $comparison, array $primaryPeriod, array $comparisonPeriod, string $granularity = 'day'): array
    {
        if (empty($comparison)) {
            return [];
        }

        $primaryBase    = self::bucketStart(substr($primaryPeriod['from'], 0, 10), $granularity);
        $comparisonBase = self::bucketStart(substr($comparisonPeriod['from'], 0, 10), $granularity);

        $aligned = [];
        foreach ($comparison as $row) {
            $bucket = new \DateTimeImmutable(substr((string) $row['date'], 0, 10));
            $index  = self::bucketIndex($comparisonBase, $bucket, $granularity);

            $aligned[] = [
                'date'         => self::stepBuckets($primaryBase, $index, $granularity)->format('Y-m-d'),
                'series_label' => $row['series_label'],
                'value'        => $row['value'],
            ];
        }

        return $aligned;
    }

    /** First bucket date containing $date, matching the SQL bucket expressions. */
    private static function bucketStart(string $date, string $granularity): \DateTimeImmutable
    {
        $d = new \DateTimeImmutable($date);
        return match ($granularity) {
            'month' => $d->modify('first day of this month'),
            // SQL uses WEEKDAY() (Monday = 0); N is ISO-8601 (Monday = 1).
            'week'  => $d->modify('-' . ((int) $d->format('N') - 1) . ' days'),
            default => $d,
        };
    }

    /** Signed number of calendar buckets between $base and $bucket. */
    private static function bucketIndex(\DateTimeImmutable $base, \DateTimeImmutable $bucket, string $granularity): int
    {
        return match ($granularity) {
            'month' => ((int) $bucket->format('Y') - (int) $base->format('Y')) * 12
                     + ((int) $bucket->format('n') - (int) $base->format('n')),
            'week'  => intdiv((int) $base->diff($bucket)->format('%r%a'), 7),
            default => (int) $base->diff($bucket)->format('%r%a'),
        };
    }

    /** $base advanced by $index calendar buckets. */
    private static function stepBuckets(\DateTimeImmutable $base, int $index, string $granularity): \DateTimeImmutable
    {
        $sign = $index >= 0 ? '+' : '';
        return match ($granularity) {
            'month' => $base->modify("{$sign}{$index} months"),
            'week'  => $base->modify($sign . ($index * 7) . ' days'),
            default => $base->modify("{$sign}{$index} days"),
        };
    }

    /**
     * @param array<int, array<string, mixed>> $rawRows
     * @return array<int, array<string, mixed>>
     */
    public function shapeRows(array $rawRows): array
    {
        $shaped = [];
        foreach ($rawRows as $row) {
            $shaped[] = [
                'date'         => (string) $row['date'],
                'series_label' => (string) $row['series_label'],
                'value'        => (float) $row['value'],
            ];
        }
        return $shaped;
    }
}
