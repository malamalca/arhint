<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Controller;

use Cake\ORM\TableRegistry;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Expenses\Test\TestCase\Lib\BankStatementImportTest;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;

/**
 * Expenses\Controller\BankStatementsController Test Case
 */
class BankStatementsControllerTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array<string>
     */
    public array $fixtures = [
        'app.Users',
        'plugin.Expenses.BankStatements',
        'plugin.Expenses.BankStatementEntries',
        'plugin.Expenses.BookingOrders',
        'plugin.Expenses.BookingLocks',
        'plugin.Expenses.BookingOrderEntries',
    ];

    /**
     * Login as a given user.
     *
     * @param string $userId User id.
     * @return void
     */
    private function login(string $userId): void
    {
        $user = TableRegistry::getTableLocator()->get('Users')->get($userId);
        $this->session(['Auth' => $user]);
    }

    /**
     * Test index method.
     *
     * @return void
     */
    public function testIndex(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/expenses/bank-statements/index');
        $this->assertResponseOk();
    }

    /**
     * Test index with IBAN filter.
     *
     * @return void
     */
    public function testIndexWithIbanFilter(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/expenses/bank-statements/index?q=iban:SI56610000005092459');
        $this->assertResponseOk();
    }

    /**
     * Test view method.
     *
     * @return void
     */
    public function testView(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/expenses/bank-statements/view/' . BANK_STATEMENT_1);
        $this->assertResponseOk();
    }

    /**
     * Test view method – unknown id returns 404.
     *
     * @return void
     */
    public function testViewNotFound(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/expenses/bank-statements/view/999');
        $this->assertResponseCode(404);
    }

    /**
     * Test import (GET) renders upload form.
     *
     * @return void
     */
    public function testImportGet(): void
    {
        $this->login(USER_ADMIN);

        $this->get('/expenses/bank-statements/import');
        $this->assertResponseOk();
    }

    /**
     * Test import (POST) without a file shows the form again with an error.
     *
     * @return void
     */
    public function testImportPostNoFile(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/expenses/bank-statements/import', []);
        // No redirect – form should re-render with error message
        $this->assertResponseOk();
    }

    /**
     * Uploads a file to the import form.
     *
     * @param string $content File content.
     * @param string $name File name.
     * @return void
     */
    private function upload(string $content, string $name): void
    {
        $this->login(USER_ADMIN);
        $this->enableSecurityToken();
        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();
        $this->setUnlockedFields(['xml_file']);

        $stream = new Stream('php://memory', 'rw');
        $stream->write($content);
        $stream->rewind();
        $this->configRequest(['files' => [
            'xml_file' => new UploadedFile($stream, strlen($content), UPLOAD_ERR_OK, $name, 'application/octet-stream'),
        ]]);
        $this->post('/expenses/bank-statements/import', []);
    }

    /**
     * Test import of one XML file redirects to the statement.
     *
     * @return void
     */
    public function testImportXml(): void
    {
        $this->upload(BankStatementImportTest::sample('UP-1'), 'izpisek.xml');

        $statement = TableRegistry::getTableLocator()->get('Expenses.BankStatements')->find()
            ->where(['no' => 'UP-1'])
            ->firstOrFail();
        $this->assertRedirectContains('/expenses/bank-statements/view/' . $statement->id);
    }

    /**
     * Test import of a ZIP imports every statement and redirects to the list.
     *
     * @return void
     */
    public function testImportZip(): void
    {
        $this->upload(BankStatementImportTest::zip([
            'a.xml' => BankStatementImportTest::sample('UP-2'),
            'b.xml' => BankStatementImportTest::sample('UP-3'),
        ]), 'izpiski.zip');

        $this->assertRedirectContains('/expenses/bank-statements');
        $this->assertSame(2, TableRegistry::getTableLocator()->get('Expenses.BankStatements')->find()
            ->where(['no IN' => ['UP-2', 'UP-3']])
            ->count());
    }

    /**
     * Test import of another file type is refused.
     *
     * @return void
     */
    public function testImportOtherFileType(): void
    {
        $this->upload('x', 'izpisek.pdf');

        $this->assertResponseOk();
        $this->assertFlashMessage(__d('expenses', 'Only XML and ZIP files are accepted.'));
    }

    /**
     * Test delete method.
     *
     * @return void
     */
    public function testDelete(): void
    {
        $this->login(USER_ADMIN);

        $this->enableSecurityToken();
        $this->enableCsrfToken();

        $this->post('/expenses/bank-statements/delete/' . BANK_STATEMENT_1);
        $this->assertRedirectContains('/expenses/bank-statements');

        /** @var \Expenses\Model\Table\BankStatementsTable $BankStatements */
        $BankStatements = TableRegistry::getTableLocator()->get('Expenses.BankStatements');
        $this->assertFalse($BankStatements->exists(['id' => BANK_STATEMENT_1]));
    }
}
