<?php
declare(strict_types=1);

namespace Marketing\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

/**
 * Subscribers of the first company: two with "news", one with "vip", one unsubscribed with "news".
 */
class MarketingSubscribersFixture extends TestFixture
{
    /**
     * @return void
     */
    public function init(): void
    {
        $base = [
            'owner_id' => COMPANY_FIRST, 'contact_id' => null, 'status' => 'subscribed', 'status_changed' => null,
            'status_reason' => null, 'notes' => null,
            'created' => '2026-12-01 08:00:00', 'modified' => '2026-12-01 08:00:00',
        ];
        $this->records = [
            ['id' => MARKETING_SUBSCRIBER_1, 'email' => 'ana@example.com', 'name' => 'Ana Novak'] + $base,
            ['id' => MARKETING_SUBSCRIBER_2, 'email' => 'bojan@example.com', 'name' => null] + $base,
            ['id' => MARKETING_SUBSCRIBER_3, 'email' => 'cene@example.com', 'name' => 'Cene'] + $base,
            ['id' => MARKETING_SUBSCRIBER_4, 'email' => 'dana@example.com', 'name' => 'Dana', 'status' => 'unsubscribed'] + $base,
        ];
        parent::init();
    }
}
