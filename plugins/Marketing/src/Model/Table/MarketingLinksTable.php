<?php
declare(strict_types=1);

namespace Marketing\Model\Table;

use Cake\ORM\Table;
use Marketing\Model\Entity\MarketingLink;

/**
 * @method \Marketing\Model\Entity\MarketingLink newEmptyEntity()
 */
class MarketingLinksTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('marketing_links');
        $this->setDisplayField('url');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);
    }

    /**
     * The tracked links of a campaign by URL, created for the URLs that have none yet.
     *
     * @param string $campaignId Campaign.
     * @param array<string> $urls URLs in the order of the content.
     * @return array<string, \Marketing\Model\Entity\MarketingLink>
     */
    public function forUrls(string $campaignId, array $urls): array
    {
        $links = [];
        foreach ($this->find()->where(['campaign_id' => $campaignId])->all() as $link) {
            /** @var \Marketing\Model\Entity\MarketingLink $link */
            $links[$link->url] = $link;
        }
        $position = count($links);
        foreach ($urls as $url) {
            if (isset($links[$url])) {
                continue;
            }
            $link = $this->newEntity([
                'campaign_id' => $campaignId,
                'url' => $url,
                'url_hash' => hash('sha256', $url),
                'position' => $position++,
            ]);
            $links[$url] = $this->saveOrFail($link);
        }

        /** @var array<string, \Marketing\Model\Entity\MarketingLink> $links */
        return $links;
    }

    /**
     * @param \Marketing\Model\Entity\MarketingLink $link Link.
     * @return string
     */
    public static function label(MarketingLink $link): string
    {
        return mb_strimwidth($link->url, 0, 90, '…');
    }
}
