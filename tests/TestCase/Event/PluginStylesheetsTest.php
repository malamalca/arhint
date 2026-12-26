<?php
declare(strict_types=1);

namespace App\Test\TestCase\Event;

use App\View\AppView;
use Cake\Event\Event;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use Crm\Event\CrmEvents;
use Documents\Event\DocumentsEvents;
use Expenses\Event\ExpensesEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use Projects\Event\ProjectsEvents;

class PluginStylesheetsTest extends TestCase
{
    /**
     * @return array<string, array{?string, string, string, list<string>}>
     */
    public static function pages(): array
    {
        return [
            'dashboard' => [null, 'Pages', 'dashboard', []],
            'unrelated plugin' => ['Marketing', 'Dashboard', 'index', []],
            'contacts' => ['Crm', 'Contacts', 'index', ['crm']],
            'contact tabs' => ['Crm', 'Contacts', 'view', ['crm', 'expenses', 'documents']],
            'payments' => ['Expenses', 'Payments', 'index', ['expenses']],
            'invoices' => ['Documents', 'Invoices', 'index', ['documents']],
            'invoice payments' => ['Documents', 'Invoices', 'view', ['expenses', 'documents']],
            'project documents' => ['Projects', 'Projects', 'view', ['documents', 'projects']],
            'project task' => ['Projects', 'ProjectsTasks', 'view', ['projects']],
        ];
    }

    /**
     * @param list<string> $expected Stylesheets added by the plugin listeners.
     */
    #[DataProvider('pages')]
    public function testStylesheets(?string $plugin, string $controller, string $action, array $expected): void
    {
        $view = new AppView(new ServerRequest(['params' => compact('plugin', 'controller', 'action')]));
        $event = new Event('View.beforeRender', $view);
        (new CrmEvents())->addScripts($event);
        (new ExpensesEvents())->addScripts($event, $action);
        (new DocumentsEvents())->addScripts($event);
        (new ProjectsEvents())->addScripts($event);

        preg_match_all('~/css/([a-z]+)\.css~', $view->fetch('css'), $matches);
        $this->assertSame($expected, $matches[1]);
        $this->assertSame('', $view->fetch('script'));
    }
}
