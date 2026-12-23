<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class ProtectMarketingDelivery extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $optional = ['null' => true, 'default' => null];
        $this->table('marketing_campaigns')
            ->addColumn('archived', 'datetime', $optional)
            ->addColumn('template_body', 'text', ['limit' => 16777215] + $optional)
            ->addColumn('template_styles', 'text', $optional)
            ->update();
        $this->table('marketing_subscribers')
            ->addColumn('consent_source', 'string', ['limit' => 200] + $optional)
            ->addColumn('consent_at', 'datetime', $optional)
            ->update();
        $this->table('marketing_messages')
            ->addColumn('claimed_at', 'datetime', $optional)
            ->addIndex(['status', 'claimed_at'])
            ->update();

        // For campaigns already started, preserve the best available version of the template.
        $this->execute(
            'UPDATE marketing_campaigns c LEFT JOIN marketing_templates t
                ON t.id = c.template_id AND t.owner_id = c.owner_id
             SET c.template_body = COALESCE(t.body, \'\'), c.template_styles = t.styles
             WHERE c.started IS NOT NULL',
        );
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->table('marketing_messages')
            ->removeIndex(['status', 'claimed_at'])
            ->removeColumn('claimed_at')
            ->update();
        $this->table('marketing_subscribers')
            ->removeColumn('consent_source')
            ->removeColumn('consent_at')
            ->update();
        $this->table('marketing_campaigns')
            ->removeColumn('archived')
            ->removeColumn('template_body')
            ->removeColumn('template_styles')
            ->update();
    }
}
