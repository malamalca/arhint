<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Payment reference of the payer (sklic, e.g. "SI00 2510") on the payment orders and in the SEPA
 * file of a payroll run; empty: Payroll.paymentReference from the configuration.
 */
class AddPaymentReference extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('payroll_runs')
            ->addColumn('payment_reference', 'string', [
                'default' => null, 'limit' => 35, 'null' => true, 'after' => 'payment_date',
                'comment' => 'Creditor reference of the payment orders; empty: configured default',
            ])
            ->update();
    }
}
