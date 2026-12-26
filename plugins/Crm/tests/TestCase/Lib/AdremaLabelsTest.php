<?php
declare(strict_types=1);

namespace Crm\Test\TestCase\Lib;

use PHPUnit\Framework\TestCase;

class AdremaLabelsTest extends TestCase
{
    private int $page = 0;
    private array $positions = [];
    private array $lines = [];

    public function testFullPageAndOffset(): void
    {
        $this->render('smak_s47', 22);
        $this->assertSame([1, 144, 264], $this->positions[20]);
        $this->assertSame([2, 10, 6], $this->positions[21]);
        $this->render('smak_s47', 2, ['start_col' => 3, 'start_row' => 7]);
        $this->assertSame([[1, 144, 264], [2, 10, 6]], $this->positions);
    }

    public function testReturnLabelUsesSenderAndRecipient(): void
    {
        $this->render('slo_povratnica', 1);
        $this->assertSame(['Example Ltd', 'Main Street', '1000 Ljubljana'], array_slice($this->lines, 2, 3));
        $this->assertSame('Recipient', $this->lines[5]);
    }

    private function render(string $template, int $count, array $settings = []): void
    {
        $this->page = 0;
        $this->positions = [];
        // The included template uses these variables.
        // phpcs:disable SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable
        $adrema = (object)['user_data' => $settings];
        $sender = (object)[
            'title' => 'Example Ltd',
            'primary_address' => (object)['street' => 'Main Street', 'zip' => '1000', 'city' => 'Ljubljana'],
        ];
        $addresses = array_fill(0, $count, (object)[
            'contact' => (object)['title' => 'Recipient'],
            'street' => 'South Road', 'zip' => '3000', 'city' => 'Celje',
        ]);
        // phpcs:enable SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable
        include dirname(__DIR__, 3) . '/templates/Adremas/pdf/' . $template . '.php';
    }

    private function addPage(): void
    {
        $this->page++;
    }

    private function setXY(int $x, int $y): void
    {
        $this->positions[] = [$this->page, $x, $y];
    }

    private function text(int $x, int $y, string $text): void
    {
        $this->lines[] = $text;
    }

    private function multiCell(): void
    {
    }

    private function getFontSizePt(): int
    {
        return 12;
    }

    private function setFontSize(int $size): void
    {
    }
}
