<?php
declare(strict_types=1);

namespace Expenses\Test\TestCase\Policy;

use App\Model\Entity\User;
use Cake\TestSuite\TestCase;
use Expenses\Model\Entity\BookingOrder;
use Expenses\Model\Entity\BookingOrderEntry;
use Expenses\Policy\BookingOrderEntryPolicy;
use Expenses\Policy\BookingOrderPolicy;

/**
 * One rule for drafts and their entries: own company, opener or administrator.
 */
class BookingOrderPolicyTest extends TestCase
{
    private const COMPANY = '00000000-0000-0000-0000-00000000000a';

    /**
     * @param string $id User id.
     * @param int $privileges Privileges (5 or less is an administrator).
     * @return \App\Model\Entity\User
     */
    private function user(string $id, int $privileges): User
    {
        return new User(['id' => $id, 'company_id' => self::COMPANY, 'privileges' => $privileges], ['guard' => false]);
    }

    /**
     * @return void
     */
    public function testSameRulesForOrderAndEntries(): void
    {
        $order = new BookingOrder([
            'id' => 'o1', 'owner_id' => self::COMPANY, 'opener_id' => 'u-opener', 'status' => 'draft',
        ], ['markNew' => false, 'guard' => false]);
        $entry = new BookingOrderEntry(
            ['booking_order_id' => 'o1', 'booking_order' => $order],
            ['markNew' => false, 'guard' => false],
        );
        $orders = new BookingOrderPolicy();
        $entries = new BookingOrderEntryPolicy();

        foreach (
            [
                'opener' => [$this->user('u-opener', 10), true],
                'admin' => [$this->user('u-admin', 5), true],
                'other user' => [$this->user('u-other', 10), false],
            ] as $who => [$user, $allowed]
        ) {
            $this->assertSame($allowed, $orders->canEdit($user, $order), $who . ' edit');
            $this->assertSame($allowed, $orders->canPost($user, $order), $who . ' post');
            $this->assertSame($allowed, $orders->canDelete($user, $order), $who . ' delete');
            $this->assertSame($allowed, $entries->canEdit($user, $entry), $who . ' edit entry');
            $this->assertSame($allowed, $entries->canDelete($user, $entry), $who . ' delete entry');
        }

        $order->status = 'posted';
        $this->assertFalse($orders->canEdit($this->user('u-admin', 5), $order));
        $this->assertFalse($entries->canEdit($this->user('u-admin', 5), $entry));
    }
}
