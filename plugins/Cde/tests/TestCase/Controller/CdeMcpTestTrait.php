<?php
declare(strict_types=1);

namespace Cde\Test\TestCase\Controller;

use App\Mcp\Exception\ToolException;
use App\Mcp\McpContext;
use App\Mcp\ToolRegistry;
use App\Model\Entity\McpGrant;
use App\Service\McpAccess;
use Dom\HTMLDocument;

/**
 * Exercise MCP against the same project, account fixtures and mocked File Station as the portal.
 */
trait CdeMcpTestTrait
{
    private function mcpContext(string $user = USER_ADMIN, string $scope = 'write'): McpContext
    {
        $grant = new McpGrant();
        $grant->set('scope', $scope, ['guard' => false]);

        return new McpContext(new McpAccess($grant, $this->fetchTable('Users')->get($user)));
    }

    private function cdeCall(string $name, array $args = [], string $user = USER_ADMIN, string $scope = 'write'): array
    {
        $context = $this->mcpContext($user, $scope);
        $tool = (new ToolRegistry())->get($name, $context);
        if ($name !== 'list_cde_projects') {
            $args += ['project_id' => self::PROJECT];
        }

        return json_decode($tool->run($args, $context), true, flags: JSON_THROW_ON_ERROR);
    }

    private function denied(string $name, array $args, string $user = USER_ADMIN, string $scope = 'write'): void
    {
        try {
            $this->cdeCall($name, $args, $user, $scope);
            $this->fail("Expected refusal for $name");
        } catch (ToolException $e) {
            $this->assertNull($e->getPrevious(), $e->getPrevious()?->getMessage() ?? '');
        }
    }

