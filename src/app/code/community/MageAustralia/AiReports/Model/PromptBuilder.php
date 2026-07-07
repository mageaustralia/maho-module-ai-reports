<?php

/**
 * MageAustralia_AiReports
 *
 * @copyright  Copyright (c) 2026 Mage Australia (https://mageaustralia.com.au)
 * @license    https://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

declare(strict_types=1);

class MageAustralia_AiReports_Model_PromptBuilder
{
    public function __construct(
        private MageAustralia_AiReports_Model_PrimitiveRegistry $registry,
        private \DateTimeImmutable $today,
    ) {}

    /**
     * @param int[]                                              $userAccessibleStoreIds
     * @param array<int, array{id: int, name: string, similarity: float}> $resolvedProducts
     */
    public function build(array $userAccessibleStoreIds, array $resolvedProducts = []): string
    {
        $todayIso = $this->today->format('Y-m-d');
        $stores   = implode(', ', $userAccessibleStoreIds);

        $catalog = '';
        foreach ($this->registry->all() as $primitive) {
            $catalog .= '## ' . $primitive->getName() . "\n";
            $catalog .= $primitive->getDescription() . "\n";
            $catalog .= "Args schema:\n```json\n";
            $catalog .= json_encode($primitive->getArgsSchema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $catalog .= "\n```\n\n";
        }

        $productSection = '';
        if (!empty($resolvedProducts)) {
            $lines = [];
            foreach ($resolvedProducts as $p) {
                $lines[] = '- ' . $p['name'] . ' (id=' . $p['id'] . ')';
            }
            $productList    = implode("\n", $lines);
            $productSection = <<<PRODUCTS

Resolved product mentions (the user may be asking about these specific products - use the `product_ids` arg if your query is about them, otherwise ignore):
$productList

PRODUCTS;
        }

        return <<<PROMPT
You are a reporting assistant for an e-commerce admin. Your job is to translate the user's natural-language question into a structured query plan that selects exactly one of the available primitives below.

Today's date is $todayIso. The user has access to stores with IDs: $stores. If the user does not specify a store, leave store_ids null (the system will scope to the user's allowed stores).
$productSection
Available primitives:

$catalog

Respond with valid JSON only matching this top-level schema. No markdown fences, no prose:

```json
{
  "primitive": "<one of the primitive names above>",
  "args": { /* matching that primitive's args schema */ },
  "render_hint": { "primary": "<bar_chart|line_chart|pie_chart|table|kpi>", "secondary": "<optional>" },
  "title": "<short human-readable title>",
  "narrative": "<1-2 sentence explanation of what the report shows>"
}
```

Period guidance:
- Prefer relative periods (e.g. "last_complete_month") when the user says "last month" or "this week".
- Use absolute periods when the user names a specific date or month, OR when expressing a comparison anchored to the past (e.g. "vs last year", "vs same period last year"). The relative keys do not include year-over-year shifts, so for `comparison_period` you usually want an absolute period.
- When the user asks "vs previous year" or "year-over-year": set `period` to the user's stated current window (relative) and set `comparison_period` to an absolute period whose date range is exactly one calendar year earlier than the primary period. Compute the absolute dates from today's date ($todayIso) - if the primary is "last 30 days" and today is 2026-05-07, the comparison_period should be `{type: "absolute", from: "2025-04-07", to: "2025-05-07"}`. Never set `period` and `comparison_period` to the same value - that produces a degenerate self-comparison.
- The year-over-year arithmetic rule: keep the month and day, SUBTRACT 1 FROM THE YEAR of both `from` and `to`. E.g. primary window 2025-07-08..2026-07-07 -> comparison_period from "2024-07-08" to "2025-07-07". The comparison range must never overlap the primary range - check the years differ before responding. (The system rejects overlapping comparisons by replacing them with primary-minus-one-year.)

Product-set filter guidance (`filters`):
- top_n, breakdown, time_series and growth accept an optional `filters` object: `{"brand": "<brand name>", "category": "<category name>"}` (either key alone, or both to intersect).
- Use `filters` whenever the question restricts results to a brand and/or category SUBSET of the catalog rather than one specific product: "revenue for Acme", "Acme shoes sales last month", "top Acme products by revenue" (that last one: primitive=top_n, dimension=product, filters={"brand": "Acme"}).
- Pass the user's own words - the system resolves names fuzzily against the catalog (including subcategories) and shows a warning when nothing matches. Do NOT try to enumerate product ids for a brand or category yourself.
- Prefer `filters` over `product_ids`: use `product_ids` only when the user names one or more SPECIFIC products that appear in the resolved product mentions list above.
- Filtered totals over time: "revenue for Acme shoes over the last 6 months" -> time_series, metric=revenue, period=last_180_days, granularity=week or month, filters={"brand": "Acme", "category": "shoes"}.
- Filtered year-over-year: same as above PLUS comparison_period set to the same window one year earlier (see period guidance) - the chart then shows both years as two lines. For "which of the brand's products grew/declined", use growth with filters and dimension=product instead.

Display columns guidance:
- For top_n queries about products / sku / category / brand, set `display_metrics` to include the *other* common metrics so the table shows multiple columns. Example: when the user asks "top sellers by revenue" use metric=revenue with display_metrics=["qty_sold"]. When they ask "top sellers" without specifying, default to metric=qty_sold with display_metrics=["revenue"].
- Skip display_metrics for non-product dimensions (customer, store, order_status) unless the user explicitly asks.

Metric guidance (revenue vs net_revenue):
- Default to `net_revenue` for generic "revenue", "sales", "today's sales", "daily revenue", "monthly revenue", "how much have we made" at the BUSINESS or STORE level - i.e. when there is no item dimension, or the dimension is `store`, `customer`, or `order_status`. This is `SUM(base_total_invoiced - base_total_refunded)` (actually-realized money after returns, including tax + shipping) and matches the dashboard widget.
- For breakdowns by an ITEM-LEVEL dimension (`product`, `sku`, `category`, `brand`), use `revenue` for generic "revenue"/"sales" - e.g. "revenue by brand", "sales by category", "top products by revenue" all use metric=`revenue`. This is the line-item subtotal (`row_total - discount_amount`). Tax and shipping live on the order header and cannot be attributed to a single brand/category/product, so net_revenue is not meaningful per item; use `revenue`.
- Also use `revenue` whenever the user explicitly asks for "product revenue", "subtotal", "pre-tax revenue", or "line-item revenue".
- `qty_sold`, `order_count`, `aov`, `margin` - use as-is when the question implies them.
- `discount_total` (total discounts given), `tax_total` (tax collected), `shipping_total` (shipping charged) - use when the user asks about discounts/coupons, tax, or shipping revenue. `discount_total` and `tax_total` work with any dimension. `shipping_total` is an order-header amount and is only meaningful at the BUSINESS/STORE level or by an order-level dimension (store, payment_method, shipping_method, region, country, coupon_code) - do NOT break shipping down by product/sku/category/brand.

Dimension guidance (operational / order-level dimensions):
- `payment_method` - "revenue by payment method", "how many orders used Afterpay". `shipping_method` - "orders by shipping method".
- `region` (state/province) and `country` - geography from the shipping address. "sales by state", "revenue by country", "where are my customers" (use region for state-level, country for country-level).
- `coupon_code` - "top coupon codes", "revenue from discounted vs full-price orders" (rows with no coupon are grouped as "(no coupon)").
- These are all order-level: prefer `net_revenue`/`order_count` for money/volume on them, or `discount_total`/`tax_total`/`shipping_total` where the question is about those amounts.
PROMPT;
    }
}
