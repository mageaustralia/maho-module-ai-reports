<?php

/**
 * MageAustralia_AiReports
 *
 * @copyright  Copyright (c) 2026 Mage Australia (https://mageaustralia.com.au)
 * @license    https://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

declare(strict_types=1);

/**
 * Resolves a plan's declarative `filters` object ({brand, category}) into a
 * concrete product-ID set at execution time, feeding the primitives' existing
 * `product_ids` mechanism. Resolution is deliberately re-done on every run so
 * saved/scheduled reports always reflect the current catalog.
 *
 * Matching is staged per term: exact (case-insensitive) first, then substring,
 * then substring of the singularised term (trailing "s" stripped) - so a user's
 * "gadgets" still finds categories named "Gadgets" or "Gadget Bags". Categories
 * include all descendants of every match.
 *
 * A filter that matches nothing is a hard stop for the caller (see apply()):
 * the report must return an explicit "nothing matched" warning, never a
 * silently-unfiltered result.
 */
class MageAustralia_AiReports_Model_FilterResolver
{
    /** Sanity cap on the resolved product set (a brand rarely exceeds a few thousand). */
    public const MAX_PRODUCTS = 50000;

    /**
     * JSON-schema fragment for the `filters` arg, shared by every primitive
     * that supports product-set filtering (single definition, one behaviour).
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type'                 => ['object', 'null'],
            'additionalProperties' => false,
            'properties'           => [
                'brand' => [
                    'type'        => ['string', 'null'],
                    'description' => 'Brand name as the user said it; resolved fuzzily against the configured brand attribute.',
                ],
                'category' => [
                    'type'        => ['string', 'null'],
                    'description' => 'Category name as the user said it; resolved fuzzily and expanded to all subcategories.',
                ],
            ],
            'description' => 'Restrict results to the products of a brand and/or category (both keys = intersection). Prefer this over product_ids whenever the user asks about a brand or category subset rather than one specific product.',
        ];
    }

    /**
     * Resolve filters and merge the outcome into a primitive args array.
     *
     * @param array<string, mixed> $args primitive args, possibly carrying `filters` and/or `product_ids`
     * @return array{args: array<string, mixed>, meta: ?array{label: string, product_count: int, warning: ?string}, empty: bool}
     *         args:  input args with `product_ids` set to the resolved set (intersected
     *                with any explicit product_ids already present)
     *         meta:  banner info for the render envelope (null when no filters given)
     *         empty: true when a filter matched nothing (caller must short-circuit
     *                to an empty result + warning, NOT run unfiltered)
     */
    public function apply(array $args): array
    {
        $filters  = is_array($args['filters'] ?? null) ? $args['filters'] : [];
        $brand    = trim((string) ($filters['brand'] ?? ''));
        $category = trim((string) ($filters['category'] ?? ''));

        if ($brand === '' && $category === '') {
            return ['args' => $args, 'meta' => null, 'empty' => false];
        }

        $labelParts = [];
        $sets       = [];
        $warnings   = [];

        if ($brand !== '') {
            $res = $this->resolveBrandProductIds($brand);
            if (($res['reason'] ?? '') === 'no_brand_attribute') {
                $warnings[] = 'No brand attribute is configured or detected (System > Configuration > Maho AI: Reports), so the brand filter "' . $brand . '" cannot be applied.';
            } elseif (empty($res['ids'])) {
                $warnings[] = 'No catalog products matched brand "' . $brand . '".';
            } else {
                $sets[]       = $res['ids'];
                $labelParts[] = 'Brand: ' . $this->describeMatch($brand, $res['matched']);
            }
            if (!empty($warnings)) {
                return $this->emptyOutcome($args, $labelParts, $warnings);
            }
        }

        if ($category !== '') {
            $res = $this->resolveCategoryProductIds($category);
            if (empty($res['ids'])) {
                $warnings[] = 'No catalog products matched category "' . $category . '".';
                return $this->emptyOutcome($args, $labelParts, $warnings);
            }
            $sets[]       = $res['ids'];
            $labelParts[] = 'Category: ' . $this->describeMatch($category, $res['matched']);
        }

        $ids = self::intersectSets($sets);
        if (empty($ids)) {
            $warnings[] = 'No products carry both brand "' . $brand . '" and category "' . $category . '" - the two filters do not intersect.';
            return $this->emptyOutcome($args, $labelParts, $warnings);
        }

        // Intersect with any explicit product_ids the plan already carried.
        if (!empty($args['product_ids'])) {
            $ids = array_values(array_intersect(array_map('intval', $args['product_ids']), $ids));
            if (empty($ids)) {
                $warnings[] = 'The specific products in this report do not match the requested filters.';
                return $this->emptyOutcome($args, $labelParts, $warnings);
            }
        }

        $args['product_ids'] = $ids;

        return [
            'args'  => $args,
            'meta'  => [
                'label'         => implode(' / ', $labelParts),
                'product_count' => count($ids),
                'warning'       => null,
            ],
            'empty' => false,
        ];
    }

