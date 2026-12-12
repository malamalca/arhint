<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Controller;

use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Laminas\Diactoros\UploadedFile;

/**
 * Payroll form and REK-O import.
 */
class PayrollControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
        'plugin.Expenses.Accounts',
        'plugin.Expenses.Partners',
        'plugin.Crm.Contacts',
    ];

    /**
     * Uploading a REK-O file fills the form and books nothing.
     *
     * @return void
     */
    public function testImportRek(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN)]);
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $path = dirname(__DIR__, 2) . '/Fixture/Files/rek_o_salary.xml';
        $countBefore = TableRegistry::getTableLocator()->get('Expenses.BookingOrders')->find()->count();

        $this->post('/expenses/payroll', [
            'rek' => new UploadedFile($path, (int)filesize($path), UPLOAD_ERR_OK, 'REK_O.xml', 'text/xml'),
        ]);

        $this->assertResponseOk();
        $this->assertResponseContains('value="2068.00"');
        $this->assertResponseContains('value="477.71"');
        $this->assertResponseContains('value="2026-11-30"');
        $this->assertSame(
            $countBefore,
            TableRegistry::getTableLocator()->get('Expenses.BookingOrders')->find()->count(),
        );
    }

    /**
     * A file that is not REK-O shows an error.
     *
     * @return void
     */
    public function testImportRejectsOtherFile(): void
    {
        $this->session(['Auth' => TableRegistry::getTableLocator()->get('Users')->get(USER_ADMIN)]);
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $path = tempnam(sys_get_temp_dir(), 'rek');
        file_put_contents($path, '<?xml version="1.0"?><Document/>');

        $this->post('/expenses/payroll', [
            'rek' => new UploadedFile($path, (int)filesize($path), UPLOAD_ERR_OK, 'x.xml', 'text/xml'),
        ]);
        unlink($path);

        $this->assertResponseOk();
        $this->assertResponseContains(h(__d('expenses', 'The file is not a REK-O form.')));
    }
}
