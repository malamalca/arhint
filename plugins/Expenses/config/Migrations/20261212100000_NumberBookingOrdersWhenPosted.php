<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Booking orders get their number when posted; drafts have none, so deleted drafts leave no gaps.
 */
class NumberBookingOrdersWhenPosted extends BaseMigration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->table('booking_orders')
            ->changeColumn('no', 'string', ['default' => null, 'limit' => 50, 'null' => true])
            ->update();
        $this->execute("UPDATE booking_orders SET no = NULL WHERE status = 'draft'");
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->execute("UPDATE booking_orders SET no = CONCAT('D-', LEFT(id, 8)) WHERE no IS NULL");
        $this->table('booking_orders')
            ->changeColumn('no', 'string', ['default' => null, 'limit' => 50, 'null' => false])
            ->update();
    }
}
