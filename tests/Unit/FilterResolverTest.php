<?php

declare(strict_types=1);

namespace MageAustralia\AiReports\Tests\Unit;

use MageAustralia_AiReports_Model_FilterResolver as FilterResolver;
use PHPUnit\Framework\TestCase;

/**
 * Fixture resolver: overrides the two DB-facing lookups so apply()'s
 * combination logic (intersection, unmatched handling, meta building) can be
 * exercised without a database. Catalog fixture:
 *   brand "Acme"  -> products 1, 2, 3
 *   brand "Umbra" -> products 7, 8
 *   category "Shoes" -> products 2, 3, 9
 *   category "Hats"  -> products 40
 */
final class FixtureFilterResolver extends FilterResolver
{
    protected function resolveBrandProductIds(string $term): array
    {
        $t = mb_strtolower($term);
        if ($t === 'nobrandattr') {
            return ['ids' => [], 'matched' => [], 'reason' => 'no_brand_attribute'];
        }
        if ($t === 'acme') {
            return ['ids' => [1, 2, 3], 'matched' => ['Acme']];
        }
        if ($t === 'umbra') {
            return ['ids' => [7, 8], 'matched' => ['Umbra']];
        }
        return ['ids' => [], 'matched' => []];
    }

    protected function resolveCategoryProductIds(string $term): array
    {
        $t = mb_strtolower($term);
        if (str_contains($t, 'shoe')) {
            return ['ids' => [2, 3, 9], 'matched' => ['Shoes']];
        }
        if ($t === 'hats') {
            return ['ids' => [40], 'matched' => ['Hats']];
        }
        return ['ids' => [], 'matched' => []];
    }
}

final class FilterResolverTest extends TestCase
{
    private FixtureFilterResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new FixtureFilterResolver();
    }

    public function testNoFiltersPassesArgsThroughUntouched(): void
    {
        $args = ['metric' => 'revenue', 'period' => ['type' => 'relative', 'value' => 'last_30_days']];
        $out  = $this->resolver->apply($args);

        $this->assertFalse($out['empty']);
        $this->assertNull($out['meta']);
        $this->assertSame($args, $out['args']);
    }

    public function testEmptyFilterValuesAreIgnored(): void
    {
        $out = $this->resolver->apply(['filters' => ['brand' => '', 'category' => null]]);
        $this->assertFalse($out['empty']);
        $this->assertNull($out['meta']);
    }

    public function testBrandOnlyResolvesToItsProducts(): void
    {
        $out = $this->resolver->apply(['filters' => ['brand' => 'Acme']]);

        $this->assertFalse($out['empty']);
        $this->assertSame([1, 2, 3], $out['args']['product_ids']);
        $this->assertSame(3, $out['meta']['product_count']);
        $this->assertStringContainsString('Brand: Acme', $out['meta']['label']);
        $this->assertNull($out['meta']['warning']);
    }

    public function testCategoryOnlyResolvesToItsProducts(): void
    {
        $out = $this->resolver->apply(['filters' => ['category' => 'Shoes']]);

        $this->assertFalse($out['empty']);
        $this->assertSame([2, 3, 9], $out['args']['product_ids']);
        $this->assertStringContainsString('Category: Shoes', $out['meta']['label']);
    }

    public function testBrandAndCategoryIntersect(): void
    {
        $out = $this->resolver->apply(['filters' => ['brand' => 'Acme', 'category' => 'Shoes']]);

        $this->assertFalse($out['empty']);
        // Acme {1,2,3} ∩ Shoes {2,3,9} = {2,3}
        $this->assertSame([2, 3], $out['args']['product_ids']);
        $this->assertSame(2, $out['meta']['product_count']);
        $this->assertStringContainsString('Brand:', $out['meta']['label']);
        $this->assertStringContainsString('Category:', $out['meta']['label']);
    }

    public function testDisjointBrandAndCategoryIsEmptyWithWarning(): void
    {
        // Umbra {7,8} ∩ Hats {40} = {}
        $out = $this->resolver->apply(['filters' => ['brand' => 'Umbra', 'category' => 'Hats']]);

        $this->assertTrue($out['empty']);
        $this->assertSame(0, $out['meta']['product_count']);
        $this->assertStringContainsString('do not intersect', $out['meta']['warning']);
    }

    public function testUnmatchedBrandIsEmptyWithWarningNeverUnfiltered(): void
    {
        $out = $this->resolver->apply(['filters' => ['brand' => 'NoSuchBrand']]);

        $this->assertTrue($out['empty']);
        $this->assertStringContainsString('No catalog products matched brand', $out['meta']['warning']);
        // args must NOT have been silently stripped of the filter intent
        $this->assertArrayNotHasKey('product_ids', $out['args']);
    }

    public function testMissingBrandAttributeProducesActionableWarning(): void
    {
        $out = $this->resolver->apply(['filters' => ['brand' => 'nobrandattr']]);

        $this->assertTrue($out['empty']);
        $this->assertStringContainsString('No brand attribute is configured', $out['meta']['warning']);
    }

    public function testExplicitProductIdsIntersectWithResolvedSet(): void
    {
        $out = $this->resolver->apply(['filters' => ['brand' => 'Acme'], 'product_ids' => [2, 99]]);

        $this->assertFalse($out['empty']);
        $this->assertSame([2], $out['args']['product_ids']);
    }

    public function testExplicitProductIdsDisjointFromResolvedSetIsEmpty(): void
    {
        $out = $this->resolver->apply(['filters' => ['brand' => 'Acme'], 'product_ids' => [99]]);

        $this->assertTrue($out['empty']);
        $this->assertStringContainsString('do not match', $out['meta']['warning']);
    }

    public function testMatchStagesEscapeLikeWildcardsAndSingularise(): void
    {
        $stages = FilterResolver::matchStages('Gadgets');
        $this->assertSame(['eq', 'gadgets'], $stages[0]);
        $this->assertSame(['like', 'gadgets'], $stages[1]);
        $this->assertSame(['like', 'gadget'], $stages[2]); // singularised fallback

        // wildcards in the term are data, not pattern
        $stages = FilterResolver::matchStages('50%_off');
        $this->assertSame(['like', '50\\%\\_off'], $stages[1]);

        // short terms don't singularise ("gas" stays whole)
        $this->assertCount(2, FilterResolver::matchStages('gas'));
    }

    public function testIntersectSets(): void
    {
        $this->assertSame([], FilterResolver::intersectSets([]));
        $this->assertSame([1, 2], FilterResolver::intersectSets([[1, 2]]));
        $this->assertSame([2], FilterResolver::intersectSets([[1, 2], [2, 3]]));
        $this->assertSame([], FilterResolver::intersectSets([[1], [2]]));
    }

    public function testSchemaShape(): void
    {
        $schema = FilterResolver::schema();
        $this->assertSame(['object', 'null'], $schema['type']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertArrayHasKey('brand', $schema['properties']);
        $this->assertArrayHasKey('category', $schema['properties']);
    }
}
