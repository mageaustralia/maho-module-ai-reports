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
        $comparisonRows   = $this->fetchPeriodRows($conn, $r, $args, $scopeStoreIds, $comparisonPeriod, 'Comparison');
        $comparisonShaped = $this->shapeRows($comparisonRows);

        $aligned = $this->alignByBucketIndex($primaryShaped, $comparisonShaped, $primaryPeriod, $comparisonPeriod);
        return array_merge($primaryShaped, $aligned);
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
     * Re-key comparison rows so their dates align with the primary period's x-axis.
     * Each comparison bucket gets the date offset (from comparison_period start) and is
     * mapped to the corresponding date in the primary period. This way both series share
     * one x-axis on the chart instead of producing a wide gappy axis.
     *
     * @param array<int, array<string, mixed>> $primary
     * @param array<int, array<string, mixed>> $comparison
     * @param array{from:string,to:string} $primaryPeriod
     * @param array{from:string,to:string} $comparisonPeriod
     * @return array<int, array<string, mixed>>
     */
    public function alignByBucketIndex(array $primary, array $comparison, array $primaryPeriod, array $comparisonPeriod): array
    {
        if (empty($comparison)) {
            return [];
        }

        $primaryStart    = new \DateTimeImmutable(substr($primaryPeriod['from'], 0, 10));
        $comparisonStart = new \DateTimeImmutable(substr($comparisonPeriod['from'], 0, 10));

        $primaryDates = [];
        foreach ($primary as $row) {
            $primaryDates[$row['date']] = true;
        }

        $aligned = [];
        foreach ($comparison as $row) {
            $compareDate    = new \DateTimeImmutable($row['date']);
            $offsetDays     = (int) $compareDate->diff($comparisonStart)->format('%r%a');
            $offsetDaysAbs  = abs($offsetDays);
            $alignedDateObj = $primaryStart->modify("+$offsetDaysAbs days");
            $alignedDate    = $alignedDateObj->format('Y-m-d');

            $aligned[] = [
                'date'         => $alignedDate,
                'series_label' => $row['series_label'],
                'value'        => $row['value'],
            ];
        }

        return $aligned;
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
