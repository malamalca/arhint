<?php
declare(strict_types=1);

namespace Marketing\Controller;

use Cake\I18n\DateTime;

/**
 * Campaign comparison by start date, including archived campaigns.
 */
class DashboardController extends AppController
{
    /**
     * @return void
     */
    public function index(): void
    {
        $request = $this->getRequest();
        $days = $request->getQuery('days');
        $days = in_array($days, ['30', '90', '365', '0'], true) ? (int)$days : 365;
        $since = $days ? DateTime::now()->startOfDay()->subDays($days - 1) : null;
        $selected = array_filter((array)$request->getQuery('campaigns', []), 'is_string');
        $sort = $request->getQuery('sort');
        $sort = in_array($sort, ['sent', 'clicked', 'bounced', 'unsubscribed', 'failed'], true) ? $sort : 'started';

        /** @var \Marketing\Model\Table\MarketingMessagesTable $messages */
        $messages = $this->fetchTable('Marketing.MarketingMessages');
        $scope = $messages->Campaigns->find()->select(['id'])->where([
            'owner_id' => $this->ownerId(), 'started IS NOT' => null,
        ]);
        if ($since) {
            $scope->where(['started >=' => $since]);
        }
        /** @var \Marketing\Model\Table\MarketingClicksTable $clicks */
        $clicks = $this->fetchTable('Marketing.MarketingClicks');
        $clicks->analyzeCampaigns(campaigns: $scope);
        $campaigns = $messages->comparison($this->ownerId(), $since);
        $available = count($campaigns);
        if ($selected) {
            $campaigns = array_intersect_key($campaigns, array_flip($selected));
        }
        $totals = ['sent' => 0, 'tracked' => 0, 'clicked' => 0, 'bounced' => 0, 'unsubscribed' => 0, 'failed' => 0];
        foreach ($campaigns as $row) {
            foreach ($totals as $key => $count) {
                $totals[$key] += $row[$key];
            }
        }
        $rates = static function (array $row): array {
            foreach (['clicked', 'bounced', 'unsubscribed'] as $key) {
                $base = $key === 'clicked' ? $row['tracked'] : $row['sent'];
                $row['rates'][$key] = $base ? 100 * $row[$key] / $base : null;
            }

            return $row;
        };
        $totals = $rates($totals);
        $campaigns = array_map($rates, $campaigns);
        if ($sort !== 'started') {
            $value = static fn(array $row) => in_array($sort, ['sent', 'failed'], true)
                ? $row[$sort] : ($row['rates'][$sort] ?? -1);
            uasort($campaigns, static fn($a, $b) => $value($b) <=> $value($a));
        }
        $this->set(compact('campaigns', 'totals', 'available', 'days', 'sort', 'selected'));
    }
}
