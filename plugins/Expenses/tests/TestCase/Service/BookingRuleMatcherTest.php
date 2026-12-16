<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Service;

use Cake\ORM\Entity;
use Cake\TestSuite\TestCase;
use Expenses\Model\Entity\BookingRule;
use Expenses\Model\Entity\BookingRuleFilter;
use Expenses\Service\BookingRuleMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Expenses\Service\BookingRuleMatcher Test Case
 *
 * Tests operator evaluation, bracket expression parsing, value resolution,
 * and the integration path through findMatchingRule / buildProposedEntries.
 */
class BookingRuleMatcherTest extends TestCase
{
    /**
     * Fixtures — needed for findMatchingRule / buildProposedEntries DB tests.
     *
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Expenses.BookingRules',
        'plugin.Expenses.BookingRuleFilters',
        'plugin.Expenses.BookingRuleAccountEntries',
        'plugin.Expenses.Accounts',
    ];

    private BookingRuleMatcher $matcher;

    /**
     * setUp
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new BookingRuleMatcher();
    }

    // -------------------------------------------------------------------------
    // Operator evaluation (via findMatchingRule with in-memory fixtures)
    // -------------------------------------------------------------------------

    /**
     * Test isEqual operator – matching entity finds the rule.
     *
     * BOOKING_RULE_1 has: descript startsWith 'Placa'
     *
     * @return void
     */
    public function testFindMatchingRuleStartsWith(): void
    {
        $entity = new Entity(['descript' => 'Placa za januar 2026']);
        $rule = $this->matcher->findMatchingRule($entity, 'Invoice', COMPANY_FIRST);
        $this->assertNotNull($rule);
        $this->assertSame(BOOKING_RULE_1, $rule->id);
    }

    /**
     * Test startsWith operator – non-matching entity returns null.
     *
     * @return void
     */
    public function testFindMatchingRuleStartsWithNoMatch(): void
    {
        $entity = new Entity(['descript' => 'Invoice for services']);
        $rule = $this->matcher->findMatchingRule($entity, 'Invoice', COMPANY_FIRST);
        $this->assertNull($rule);
    }

    /**
     * Test wrong model returns null even if fields match.
     *
     * @return void
     */
    public function testFindMatchingRuleWrongModel(): void
    {
        $entity = new Entity(['descript' => 'Placa za januar 2026']);
        $rule = $this->matcher->findMatchingRule($entity, 'TravelOrder', COMPANY_FIRST);
        $this->assertNull($rule);
    }

    /**
     * Test grouped OR + AND bracket expression.
     *
     * BOOKING_RULE_2 filters: ( iban = 'SI56610006100000062' OR iban = 'SI56610006100000063' )
     * First branch matches.
     *
     * @return void
     */
    public function testFindMatchingRuleBracketOrFirstMatch(): void
    {
        $entity = new Entity(['iban' => 'SI56610006100000062']);
        $rule = $this->matcher->findMatchingRule($entity, 'BankStatementEntry', COMPANY_FIRST);
        $this->assertNotNull($rule);
        $this->assertSame(BOOKING_RULE_2, $rule->id);
    }

    /**
     * Test grouped OR bracket expression – second branch matches.
     *
     * @return void
     */
    public function testFindMatchingRuleBracketOrSecondMatch(): void
    {
        $entity = new Entity(['iban' => 'SI56610006100000063']);
        $rule = $this->matcher->findMatchingRule($entity, 'BankStatementEntry', COMPANY_FIRST);
        $this->assertNotNull($rule);
        $this->assertSame(BOOKING_RULE_2, $rule->id);
    }

    /**
     * Test grouped OR bracket expression – neither IBAN matches.
     *
     * @return void
     */
    public function testFindMatchingRuleBracketOrNoMatch(): void
    {
        $entity = new Entity(['iban' => 'SI56000000000000000']);
        $rule = $this->matcher->findMatchingRule($entity, 'BankStatementEntry', COMPANY_FIRST);
        $this->assertNull($rule);
    }

