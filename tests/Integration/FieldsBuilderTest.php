<?php

declare(strict_types=1);

namespace QueryBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use Propel\Runtime\Propel;
use QueryBuilder\QueryBuilder;
use QueryBuilder\Service\DataDictionary;
use QueryBuilder\Service\FieldsBuilder;
use QueryBuilder\Tests\Support\DictionaryFactory;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The lists of values the editor offers come from the values_query of the dictionary, run against the shop
 * database. FieldsBuilder falls back to the free input on an SQL error, so a broken query shows nowhere but here.
 *
 * Prerequisites: a shop test database (bin/test-prepare) where the module is
 * activated (module:activate QueryBuilder).
 */
final class FieldsBuilderTest extends ActionIntegrationTestCase
{
    private const LOCALE = 'en_US';

    //Ten digits crossed three times list 0 to 999: a thousand rows whatever the shop holds
    private const THOUSAND_ROWS = 'SELECT hundreds.digit * 100 + tens.digit * 10 + units.digit AS value FROM %1$s hundreds CROSS JOIN %1$s tens CROSS JOIN %1$s units';
    private const DIGITS = '(SELECT 0 AS digit UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';

    protected function setUp(): void
    {
        parent::setUp();

        $module = ModuleQuery::create()->findOneByCode(QueryBuilder::getModuleCode());

        if ($module === null || (int) $module->getActivate() !== BaseModule::IS_ACTIVATED) {
            self::markTestSkipped('The QueryBuilder module is not activated in the test database.');
        }
    }

    protected function tearDown(): void
    {
        DictionaryFactory::cleanUp();

        parent::tearDown();
    }

    #[Test]
    public function everyValuesQueryOfTheDictionaryRunsAndExposesAValueColumn(): void
    {
        $listed = 0;

        foreach (DictionaryFactory::base()->getFields() as $field) {
            if ($field->valuesQuery === null) {
                continue;
            }

            $statement = Propel::getConnection()->prepare($field->valuesQuery);

            if (str_contains($field->valuesQuery, ':locale')) {
                $statement->bindValue(':locale', self::LOCALE);
            }

            $statement->execute();
            $row = $statement->fetch(\PDO::FETCH_ASSOC);

            if ($row !== false) {
                self::assertArrayHasKey('value', $row, $field->code);
            }

            ++$listed;
        }

        self::assertGreaterThan(0, $listed);
    }

    #[Test]
    public function theCategoryIdFieldListsTheCategoriesAndOffersThePickedLists(): void
    {
        $category = $this->factory->category();
        $category->setLocale(self::LOCALE)->setTitle('Garden furniture')->save();

        $field = $this->field($this->getService(FieldsBuilder::class), 'product_category_id');

        self::assertNotNull($field['values']);
        self::assertContains(
            ['name' => (string) $category->getId(), 'label' => 'Garden furniture'],
            $field['values']
        );
        self::assertSame('valuesList', $field['operators'][0]);
        self::assertContains('in', $field['operators']);
        self::assertContains('notIn', $field['operators']);
    }

    #[Test]
    public function aListOfAThousandValuesIsOfferedAndOneMoreFallsBackToTheFreeInput(): void
    {
        $thousandRows = sprintf(self::THOUSAND_ROWS, self::DIGITS);

        $fieldsBuilder = new FieldsBuilder($this->dictionaryListing([
            'thousand_values' => $thousandRows,
            'thousand_and_one_values' => $thousandRows . ' UNION ALL SELECT 1000',
        ]));

        $withinTheCap = $this->field($fieldsBuilder, 'thousand_values');

        self::assertNotNull($withinTheCap['values']);
        self::assertCount(1000, $withinTheCap['values']);
        self::assertSame('valuesList', $withinTheCap['operators'][0]);

        $beyond = $this->field($fieldsBuilder, 'thousand_and_one_values');

        self::assertNull($beyond['values']);
        self::assertNotContains('valuesList', $beyond['operators']);
    }

    /** @param array<string, string> $valuesQueries field code => values_query */
    private function dictionaryListing(array $valuesQueries): DataDictionary
    {
        $yaml = "fields:\n";

        foreach ($valuesQueries as $code => $valuesQuery) {
            $yaml .= sprintf(
                "    %s:\n        label: \"%s\"\n        field: product.ref\n        values_query: \"%s\"\n",
                $code,
                $code,
                $valuesQuery
            );
        }

        return DictionaryFactory::withOverrides($yaml);
    }

    /** @return array{name: string, values: ?list<array{name: string, label: string}>, operators: list<string>} */
    private function field(FieldsBuilder $fieldsBuilder, string $code): array
    {
        foreach ($fieldsBuilder->buildForContext(null, self::LOCALE) as $field) {
            if ($field['name'] === $code) {
                return $field;
            }
        }

        self::fail(sprintf('The field "%s" is not offered by the editor.', $code));
    }
}