    /**
     * Products carrying the given brand (matched against the configured brand
     * attribute - option labels for select attributes, raw values for text).
     *
     * @return array{ids: int[], matched: string[], reason?: string}
     */
    protected function resolveBrandProductIds(string $term): array
    {
        $attr = Mage::helper('aireports')->getBrandAttribute();
        if ($attr === null) {
            return ['ids' => [], 'matched' => [], 'reason' => 'no_brand_attribute'];
        }

        $conn       = Mage::getSingleton('core/resource')->getConnection('core_read');
        $r          = Mage::getSingleton('core/resource');
        $valueTable = $r->getTableName('catalog/product') . '_' . $attr['backend_type'];
        $isOption   = $attr['backend_type'] === 'int'
            && in_array($attr['frontend_input'], ['select', 'multiselect'], true);

        if ($isOption) {
            // Stage-match the option LABEL, then collect products carrying the option id(s).
            $options = [];
            foreach (self::matchStages($term) as [$op, $needle]) {
                $select = $conn->select()
                    ->from(['eaov' => $r->getTableName('eav/attribute_option_value')], ['option_id', 'value'])
                    ->joinInner(
                        ['eao' => $r->getTableName('eav/attribute_option')],
                        'eao.option_id = eaov.option_id',
                        [],
                    )
                    ->where('eao.attribute_id = ?', (int) $attr['id'])
                    ->where('eaov.store_id = ?', 0);
                $op === 'eq'
                    ? $select->where('LOWER(eaov.value) = ?', $needle)
                    : $select->where('eaov.value LIKE ?', '%' . $needle . '%');
                $options = $conn->fetchAll($select);
                if (!empty($options)) {
                    break;
                }
            }
            if (empty($options)) {
                return ['ids' => [], 'matched' => []];
            }

            $optionIds = array_map(static fn(array $o): int => (int) $o['option_id'], $options);
            $matched   = array_values(array_unique(array_map(static fn(array $o): string => (string) $o['value'], $options)));

            $select = $conn->select()
                ->from($valueTable, ['entity_id'])
                ->where('attribute_id = ?', (int) $attr['id'])
                ->where('store_id = ?', 0)
                ->where('value IN (?)', $optionIds)
                ->limit(self::MAX_PRODUCTS);

            return ['ids' => $this->fetchIntColumn($conn, $select, 'entity_id'), 'matched' => $matched];
        }

        // Text/varchar brand attribute - stage-match the stored value directly.
        foreach (self::matchStages($term) as [$op, $needle]) {
            $select = $conn->select()
                ->from($valueTable, ['entity_id', 'value'])
                ->where('attribute_id = ?', (int) $attr['id'])
                ->where('store_id = ?', 0)
                ->limit(self::MAX_PRODUCTS);
            $op === 'eq'
                ? $select->where('LOWER(value) = ?', $needle)
                : $select->where('value LIKE ?', '%' . $needle . '%');
            $rows = $conn->fetchAll($select);
            if (!empty($rows)) {
                $ids     = array_map(static fn(array $row): int => (int) $row['entity_id'], $rows);
                $matched = array_slice(array_values(array_unique(array_map(static fn(array $row): string => (string) $row['value'], $rows))), 0, 5);
                return ['ids' => array_values(array_unique($ids)), 'matched' => $matched];
            }
        }

        return ['ids' => [], 'matched' => []];
    }