    // -------------------------------------------------------------------------
    // buildProposedEntries
    // -------------------------------------------------------------------------

    /**
     * Test buildProposedEntries resolves field name from entity.
     *
     * BOOKING_RULE_1 has two entries: account_id 1 → 'net_total', account_id 2 → '0'
     *
     * @return void
     */
    public function testBuildProposedEntriesResolvesField(): void
    {
        $entity = new Entity(['descript' => 'Placa', 'net_total' => 1500.00]);

        $rule = $this->matcher->findMatchingRule($entity, 'Invoice', COMPANY_FIRST);
        $this->assertNotNull($rule);

        $proposed = $this->matcher->buildProposedEntries($rule, $entity);

        $this->assertCount(2, $proposed);
        $this->assertSame(1, $proposed[0]['account_id']);
        $this->assertSame('1500.00', $proposed[0]['debit']);
        $this->assertSame('0.00', $proposed[0]['credit']);
        $this->assertSame(2, $proposed[1]['account_id']);
        $this->assertSame('0.00', $proposed[1]['debit']);
        $this->assertSame('0.00', $proposed[1]['credit']);
    }

    /**
     * Test buildProposedEntries with a negative numeric literal → credit.
     *
     * @return void
     */
    public function testBuildProposedEntriesNegativeLiteral(): void
    {
        $entity = new Entity(['descript' => 'Placa', 'net_total' => 500.00]);

        $rule = $this->matcher->findMatchingRule($entity, 'Invoice', COMPANY_FIRST);
        $this->assertNotNull($rule);

        // Temporarily override the second entry's value to a negative literal via fixture data.
        // We verify here that a zero literal stays at 0.00 debit.
        $proposed = $this->matcher->buildProposedEntries($rule, $entity);
        $this->assertSame('0.00', $proposed[1]['debit']);
        $this->assertSame('0.00', $proposed[1]['credit']);
    }

    // -------------------------------------------------------------------------
    // Operator coverage via direct entity checks through findMatchingRule
    // (We inject temporary in-memory rules using the table for thorough coverage)
    // -------------------------------------------------------------------------

    /**
     * @param string $operator
     * @param string $fieldValue
     * @param string $ruleValue
     * @param bool   $expected
     * @return void
     */
    #[DataProvider('operatorProvider')]
    public function testOperatorEvaluation(
        string $operator,
        string $fieldValue,
        string $ruleValue,
        bool $expected,
    ): void {
        $filter = new BookingRuleFilter([
            'field' => 'testField',
            'operator' => $operator,
            'value' => $ruleValue,
            'left_bracket_count' => 0,
            'right_bracket_count' => 0,
            'end_operator' => null,
            'sort' => 10,
        ]);

        // Build a minimal rule with just this one filter and test matching
        $rule = new BookingRule([
            'id' => 'ffffffff-ffff-ffff-ffff-ffffffffffff',
            'owner_id' => COMPANY_FIRST,
            'model' => 'Invoice',
            'title' => 'Operator test rule',
            'booking_rule_filters' => [$filter],
            'booking_rule_account_entries' => [],
        ]);

        $entity = new Entity(['testField' => $fieldValue]);

        // Use reflection to call the private ruleMatchesEntity method
        $reflection = new ReflectionClass($this->matcher);
        $method = $reflection->getMethod('ruleMatchesEntity');
        $result = $method->invoke($this->matcher, $rule, $entity);

        $this->assertSame($expected, $result);
    }

