<?php
declare(strict_types=1);

namespace Expenses\Event;

use App\Lib\LilForm;
use App\View\AppView;
use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Documents\Model\Table\InvoicesTable;
use Documents\Model\Table\TravelOrdersTable;
use Expenses\Lib\ExpensesSidebar;
use Expenses\Model\Entity\BookingOrder;

class ExpensesEvents implements EventListenerInterface
{
    /**
     * Setup event methods
     *
     * @access public
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            'View.beforeRender' => 'addScripts',
            'App.Sidebar.beforeRender' => 'modifySidebar',
            'App.Form.Documents.DocumentsCounters.edit' => 'modifyCountersForm',
            'App.Panels.Documents.Invoices.view' => 'modifyDocumentsView',
            'App.Panels.Crm.Contacts.view' => 'showPartnersTab',
            'Model.afterSave' => 'createExpenseOnSave',
        ];
    }

    /**
     * Add styles and scripts to main layout.
     *
     * @param \Cake\Event\Event $event Event object
     * @param string $fileName Filename
     * @return void
     */
    public function addScripts(Event $event, string $fileName): void
    {
        /** @var \App\View\AppView $view */
        $view = $event->getSubject();
        $request = $view->getRequest();
        $plugin = $request->getParam('plugin');
        $controller = $request->getParam('controller');
        $isView = $request->getParam('action') === 'view';

        // Contacts embed the partners tab and invoices embed the payment editor.
        if (
            $plugin === 'Expenses' ||
            ($isView && $plugin === 'Crm' && $controller === 'Contacts') ||
            ($isView && $plugin === 'Documents' && $controller === 'Invoices')
        ) {
            $view->Html->css('Expenses.expenses', ['block' => true]);
        }

        if ($plugin === 'Expenses') {
            $view->set('admin_title', __d('expenses', 'Income and Expenses'));
        }
    }

    /**
     * Add actions to sidebar.
     *
     * @param \Cake\Event\Event $event Event object
     * @param \ArrayObject $sidebar Sidebar object
     * @return void
     */
    public function modifySidebar(Event $event, ArrayObject $sidebar): void
    {
        /** @var \App\View\AppView $view */
        $view = $event->getSubject();

        $user = $view->getRequest()->getAttribute('identity');

        if ($user && $user->canUsePlugin('Expenses')) {
            ExpensesSidebar::setAdminSidebar($event, $sidebar);
        }
    }

    /**
     * Adds income/expense field to documents counters form.
     *
     * @param \Cake\Event\Event $event Event object
     * @param \App\Lib\LilForm $form Form array
     * @return void
     */
    public function modifyCountersForm(Event $event, LilForm $form): void
    {
        /** @var \App\View\AppView $view */
        $view = $event->getSubject();
        $expenseFieldset = [
            'fs_expense_start' => '<fieldset>',
            'lg_expense' => sprintf('<legend>%s</legend>', __d('expenses', 'Accounting')),
            'expense_kind' => [
                'method' => 'control',
                'parameters' => ['expense', [
                    'label' => __d('expenses', 'Income/Expense') . ':',
                    'type' => 'select',
                    'options' => [
                        constant('EXPENSES_COUNTER_INCOME') => __d('expenses', 'Income'),
                        constant('EXPENSES_COUNTER_EXPENSE') => __d('expenses', 'Expense'),
                    ],
                    'empty' => __d('expenses', 'Neither expense nor income'),
                ]],
            ],
            'fs_expense_end' => '</fieldset>',
        ];

        $form->form['lines'] = $form->form['lines'] ?? [];
        $view->Lil->insertIntoArray($form->form['lines'], $expenseFieldset, ['after' => 'fs_basics_end']);
    }

    /**
     * Add partners tab to Crm Contact view page.
     *
     * @param \Cake\Event\Event $event Event object
     * @param mixed $panels Panels object
     * @return void
     */
    public function showPartnersTab(Event $event, mixed $panels): void
    {
        /** @var \App\View\AppView $view */
        $view = $event->getSubject();

        $contactId = $view->getRequest()->getParam('pass.0');

        $partnersTab = sprintf(
            '<li class="tab col"><a href="%1$s" target="_self"%3$s>%2$s</a></li>',
            $view->Url->build([$contactId, '?' => ['tab' => 'partners']]),
            __d('expenses', 'Partners'),
            $view->getRequest()->getQuery('tab') == 'partners' ? ' class="active"' : '',
        );

        $view->Lil->insertIntoArray(
            $panels->panels['tabs']['lines'],
            ['partners' => $partnersTab],
            ['before' => 'post'],
        );

        if ($view->getRequest()->getQuery('tab') == 'partners') {
            $panels->panels['partners_table'] = '<div id="tab-content-partners"></div>';

            $url = Router::url([
                'plugin' => 'Expenses',
                'controller' => 'Partners',
                'action' => 'index',
                '_ext' => 'aht',
                '?' => ['contact_id' => $contactId],
            ]);
            $view->Lil->jsReady('$.get("' . $url . '", function(data) { $("#tab-content-partners").html(data); });');
        }

        $event->setResult($panels);
    }

