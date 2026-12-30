<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddCdePublicLinks extends BaseMigration
{
    /**
     * Sharing within the project does not enable public access by default.
     */
    public function change(): void
    {
        $this->table('cde_documents')
            ->addColumn('public_link_nonce', 'string', ['limit' => 32, 'null' => true])
            ->update();
    }
}