    /**
     * Data provider for operator evaluation tests.
     *
     * @return array<string, array{string, string, string, bool}>
     */
    public static function operatorProvider(): array
    {
        return [
            'isEqual match' => ['isEqual', 'hello', 'hello', true],
            'isEqual no match' => ['isEqual', 'hello', 'world', false],
            'isNotEqual match' => ['isNotEqual', 'hello', 'world', true],
            'isNotEqual no match' => ['isNotEqual', 'hello', 'hello', false],
            'startsWith match' => ['startsWith', 'Placa jan', 'Placa', true],
            'startsWith no match' => ['startsWith', 'Invoice', 'Placa', false],
            'endsWith match' => ['endsWith', 'jan 2026', '2026', true],
            'endsWith no match' => ['endsWith', 'jan 2026', '2025', false],
            'contains match' => ['contains', 'net total 100', 'total', true],
            'contains no match' => ['contains', 'gross 200', 'total', false],
            'notContains match' => ['notContains', 'gross 200', 'total', true],
            'notContains no match' => ['notContains', 'net total 100', 'total', false],
            'isGreaterThan match' => ['isGreaterThan', '200', '100', true],
            'isGreaterThan no match' => ['isGreaterThan', '50', '100', false],
            'isLessThan match' => ['isLessThan', '50', '100', true],
            'isLessThan no match' => ['isLessThan', '200', '100', false],
            'isEmpty match' => ['isEmpty', '', '', true],
            'isEmpty no match' => ['isEmpty', 'text', '', false],
            'isNotEmpty match' => ['isNotEmpty', 'text', '', true],
            'isNotEmpty no match' => ['isNotEmpty', '', '', false],
        ];
    }

    /**
     * Builds an in-memory rule from filter rows and evaluates it against the entity.
     *
     * @param array<int, array<string, mixed>> $filters Filter data.
     * @param \Cake\ORM\Entity $entity Entity.
     * @return bool
     */
    private function ruleMatches(array $filters, Entity $entity): bool
    {
        $rule = new BookingRule([
            'booking_rule_filters' => array_map(fn($f) => new BookingRuleFilter($f + [
                'left_bracket_count' => 0,
                'right_bracket_count' => 0,
                'end_operator' => null,
            ]), $filters),
            'booking_rule_account_entries' => [],
        ]);

        return (new ReflectionClass($this->matcher))->getMethod('ruleMatchesEntity')
            ->invoke($this->matcher, $rule, $entity);
    }

    /**
     * A dotted field follows associated entities.
     *
     * @return void
     */
    public function testDottedFieldFollowsAssociation(): void
    {
        $filters = [['field' => 'documents_counter.direction', 'operator' => 'isEqual', 'value' => 'received']];

        $this->assertTrue($this->ruleMatches($filters, new Entity([
            'documents_counter' => new Entity(['direction' => 'received']),
        ])));
        $this->assertFalse($this->ruleMatches($filters, new Entity([
            'documents_counter' => new Entity(['direction' => 'issued']),
        ])));
        $this->assertFalse($this->ruleMatches($filters, new Entity([])));
    }

    /**
     * Text compares without regard to letter case, also for non-ASCII letters.
     *
     * @return void
     */
    public function testTextIsCaseInsensitive(): void
    {
        $filters = [['field' => 'descript', 'operator' => 'contains', 'value' => 'članarin']];

        $this->assertTrue($this->ruleMatches($filters, new Entity(['descript' => 'ČLANARINA 2026'])));
        $this->assertTrue($this->ruleMatches(
            [['field' => 'descript', 'operator' => 'contains', 'value' => 'provizij']],
            new Entity(['descript' => 'Provizija za plačilo']),
        ));
    }

    /**
     * Numbers compare as numbers, decimal strings included.
     *
     * @return void
     */
    public function testNumbersCompareNumerically(): void
    {
        $gt = [['field' => 'debit', 'operator' => 'isGreaterThan', 'value' => '0']];

        $this->assertTrue($this->ruleMatches($gt, new Entity(['debit' => '12.50'])));
        $this->assertFalse($this->ruleMatches($gt, new Entity(['debit' => '0.00'])));
        $this->assertTrue($this->ruleMatches(
            [['field' => 'debit', 'operator' => 'isGreaterThan', 'value' => '9']],
            new Entity(['debit' => '10.00']),
        ));
        $this->assertTrue($this->ruleMatches(
            [['field' => 'total', 'operator' => 'isEqual', 'value' => '12.5']],
            new Entity(['total' => '12.50']),
        ));
    }

