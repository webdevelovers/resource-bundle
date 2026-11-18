<?php

declare(strict_types=1);

namespace WebDevelovers\ResourceBundle\Tests\Index\Definition\Filter;

use PHPUnit\Framework\TestCase;
use WebDevelovers\ResourceBundle\Index\Definition\Filter\BooleanFilter;
use WebDevelovers\ResourceBundle\Index\Definition\Filter\DateRangeFilter;
use WebDevelovers\ResourceBundle\Index\Definition\Filter\DatetimeRangeFilter;
use WebDevelovers\ResourceBundle\Index\Definition\Filter\EntityFilter;
use WebDevelovers\ResourceBundle\Index\Definition\Filter\PredefinedFilter;
use WebDevelovers\ResourceBundle\Index\Definition\Filter\TextFilter;

final class PredefinedFilterTest extends TestCase
{
    public function testTextFilterBuildsExpectedDefinition(): void
    {
        $filter = new TextFilter(
            name: 'name',
            label: 'Nome',
            field: 'productName',
        );

        self::assertSame('name', $filter->getName());
        self::assertSame('text', $filter->getType());
        self::assertSame('Nome', $filter->getLabel());
        self::assertSame([
            'field' => 'productName',
            'case_insensitive' => true,
        ], $filter->getOptions());
    }

    public function testBooleanAndDateRangeFiltersDefaultFieldToName(): void
    {
        $booleanFilter = new BooleanFilter('synchronized', 'Sincronizzato');
        $dateRangeFilter = new DateRangeFilter('createdAt', 'Creato il');

        self::assertSame('boolean', $booleanFilter->getType());
        self::assertSame([
            'field' => 'synchronized',
        ], $booleanFilter->getOptions());

        self::assertSame('date_range', $dateRangeFilter->getType());
        self::assertSame([
            'field' => 'createdAt',
            'inclusive_from' => true,
            'inclusive_to' => true,
        ], $dateRangeFilter->getOptions());
    }

    public function testDatetimeRangeFilterBuildsExpectedDefinitionAndSupportsExclusiveBounds(): void
    {
        $filter = new DatetimeRangeFilter(
            name: 'publishedAt',
            label: 'Pubblicato il',
            field: 'publicationDate',
            inclusiveFrom: false,
            inclusiveTo: false,
        );

        self::assertSame('publishedAt', $filter->getName());
        self::assertSame('datetime_range', $filter->getType());
        self::assertSame('Pubblicato il', $filter->getLabel());
        self::assertSame([
            'field' => 'publicationDate',
            'inclusive_from' => false,
            'inclusive_to' => false,
        ], $filter->getOptions());
    }

    public function testEntityFilterMergesOptionsWithDefaults(): void
    {
        $filter = new EntityFilter(
            name: 'category',
            target: DummyCategory::class,
            label: 'Categoria',
            field: 'category',
            multiple: true,
            options: [
                'search_property' => 'name',
                'label_property' => 'name',
            ],
        );

        self::assertSame('entity', $filter->getType());
        self::assertSame([
            'field' => 'category',
            'target' => DummyCategory::class,
            'multiple' => true,
            'search_property' => 'name',
            'label_property' => 'name',
        ], $filter->getOptions());
    }

    public function testPredefinedFilterBuildsExpectedDefinition(): void
    {
        $filter = new PredefinedFilter(
            name: 'expiredFor2025',
            criteria: [
                ['field' => 'expired', 'operator' => 'equals', 'value' => true],
                ['field' => 'lastMembershipFeePeriod.labelYear', 'operator' => 'equals', 'value' => 2025],
            ],
            label: 'Scaduti per 2025',
        );

        self::assertSame('expiredFor2025', $filter->getName());
        self::assertSame('predefined', $filter->getType());
        self::assertSame('Scaduti per 2025', $filter->getLabel());
        self::assertSame([
            'criteria' => [
                ['field' => 'expired', 'operator' => 'equals', 'value' => true],
                ['field' => 'lastMembershipFeePeriod.labelYear', 'operator' => 'equals', 'value' => 2025],
            ],
        ], $filter->getOptions());
    }
}

final class DummyCategory
{
}
