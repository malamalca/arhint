<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Lib;

use Cake\TestSuite\TestCase;
use Expenses\Lib\Payroll;
use Expenses\Lib\RekImport;
use RuntimeException;

/**
 * REK-O XML import into payroll amounts.
 */
class RekImportTest extends TestCase
{
    /**
     * Contents of a fixture file.
     *
     * @param string $name File name.
     * @return string
     */
    private function file(string $name): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/Fixture/Files/' . $name);
    }

    /**
     * Monthly salary (income type 1101) with contributions, tax and reimbursements.
     *
     * @return void
     */
    public function testSalary(): void
    {
        $rek = RekImport::parse($this->file('rek_o_salary.xml'));

        $this->assertSame([
            'gross' => 2068.0,
            'compensations' => 0.0,
            'benefits' => 0.0,
            'reimbursements' => 696.36,
            'employee_contributions' => 477.71,
            'income_tax' => 137.03,
            'other_deductions' => 39.36,
            'employer_pension' => 183.02,
            'employer_contributions' => 170.61,
        ], $rek['amounts']);
        $this->assertSame(1413.9, Payroll::net($rek['amounts']));
        $this->assertSame('2026-11-30', $rek['date']);
        $this->assertSame('2026-12-15', $rek['payment_date']);
        $this->assertSame(__d('expenses', 'Payroll {0}', '11/2026'), $rek['title']);
        $this->assertSame(['1101'], $rek['income_types']);
        $this->assertSame(1, $rek['recipients']);
        $this->assertSame([], $rek['warnings']);
    }

    /**
     * Winter bonus (income type 1112) for a whole year, without tax and contributions.
     *
     * @return void
     */
    public function testWinterBonus(): void
    {
        $rek = RekImport::parse($this->file('rek_o_winter_bonus.xml'));

        $this->assertSame(740.94, $rek['amounts']['benefits']);
        $this->assertSame(0.0, $rek['amounts']['gross']);
        $this->assertSame(0.0, $rek['amounts']['income_tax']);
        $this->assertSame(0.0, $rek['amounts']['employee_contributions']);
        $this->assertSame(740.94, Payroll::net($rek['amounts']));
        $this->assertSame('2026-12-31', $rek['date']);
        $this->assertSame(__d('expenses', 'Bonus {0}', '01/2026–12/2026'), $rek['title']);
        $this->assertSame([], $rek['warnings']);
    }

    /**
     * Two recipients are summed; a net pay that does not match S08 gives a warning.
     *
     * @return void
     */
    public function testSumsRecipientsAndChecksNet(): void
    {
        $xml = $this->file('rek_o_salary.xml');
        $item = preg_match('#<AnalyticalDataItem>.*?</AnalyticalDataItem>#s', $xml, $m) ? $m[0] : '';
        $xml = str_replace($item, $item . str_replace('<A093>137.03</A093>', '<A093>100.00</A093>', $item), $xml);

        $rek = RekImport::parse($xml);

        $this->assertSame(2, $rek['recipients']);
        $this->assertSame(4136.0, $rek['amounts']['gross']);
        $this->assertSame(237.03, $rek['amounts']['income_tax']);
        $this->assertCount(1, $rek['warnings']);
    }

    /**
     * Unknown income types go to the gross pay with a warning.
     *
     * @return void
     */
    public function testUnknownIncomeType(): void
    {
        $xml = str_replace('<A051>1101</A051>', '<A051>9999</A051>', $this->file('rek_o_salary.xml'));

        $rek = RekImport::parse($xml);

        $this->assertSame(2068.0, $rek['amounts']['gross']);
        $this->assertCount(1, $rek['warnings']);
        $this->assertStringContainsString('9999', $rek['warnings'][0]);
    }

    /**
     * Files that are not REK-O are rejected.
     *
     * @return void
     */
    public function testRejectsOtherFiles(): void
    {
        foreach (['', 'not xml', '<?xml version="1.0"?><Document/>'] as $xml) {
            try {
                RekImport::parse($xml);
                $this->fail('Expected an exception for: ' . $xml);
            } catch (RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