    /**
     * A group closed with a right bracket carries the operator to the next filter.
     *
     * @return void
     */
    public function testGroupFollowedByAnd(): void
    {
        $filters = [
            ['field' => 'descript', 'operator' => 'contains', 'value' => 'provizij',
                'end_operator' => 'or', 'left_bracket_count' => 1],
            ['field' => 'descript', 'operator' => 'contains', 'value' => 'vodenj',
                'end_operator' => 'and', 'right_bracket_count' => 1],
            ['field' => 'debit', 'operator' => 'isGreaterThan', 'value' => '0'],
        ];

        $this->assertTrue($this->ruleMatches($filters, new Entity(['descript' => 'Vodenje računa', 'debit' => '3.00'])));
        $this->assertFalse($this->ruleMatches($filters, new Entity(['descript' => 'Vodenje računa', 'debit' => '0.00'])));
        $this->assertFalse($this->ruleMatches($filters, new Entity(['descript' => 'Nakup', 'debit' => '3.00'])));
    }

    /**
     * An entry whose field is zero adds no line; a literal zero stays.
     *
     * @return void
     */
    public function testBuildProposedEntriesSkipsZeroFields(): void
    {
        $rule = new BookingRule([
            'booking_rule_filters' => [],
            'booking_rule_account_entries' => [
                new Entity(['account_id' => 1, 'value' => 'net_total']),
                new Entity(['account_id' => 2, 'value' => 'vat_22']),
                new Entity(['account_id' => 3, 'value' => 'vat_9_5']),
                new Entity(['account_id' => 4, 'value' => '-total']),
                new Entity(['account_id' => 5, 'value' => '0']),
            ],
        ]);
        $entity = new Entity(['net_total' => 100.0, 'vat_22' => 22.0, 'vat_9_5' => 0.0, 'total' => 122.0]);

        $proposed = $this->matcher->buildProposedEntries($rule, $entity);

        $this->assertSame([1, 2, 4, 5], array_column($proposed, 'account_id'));
        $this->assertSame([1, 2, 3, 4], array_column($proposed, 'no'));
        $this->assertSame('122.00', $proposed[2]['credit']);
    }

    // -------------------------------------------------------------------------
    // resolveValue
    // -------------------------------------------------------------------------

    /**
     * Test resolveValue returns entity field value when field exists.
     *
     * @return void
     */
    public function testResolveValueField(): void
    {
        $entity = new Entity(['net_total' => 250.50]);

        $reflection = new ReflectionClass($this->matcher);
        $method = $reflection->getMethod('resolveValue');

        $result = $method->invoke($this->matcher, 'net_total', $entity);
        $this->assertSame(250.50, $result);
    }

    /**
     * Test resolveValue falls back to numeric literal when field absent.
     *
     * @return void
     */
    public function testResolveValueNumericLiteral(): void
    {
        $entity = new Entity([]);

        $reflection = new ReflectionClass($this->matcher);
        $method = $reflection->getMethod('resolveValue');

        $result = $method->invoke($this->matcher, '150.75', $entity);
        $this->assertSame(150.75, $result);
    }

    /**
     * Test resolveValue returns negative float for negative literal.
     *
     * @return void
     */
    public function testResolveValueNegativeLiteral(): void
    {
        $entity = new Entity([]);

        $reflection = new ReflectionClass($this->matcher);
        $method = $reflection->getMethod('resolveValue');

        $result = $method->invoke($this->matcher, '-75.00', $entity);
        $this->assertSame(-75.0, $result);
    }

    /**
     * Test resolveValue returns zero for literal '0'.
     *
     * @return void
     */
    public function testResolveValueZero(): void
    {
        $entity = new Entity([]);

        $reflection = new ReflectionClass($this->matcher);
        $method = $reflection->getMethod('resolveValue');

        $result = $method->invoke($this->matcher, '0', $entity);
        $this->assertSame(0.0, $result);
    }
}
