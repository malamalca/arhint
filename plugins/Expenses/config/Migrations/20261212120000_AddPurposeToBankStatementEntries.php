<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Purpose code of a bank transaction (camt.053 Purp/Cd: SALA, TAXS, VATX, SUPP …), for booking rules.
 */
class AddPurposeToBankStatementEntries extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('bank_statement_entries')
            ->addColumn('purpose', 'string', [
                'default' => null,
                'limit' => 35,
                'null' => true,
                'comment' => 'ISO 20022 purpose code',
                'after' => 'ref',
            ])
            ->update();
    }
}