    /**
     * Products in any category whose (default-store) name matches the term,
     * INCLUDING all descendant categories of every match - "accessories"
     * covers its whole subtree, matching how merchants read category totals.
     *
     * @return array{ids: int[], matched: string[]}
     */
    protected function resolveCategoryProductIds(string $term): array
    {
        $conn       = Mage::getSingleton('core/resource')->getConnection('core_read');
        $r          = Mage::getSingleton('core/resource');
        $nameAttrId = (int) Mage::getSingleton('eav/config')
            ->getAttribute('catalog_category', 'name')->getId();
        $catTable     = $r->getTableName('catalog/category');
        $varcharTable = $catTable . '_varchar';

        $matches = [];
        foreach (self::matchStages($term) as [$op, $needle]) {
            $select = $conn->select()
                ->from(['cce' => $catTable], ['entity_id', 'path'])
                ->joinInner(
                    ['ccev' => $varcharTable],
                    "ccev.entity_id = cce.entity_id AND ccev.store_id = 0 AND ccev.attribute_id = {$nameAttrId}",
                    ['name' => 'value'],
                )
                ->where('cce.level > ?', 1);
            $op === 'eq'
                ? $select->where('LOWER(ccev.value) = ?', $needle)
                : $select->where('ccev.value LIKE ?', '%' . $needle . '%');
            $matches = $conn->fetchAll($select);
            if (!empty($matches)) {
                break;
            }
        }
        if (empty($matches)) {
            return ['ids' => [], 'matched' => []];
        }

        $categoryIds = array_map(static fn(array $m): int => (int) $m['entity_id'], $matches);
        $matched     = array_values(array_unique(array_map(static fn(array $m): string => (string) $m['name'], $matches)));

        // Expand to descendants: any category whose path sits under a match.
        $descSelect = $conn->select()->from($catTable, ['entity_id']);
        $conditions = [];
        foreach ($matches as $m) {
            $conditions[] = $conn->quoteInto('path LIKE ?', $m['path'] . '/%');
        }
        $descSelect->where(implode(' OR ', $conditions));
        $categoryIds = array_values(array_unique(array_merge(
            $categoryIds,
            $this->fetchIntColumn($conn, $descSelect, 'entity_id'),
        )));

        $select = $conn->select()
            ->from($r->getTableName('catalog/category_product'), ['product_id'])
            ->where('category_id IN (?)', $categoryIds)
            ->distinct()
            ->limit(self::MAX_PRODUCTS);

        return ['ids' => $this->fetchIntColumn($conn, $select, 'product_id'), 'matched' => $matched];
    }

    /**
     * Match stages tried in order until one hits: exact (case-insensitive),
     * substring, substring of the singularised term. LIKE wildcards in the
     * user's term are escaped - the term is data, never a pattern.
     *
     * @return array<int, array{0: 'eq'|'like', 1: string}>
     */
    public static function matchStages(string $term): array
    {
        $lower   = mb_strtolower(trim($term));
        $escaped = addcslashes($lower, '%_\\');
        $stages  = [['eq', $lower], ['like', $escaped]];
        if (mb_strlen($lower) > 3 && str_ends_with($lower, 's')) {
            $stages[] = ['like', addcslashes(mb_substr($lower, 0, -1), '%_\\')];
        }
        return $stages;
    }

    /**
     * Intersection of one or more ID sets (a single set passes through).
     *
     * @param array<int, int[]> $sets
     * @return int[]
     */
    public static function intersectSets(array $sets): array
    {
        if (empty($sets)) {
            return [];
        }
        $result = array_shift($sets);
        foreach ($sets as $set) {
            $result = array_intersect($result, $set);
        }
        return array_values(array_map('intval', $result));
    }

    /** "term" resolved verbatim shows as-is; a fuzzy match shows what it hit. */
    private function describeMatch(string $term, array $matched): string
    {
        if (count($matched) === 1 && mb_strtolower($matched[0]) === mb_strtolower($term)) {
            return $matched[0];
        }
        $shown = array_slice($matched, 0, 3);
        $label = implode(', ', $shown);
        if (count($matched) > 3) {
            $label .= sprintf(' (+%d more)', count($matched) - 3);
        }
        return sprintf('"%s" > %s', $term, $label);
    }

    /**
     * @return array{args: array<string, mixed>, meta: array{label: string, product_count: int, warning: string}, empty: true}
     */
    private function emptyOutcome(array $args, array $labelParts, array $warnings): array
    {
        return [
            'args'  => $args,
            'meta'  => [
                'label'         => implode(' / ', $labelParts),
                'product_count' => 0,
                'warning'       => implode(' ', $warnings),
            ],
            'empty' => true,
        ];
    }

    /** @return int[] */
    private function fetchIntColumn(mixed $conn, mixed $select, string $column): array
    {
        $ids = [];
        foreach ($conn->fetchAll($select) as $row) {
            $ids[] = (int) $row[$column];
        }
        return array_values(array_unique($ids));
    }
}