    /**
     * Add payments table to Documents View action
     *
     * @param \Cake\Event\Event $event Event object
     * @param mixed $panels Panels array
     * @return void
     */
    public function modifyDocumentsView(Event $event, mixed $panels): void
    {
        /** @var \App\View\AppView $view */
        $view = $event->getSubject();

        $invoice = $panels->entity;

        /** @var \Documents\Model\Table\DocumentsCountersTable $DocumentsCounters */
        $DocumentsCounters = TableRegistry::getTableLocator()->get('Documents.DocumentsCounters');
        $counter = $DocumentsCounters->get($invoice->counter_id);

        if (!is_null($counter->expense)) {
            $expenses = TableRegistry::getTableLocator()->get('Expenses.Expenses')->find()
                ->where(['model' => 'Invoice', 'foreign_id' => $invoice->id])
                ->contain(['Payments'])
                ->all();

            /** @var \Expenses\Model\Table\PaymentsAccountsTable $PaymentsAccountsTable */
            $PaymentsAccountsTable = TableRegistry::getTableLocator()->get('Expenses.PaymentsAccounts');
            $accounts = $PaymentsAccountsTable->listForOwner($invoice->owner_id);

            $paymentsPanels = [
                'payments_title' => '<h3>' . __d('expenses', 'Payments') . '</h3>',
                'payments_table' => $view->element('Expenses.payments_list', [
                    'expense' => $expenses->first(),
                    'accounts' => $accounts,
                ]),
            ];

            if ($expenses->count() > 1) {
                $paymentsPanels['payments_warning'] = sprintf(
                    '<div class="error">%s</div>',
                    __d('expenses', 'WARNING: There are multiple expenses for this document!'),
                );
            }

            $view->Lil->insertIntoArray($panels->panels, $paymentsPanels);
        }

        $view->Lil->insertIntoArray($panels->panels, ['booking' => $this->bookingPanel($view, $invoice)]);

        //return $panels;
        $event->setResult($panels);
    }

    /**
     * Booking status of an invoice with a link to the booking form.
     *
     * @param \App\View\AppView $view View.
     * @param \Cake\Datasource\EntityInterface $invoice Invoice.
     * @return string
     */
    private function bookingPanel(AppView $view, EntityInterface $invoice): string
    {
        /** @var \Expenses\Model\Entity\BookingOrderEntry|null $entry */
        $entry = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries')->find()
            ->contain(['BookingOrders'])
            ->where(['BookingOrderEntries.model' => 'Invoice', 'BookingOrderEntries.foreign_id' => $invoice->id])
            ->first();

        $linksUrl = [
            'plugin' => 'Expenses',
            'controller' => 'BookingOrders',
            'action' => 'links',
            '?' => ['model' => 'Invoice', 'foreignid' => $invoice->id],
        ];

        if ($entry === null) {
            $status = __d('expenses', 'Not booked.');
            $button = $view->Html->link(__d('expenses', 'Book'), $linksUrl, ['class' => 'btn filled']);
        } else {
            $order = $entry->booking_order;
            $status = __d(
                'expenses',
                'Booked on booking order {0} ({1}).',
                $view->Html->link(
                    (string)$order,
                    ['plugin' => 'Expenses', 'controller' => 'BookingOrders', 'action' => 'view', $order->id],
                ),
                BookingOrder::statusLabels()[$order->status] ?? h($order->status),
            );
            $button = $view->Html->link(__d('expenses', 'Show booking'), $linksUrl, ['class' => 'btn text']);
        }

        return sprintf('<h3>%s</h3><p>%s %s</p>', __d('expenses', 'Booking'), $status, $button);
    }

    /**
     * Create Expense on DocumentsCounter "expense" field set to "expense" or "income"
     *
     * @param \Cake\Event\Event $event Event object
     * @param \Cake\Datasource\EntityInterface $entity Entity object
     * @param \ArrayObject $options Options array
     * @return void
     */
    public function createExpenseOnSave(Event $event, EntityInterface $entity, ArrayObject $options): void
    {
        switch (get_class($event->getSubject())) {
            case InvoicesTable::class:
                $modelName = 'Invoice';
                break;
            case TravelOrdersTable::class:
                $modelName = 'TravelOrder';
                break;
            default:
                return;
        }

        if (get_class($event->getSubject()) == InvoicesTable::class) {
            /** @var \Documents\Model\Entity\Invoice $entity */
            $counter = $event->getSubject()->DocumentsCounters->get($entity->counter_id);

            if (($counter->expense === 0) || ($counter->expense === 1)) {
                /** @var \Expenses\Model\Table\ExpensesTable $Expenses */
                $Expenses = TableRegistry::getTableLocator()->get('Expenses.Expenses');

                if (!$entity->isNew()) {
                    /** @var \Expenses\Model\Entity\Expense $expense */
                    $expense = $Expenses->find()
                        ->where(['foreign_id' => $entity->id])
                        ->first();
                }

                if (empty($expense)) {
                    /** @var \Expenses\Model\Entity\Expense $expense */
                    $expense = $Expenses->newEmptyEntity();
                }

                $expense->owner_id = $entity->owner_id;
                $expense->model = $modelName;
                $expense->foreign_id = $entity->id;
                $expense->title = $entity->title;
                $expense->dat_happened = $entity->dat_issue;
                switch ((int)$counter->expense) {
                    case 0:
                        $expense->net_total = abs((float)$entity->net_total);
                        $expense->total = abs((float)$entity->total);
                        break;
                    case 1:
                        $expense->net_total = -abs((float)$entity->net_total);
                        $expense->total = -abs((float)$entity->total);
                        break;
                }

                $Expenses->save($expense);
            }
        }
    }
}