    public function testMcpSubmitAndApproveOwnDocument(): void
    {
        $this->link();
        $registry = new ToolRegistry();
        $reader = $this->mcpContext(USER_ADMIN, 'read');
        $names = array_column($registry->descriptors($reader), 'name');
        $this->assertContains('read_cde_revision', $names);
        $this->assertNotContains('publish_cde_revision', $names);
        $this->assertSame(self::PROJECT, $this->cdeCall('list_cde_projects')['items'][0]['project_id']);
        $this->assertSame('administrator', $this->cdeCall('get_cde_project')['role']);
        $stage = ['stage' => 'PZI'];
        $file = $stage + ['path' => 'ARC/Plan.pdf'];
        $this->assertSame(1, $this->cdeCall('list_cde_files', $stage + ['recursive' => true, 'q' => 'Plan.pdf'])['total']);
        $chunk = $this->cdeCall('read_cde_file', $file + ['length' => 2]);
        $this->assertSame('da', base64_decode($chunk['data']));
        $this->assertSame(2, $chunk['next_offset']);
        $this->denied('read_cde_file', $file + ['checksum' => 'stale']);
        $this->denied('read_cde_file', $stage + ['path' => '../Private.pdf']);
        $submit = $file + ['size' => 4, 'mtime' => 500, 'purpose' => 'construction'];
        $commit = ['dry_run' => false];
        $this->denied('submit_cde_file', $submit + $commit, USER_ADMIN, 'read');
        $this->assertTrue($this->cdeCall('submit_cde_file', $submit)['dry_run']);
        $this->assertSame([], $this->contents);
        $this->assertSame(0, $this->fetchTable('Cde.Revisions')->find()->count());
        $created = $this->cdeCall('submit_cde_file', $submit + $commit)['result'];
        $rev = ['revision_id' => $created['revision_id']];
        $this->assertSame('data', base64_decode($this->cdeCall('read_cde_revision', $rev)['data']));
        $this->assertSame(1, $this->cdeCall('list_cde_revisions', $stage + ['state' => 'mine'])['total']);
        $details = $this->cdeCall('get_cde_revision', $rev);
        $this->assertTrue($details['canDecide']);
        $this->assertTrue($details['canPublishDirectly']);
        $comment = $rev + ['decision' => 'comment', 'comment' => 'Internal note', 'review_version' => 0];
        $this->assertTrue($this->cdeCall('review_cde_revision', $comment)['dry_run']);
        $this->assertSame([], $this->cdeCall('get_cde_revision', $rev)['events']);
        $this->cdeCall('review_cde_revision', $comment + $commit);
        $this->denied('review_cde_revision', $comment + $commit);
        $this->assertSame('Internal note', $this->cdeCall('get_cde_revision', $rev)['events'][0]['comment']);
        $share = $rev + ['review_version' => 1];
        $this->assertTrue($this->cdeCall('share_cde_revision', $share)['dry_run']);
        $this->assertCount(1, $this->contents);
        $this->cdeCall('share_cde_revision', $share + $commit);
        $publish = $rev + ['review_version' => 2];
        $this->denied('publish_cde_revision', $publish + $commit);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'viewer', 'cde_stages' => ['PZI'],
        ]);
        $this->denied('read_cde_revision', $rev, USER_COMMON);
        $this->cdeCall('publish_cde_revision', $publish + $commit + ['construction' => true]);
        $public = $this->cdeCall('get_cde_revision', $rev, USER_COMMON, 'read');
        $this->assertSame([], $public['events']);
        $this->assertSame([], $public['receipts']);
        $this->assertArrayNotHasKey('storage_path', $public);
        $this->assertNotEmpty($this->cdeCall('list_cde_activity', $stage, USER_COMMON)['items']);
        $this->cdeCall('acknowledge_cde_revision', $rev + $commit, USER_COMMON);
        $this->assertNotNull($this->cdeCall('get_cde_revision', $rev, USER_COMMON)['my_receipt']['acknowledged']);
        $this->assertTrue($this->cdeCall('check_cde_issue', $rev)['valid']);
        $this->assertSame(1, $this->cdeCall('list_cde_revisions', $stage + ['state' => 'site'])['total']);
        $this->cdeCall('transfer_cde_revision', $rev + $commit + ['target' => 'DGD/link']);
        $this->assertCount(1, $this->cdeCall('get_cde_project')['stages']['DGD']['links']);
        $withdraw = $rev + ['state' => 'published', 'review_version' => 3, 'comment' => 'Obsolete'];
        $this->cdeCall('withdraw_cde_revision', $withdraw);
        $this->assertTrue($this->cdeCall('check_cde_issue', $rev)['valid']);
        $this->cdeCall('withdraw_cde_revision', $withdraw + $commit);
        $this->assertTrue($this->cdeCall('check_cde_issue', $rev)['revoked']);
        $this->denied('read_cde_revision', $rev, USER_COMMON);
        $this->assertFalse($this->cdeCall('check_cde_issue', $rev, USER_COMMON)['valid']);
    }

    public function testMcpScopeAndIndependentReview(): void
    {
        $this->link();
        $stage = ['stage' => 'PZI'];
        $file = $stage + ['path' => 'ARC/Plan.pdf'];
        $write = ['dry_run' => false];
        $this->denied('get_cde_project', [], USER_COMMON);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->assertSame('ARC', $this->cdeCall('list_cde_files', $stage, USER_COMMON)['folder']);
        $this->denied('read_cde_file', $stage + ['path' => 'STR/Frame.ifc'], USER_COMMON);
        $this->denied('list_cde_files', ['stage' => 'DGD'], USER_COMMON);
        $this->denied('get_cde_permissions', [], USER_COMMON);
        $this->denied('list_cde_activity', $stage + ['audit' => true], USER_COMMON);
        $this->fetchTable('Cde.Spaces')->updateAll(['independent_review' => true], ['project_id' => self::PROJECT]);
        $submission = $this->cdeCall('submit_cde_file', $file + $write + [
            'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ])['result'];
        $rev = ['revision_id' => $submission['revision_id']];
        $this->assertTrue($this->cdeCall('get_cde_revision', $rev)['independentRequired']);
        $this->denied('publish_cde_revision', $rev + $write + ['review_version' => 0, 'direct' => true]);
        $this->denied('share_cde_revision', $rev + $write + ['review_version' => 0], USER_COMMON);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->denied('read_cde_revision', $rev, USER_COMMON);
        $this->cdeCall('review_cde_revision', $rev + $write + [
            'decision' => 'assigned', 'review_version' => 0, 'reviewer_id' => USER_COMMON,
        ]);
        $this->assertTrue($this->cdeCall('get_cde_revision', $rev, USER_COMMON)['canDecide']);
        $this->cdeCall('share_cde_revision', $rev + $write + ['review_version' => 1], USER_COMMON);
        $this->denied('publish_cde_revision', $rev + $write + ['review_version' => 2], USER_COMMON);
        $this->denied('publish_cde_revision', $rev + $write + ['review_version' => 2]);
    }

    public function testMcpSettingsAndFileActions(): void
    {
        $this->link();
        $write = ['dry_run' => false];
        $stage = ['stage' => 'PZI'];
        $file = $stage + ['path' => 'ARC/Added.pdf'];
        $settings = $this->cdeCall('get_cde_settings');
        $this->assertSame('Building', $settings['space']['folder']);
        $this->assertNotEmpty($this->cdeCall('get_cde_permissions')['items']);
        $this->assertTrue($this->cdeCall('scan_cde_exports')['dry_run']);
        $this->assertFalse($this->fetchTable('Cde.Spaces')->get(self::PROJECT)->scan_requested);
        $upload = $stage + ['folder' => 'ARC', 'filename' => 'Added.pdf', 'base64' => base64_encode('test')];
        $preview = $this->cdeCall('upload_cde_file', $upload);
        $this->assertArrayNotHasKey('base64', $preview['result']['arguments']);
        $this->assertSame([], $this->contents);
        $this->cdeCall('upload_cde_file', $upload + $write);
        $this->assertSame('test', $this->contents[self::ROOT . '/ARC/Added.pdf']);
        $this->cdeCall('register_cde_document', $file + $write);
        $docs = $this->cdeCall('list_cde_documents', $stage);
        $doc = ['document_id' => $docs['items'][0]['document_id']];
        $this->assertSame(0, $this->cdeCall('get_cde_document', $doc)['edit_version']);
        $update = $doc + ['edit_version' => 0, 'title' => 'Test drawing'];
        $this->cdeCall('update_cde_document', $update + $write);
        $this->denied('update_cde_document', $update + $write);
        $this->assertSame('Test drawing', $this->cdeCall('get_cde_document', $doc)['metadata']['title']);
        $move = $file + $write + ['size' => 4, 'mtime' => 500];
        $this->cdeCall('move_cde_file', $move + ['operation' => 'trash']);
        $this->assertSame(1, $this->cdeCall('list_cde_files', $stage + ['trash' => true, 'q' => 'Added', 'recursive' => true])['total']);
        $this->cdeCall('move_cde_file', $move + ['operation' => 'restore']);
        $this->assertNotEmpty($this->cdeCall('list_cde_activity', $stage + ['audit' => true])['items']);
        $this->cdeCall('set_cde_export_folder', $stage + $write + ['folder' => 'ARC', 'enabled' => true]);
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->cdeCall('list_cde_exports', $stage + ['q' => 'Added'])['items'][0];
        $previewUrl = self::URL . 'preview/' . self::PROJECT . '/PZI?path=ARC%2FAdded.pdf';
        $this->get($previewUrl);
        $this->assertResponseContains('/submit/' . self::PROJECT . '/' . $entry['entry_id']);
        $this->assertResponseContains($entry['checksum']);
        $result = $this->cdeCall('submit_cde_export', $write + [
            'entry_id' => $entry['entry_id'], 'checksum' => $entry['checksum'], 'purpose' => 'review',
        ]);
        $this->assertSame($doc['document_id'], $result['result']['document_id']);
        $this->assertSame('published', $this->cdeCall('publish_cde_revision', $write + [
            'revision_id' => $result['result']['revision_id'], 'review_version' => 0, 'direct' => true,
        ])['result']['state']);
        $config = ['stages' => [['code' => 'PZI', 'status' => 'hold']]];
        $this->denied('configure_cde_space', $write + $config + ['version' => $settings['version']]);
        $this->cdeCall('configure_cde_space', $write + $config + ['version' => $this->cdeCall('get_cde_settings')['version']]);
        $this->denied('upload_cde_file', $upload);
        $this->assertSame('hold', $this->cdeCall('get_cde_project')['stages']['PZI']['status']);
        $this->get($previewUrl);
        $this->assertResponseNotContains('/submit/');
        $this->assertResponseNotContains('/submit-working/');
    }

    public function testCatalogAndPreviewSubmission(): void
    {
        $this->link();
        $path = 'ARC/Plan.pdf';
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', compact('path'));
        $catalog = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog&state=wip';
        $this->get($catalog);
        $this->assertResponseContains('data-submission=');
        $this->assertResponseContains(__d('cde', 'Submit revision'));
        $preview = self::URL . 'preview/' . self::PROJECT . '/PZI?path=ARC%2FPlan.pdf';
        $this->get($preview . '&submission=1');
        $this->assertResponseOk();
        $this->assertResponseNotContains('<header');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $form = $page->querySelector('details > form');
        $this->assertNotNull($form);
        $this->assertSame('4', $form->querySelector('input[name=size]')->getAttribute('value'));
        $this->assertSame('500', $form->querySelector('input[name=mtime]')->getAttribute('value'));
        $this->assertNotNull($form->querySelector('select[name=reviewer_id]'));
        $this->get($preview);
        $this->assertResponseContains('/submit-working/');
        $this->get($preview . '&from=trash');
        $this->assertResponseNotContains('/submit-working/');
        $this->post($form->getAttribute('action'), compact('path') + ['size' => 4, 'mtime' => 500, 'purpose' => 'review']);
        $this->get($preview);
        $this->assertResponseNotContains('/submit-working/');
        $this->get($catalog);
        $this->assertResponseNotContains('data-submission=');
    }
}
