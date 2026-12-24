<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddMarketingCrmAudience extends BaseMigration
{
    public function change(): void
    {
        $this->table('marketing_campaigns')
            ->addColumn('crm_contacts', 'boolean', ['default' => false, 'null' => false])
            ->update();
        $this->table('marketing_messages')
            ->addColumn('contact_id', 'uuid', ['default' => null, 'null' => true])
            ->addIndex(['campaign_id', 'contact_id'], ['unique' => true])
            ->update();
    }
}
