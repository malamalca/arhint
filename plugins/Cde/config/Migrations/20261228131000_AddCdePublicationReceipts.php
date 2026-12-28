<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdePublicationReceipts extends BaseMigration
{
    public function change(): void
    {
        $this->table('cde_notifications')
            ->addColumn('acknowledged', 'datetime', ['null' => true])
            ->update();
    }
}
