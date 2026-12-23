<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Marketing: subscribers, e-mail templates, sending providers, campaigns, the message queue and click tracking.
 */
class CreateMarketingTables extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $uuid = fn(bool $null = false, ?string $comment = null) => array_filter([
            'default' => null, 'null' => $null, 'comment' => $comment,
        ], fn($v) => $v !== null);

        $this->table('marketing_subscribers', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', $uuid())
            ->addColumn('owner_id', 'uuid', $uuid())
            ->addColumn('contact_id', 'uuid', $uuid(true, 'Crm contact the subscriber was imported from'))
            ->addColumn('email', 'string', ['default' => null, 'limit' => 200, 'null' => false])
            ->addColumn('name', 'string', ['default' => null, 'limit' => 200, 'null' => true])
            ->addColumn('tags', 'string', [
                'default' => null, 'limit' => 1000, 'null' => true,
                'comment' => 'Tags as ",tag1,tag2," (lower case) so one tag is found with LIKE',
            ])
            ->addColumn('status', 'string', [
                'default' => 'subscribed', 'limit' => 20, 'null' => false,
                'comment' => 'subscribed, unsubscribed, bounced, complained',
            ])
            ->addColumn('status_changed', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('status_reason', 'string', ['default' => null, 'limit' => 500, 'null' => true])
            ->addColumn('notes', 'text', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['owner_id', 'email'], ['unique' => true])
            ->addIndex(['owner_id', 'status'])
            ->create();

        $this->table('marketing_templates', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', $uuid())
            ->addColumn('owner_id', 'uuid', $uuid())
            ->addColumn('title', 'string', ['default' => null, 'limit' => 200, 'null' => false])
            ->addColumn('body', 'text', [
                'default' => null, 'limit' => 16777215, 'null' => true,
                'comment' => 'HTML of the body with {{content}}, {{name}}, {{email}}, {{unsubscribe_url}}',
            ])
            ->addColumn('styles', 'text', ['default' => null, 'null' => true, 'comment' => 'CSS for <head>'])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['owner_id'])
            ->create();

        $this->table('marketing_providers', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', $uuid())
            ->addColumn('owner_id', 'uuid', $uuid())
            ->addColumn('title', 'string', ['default' => null, 'limit' => 200, 'null' => false])
            ->addColumn('kind', 'string', [
                'default' => 'cakephp', 'limit' => 20, 'null' => false,
                'comment' => 'cakephp, smtp, ses, mailgun, sendgrid, brevo',
            ])
            ->addColumn('settings', 'text', [
                'default' => null, 'null' => true, 'comment' => 'Encrypted JSON with the credentials of the kind',
            ])
            ->addColumn('per_second', 'decimal', [
                'default' => 1, 'precision' => 8, 'scale' => 2, 'null' => false,
                'comment' => 'Maximum send rate in messages per second',
            ])
            ->addColumn('per_hour', 'integer', ['default' => null, 'null' => true, 'comment' => 'Empty: no limit'])
            ->addColumn('per_day', 'integer', ['default' => null, 'null' => true, 'comment' => 'Empty: no limit'])
            ->addColumn('webhook_token', 'string', [
                'default' => null, 'limit' => 64, 'null' => true,
                'comment' => 'Secret part of the URL for bounce and complaint notifications',
            ])
            ->addColumn('is_default', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['owner_id'])
            ->create();

        $this->table('marketing_campaigns', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', $uuid())
            ->addColumn('owner_id', 'uuid', $uuid())
            ->addColumn('name', 'string', ['default' => null, 'limit' => 200, 'null' => false])
            ->addColumn('subject', 'string', ['default' => null, 'limit' => 255, 'null' => false])
            ->addColumn('from_name', 'string', ['default' => null, 'limit' => 200, 'null' => true])
            ->addColumn('from_email', 'string', ['default' => null, 'limit' => 200, 'null' => false])
            ->addColumn('reply_to', 'string', ['default' => null, 'limit' => 200, 'null' => true])
            ->addColumn('template_id', 'uuid', $uuid(true))
            ->addColumn('provider_id', 'uuid', $uuid(true, 'Empty: the default provider, else CakePHP e-mail'))
            ->addColumn('tags', 'string', [
                'default' => null, 'limit' => 1000, 'null' => true,
                'comment' => 'Recipients: subscribers with at least one of the tags (",a,b,"); empty: all',
            ])
            ->addColumn('track_clicks', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('content', 'text', ['default' => null, 'limit' => 16777215, 'null' => true])
            ->addColumn('status', 'string', [
                'default' => 'draft', 'limit' => 20, 'null' => false,
                'comment' => 'draft, scheduled, sending, paused, sent, cancelled',
            ])
            ->addColumn('scheduled', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('started', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('finished', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['owner_id', 'status'])
            ->create();

        $this->table('marketing_messages', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', $uuid())
            ->addColumn('campaign_id', 'uuid', $uuid())
            ->addColumn('subscriber_id', 'uuid', $uuid(true))
            ->addColumn('email', 'string', ['default' => null, 'limit' => 200, 'null' => false])
            ->addColumn('name', 'string', ['default' => null, 'limit' => 200, 'null' => true])
            ->addColumn('status', 'string', [
                'default' => 'queued', 'limit' => 20, 'null' => false,
                'comment' => 'queued, sent, failed, skipped, bounced, complained',
            ])
            ->addColumn('attempts', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('next_attempt', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('error', 'string', ['default' => null, 'limit' => 1000, 'null' => true])
            ->addColumn('provider_id', 'uuid', $uuid(true))
            ->addColumn('provider_message_id', 'string', ['default' => null, 'limit' => 255, 'null' => true])
            ->addColumn('sent', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('clicks', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addColumn('modified', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['campaign_id', 'subscriber_id'], ['unique' => true])
            ->addIndex(['campaign_id', 'status'])
            ->addIndex(['provider_id', 'sent'])
            ->addIndex(['provider_message_id'])
            ->create();

        $this->table('marketing_links', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', $uuid())
            ->addColumn('campaign_id', 'uuid', $uuid())
            ->addColumn('url', 'text', ['default' => null, 'null' => false])
            ->addColumn('url_hash', 'string', ['default' => null, 'limit' => 64, 'null' => false])
            ->addColumn('position', 'integer', ['default' => 0, 'null' => false, 'comment' => 'Order in the content'])
            ->addColumn('clicks', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('unique_clicks', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['campaign_id', 'url_hash'], ['unique' => true])
            ->create();

        $this->table('marketing_clicks', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'uuid', $uuid())
            ->addColumn('campaign_id', 'uuid', $uuid())
            ->addColumn('link_id', 'uuid', $uuid())
            ->addColumn('message_id', 'uuid', $uuid())
            ->addColumn('ip', 'string', ['default' => null, 'limit' => 45, 'null' => true])
            ->addColumn('user_agent', 'string', ['default' => null, 'limit' => 500, 'null' => true])
            ->addColumn('created', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['link_id', 'message_id'])
            ->addIndex(['campaign_id', 'created'])
            ->create();
    }
}
