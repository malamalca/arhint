<?php
declare(strict_types=1);

namespace Expenses\Lib;

use App\AppPluginsEnum;
use App\Controller\AppController;
use ArrayObject;
use Cake\Event\Event;

class ExpensesSidebar
{
    /**
     * Add admin sidebar elements.
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \ArrayObject $sidebar Sidebar data.
     * @return void
     */
    public static function setAdminSidebar(Event $event, ArrayObject $sidebar): void
    {
        if (!$event->getSubject() instanceof AppController) {
            return;
        }

        /** @var \App\Controller\AppController $controller */
        $controller = $event->getSubject();
        if (!$controller->hasCurrentUser()) {
            return;
        }

        if (!$controller->getCurrentUser()->hasAccess(AppPluginsEnum::Expenses)) {
            return;
        }

        $request = $controller->getRequest();

        $accounting['title'] = __d('expenses', 'Accounting');
        $accounting['visible'] = true;
        $accounting['active'] = $request->getParam('plugin') == 'Expenses';
        $accounting['url'] = [
            'plugin' => 'Expenses',
            'controller' => 'Payments',
            'action' => 'index',
        ];
        $accounting['items'] = [
            'booking_orders' => [
                'title' => __d('expenses', 'Booking Orders'),
                'visible' => true,
                'url' => [
                    'plugin' => 'Expenses',
                    'controller' => 'BookingOrders',
                    'action' => 'index',
                ],
                'active' => $request->getParam('controller') == 'BookingOrders',
            ],
            'fixed_assets' => [
                'title' => __d('expenses', 'Fixed Assets'),
                'visible' => true,
                'url' => [
                    'plugin' => 'Expenses',
                    'controller' => 'FixedAssets',
                    'action' => 'index',
                ],
                'active' => $request->getParam('controller') == 'FixedAssets',
            ],
            'payroll' => [
                'title' => __d('expenses', 'Payroll'),
                'visible' => $controller->getCurrentUser()->hasRole('admin'),
                'url' => [
                    'plugin' => 'Expenses',
                    'controller' => 'Payroll',
                    'action' => 'index',
                ],
                'active' => $request->getParam('controller') == 'Payroll',
            ],
            'ledger' => [
                'visible' => true,
                'title' => __d('expenses', 'General Ledger'),
                'url' => false,
                'expandable' => true,
                'params' => [],
                'active' => in_array($request->getParam('controller'), ['Ledger', 'Vat', 'FiscalYear']),
                'expand' => in_array($request->getParam('controller'), ['Ledger', 'Vat', 'FiscalYear']),
                'submenu' => self::ledgerSubmenu($request->getParam('controller') == 'Ledger'
                    ? (string)$request->getParam('action') : '') + [
                    'vat' => [
                        'visible' => true,
                        'title' => __d('expenses', 'VAT'),
                        'url' => ['plugin' => 'Expenses', 'controller' => 'Vat', 'action' => 'index'],
                        'active' => $request->getParam('controller') == 'Vat',
                    ],
                    'fiscal_year' => [
                        'visible' => $controller->getCurrentUser()->hasRole('admin'),
                        'title' => __d('expenses', 'Fiscal Year'),
                        'url' => ['plugin' => 'Expenses', 'controller' => 'FiscalYear', 'action' => 'index'],
                        'active' => $request->getParam('controller') == 'FiscalYear',
                    ],
                ],
            ],
            'bank_statements' => [
                'title' => __d('expenses', 'Bank Statements'),
                'visible' => true,
                'url' => [
                    'plugin' => 'Expenses',
                    'controller' => 'BankStatements',
                    'action' => 'index',
                ],
                'active' => $request->getParam('controller') == 'BankStatements',
            ],
            'payments' => [
                'title' => __d('expenses', 'Payments'),
                'visible' => true,
                'url' => [
                    'plugin' => 'Expenses',
                    'controller' => 'Payments',
                    'action' => 'index',
                ],
                'active' => $request->getParam('controller') == 'Payments',
            ],
            'expenses' => [
                'title' => __d('expenses', 'Expenses'),
                'visible' => true,
                'url' => [
                    'plugin' => 'Expenses',
                    'controller' => 'Expenses',
                    'action' => 'index',
                ],
                'active' => $request->getParam('controller') == 'Expenses' &&
                    !in_array($request->getParam('action'), ['reportUnpaid', 'graphYeary', 'importSepa']),
            ],
            'reports' => [
                'visible' => true,
                'title' => __d('expenses', 'Reports'),
                'url' => false,
                'expandable' => true,
                'params' => [],
                'active' => ($request->getParam('controller') == 'Expenses') &&
                    (in_array(substr($request->getParam('action'), 0, 5), ['repor', 'graph'])),
                'expand' => ($request->getParam('controller') == 'Expenses') &&
                    (in_array(substr($request->getParam('action'), 0, 5), ['repor', 'graph'])),
                'submenu' => [
                    'payments_accounts' => [
                        'visible' => true,
                        'title' => __d('expenses', 'Unpaid Invoices'),

                        'url' => [
                            'plugin' => 'Expenses',
                            'controller' => 'Expenses',
                            'action' => 'reportUnpaid',
                        ],
                        'active' => $request->getParam('controller') == 'Expenses' &&
                        $request->getParam('action') == 'reportUnpaid',
                    ],
                    'graph_expenses' => [
                        'visible' => true,
                        'title' => __d('expenses', 'Expenses Graph'),

                        'url' => [
                            'plugin' => 'Expenses',
                            'controller' => 'Expenses',
                            'action' => 'graphExpenses',
                        ],
                        'active' => $request->getParam('controller') == 'Expenses' &&
                        $request->getParam('action') == 'graphExpenses',
                    ],
                    'graph_yearly' => [
                        'visible' => true,
                        'title' => __d('expenses', 'Yearly Graph'),

                        'url' => [
                            'plugin' => 'Expenses',
                            'controller' => 'Expenses',
                            'action' => 'graphYearly',
                        ],
                        'active' => $request->getParam('controller') == 'Expenses' &&
                        $request->getParam('action') == 'graphYearly',
                    ],
                ],
            ],
            'import' => [
                'visible' => true,
                'title' => __d('expenses', 'Import'),
                'url' => false,
                'expandable' => true,
                'params' => [],
                'active' => ($request->getParam('controller') == 'Expenses') &&
                    (substr($request->getParam('action'), 0, 6) == 'import'),
                'expand' => ($request->getParam('controller') == 'Expenses') &&
                    (substr($request->getParam('action'), 0, 6) == 'import'),
                'submenu' => [
                    'sepaxml' => [
                        'visible' => true,
                        'title' => __d('expenses', 'Sepa XML'),

                        'url' => [
                            'plugin' => 'Expenses',
                            'controller' => 'Expenses',
                            'action' => 'importSepa',
                        ],
                        'active' => $request->getParam('controller') == 'Expenses' &&
                        $request->getParam('action') == 'importSepa',
                    ],
                ],
            ],
            'lookups' => [
                'visible' => true,
                'title' => __d('expenses', 'Lookups'),
                'url' => false,
                'expandable' => true,
                'active' => in_array(
                    $request->getParam('controller'),
                    [
                        'PaymentsAccounts', 'Accounts', 'Partners',
                        'BookingRules', 'BookingRuleFilters', 'BookingRuleAccountEntries',
                    ],
                ),
                'expand' => in_array($request->getParam('controller'), ['PaymentsAccounts', 'Accounts', 'Partners']),
                'submenu' => [
                    'payments_accounts' => [
                        'visible' => true,
                        'title' => __d('expenses', 'Payment Accounts'),

                        'url' => [
                            'plugin' => 'Expenses',
                            'controller' => 'PaymentsAccounts',
                            'action' => 'index',
                        ],
                        'active' => $request->getParam('controller') == 'PaymentsAccounts',
                    ],
                    'accounts' => [
                        'visible' => true,
                        'title' => __d('expenses', 'Chart of Accounts'),

                        'url' => [
                            'plugin' => 'Expenses',
                            'controller' => 'Accounts',
                            'action' => 'index',
                        ],
                        'active' => $request->getParam('controller') == 'Accounts',
                    ],
                    'partners' => [
                        'visible' => true,
                        'title' => __d('expenses', 'Partners'),

                        'url' => [
                            'plugin' => 'Expenses',
                            'controller' => 'Partners',
                            'action' => 'index',
                        ],
                        'active' => $request->getParam('controller') == 'Partners',
                    ],
                    'booking_rules' => [
                        'visible' => true,
                        'title' => __d('expenses', 'Booking Rules'),

                        'url' => [
                            'plugin' => 'Expenses',
                            'controller' => 'BookingRules',
                            'action' => 'index',
                        ],
                        'active' => in_array(
                            $request->getParam('controller'),
                            ['BookingRules', 'BookingRuleFilters', 'BookingRuleAccountEntries'],
                        ),
                    ],
                ],
            ],
        ];

        $sidebar->append($accounting);

        $event->setResult(['sidebar' => $sidebar]);
    }

    /**
     * Submenu items for ledger reports.
     *
     * @param string $activeAction Current Ledger action, or empty string.
     * @return array<string, array<string, mixed>>
     */
    private static function ledgerSubmenu(string $activeAction): array
    {
        $items = [
            'journal' => __d('expenses', 'Journal'),
            'card' => __d('expenses', 'Ledger Card'),
            'trialBalance' => __d('expenses', 'Trial Balance'),
            'incomeStatement' => __d('expenses', 'Income Statement'),
            'partners' => __d('expenses', 'Partner Balances'),
            'openItems' => __d('expenses', 'Open Items'),
        ];

        $submenu = [];
        foreach ($items as $action => $title) {
            $submenu[$action] = [
                'visible' => true,
                'title' => $title,
                'url' => ['plugin' => 'Expenses', 'controller' => 'Ledger', 'action' => $action],
                'active' => $activeAction === $action,
            ];
        }

        return $submenu;
    }
}
