<?php
declare(strict_types=1);

namespace Cde\Test\TestCase\Controller;

use Cake\Cache\Cache;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\I18n\I18n;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Cde\Command\NotifyCommand;
use Cde\Command\RelocateCommand;
use Cde\Command\ScanCommand;
use Cde\Lib\FileStation;
use Cde\Lib\Location;
use Cde\Lib\Register;
use Cde\Lib\ReviewAnnotation;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Cde\Lib\SyncPlan;
use Dom\HTMLDocument;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use TCPDF;
use ZipArchive;

class DocumentsControllerTest extends TestCase
{
    use EmailTrait;
    use IntegrationTestTrait;
    use CdeMcpTestTrait;

    private const PROJECT = '4dd53305-9715-4be4-b169-20defe113d2b';
    private const OTHER = '4dd53305-9715-4be4-b169-20defe113d2a';
    private const ROOT = '/Projects/Building/03_PZI/01_WIP';
    private const TRASH = '/Projects/Building/_CDE_STORAGE/_TRASH/03_PZI';
    private const URL = '/cde/documents/';

    protected array $fixtures = ['app.Users', 'plugin.Projects.Projects', 'plugin.Projects.ProjectsUsers'];
    private array $tree = [];
    private array $created = [];
    private array $deleted = [];
    private array $config;
    private array $contents = [];
    private array $listed = [];
    private int $downloads = 0;
    private array $httpErrors = [];
    private array $outages = [];
    private int $existsCode = 1805;
    private int $mtime = 500;
    private array $modified = [];
    private string $multipart = '';

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->config = (array)Configure::read('Cde');
        Configure::write('Cde', [
            'url' => 'https://nas.example.test:5001', 'account' => 'test', 'password' => 'test',
            'roots' => [COMPANY_FIRST => '/Projects'], 'stableSeconds' => 60,
            'extensions' => ['pdf'], 'maxUploadBytes' => 1024,
            'http' => new MockHttpClient($this->respond(...)),
        ]);
        $this->tree = [
            '/Projects' => ['Building' => null, 'README.pdf' => 10],
            '/Projects/Building' => [],
            self::ROOT => ['ARC' => null, 'STR' => null, 'draft.tmp' => 5, '~pending.pdf' => 8],
            self::ROOT . '/ARC' => ['Plan.pdf' => 4, 'Models' => null],
            self::ROOT . '/ARC/Models' => ['House.ifc' => 4],
            self::ROOT . '/STR' => ['Frame.ifc' => 4],
            '/Projects/Building/02_DGD/01_WIP' => ['Other.pdf' => 4],
            '/Projects/Building/02_DGD/02_SHARED' => [],
            '/Projects/Building/03_PZI/02_SHARED' => [],
        ];
        $this->enableSecurityToken();
        $this->enableCsrfToken();
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        $this->fetchTable('Cde.StageLinks')->deleteAll(['project_id' => self::PROJECT]);
        $this->fetchTable('Cde.Notifications')->deleteAll(['id >' => 0]);
        $this->fetchTable('Cde.ActivityLogs')->deleteAll(['id >' => 0]);
        $this->fetchTable('Cde.ReviewEvents')->deleteAll(['id >' => 0]);
        $this->fetchTable('Cde.Revisions')->deleteAll(['number >' => 0]);
        $this->fetchTable('Cde.Documents')->deleteAll(['project_id' => self::PROJECT]);
        $this->fetchTable('Cde.Entries')->deleteAll(['project_id' => self::PROJECT]);
        $this->fetchTable('Cde.SynologyAccounts')->deleteAll(['company_id' => COMPANY_FIRST]);
        $this->fetchTable('Cde.Spaces')->deleteAll(['project_id IN' => [self::PROJECT, self::OTHER]]);
        Configure::write('Cde', $this->config);
        parent::tearDown();
    }

    /**
     * Validate the actual HTTP body without connecting to a NAS.
     */
    private function respond(string $method, string $url, array $options): MockResponse
    {
        $this->assertSame('POST', $method);
        $this->assertStringNotContainsString('?', $url);
        $body = $options['body'];
        if (is_callable($body)) {
            // DSM can reject multipart requests before reading the form fields.
            if (($options['normalized_headers']['cookie'] ?? []) !== ['Cookie: id=session-id']) {
                return new MockResponse('{"success":false,"error":{"code":119}}');
            }
            $this->multipart = '';
            while (($chunk = $body(8192)) !== '') {
                $this->multipart .= $chunk;
            }

            preg_match('/name="path"\r\n\r\n([^\r]+)/', $this->multipart, $folder);
            preg_match('/filename="([^"]+)"[^\r]*\r\n.*?\r\n\r\n(.*?)\r\n--/s', $this->multipart, $file);
            $path = $folder[1] . '/' . $file[1];
            if (isset($this->contents[$path]) && !str_contains($this->multipart, 'name="overwrite"')) {
                return new MockResponse('{"success":false,"error":{"code":' . $this->existsCode . '}}');
            }
            $this->contents[$path] = $file[2];
            $this->tree[$folder[1]][$file[1]] = strlen($file[2]);

            return new MockResponse('{"success":true}');
        }
        $this->assertArrayNotHasKey('cookie', $options['normalized_headers']);
        parse_str($body, $params);
        $data = [];
        if ($params['method'] !== 'login') {
            $this->assertSame('session-id', $params['_sid']);
        }
        switch ($params['method']) {
            case 'login':
                $data['sid'] = 'session-id';
                break;
            case 'create':
                foreach (json_decode($params['folder_path']) as $i => $folder) {
                    if ($folder === '/Projects') {
                        $this->assertSame('false', $params['force_parent']);
                        $this->tree[$folder . '/' . json_decode($params['name'])[$i]] = [];
                    }
                    $this->created[] = $folder . '/' . json_decode($params['name'])[$i];
                    if (str_starts_with($folder, self::TRASH) || str_contains($folder, '/_CDE_STORAGE/_WITHDRAWN/')) {
                        $name = json_decode($params['name'])[$i];
                        $this->tree[$folder][$name] = null;
                        $this->tree[$folder . '/' . $name] ??= [];
                    }
                }
                break;
            case 'start':
                $this->assertSame('SYNO.FileStation.CopyMove', $params['api']);
                $this->assertSame('3', $params['version']);
                $this->assertSame('true', $params['remove_src']);
                $this->assertArrayNotHasKey('overwrite', $params);
                $source = json_decode($params['path'])[0];
                $destination = json_decode($params['dest_folder_path']);
                $name = basename($source);
                $this->assertArrayHasKey($destination, $this->tree);
                $this->assertArrayNotHasKey($name, $this->tree[$destination]);
                $this->tree[$destination][$name] = $this->tree[dirname($source)][$name];
                unset($this->tree[dirname($source)][$name]);
                if (isset($this->contents[$source])) {
                    $this->contents[$destination . '/' . $name] = $this->contents[$source];
                    unset($this->contents[$source]);
                }
                $data['taskid'] = 'move-task';
                break;
            case 'status':
                $this->assertSame('move-task', json_decode($params['taskid']));
                $data['finished'] = true;
                break;
            case 'delete':
                $this->assertSame('SYNO.FileStation.Delete', $params['api']);
                $this->assertSame('false', $params['recursive']);
                $paths = json_decode($params['path']);
                $this->assertCount(1, $paths);
                $path = $paths[0];
                $this->assertSame([], $this->tree[$path]);
                $this->deleted[] = $path;
                unset($this->tree[$path], $this->tree[dirname($path)][basename($path)]);
                break;
            case 'list':
            case 'getinfo':
                $path = isset($params['path']) ? json_decode($params['path'])[0] : null;
                $folder = $path ? dirname($path) : json_decode($params['folder_path']);
                $this->listed[] = $folder;
                if (!isset($this->tree[$folder])) {
                    return new MockResponse('{"success":false,"error":{"code":408}}');
                }
                $files = [];
                foreach ($this->tree[$folder] as $name => $size) {
                    if ($path && $path !== $folder . '/' . $name) {
                        continue;
                    }
                    $files[] = [
                        'name' => (string)$name, 'path' => $folder . '/' . $name, 'isdir' => $size === null,
                        'additional' => [
                            'size' => $size,
                            'time' => ['mtime' => $this->modified[$folder . '/' . $name] ?? $this->mtime],
                        ],
                    ];
                }
                $offset = (int)($params['offset'] ?? 0);
                $data = ['offset' => $offset, 'total' => count($files), 'files' => array_slice($files, $offset, 2)];
                break;
            case 'download':
                $this->downloads++;
                $path = json_decode($params['path'])[0];
                if (in_array($path, $this->outages, true)) {
                    return new MockResponse('', ['error' => 'Connection timed out']);
                }

                if (in_array($path, $this->httpErrors, true)) {
                    return new MockResponse('', ['http_code' => 503]);
                }

                return new MockResponse($this->contents[$path] ?? 'data', [
                    'response_headers' => ['Content-Disposition: attachment'],
                ]);
            case 'logout':
                break;
            default:
                $this->fail('Unexpected operation');
        }

        return new MockResponse(json_encode(['success' => true, 'data' => $data], JSON_THROW_ON_ERROR));
    }

    /**
     * @return void
     */
    private function login(string $id): void
    {
        $this->session(['Auth' => $this->fetchTable('Users')->get($id)]);
    }

    /**
     * @return void
     */
    private function link(): void
    {
        $this->login(USER_ADMIN);
        $this->post(self::URL . 'setup/' . self::PROJECT, ['folder' => 'Building', 'stages' => ['PZI', 'DGD']]);
        $this->assertRedirect();
        $this->assertContains(self::ROOT . '/ARC', $this->created);
        $this->assertContains('/Projects/Building/_CDE_STORAGE', $this->created);
        $this->assertNotContains(self::ROOT . '/ARC/05_EXPORT', $this->created);
        $this->assertNotContains('/Projects/Building/02_DGD/04_ARCHIVE', $this->created);
    }

    /**
     * @return int
     */
    private function scan(int $now): int
    {
        $space = $this->fetchTable('Cde.Spaces')->get(self::PROJECT);

        return (new FileStation())->run(fn($fs) => (new Register($fs, new Location(COMPANY_FIRST)))->scan($space, $now));
    }

    private function linkLegacy(): void
    {
        $this->link();
        $spaces = $this->fetchTable('Cde.Spaces');
        $stages = $spaces->get(self::PROJECT)->stages;
        foreach (array_keys($stages) as $code) {
            unset($stages[$code]['exports']);
        }
        $spaces->updateAll(['stages' => $stages], ['project_id' => self::PROJECT]);
    }

    public function testLegacyExportsAreDetectedOnce(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/EXPORT'] = ['Top.pdf' => 4];
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = [];
        $this->scan(1000);
        $spaces = $this->fetchTable('Cde.Spaces');
        $this->assertSame(['EXPORT', 'ARC/05_EXPORT'], $spaces->get(self::PROJECT)->stages['PZI']['exports']);
        $this->post(self::URL . 'export-folder/' . self::PROJECT . '/PZI', ['path' => 'EXPORT', 'enabled' => '0']);
        $this->assertRedirect();
        $this->assertSame(0, $this->scan(1060));
        $this->assertSame(['ARC/05_EXPORT'], $spaces->get(self::PROJECT)->stages['PZI']['exports']);
        $this->assertSame(['Top.pdf' => 4], $this->tree[self::ROOT . '/EXPORT']);
    }

    public function testTopLevelExportFolderAndStageSettings(): void
    {
        $this->link();
        $this->tree[self::ROOT]['Final plans'] = null;
        $this->tree[self::ROOT . '/Final plans'] = ['Plan.pdf' => 4];
        $action = self::URL . 'export-folder/' . self::PROJECT . '/PZI';
        $this->post($action, ['path' => 'Final plans', 'enabled' => '1']);
        $this->assertRedirect();
        $this->scan(1000);
        $this->assertSame(1, $this->scan(1060));
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'tender', 'checksum' => $entry->checksum,
        ]);
        $doc = $this->fetchTable('Cde.Documents')->find()->firstOrFail();
        $this->assertSame('Plan.pdf', $doc->release_path);
        $spaces = $this->fetchTable('Cde.Spaces');
        $layout = $spaces->get(self::PROJECT)->stages;
        $this->post(self::URL . 'setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD'],
            'disciplines' => array_map(static fn($stage) => $stage['disciplines'], $layout),
            'status' => ['PZI' => 'hold'],
        ]);
        $this->assertSame(['Final plans'], $spaces->get(self::PROJECT)->stages['PZI']['exports']);
        $this->post($action, ['path' => 'Final plans', 'enabled' => '0']);
        $this->assertResponseCode(403);
    }

    public function testAutomaticRegistrationAndCatalogStates(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['Plan.PDF' => 4, 'Model.ifc' => 4, 'More' => null, 'Notes.txt' => 4];
        $this->tree[$folder . '/More'] = ['Other.IFCZIP' => 4, 'Details.dwg' => 4];
        $catalog = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog';
        $docs = $this->fetchTable('Cde.Documents');
        $revisions = $this->fetchTable('Cde.Revisions');
        $this->scan(1000);
        $this->assertSame(0, $docs->find()->count());
        $this->scan(1060);
        $this->scan(1120);
        $this->assertSame(4, $docs->find()->count());
        $this->assertSame(0, $revisions->find()->count());
        $this->assertSame(4, $this->fetchTable('Cde.ActivityLogs')->find()->where(['action' => 'registered'])->count());
        $this->assertSame(0, $this->fetchTable('Cde.Notifications')->find()->count());
        $path = 'ARC/05_EXPORT/Plan.PDF';
        $doc = $docs->find()->where(['path' => $path])->firstOrFail();
        $this->get($catalog . '&state=wip');
        $this->assertResponseOk();
        $this->assertResponseNotContains('tab=exports');
        $this->assertResponseNotContains('Notes.txt');
        $this->assertResponseContains('Details.dwg');
        $this->assertResponseContains('Other.IFCZIP');
        $this->assertResponseContains('Model.ifc');
        $this->assertResponseContains($path);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('#file-actions[popover=auto]'));
        $this->assertCount(4, $page->querySelectorAll('table.document-register tbody a.file[href*="/preview/"]'));
        $this->assertCount(4, $page->querySelectorAll('td .row-tools button[data-row-actions]'));
        $this->assertCount(4, $page->querySelectorAll('.row-tools a[href*="/document/"]'));
        $this->assertCount(4, $page->querySelectorAll('td template'));
        foreach (['wip', 'changed', 'review', 'shared', 'published', 'missing'] as $state) {
            $this->assertNotNull($page->querySelector('select[name=state] option[value="' . $state . '"]'));
        }
        $entry = $this->fetchTable('Cde.Entries')->find()->where(['path' => $path])->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $first = $revisions->find()->firstOrFail();
        $this->assertSame($doc->id, $first->document_id);
        $this->get($catalog . '&state=wip');
        $this->assertResponseNotContains($path);
        $this->get($catalog . '&state=review');
        $this->assertResponseContains($first->id);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $preview = $page->querySelector('td a.file')->getAttribute('href');
        $this->assertStringContainsString('/preview-revision/' . self::PROJECT . '/' . $first->id, $preview);
        $this->assertNotNull($page->querySelector('.revision-states a .review'));
        $this->assertNull($page->querySelector('td a.file .open-label'));
        $this->assertResponseNotContains('/submit/');
        $this->get($preview);
        $this->assertResponseOk();
        $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseContains('data-pdf=');
        $this->assertResponseNotContains('class="review-panel"');
        $this->assertResponseNotContains('/download/');
        $this->get($catalog . '&state=changed');
        $this->assertResponseNotContains($path);
        $this->contents[$folder . '/Plan.PDF'] = 'edit';
        $this->mtime++;
        $this->scan(1200);
        $this->get($catalog . '&state=changed');
        $this->assertResponseNotContains($path);
        $this->scan(1260);
        $this->get($catalog . '&state=changed');
        $this->assertResponseContains($path);
        $this->assertResponseContains(hash('sha256', 'edit'));
        $this->assertSame(1, $revisions->find()->count());
        unset($this->tree[$folder]['Plan.PDF']);
        $this->scan(1320);
        $this->get($catalog . '&state=missing');
        $this->assertResponseContains($doc->id);
        $this->assertResponseNotContains('/submit/');
        $this->assertResponseNotContains('/preview/');
        $this->assertResponseNotContains('/download/');
        $this->tree[$folder]['Plan.PDF'] = 4;
        $this->scan(1380);
        $this->scan(1440);
        $this->get($catalog . '&state=changed');
        $this->assertResponseContains($doc->id);
        $this->assertSame(4, $docs->find()->count());
        $this->assertSame(1, $docs->get($doc->id)->latest);
    }

    public function testExistingExportsRegisterOnlyInActiveStages(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['First.pdf' => 4, 'Second.pdf' => 4];
        $spaces = $this->fetchTable('Cde.Spaces');
        $documents = $this->fetchTable('Cde.Documents');
        $layout = $spaces->get(self::PROJECT)->stages;
        $layout['PZI']['status'] = 'hold';
        $spaces->updateAll(['stages' => $layout], ['project_id' => self::PROJECT]);
        $this->scan(1000);
        $this->scan(1060);
        $this->assertSame(0, $documents->find()->count());
        $layout = $spaces->get(self::PROJECT)->stages;
        $layout['PZI']['status'] = 'active';
        $spaces->updateAll(['stages' => $layout], ['project_id' => self::PROJECT]);
        $path = 'ARC/05_EXPORT/First.pdf';
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => $path]);
        $first = $documents->find()->firstOrFail();
        $documents->updateAll(['title' => 'Manual title'], ['id' => $first->id]);
        $this->scan(1120);
        $this->assertSame(2, $documents->find()->count());
        $this->assertSame('Manual title', $documents->get($first->id)->title);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=audit');
        $this->assertResponseOk();
        $this->assertResponseNotContains('00000000-0000-0000-0000-000000000000');
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Manual title');
        $this->assertResponseNotContains('Second.pdf');
        $this->assertResponseNotContains('/submit/');
    }

    public function testExportFolders(): void
    {
        $this->link();
        $root = self::ROOT . '/ARC';
        $this->tree[$root]['Plans'] = null;
        $this->tree[$root . '/Plans'] = ['PDF' => null, 'PDF-old' => null];
        $this->tree[$root . '/Plans/PDF'] = ['A.pdf' => 4];
        $this->tree[$root . '/Plans/PDF-old'] = ['B.pdf' => 4];
        $this->tree[$root . '/05_EXPORT'] = ['Ignored.pdf' => 4];
        $action = self::URL . 'export-folder/' . self::PROJECT . '/PZI';
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $path = 'ARC/Plans/PDF';
        $this->post($action, ['path' => 'ARC/../STR', 'enabled' => '1']);
        $this->assertResponseCode(403);
        $this->post($action, ['path' => 'ARC/Plan.pdf', 'enabled' => '1']);
        $this->assertRedirect();
        $this->post($action, ['path' => $path, 'enabled' => '1']);
        $this->assertRedirect();
        $this->get($index . '&folder=ARC/Plans');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $folder = $page->querySelector('a.file[title="ARC/Plans/PDF"]');
        $this->assertNotNull($folder->querySelector('use[href="#folder-export"]'));
        $this->assertSame(__d('cde', 'Export folder'), $folder->querySelector('small.export-folder')->textContent);
        $this->assertNotNull($page->querySelector('a.file[title="ARC/Plans/PDF-old"] use[href="#folder"]'));
        $this->assertNull($page->querySelector('.state .export-folder'));
        $this->assertResponseContains('export-folder/');
        $this->get($index . '&folder=' . $path);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('p > .export-folder use[href="#folder-export"]'));
        $this->scan(1000);
        $this->assertSame(1, $this->scan(1060));
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->assertSame($path . '/A.pdf', $entry->path);
        $this->get($index . '&tab=exports');
        $this->assertResponseContains('A.pdf');
        $this->assertResponseNotContains('B.pdf');
        $submit = self::URL . 'submit/' . self::PROJECT . '/' . $entry->id;
        $data = ['purpose' => 'tender', 'checksum' => $entry->checksum];
        $this->post($submit, $data);
        $this->assertRedirect();
        $this->post($action, ['path' => 'ARC/Plans', 'enabled' => '1']);
        $this->scan(1120);
        $this->assertSame(2, $this->scan(1180));
        $this->post($action, ['path' => 'ARC/Plans', 'enabled' => '0']);
        $this->post($action, ['path' => $path, 'enabled' => '0']);
        $this->post($submit, $data);
        $this->assertResponseCode(403);
        $this->assertSame(0, $this->scan(1240));
        $this->assertSame(1, $this->fetchTable('Cde.Revisions')->find()->count());
        $this->assertSame([], $this->deleted);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->post($action, ['path' => $path, 'enabled' => '1']);
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testCreateFromProjectAndFilterSelector(): void
    {
        $this->login(USER_ADMIN);
        $projects = $this->fetchTable('Projects.Projects');
        $projects->updateAll(['no' => '2026-01/A', 'title' => 'Hiša Čebelica – Žužemberk'], ['id' => self::PROJECT]);
        $this->get('/cde');
        $this->assertResponseOk();
        $this->assertResponseNotContains('First Project Title');
        $this->get('/projects/projects/view/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains(self::URL . 'create/' . self::PROJECT);
        $this->assertResponseContains(self::URL . 'setup/' . self::PROJECT);
        $this->post(self::URL . 'create/' . self::PROJECT, ['folder' => '../other']);
        $this->assertRedirect(['action' => 'setup', self::PROJECT]);
        $space = $this->fetchTable('Cde.Spaces')->get(self::PROJECT);
        $this->assertSame('2026-01_A_Hisa_Cebelica_Zuzemberk', $space->folder);
        $this->assertSame('/Projects/' . $space->folder, $this->created[0]);
        $this->assertContains('/Projects/' . $space->folder . '/00_PROJECT', $this->created);
        $this->assertSame([], $space->stages);
        $this->get('/projects/projects/view/' . self::PROJECT);
        $this->assertResponseNotContains(self::URL . 'create/' . self::PROJECT);
        $this->assertResponseContains(self::URL . 'index/' . self::PROJECT);
        $this->created = [];
        $this->post(self::URL . 'create/' . self::PROJECT);
        $this->assertEmpty($this->created);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseNotContains('First Project Title');
        $this->assertResponseContains(self::URL . 'setup/' . self::PROJECT);
        $this->post(self::URL . 'setup/' . self::PROJECT, [
            'version' => hash('sha256', '[]'), 'stages' => ['PZI'], 'disciplines' => ['PZI' => ['ARC']],
        ]);
        $this->assertContains('/Projects/' . $space->folder . '/03_PZI/01_WIP/ARC', $this->created);
        $this->post(self::URL . 'create/' . self::OTHER);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseContains('First Project Title');
        $projects->updateAll(['active' => false], ['id' => self::OTHER]);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseNotContains('First Project Title');
        $this->get('/cde');
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
    }

    /**
     * @return void
     */
    public function testCreateRejectsUnauthorizedInactiveAndConflictingNames(): void
    {
        $this->login(USER_COMMON);
        $url = self::URL . 'create/' . self::PROJECT;
        $this->post($url);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $projects = $this->fetchTable('Projects.Projects');
        $projects->updateAll(['active' => false], ['id' => self::PROJECT]);
        $this->post($url);
        $this->assertResponseCode(403);
        $projects->updateAll(['active' => true], ['id' => self::PROJECT]);
        $this->tree['/Projects']['2022-02_second_project_title'] = null;
        $this->post($url);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertEmpty($this->created);
        $this->assertFalse($this->fetchTable('Cde.Spaces')->exists(['project_id' => self::PROJECT]));
        $this->assertSame(255, strlen(Location::projectSlug('A-2', str_repeat('Č', 300))));
    }

    /**
     * @return void
     */
    public function testSetupReportsMissingShareAndAcceptsBareHost(): void
    {
        Configure::write('Cde.url', 'nas.example.test:5001');
        Configure::write('Cde.roots.' . COMPANY_FIRST, 'Projects/Absent/');
        $this->assertSame('https://nas.example.test:5001', FileStation::baseUrl());
        $this->login(USER_ADMIN);
        $this->get(self::URL . 'setup/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('role="alert"');
        $this->assertResponseContains('(408)');
        $this->assertResponseContains('/Projects/Absent');
        $this->assertResponseNotContains(__d('cde', 'No available project folders.'));
    }

    public function testYearFolderChoicesAndLink(): void
    {
        $this->login(USER_ADMIN);
        $url = self::URL . 'setup/';
        $this->tree['/Projects'] += ['2025' => null, '_p2026' => null, '_p26' => null];
        $this->tree['/Projects/2025'] = ['House' => null, '#recycle' => null, 'Plan.pdf' => 3];
        $this->tree['/Projects/_p2026'] = ['House' => null, 'School' => null];
        $this->tree['/Projects/_p2026/House'] = [];
        $this->get($url . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('value="Building"');
        $this->assertResponseContains('value="2025/House"');
        $this->assertResponseNotContains('value="2025"');
        $this->assertResponseNotContains('2025/Plan.pdf');
        $this->assertResponseNotContains('#recycle');
        $this->assertNotContains('/Projects/_p2026', $this->listed);
        Configure::write('Cde.roots.' . COMPANY_FIRST, '/Projects/_p{{year}}');
        $this->get($url . self::PROJECT);
        $this->assertResponseContains('<optgroup label="_p2026"');
        $this->assertResponseContains('value="_p2026/House"');
        $this->assertResponseContains('value="2025/House"');
        $this->assertNotContains('/Projects/_p26', $this->listed);
        $this->assertNotContains('/Projects/_p2026/House', $this->listed);
        $this->listed = [];
        $this->post($url . self::PROJECT, ['folder' => '_p2026/House', 'stages' => ['PID']]);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertNotContains('/Projects/2025', $this->listed);
        $this->assertContains('/Projects/_p2026/House/05_PID/01_WIP', $this->created);
        $space = $this->fetchTable('Cde.Spaces')->get(self::PROJECT);
        $this->assertSame('_p2026/House', $space->folder);
        $this->assertSame('_p2026/House', (new SyncPlan())->company(COMPANY_FIRST)['projects'][0]['folder']);
        Configure::write('Cde.roots.' . COMPANY_FIRST, ['path' => '/Projects', 'template' => '_p{{year}}']);
        $this->get($url . self::OTHER);
        $this->assertResponseNotContains('value="_p2026/House"');
        $this->assertResponseContains('value="_p2026/School"');
        Configure::write('Cde.roots.' . COMPANY_FIRST, '/Projects');
        $this->assertSame('/Projects/_p2026/House', (new Location(COMPANY_FIRST))->project($space));
        $this->get($url . self::OTHER);
        $this->assertResponseNotContains('value="_p2026"');
    }

    public function testYearFolderLinkRejectsInvalidOrStaleSelection(): void
    {
        $this->login(USER_ADMIN);
        $this->tree['/Projects']['2025'] = null;
        $this->tree['/Projects/2025'] = ['House' => null, 'Plan.pdf' => 5];
        $this->tree['/Projects/Building'] = ['House' => null];
        foreach (['2025', '2025/Removed', '2025/Plan.pdf', '2025/House/Sub', '2025/..', 'Building/House'] as $folder) {
            $this->post(self::URL . 'setup/' . self::PROJECT, ['folder' => $folder, 'stages' => ['PID']]);
            $this->assertRedirect(['action' => 'setup', self::PROJECT]);
        }
        $this->assertEmpty($this->created);
        $this->assertNotContains('/Projects/Building', $this->listed);
    }

    public function testExistingStageAndDisciplineFoldersArePreserved(): void
    {
        $this->login(USER_ADMIN);
        $url = self::URL . 'setup/' . self::PROJECT;
        $base = '/Projects/Building';
        $pid = $base . '/05_PID';
        $this->tree[$base] = ['05_PID' => null, '_CDE_STORAGE' => null];
        $this->tree[$pid] = ['01_WIP' => null, '03_PUBLISHED' => null];
        $this->tree[$pid . '/01_WIP'] = ['ARC' => null];
        $this->tree[$pid . '/01_WIP/ARC'] = [];
        $this->tree[$pid . '/03_PUBLISHED'] = [];
        $this->post($url, ['folder' => 'Building', 'stages' => ['PID'], 'disciplines' => ['PID' => ['ARC']]]);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertNotContains($base . '/_CDE_STORAGE', $this->created);
        $this->assertNotContains($pid, $this->created);
        $this->assertNotContains($pid . '/01_WIP', $this->created);
        $this->assertNotContains($pid . '/01_WIP/ARC', $this->created);
        $this->assertNotContains($pid . '/03_PUBLISHED', $this->created);
        $this->assertContains($pid . '/02_SHARED/ARC', $this->created);
        $this->tree[$pid . '/02_SHARED'] = ['ARC' => null];
        $this->tree[$pid . '/02_SHARED/ARC'] = [];
        $space = $this->fetchTable('Cde.Spaces')->get(self::PROJECT);
        $this->post($url, [
            'version' => hash('sha256', json_encode($space->stages, JSON_THROW_ON_ERROR)),
            'stages' => ['PID' => '0'],
        ]);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertSame([$pid . '/02_SHARED/ARC', $pid . '/02_SHARED'], $this->deleted);
    }

    public function testEmptyStageAndLegacyFoldersStayOnNas(): void
    {
        $this->login(USER_ADMIN);
        $url = self::URL . 'setup/' . self::PROJECT;
        $base = '/Projects/Building';
        $pid = $base . '/05_PID';
        $this->tree[$base] = ['05_PID' => null];
        $this->tree[$pid] = [];
        $this->post($url, ['folder' => 'Building', 'stages' => ['PID'], 'disciplines' => ['PID' => []]]);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertNotContains($pid, $this->created);
        $spaces = $this->fetchTable('Cde.Spaces');
        $space = $spaces->get(self::PROJECT);
        $this->tree[$base . '/02_DGD'] = [];
        $this->tree[$base . '/02_DGD/01_WIP'] = [];
        $layout = $space->stages + ['DGD' => ['folder' => '02_DGD', 'disciplines' => []]];
        $spaces->updateAll(['stages' => $layout], ['project_id' => self::PROJECT]);
        $this->listed = [];
        $this->post($url, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PID' => '0', 'DGD' => '0'],
        ]);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertContains($pid . '/01_WIP', $this->listed);
        $this->assertNotContains($pid, $this->listed);
        $this->assertNotContains($base . '/02_DGD/01_WIP', $this->listed);
        $this->assertEmpty($this->deleted);
    }

    /**
     * @return void
     */
    public function testStageDisciplines(): void
    {
        $this->login(USER_ADMIN);
        $url = self::URL . 'setup/' . self::PROJECT;
        $this->post($url, [
            'folder' => 'Building',
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD', 'DPP' => '0'],
            'disciplines' => ['PZI' => ['ARC', 'STR'], 'DGD' => ['ARC'], 'DPP' => ['ELE']],
        ]);
        $this->assertRedirect();
        $this->assertContains(self::ROOT . '/STR', $this->created);
        $this->assertNotContains('/Projects/Building/02_DGD/01_WIP/STR', $this->created);
        $this->assertNotContains('/Projects/Building/01_DPP/01_WIP/ELE', $this->created);
        $spaces = $this->fetchTable('Cde.Spaces');
        $before = $spaces->get(self::PROJECT);
        $this->assertSame(['ARC'], $before->stages['DGD']['disciplines']);
        $this->scan(1000);
        $this->scan(1060);
        $this->assertSame(0, $this->fetchTable('Cde.Entries')->find()->count());
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('name="disciplines[PZI][]"');
        $this->created = [];
        $post = [
            'version' => hash('sha256', json_encode($before->stages, JSON_THROW_ON_ERROR)),
            'stages' => ['PID' => 'PID'],
            'disciplines' => ['PZI' => ['ARC'], 'DGD' => ['ARC', 'STR'], 'PID' => ''],
        ];
        $this->post($url, $post);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertContains('/Projects/Building/02_DGD/02_SHARED/STR', $this->created);
        $this->assertContains('/Projects/Building/05_PID/01_WIP', $this->created);
        $this->assertNotContains(self::ROOT . '/ARC', $this->created);
        $after = $spaces->get(self::PROJECT);
        $this->assertSame(['ARC'], $after->stages['PZI']['disciplines']);
        $this->assertSame(['ARC', 'STR'], $after->stages['DGD']['disciplines']);
        $this->assertSame([], $after->stages['PID']['disciplines']);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Frame.ifc');
        $this->assertResponseNotContains('value="STR"');
        $this->get(self::URL . 'download/' . self::PROJECT . '/PZI?path=STR/Frame.ifc&size=4&mtime=500');
        $this->assertResponseCode(403);
        $this->post(self::URL . 'upload/' . self::PROJECT . '/PZI', ['folder' => 'STR']);
        $this->assertResponseCode(403);
        $this->tree['/Projects/Building/05_PID/01_WIP'] = [];
        unset($this->tree[self::ROOT . '/STR']);
        $this->assertSame(0, $this->scan(1120));
        $this->created = [];
        $this->post($url, $post);
        $this->assertRedirect(['action' => 'setup', self::PROJECT]);
        $this->assertEmpty($this->created);
        $this->login(USER_COMMON);
        $this->get($url);
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testNavigationAndSettingsByRole(): void
    {
        $this->link();
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $this->get($index . '&tab=storage');
        $this->assertResponseOk();
        $this->assertResponseContains(self::URL . 'scan/' . self::PROJECT);
        $this->assertResponseContains(self::URL . 'permissions/' . self::PROJECT);
        $this->assertResponseContains(__d('cde', 'Waiting for first export scan'));
        $this->get($index . '&tab=exports');
        $this->assertResponseContains(__d('cde', 'Waiting for first export scan'));
        $this->assertResponseNotContains(self::URL . 'scan/' . self::PROJECT);
        $this->assertResponseNotContains('class="dropzone"');
        $this->get($index . '&tab=activity');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $home = $page->querySelector('.switches > a.project-home');
        $this->assertSame($index, $home->getAttribute('href'));
        $this->assertNotEmpty(trim($home->textContent));
        $this->assertStringNotContainsString('SimpleCDE', $page->querySelector('header')->textContent);
        $this->assertSame(trim($home->textContent), $page->querySelector('title')->textContent);
        $this->assertNotNull($page->querySelector(
            'header > .project-home + .projects + .stages + .notices + .project-settings + .site-link + .account',
        ));
        $current = $page->querySelector('header .projects a[aria-current="true"]');
        $this->assertStringContainsString(trim($home->textContent), $current->textContent);
        $this->assertSame(self::URL . 'index/' . self::PROJECT, $current->getAttribute('href'));
        $site = $page->querySelector('header > .site-link');
        $this->assertSame(__d('cde', 'Construction site'), $site->getAttribute('aria-label'));
        $this->assertSame('', trim($site->textContent));
        $this->assertNotNull($site->querySelector('svg'));
        $this->assertSame($index . '&tab=site', $site->getAttribute('href'));
        $this->assertSame('Register', $page->querySelector('.primary [aria-current]')->textContent);
        $this->assertSame(__d('cde', 'Revision history'), $page->querySelector('.views [aria-current]')->textContent);
        $this->assertCount(3, $page->querySelectorAll('.views a'));
        $this->assertSame('Registriraj', I18n::getTranslator('cde', 'sl_SI')->translate('Register file'));
        $this->assertSame('Register', I18n::getTranslator('cde', 'sl_SI')->translate('Register'));

        $all = ['documents', 'catalog', 'annotations', 'reviews', 'shared', 'published'];
        $roles = [
            'administrator' => $all,
            'manager' => $all,
            'contributor' => ['documents', 'catalog', 'annotations', 'shared', 'published'],
            'reviewer' => ['catalog', 'annotations', 'reviews', 'shared', 'published'],
            'viewer' => [],
        ];
        foreach ($roles as $role => $expected) {
            $this->login(USER_ADMIN);
            $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
                'cde_role' => $role, 'cde_discipline' => $role === 'contributor' ? 'ARC' : '', 'cde_stages' => ['PZI'],
            ]);
            $this->assertRedirect();
            $this->login(USER_COMMON);
            $this->get($index);
            $this->assertResponseOk();
            $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
            $actual = [];
            foreach ($page->querySelectorAll('.primary a') as $link) {
                parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $params);
                $actual[] = $params['tab'];
            }
            $this->assertSame($expected, $actual, $role);
            $this->assertSame($index, $page->querySelector('.switches > a.project-home')->getAttribute('href'));
            $this->assertSame($role !== 'viewer', $page->querySelector('.switches .site-link') !== null);
            $this->assertNotNull($page->querySelector('header a[href*="tab=notifications"]'));
            $this->assertNull($page->querySelector('.stats'));
            $this->assertResponseNotContains(self::URL . 'permissions/' . self::PROJECT);
            $this->assertResponseNotContains('tab=storage');
            $this->assertResponseNotContains(__d('cde', 'Waiting for first export scan'));
            if ($role === 'viewer') {
                $this->assertNull($page->querySelector('nav'));
                $this->assertNotNull($page->querySelector('.site-filter input[type=search]'));
                $this->assertResponseContains(__d('cde', 'Authorized for construction'));
            } else {
                $active = $page->querySelector('.primary [aria-current]')->getAttribute('href');
                $this->assertStringContainsString($role === 'reviewer' ? 'tab=reviews' : 'tab=documents', $active);
            }
            $manages = in_array($role, ['administrator', 'manager'], true);
            $this->assertSame($manages, $page->querySelector('.project-settings .audit') !== null);
            $this->get($index . '&tab=audit');
            $this->assertResponseCode($manages ? 200 : 403);
            $this->get($index . '&tab=storage');
            $this->assertResponseCode(403);
        }
    }

    /**
     * @return void
     */
    public function testProjectSettingsAndCustomDiscipline(): void
    {
        $this->link();
        $this->get(self::URL . 'index/' . self::PROJECT . '?tab=overview');
        $this->assertResponseOk();
        $this->assertResponseContains('class="menu project-settings"');
        $this->assertSame(1, substr_count((string)$this->_response->getBody(), self::URL . 'setup/' . self::PROJECT));
        $this->get(self::URL . 'setup/' . self::PROJECT);
        $this->assertResponseContains('<details class="add-discipline">');
        $this->assertResponseContains('name="additional[PZI]"');
        $this->assertResponseContains('portal.js?');
        $this->assertResponseContains('04_CONSTRUCTION');
        $this->assertResponseContains('06_HANDOVER');
        $layout = $this->fetchTable('Cde.Spaces')->get(self::PROJECT)->stages;
        $this->created = [];
        $this->post(self::URL . 'setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD'],
            'disciplines' => ['PZI' => ['ARC'], 'DGD' => ['ARC']],
            'additional' => ['PZI' => 'geo', 'DGD' => ''],
        ]);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertSame([
            self::ROOT . '/GEO', '/Projects/Building/03_PZI/02_SHARED/GEO',
        ], $this->created);
        $this->get('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON);
        $this->assertResponseContains('value="GEO"');
        $this->get('/projects/projects/user/' . self::OTHER);
        $this->assertResponseNotContains('value="GEO"');
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'GEO', 'cde_stages' => ['PZI', 'DGD'],
        ]);
        $this->assertRedirect();
        $this->login(USER_COMMON);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseNotContains('class="menu project-settings"');
        $this->assertResponseContains('class="message upload-notice"');
        $this->tree[self::ROOT . '/GEO'] = [];
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseContains('value="GEO"');
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=DGD');
        $this->assertResponseCode(403);
    }

    /**
     * Share one identity across projects but require separate, explicit opt-ins.
     */
    public function testSynologyLinkAndPreview(): void
    {
        $this->link();
        $url = self::URL . 'permissions/' . self::PROJECT;
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseContains($url);
        $members = $this->fetchTable('Projects.ProjectsUsers');
        $members->updateAll([
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ], ['user_id' => USER_COMMON]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('Regular User');
        $this->assertResponseNotContains('01_WIP/');
        $this->post($url . '/' . USER_COMMON, ['account_id' => '', 'username' => 'Janez.Novak', 'enabled' => '1']);
        $this->assertRedirect();
        $accounts = $this->fetchTable('Cde.SynologyAccounts');
        $link = $accounts->find()->where(['user_id' => USER_COMMON])->firstOrFail();
        $this->assertSame('Janez.Novak', $link->username);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('03_PZI/01_WIP/STR');
        $this->assertMatchesRegularExpression('/cde_[a-f0-9]{11}/', (string)$this->_response->getBody());
        $this->assertResponseNotContains('01_WIP/ARC');
        $this->assertResponseNotContains('02_DGD/01_WIP');
        $this->assertResponseNotContains('02_SHARED');
        $this->post($url . '/' . USER_ADMIN, ['username' => 'janez.novak', 'enabled' => '1']);
        $this->assertRedirect();
        $this->assertSame(1, $accounts->find()->count());
        $this->tree['/Projects']['Second'] = null;
        $this->tree['/Projects/Second'] = [];
        $this->post(self::URL . 'setup/' . self::OTHER, ['folder' => 'Second', 'stages' => ['PZI']]);
        $this->assertRedirect();
        $this->post('/projects/projects/user/' . self::OTHER, [
            'user_id' => USER_COMMON, 'cde_role' => 'manager', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $other = self::URL . 'permissions/' . self::OTHER;
        $this->get($other);
        $this->assertResponseOk();
        $this->assertResponseContains('Janez.Novak');
        $this->assertResponseNotContains('01_WIP/');
        $this->post($other . '/' . USER_COMMON, ['account_id' => $link->id, 'enabled' => '1']);
        $this->assertRedirect();
        $this->get($other);
        $this->assertResponseContains('03_PZI/01_WIP/STR');
        $this->assertResponseContains('03_PZI/01_WIP/ARC');
        $this->assertSame(4, substr_count((string)$this->_response->getBody(), '<code>cde_'));
        $this->post($url . '/' . USER_COMMON, ['account_id' => $link->id, 'enabled' => '0']);
        $this->assertRedirect();
        $this->get($url);
        $this->assertResponseNotContains('01_WIP/');
        $this->assertSame(1, $this->fetchTable('Cde.SmbAssignments')->find()->count());
        $this->post($url . '/' . USER_COMMON, ['account_id' => $link->id, 'unlink' => '1']);
        $this->assertRedirect();
        $this->assertSame(0, $accounts->find()->count());
        $this->assertSame(0, $this->fetchTable('Cde.SmbAssignments')->find()->count());
        $this->post($url . '/' . USER_COMMON, ['account_id' => $link->id, 'enabled' => '1']);
        $this->assertRedirect();
        $this->assertSame(0, $accounts->find()->count());
    }

    /**
     * The NAS sees only company plans and reports against the exact version it retrieved.
     */
    public function testDsmPermissionExchange(): void
    {
        $this->link();
        $page = self::URL . 'permissions/' . self::PROJECT;
        $this->post($page . '/' . USER_ADMIN, ['username' => 'my.account', 'enabled' => '1']);
        $this->assertRedirect();
        $url = 'https://localhost/cde/sync/exchange/' . COMPANY_FIRST;
        $token = str_repeat('a', 64);
        $headers = ['X-Cde-Token' => $token, 'Content-Type' => 'application/json'];
        Configure::write('Cde.syncKeys.' . COMPANY_FIRST, hash('sha256', $token));
        $this->get($url);
        $this->assertResponseCode(403);
        $this->configRequest(['headers' => $headers]);
        $this->get('/cde/sync/exchange/' . COMPANY_FIRST);
        $this->assertResponseCode(403);
        $this->session(['Auth' => null]);
        $this->configRequest(['headers' => $headers]);
        $this->get($url);
        $this->assertResponseOk();
        $plan = json_decode((string)$this->_response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('/Projects', $plan['root']);
        $this->assertCount(1, $plan['projects']);
        $project = $plan['projects'][0];
        $this->assertFalse($project['enabled']);
        $this->assertCount(8, $project['groups']);
        $this->assertSame(['my.account'], array_values($project['accounts']));
        $this->assertResponseNotContains('password');
        $report = [self::PROJECT => [
            'version' => $project['version'], 'mode' => 'preview',
            'accounts' => [array_key_first($project['accounts']) => 'verified'],
        ]];
        $this->configRequest(['headers' => $headers]);
        $this->post($url, json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertResponseOk();
        $this->login(USER_ADMIN);
        $this->get($page);
        $this->assertResponseContains('name="sync"');
        $this->post($page, ['sync' => '1', 'version' => $project['version']]);
        $this->assertRedirect();
        $this->assertTrue($this->fetchTable('Cde.Spaces')->get(self::PROJECT)->smb_sync);
        $this->configRequest(['headers' => $headers]);
        $this->post($url, json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertResponseCode(409);
        $this->fetchTable('Projects.Projects')->updateAll(['active' => false], ['id' => self::PROJECT]);
        $this->configRequest(['headers' => $headers]);
        $this->get($url);
        $this->assertResponseOk();
        $latest = json_decode((string)$this->_response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $latest['projects'][0]['groups']);
    }

    /**
     * A stale choice never carries over to a new membership. Recompute assignments on every request.
     */
    public function testPlanFollowsCurrentAccess(): void
    {
        $this->link();
        $url = self::URL . 'permissions/' . self::PROJECT;
        $members = $this->fetchTable('Projects.ProjectsUsers');
        $member = $members->find()->where(['user_id' => USER_COMMON])->firstOrFail();
        $member->patch(['cde_role' => 'contributor', 'cde_stages' => ['PZI', 'DGD'], 'cde_discipline' => 'ARC']);
        $members->saveOrFail($member);
        $this->post($url . '/' . USER_COMMON, ['username' => 'user.one', 'enabled' => '1']);
        $this->assertRedirect();
        $spaces = $this->fetchTable('Cde.Spaces');
        $space = $spaces->get(self::PROJECT);
        $space->stages = ['PZI' => ['folder' => '03_PZI', 'disciplines' => ['GEO']]];
        $spaces->saveOrFail($space);
        $this->get($url);
        $this->assertResponseNotContains('01_WIP/');
        $member->cde_discipline = 'GEO';
        $members->saveOrFail($member);
        $this->get($url);
        $this->assertResponseContains('03_PZI/01_WIP/GEO');
        $this->assertResponseNotContains('02_DGD/01_WIP');
        foreach (['viewer', 'reviewer', null] as $role) {
            $members->updateAll(['cde_role' => $role], ['user_id' => USER_COMMON]);
            $this->get($url);
            $this->assertResponseOk();
            $this->assertResponseNotContains('01_WIP/');
        }
        $members->updateAll(['cde_role' => 'manager'], ['user_id' => USER_COMMON]);
        $users = $this->fetchTable('Users');
        $users->updateAll(['active' => false], ['id' => USER_COMMON]);
        $this->get($url);
        $this->assertResponseNotContains('01_WIP/');
        $users->updateAll(['active' => true], ['id' => USER_COMMON]);
        $members->deleteOrFail($member);
        $this->post('/projects/projects/user/' . self::PROJECT, [
            'user_id' => USER_COMMON, 'cde_role' => 'manager', 'cde_stages' => ['PZI'],
        ]);
        $this->get($url);
        $this->assertResponseContains('user.one');
        $this->assertResponseNotContains('01_WIP/');
    }

    /**
     * An admin action must be scoped to an existing CDE project and its own users.
     */
    public function testPermissionBoundaries(): void
    {
        $this->link();
        $url = self::URL . 'permissions/' . self::PROJECT;
        $this->get(self::URL . 'permissions/' . self::OTHER);
        $this->assertResponseCode(404);
        $this->post($url . '/' . self::OTHER, ['username' => 'unknown']);
        $this->assertResponseCode(403);
        foreach (['guest', 'ADMIN', 'root', 'test', '../bob', 'a\b', ['bob'], ''] as $name) {
            $this->post($url . '/' . USER_COMMON, ['username' => $name]);
            $this->assertRedirect();
        }
        $this->assertSame(0, $this->fetchTable('Cde.SynologyAccounts')->find()->count());
        $this->post($url . '/' . USER_COMMON, ['username' => 'personal', 'enabled' => '0']);
        $this->get($url);
        $this->assertResponseContains('personal');
        $this->assertResponseNotContains('01_WIP/');
        $this->login(USER_COMMON);
        $this->get($url);
        $this->assertResponseCode(403);
        $this->post($url . '/' . USER_COMMON, ['username' => 'someuser']);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->fetchTable('Users')->updateAll(['company_id' => self::OTHER], ['id' => USER_COMMON]);
        $this->get($url);
        $this->assertResponseNotContains('Regular User');
        $this->assertResponseNotContains('personal');
        $this->post($url . '/' . USER_COMMON, ['username' => 'someuser']);
        $this->assertResponseCode(403);
        $this->post($url . '/' . USER_ADMIN, ['username' => 'my.account', 'enabled' => '1']);
        $this->get($url);
        $this->assertResponseContains('02_DGD/01_WIP/STR');
        $this->assertResponseContains('03_PZI/01_WIP/STR');
        $this->fetchTable('Projects.Projects')->updateAll(['active' => false], ['id' => self::PROJECT]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseNotContains('01_WIP/');
    }

    /**
     * @return void
     */
    public function testCleanupOnlyRemovesEmptyManagedFolders(): void
    {
        $this->link();
        $layout = $this->fetchTable('Cde.Spaces')->get(self::PROJECT)->stages;
        $dgd = '/Projects/Building/02_DGD';
        $pzi = '/Projects/Building/03_PZI';
        $this->tree[$dgd] = ['01_WIP' => null, '02_SHARED' => null, '03_PUBLISHED' => null, '04_ARCHIVE' => null];
        $this->tree[$dgd . '/01_WIP'] = ['ARC' => null];
        $this->tree[$dgd . '/01_WIP/ARC'] = [];
        $this->tree[$dgd . '/02_SHARED'] = [];
        $this->tree[$dgd . '/03_PUBLISHED'] = [];
        $this->tree[$dgd . '/04_ARCHIVE'] = [];
        $this->tree[$pzi . '/02_SHARED/STR'] = [];
        $this->tree[$pzi . '/02_SHARED/MEC'] = ['.hidden' => 1];
        $this->tree[$pzi . '/02_SHARED/ELE'] = ['Custom' => null];
        $this->post(self::URL . 'setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => 'PZI', 'DGD' => '0'],
            'disciplines' => ['PZI' => ['ARC'], 'DGD' => ['ARC']],
        ]);
        $this->assertRedirect(['action' => 'index', self::PROJECT]);
        $this->assertSame([
            $dgd . '/01_WIP/ARC', $dgd . '/01_WIP', $dgd . '/02_SHARED',
            $dgd . '/03_PUBLISHED', $pzi . '/02_SHARED/STR',
        ], $this->deleted);
        $this->assertSame(['Frame.ifc' => 4], $this->tree[self::ROOT . '/STR']);
        $this->assertSame(['PZI'], array_keys($this->fetchTable('Cde.Spaces')->get(self::PROJECT)->stages));
    }

    /**
     * @return void
     */
    public function testLegacyLayoutAndInvalidSelection(): void
    {
        $old = StageLayout::read(['DGD' => '02_DGD']);
        $this->assertSame(['ARC', 'STR', 'MEC', 'ELE'], $old['DGD']['disciplines']);
        $this->expectException(StorageException::class);
        StageLayout::select($old, [], ['DGD' => ['../ARC']]);
    }

    /**
     * @return void
     */
    public function testSetupAndStableScan(): void
    {
        $this->login(USER_ADMIN);
        $this->get(self::URL . 'setup/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('Building');
        $this->assertResponseNotContains('README.pdf');
        $this->linkLegacy();
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC');
        $this->assertResponseOk();
        $this->assertResponseContains('portal.css');
        $this->assertResponseContains('portal.js');
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseNotContains('Frame.ifc');
        $this->assertResponseNotContains('Other.pdf');
        $this->assertSame(0, $this->fetchTable('Cde.Entries')->find()->count());
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => 'ARC/Plan.pdf']);
        $this->assertRedirect();
        $document = $this->fetchTable('Cde.Documents')->find()->firstOrFail();
        $this->assertSame(0, $document->latest);
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = 7;
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&all=1');
        $this->assertResponseContains($document->id);
        $this->assertResponseContains('size=7');
        $this->assertResponseContains('Frame.ifc');
        $this->assertResponseNotContains('draft.tmp');
        $this->listed = [];
        $export = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$export] = ['A101.pdf' => 4, 'test.bak' => 5, 'more' => null];
        $this->tree[$export . '/more'] = ['Other.ifc' => 4];
        $this->assertSame(0, $this->scan(1000));
        $this->assertSame(0, $this->scan(1059));
        $this->assertSame(2, $this->scan(1060));
        $this->assertNotContains(self::ROOT . '/ARC/Models', $this->listed);
        $this->assertSame(2, $this->fetchTable('Cde.Entries')->find()->count());
        $this->assertSame(0, $this->fetchTable('Cde.Revisions')->find()->count());
        $this->assertSame('', $this->multipart);
        $io = $this->createMock(ConsoleIo::class);
        $io->expects($this->once())->method('out')->with(self::PROJECT . ': 2 stable exports');
        $args = new Arguments([self::PROJECT], [], ['project']);
        $this->assertSame(0, (new ScanCommand())->execute($args, $io));
        unset($this->tree[$export . '/more']);
        try {
            $this->scan(1220);
            $this->fail('Expected scan to fail.');
        } catch (StorageException) {
            $this->assertSame(2, $this->fetchTable('Cde.Entries')->find()->where(['ready' => true])->count());
        }
    }

    /**
     * Issuing the same bytes for construction requires a separate snapshot and positive authorization.
     */
    public function testPurposeReissueAndSiteAccess(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $this->tree['/Projects/Building/02_DGD/01_WIP/ARC/05_EXPORT'] = ['Permit.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entries = $this->fetchTable('Cde.Entries')->find()->all()->indexBy('stage')->toArray();
        $submit = self::URL . 'submit/' . self::PROJECT . '/';
        $release = self::URL . 'release/' . self::PROJECT . '/';
        $snapshot = self::URL . 'snapshot/' . self::PROJECT . '/';
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $revisions = $this->fetchTable('Cde.Revisions');
        $this->post($submit . $entries['DGD']->id, [
            'purpose' => 'construction', 'checksum' => $entries['DGD']->checksum,
        ]);
        $path = $submit . $entries['PZI']->id;
        $data = ['checksum' => $entries['PZI']->checksum];
        $this->post($path, ['purpose' => 'Please approve for site'] + $data);
        $this->assertSame(0, $revisions->find()->count());
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'viewer', 'cde_stages' => ['PZI', 'DGD'],
        ]);
        $this->post($path, ['purpose' => 'tender'] + $data);
        $first = $revisions->find()->firstOrFail();
        $this->post($release . $first->id . '/shared');
        $this->post($release . $first->id . '/published', ['construction' => '1']);
        $this->assertSame('tender', $revisions->get($first->id)->suitability);
        $this->assertSame(0, $this->fetchTable('Cde.Notifications')->find()->count());
        $this->login(USER_COMMON);
        $this->get($snapshot . $first->id);
        $this->assertResponseCode(403);
        $this->get($index . 'catalog');
        $this->assertResponseNotContains('Plan.pdf');
        $this->login(USER_ADMIN);
        $this->get($index . 'catalog');
        $this->assertResponseContains('name="reissue"');
        $data['reissue'] = $first->id;
        $this->post($path, ['purpose' => 'tender'] + $data);
        $this->assertSame(1, $revisions->find()->count());
        $this->post($path, ['purpose' => 'construction'] + $data);
        $second = $revisions->find()->where(['number' => 2])->firstOrFail();
        $this->assertSame($first->checksum, $second->checksum);
        $this->assertNotSame($first->storage_path, $second->storage_path);
        $this->post($release . $second->id . '/shared');
        $this->assertSame('coordination', $revisions->get($second->id)->suitability);
        $this->post($release . $second->id . '/published');
        $this->assertNull($revisions->get($second->id)->published_at);
        $this->post($release . $second->id . '/published', ['construction' => '1']);
        $this->assertSame('construction', $revisions->get($second->id)->suitability);
        $this->login(USER_COMMON);
        $this->get($index . 'notifications');
        $this->assertResponseOk();
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseNotContains('R01');
        $this->get($index . 'catalog&purpose=tender');
        $this->assertResponseNotContains('Plan.pdf');
        $this->get($index . 'published&q=plan&discipline=ARC');
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseNotContains('R01');
        $this->get($index . 'published&discipline=STR');
        $this->assertResponseNotContains('Plan.pdf');
        $this->get($snapshot . $second->id);
        $this->assertResponseEquals('data');
        $ack = self::URL . 'acknowledge/' . self::PROJECT . '/' . $second->id;
        $review = self::URL . 'review/' . self::PROJECT . '/' . $second->id;
        $this->get($review);
        $this->assertResponseContains('/acknowledge/');
        $this->post($ack);
        $this->assertRedirect();
        $this->post($ack);
        $this->assertSame(1, $this->fetchTable('Cde.ActivityLogs')->find()->where([
            'action' => 'acknowledged', 'actor_id' => USER_COMMON, 'revision_id' => $second->id,
        ])->count());
        $this->assertSame(USER_ADMIN, $revisions->get($second->id)->published_by);
        $this->login(USER_ADMIN);
        $this->get($review);
        $this->assertResponseContains('Regular User');
        $this->post($ack);
        $this->assertResponseCode(403);
        $this->post($path, ['purpose' => 'tender', 'reissue' => $second->id] + $data);
        $third = $revisions->find()->where(['number' => 3])->firstOrFail();
        $this->post($release . $third->id . '/shared');
        $this->post($release . $third->id . '/published');
        $this->login(USER_COMMON);
        $this->get($snapshot . $second->id);
        $this->assertResponseCode(403);
        $this->get($index . 'notifications');
        $this->assertResponseNotContains('Plan.pdf');
    }

    public function testWithdrawIndependentReleasesAndSiteAccess(): void
    {
        $this->linkLegacy();
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'viewer', 'cde_stages' => ['PZI'],
        ]);
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'construction', 'checksum' => $entry->checksum,
        ]);
        $table = $this->fetchTable('Cde.Revisions');
        $revision = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $withdraw = self::URL . 'withdraw/' . $key;
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $this->post(self::URL . 'release/' . $key . '/shared');
        $this->post(self::URL . 'release/' . $key . '/published', ['construction' => '1']);
        $shared = '/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf';
        $published = '/Projects/Building/03_PZI/03_PUBLISHED/ARC/Plan.pdf';
        $this->get($index . 'shared');
        $this->assertResponseContains($withdraw . '/shared');
        $this->assertResponseNotContains($withdraw . '/published');
        $this->get($index . 'published');
        $this->assertResponseContains($withdraw . '/published');
        $this->get(self::URL . 'review/' . $key);
        $this->assertResponseContains($withdraw . '/shared');
        $this->assertResponseContains($withdraw . '/published');
        $this->login(USER_COMMON);
        $this->get(self::URL . 'review/' . $key);
        $this->assertResponseNotContains($withdraw);
        $this->post($withdraw . '/published', ['review_version' => '2', 'comment' => 'test']);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post($withdraw . '/published', ['review_version' => '2', 'comment' => '   ']);
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[$published]);
        $this->post($withdraw . '/shared', ['review_version' => '2']);
        $this->assertRedirect();
        $this->assertArrayNotHasKey($shared, $this->contents);
        $this->assertSame('data', $this->contents[$published]);
        $this->get($index . 'shared');
        $this->assertResponseContains(__d('cde', 'No revisions to display.'));
        $this->get($index . 'published');
        $this->assertRevisionRows([$revision->id]);
        $this->post($withdraw . '/published', ['review_version' => '2', 'comment' => 'stale']);
        $this->assertSame('data', $this->contents[$published]);
        $this->post($withdraw . '/published', ['review_version' => '3', 'comment' => 'Incorrect dimensions']);
        $this->assertRedirect();
        $this->assertArrayNotHasKey($published, $this->contents);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $revision->storage_path]);
        $this->assertNotNull($table->get($revision->id)->published_at);
        $this->assertNotNull($table->get($revision->id)->shared_at);
        $this->get(self::URL . 'review/' . $key);
        $this->assertResponseContains('Incorrect dimensions');
        $this->assertResponseNotContains($withdraw);
        $this->get($index . 'archive');
        $this->assertRevisionRows([$revision->id], true);
        $this->get(self::URL . 'preview-revision/' . $key . '?from=archive');
        $this->assertResponseOk();
        $this->assertResponseContains(__d('cde', 'Publication revoked. Do not use this revision for construction.'));
        $this->assertResponseContains('tab=archive');
        $this->get($index . 'reviews');
        $this->assertResponseNotContains('Plan.pdf');
        $this->post($withdraw . '/published', ['review_version' => '4', 'comment' => 'duplicate']);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->get(self::URL . 'preview-revision/' . $key);
        $this->assertResponseCode(403);
        $this->get(self::URL . 'snapshot/' . $key);
        $this->assertResponseCode(403);
        $this->get($index . 'site');
        $this->assertResponseNotContains('Plan.pdf');
        $this->get(self::URL . 'check/' . $key);
        $this->assertResponseContains(__d('cde', 'Publication revoked. Do not use this revision for construction.'));
        $this->assertResponseNotContains('/review/');
        $this->get($index . 'notifications');
        $this->assertResponseContains(__d('cde', 'Publication revoked'));
        $this->assertResponseNotContains('Incorrect dimensions');
        $this->assertResponseNotContains('/review/');
        $this->assertResponseNotContains(__d('cde', 'Withdrawn from Shared'));
        $this->assertSame(2, $this->fetchTable('Cde.Notifications')->find()->count());
        $this->assertNoMailSent();
        $base = Configure::read('App.fullBaseUrl');
        Configure::write('App.fullBaseUrl', 'https://portal.example.test');
        try {
            $worker = new NotifyCommand();
            $this->assertSame(0, $worker->execute(new Arguments([], [], []), $this->createStub(ConsoleIo::class)));
            $this->assertMailCount(1);
            $this->assertMailContainsText(__d('cde', 'Publication revoked'));
            $this->assertMailContainsText('tab=notifications');
            $this->assertMailContainsText('Plan.pdf');
        } finally {
            Configure::write('App.fullBaseUrl', $base);
        }
    }

    /**
     * An independent publication revocation must still take effect if the mirror has been edited on SMB.
     */
    public function testRevokeWithMismatchedMirror(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $table = $this->fetchTable('Cde.Revisions');
        $revision = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $this->post(self::URL . 'release/' . $key . '/shared');
        $this->post(self::URL . 'release/' . $key . '/published');
        $published = '/Projects/Building/03_PZI/03_PUBLISHED/ARC/Plan.pdf';
        $this->contents[$published] = 'edit';
        $this->post(self::URL . 'withdraw/' . $key . '/published', [
            'review_version' => '2', 'comment' => 'Changed externally',
        ]);
        $this->assertRedirect();
        $doc = $this->fetchTable('Cde.Documents')->get($revision->document_id);
        $this->assertSame(1, $doc->shared);
        $this->assertSame(0, $doc->published);
        $this->assertSame('edit', $this->contents[$published]);
        $this->assertSame('data', $this->contents['/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf']);
        $this->assertFlashMessage(__d('cde', 'Withdrawn in CDE. Check the copy in File Station immediately.'));
        $this->get(self::URL . 'review/' . $key);
        $this->assertResponseContains(__d('cde', 'Coordination only. Not for construction.'));
        $this->assertResponseNotContains(__d('cde', 'Authorize publication'));
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=audit');
        $this->assertResponseContains(__d('cde', 'File Station withdrawal not confirmed'));
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'tender', 'checksum' => $entry->checksum, 'reissue' => $revision->id,
        ]);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $approve = self::URL . 'decide/' . self::PROJECT . '/' . $second->id;
        $this->post($approve, ['decision' => 'published']);
        $this->assertNull($table->get($second->id)->published_at);
        $this->assertSame('edit', $this->contents[$published]);
        $this->contents[$published] = 'data';
        $this->post($approve, ['decision' => 'published']);
        $this->assertNotNull($table->get($second->id)->published_at);
    }

    /**
     * Check delivery with the test transport only, including retries, duplicate runs and revoked roles.
     */
    public function testReviewMailAndAudit(): void
    {
        $this->linkLegacy();
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Review.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum, 'reviewer_id' => USER_COMMON,
        ]);
        $this->assertNoMailSent();
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $queue = $this->fetchTable('Cde.Notifications');
        $this->assertSame(1, $queue->find()->count());
        $this->assertSame(USER_COMMON, $queue->find()->firstOrFail()->user_id);
        $base = Configure::read('App.fullBaseUrl');
        Configure::write('App.fullBaseUrl', 'https://portal.example.test');
        try {
            $worker = new NotifyCommand();
            $args = new Arguments([], [], []);
            $io = $this->createStub(ConsoleIo::class);
            $this->assertSame(0, $worker->execute($args, $io));
            $this->assertSame(0, $worker->execute($args, $io));
            $this->assertMailCount(1);
            $queue->updateAll([
                'status' => 'sending', 'attempts' => 5, 'available' => new DateTime('-1 hour'),
            ], ['user_id' => USER_COMMON]);
            $this->assertSame(0, $worker->execute($args, $io));
            $this->assertSame('failed', $queue->find()->firstOrFail()->status);
            $this->assertMailCount(1);
            $this->assertMailSentTo('user@arhim.si');
            $this->assertMailContainsText('https://portal.example.test/cde/documents/review/' . self::PROJECT);
            $this->assertMailContainsText($revision->id);
            $this->login(USER_COMMON);
            $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
            $this->get($index . 'audit');
            $this->assertResponseCode(403);
            $this->get($index . 'notifications');
            $this->assertResponseContains('Review.pdf');
            $snapshot = self::URL . 'snapshot/' . self::PROJECT . '/' . $revision->id;
            $this->get($snapshot);
            $this->assertResponseEquals('data');
            $this->configRequest(['headers' => ['X-CDE-Preview' => 'pdf']]);
            $this->get($snapshot);
            $this->assertResponseEquals('data');
            $actions = $this->fetchTable('Cde.ActivityLogs')->find()->orderByAsc('id')
                ->all()->extract('action')->toList();
            $this->assertSame(['registered', 'submitted', 'assigned', 'download', 'preview'], $actions);
            $this->post(self::URL . 'decide/' . self::PROJECT . '/' . $revision->id, [
                'decision' => 'returned', 'comment' => 'Missing grid',
            ]);
            $this->assertSame(2, $queue->find()->count());
            $this->login(USER_ADMIN);
            $this->get($index . 'audit');
            $this->assertResponseOk();
            $this->assertResponseContains('Review.pdf');
            $this->assertResponseContains('Regular User');
            $this->get($index . 'notifications');
            $this->assertResponseContains('Review.pdf');
            $this->fetchTable('App.Users')->updateAll(['active' => false], ['id' => USER_ADMIN]);
            $this->assertSame(0, $worker->execute($args, $io));
            $this->assertMailCount(1);
            $this->assertSame(1, $queue->find()->where(['status' => 'skipped'])->count());
        } finally {
            Configure::write('App.fullBaseUrl', $base);
        }
    }

    /**
     * Exercise both delivery modes with an isolated cache and the real first-page renderer.
     */
    public function testPdfThumbnailCache(): void
    {
        $this->link();
        $pdf = new TCPDF();
        $pdf->AddPage();
        $pdf->Write(0, 'Plan');
        $source = self::ROOT . '/ARC/Plan.pdf';
        $bytes = $this->contents[$source] = $pdf->Output('', 'S');
        $size = $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = strlen($bytes);
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => $size, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $snapshot = self::URL . 'snapshot/' . self::PROJECT . '/' . $revision->id;
        $working = self::URL . 'download/' . self::PROJECT . '/PZI?path=ARC%2FPlan.pdf';
        $request = ['headers' => ['X-CDE-Preview' => 'thumbnail']];
        $config = Cache::getConfig('cde_thumbnails');
        Cache::drop('cde_thumbnails');
        Cache::setConfig('cde_thumbnails', [
            'className' => 'File', 'path' => CACHE . 'tests' . DS, 'prefix' => 'thumb_' . bin2hex(random_bytes(8)),
        ]);
        try {
            foreach ([$working, $snapshot] as $url) {
                $before = $this->downloads;
                $this->configRequest($request);
                $this->get($url);
                $this->assertResponseOk();
                $this->assertContentType('image/png');
                $this->assertHeader('Cache-Control', 'private, no-store');
                $png = (string)$this->_response->getBody();
                $this->assertSame(480, getimagesizefromstring($png)[1]);
                $this->configRequest($request);
                $this->get($url);
                $this->assertResponseEquals($png);
                $this->assertSame($before + 1, $this->downloads);
                $this->configRequest(['headers' => ['X-CDE-Preview' => 'pdf']]);
                $this->get($url);
                $this->assertResponseEquals($bytes);
            }

            $logs = $this->fetchTable('Cde.ActivityLogs');
            $this->assertSame(4, $logs->find()->where(['action' => 'thumbnail'])->count());
            $this->assertSame(2, $logs->find()->where(['action' => 'preview'])->count());

            // Stale query parameters cannot force a hit. Failed renders fall back to PDF.js.
            $this->mtime++;
            $this->contents[$source] = str_repeat('x', $size);
            $this->configRequest($request);
            $this->get($working . '&size=' . $size . '&mtime=500');
            $this->assertResponseEquals($this->contents[$source]);
            $this->contents[$source] = $bytes;
            $this->configRequest($request);
            $this->get($working);
            $this->assertContentType('image/png');

            $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
                'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
            ]);
            $this->login(USER_COMMON);
            foreach ([$working, $snapshot] as $url) {
                $this->configRequest($request);
                $this->get($url);
                $this->assertResponseCode(403);
            }
        } finally {
            Cache::clear('cde_thumbnails');
            Cache::drop('cde_thumbnails');
            Cache::setConfig('cde_thumbnails', $config);
        }
    }

    public function testWipOpensOnlyAccessibleTopLevelFolder(): void
    {
        $this->link();
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=documents';
        $this->get($index);
        $this->assertResponseContains('title="STR"');
        $this->assertResponseNotContains('title="ARC/Plan.pdf"');
        $this->tree[self::ROOT] = ['ARC' => null, 'Readme.pdf' => 4, '#recycle' => null];
        $this->get($index);
        $this->assertResponseOk();
        $this->assertResponseContains('title="ARC/Plan.pdf"');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('form#upload input[name=folder][value=ARC]'));
        $this->get($index . '&folder=ARC/Models');
        $this->assertResponseContains('title="ARC/Models/House.ifc"');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $home = $page->querySelector('p a[href*="tab=documents"]')->getAttribute('href');
        $this->get($home);
        $this->assertResponseContains('title="ARC/Plan.pdf"');
        $this->assertResponseNotContains('title="Readme.pdf"');
        $this->assertResponseNotContains('title="ARC/Models/House.ifc"');
        $this->get($index . '&all=1');
        $this->assertResponseContains('title="Readme.pdf"');
        $this->assertResponseContains('title="ARC/Models/House.ifc"');
        $this->tree[self::ROOT]['STR'] = null;
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->listed = [];
        $this->get($index);
        $this->assertResponseContains('title="ARC/Plan.pdf"');
        $this->assertNotContains(self::ROOT, $this->listed);
        $this->assertResponseNotContains('Readme.pdf');
        $this->get($index . '&folder=STR');
        $this->assertResponseCode(403);
    }

    public function testRasterAndModelThumbnailCache(): void
    {
        $this->link();
        $config = Cache::getConfig('cde_thumbnails');
        Cache::drop('cde_thumbnails');
        Cache::setConfig('cde_thumbnails', [
            'className' => 'File', 'path' => CACHE . 'tests' . DS, 'prefix' => 'thumb_' . bin2hex(random_bytes(8)),
        ]);
        try {
            $thumb = ['headers' => ['X-CDE-Preview' => 'thumbnail']];
            $base = self::URL . 'download/' . self::PROJECT . '/PZI?path=';
            $image = imagecreatetruecolor(960, 640);
            foreach (['png', 'jpg'] as $extension) {
                ob_start();
                $extension === 'jpg' ? imagejpeg($image) : imagepng($image);
                $bytes = ob_get_clean();
                $name = 'Photo.' . $extension;
                $url = $base . 'ARC%2F' . $name;
                $this->tree[self::ROOT . '/ARC'][$name] = strlen($bytes);
                $this->contents[self::ROOT . '/ARC/' . $name] = $bytes;
                $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => 'ARC/' . $name]);
                $doc = $this->fetchTable('Cde.Documents')->find()->where(['path' => 'ARC/' . $name])->firstOrFail();
                $this->get(self::URL . 'document/' . self::PROJECT . '/' . $doc->id);
                $this->assertResponseContains('data-media=');
                $this->get(self::URL . 'preview/' . self::PROJECT . '/PZI?path=ARC%2F' . $name);
                $this->assertResponseContains('class="image-reader"');
                $this->assertResponseNotContains(__d('cde', 'Preview is not available for this file type.'));
                $before = $this->downloads;
                $this->configRequest($thumb);
                $this->get($url);
                $this->assertContentType('image/png');
                $png = (string)$this->_response->getBody();
                $this->assertSame([480, 320], array_slice(getimagesizefromstring($png), 0, 2));
                $this->configRequest($thumb);
                $this->get($url);
                $this->assertResponseEquals($png);
                $this->assertSame($before + 1, $this->downloads);
                $this->get($url);
                $this->assertResponseEquals($bytes);
            }

            $path = 'ARC%2FModels%2FHouse.ifc';
            $this->get(self::URL . 'preview/' . self::PROJECT . '/PZI?path=' . $path);
            $this->assertResponseContains('data-capture=');
            $this->assertResponseContains('/capture/' . self::PROJECT);
            $before = $this->downloads;
            $log = $this->fetchTable('Cde.ActivityLogs');
            $events = $log->find()->count();
            $this->configRequest($thumb);
            $this->get($base . $path);
            $this->assertResponseCode(204);
            $this->assertSame($events, $log->find()->count());
            $this->assertSame($before, $this->downloads);
            $viewer = ['headers' => ['X-CDE-Preview' => 'ifc', 'X-CDE-Capture' => '1']];
            $this->configRequest($viewer);
            $this->get($base . $path);
            $this->assertResponseEquals('data');
            $ticket = $this->_response->getHeaderLine('X-CDE-Capture');
            $this->assertSame(48, strlen($ticket));
            $capture = self::URL . 'capture/' . self::PROJECT;
            foreach (['invalid', $png, $png] as $i => $contents) {
                $stream = new Stream('php://temp', 'w+b');
                $stream->write($contents);
                $stream->rewind();
                $file = new UploadedFile($stream, strlen($contents), UPLOAD_ERR_OK, 'thumbnail.png', 'image/png');
                $this->replaceRequest(['files' => ['image' => $file]]);
                $this->post($capture, compact('ticket') + ['image' => $file]);
                $this->assertResponseCode([400, 204, 403][$i]);
            }
            $this->replaceRequest([]);
            $this->configRequest($thumb);
            $this->get($base . $path);
            $this->assertContentType('image/png');
            $this->assertSame($before + 1, $this->downloads);
            $this->configRequest($viewer);
            $this->get($base . $path);
            $this->assertSame('', $this->_response->getHeaderLine('X-CDE-Capture'));
            $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
                'path' => 'ARC/Models/House.ifc', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
            ]);
            $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
            $snapshot = self::URL . 'snapshot/' . self::PROJECT . '/' . $revision->id;
            $this->get(self::URL . 'document/' . self::PROJECT . '/' . $revision->document_id);
            $this->assertResponseContains('data-media="' . $snapshot);
            $before = $this->downloads;
            $this->configRequest($thumb);
            $this->get($snapshot);
            $this->assertContentType('image/png');
            $this->assertSame($before, $this->downloads);
            $this->assertSame([480, 320], array_slice(getimagesizefromstring((string)$this->_response->getBody()), 0, 2));
            $this->mtime++;
            $this->configRequest($thumb);
            $this->get($base . $path . '&size=4&mtime=500');
            $this->assertResponseCode(204);
            $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
                'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
            ]);
            $this->login(USER_COMMON);
            $events = $log->find()->count();
            $this->configRequest($thumb);
            $this->get($snapshot);
            $this->assertResponseCode(204);
            $this->assertSame($events, $log->find()->count());
        } finally {
            Cache::clear('cde_thumbnails');
            Cache::drop('cde_thumbnails');
            Cache::setConfig('cde_thumbnails', $config);
        }
    }

    private function workingPage(string $url, array $expected): HTMLDocument
    {
        $this->get($url);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $paths = [];
        foreach ($page->querySelectorAll('table.working tbody a.file') as $link) {
            $paths[] = $link->getAttribute('title');
        }
        $this->assertSame($expected, $paths);

        return $page;
    }

    public function testWorkingFoldersBeforeFiles(): void
    {
        $this->link();
        $this->tree[self::ROOT . '/ARC'] = ['A10.pdf' => 4, 'Plans10' => null, 'a2.pdf' => 4, 'plans2' => null];
        $base = self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC';
        $expected = ['ARC/plans2', 'ARC/Plans10', 'ARC/a2.pdf', 'ARC/A10.pdf'];
        $page = $this->workingPage($base, $expected);
        $this->assertNotNull($page->querySelector('th:first-child[aria-sort="ascending"]'));
        $this->workingPage($page->querySelector('table.working th a')->getAttribute('href'), [
            'ARC/Plans10', 'ARC/plans2', 'ARC/A10.pdf', 'ARC/a2.pdf',
        ]);
        $this->workingPage($base . '&sort[]=size&direction=desc', $expected);
    }

    public function testWorkingDateAndSizeSortLinks(): void
    {
        $this->link();
        $this->tree[self::ROOT . '/ARC'] = ['Plans' => null, 'A.pdf' => 10, 'B.pdf' => 2, 'C.pdf' => 100];
        $this->modified[self::ROOT . '/ARC/B.pdf'] = 900;
        $this->modified[self::ROOT . '/ARC/C.pdf'] = 100;
        $page = $this->workingPage(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC', [
            'ARC/Plans', 'ARC/A.pdf', 'ARC/B.pdf', 'ARC/C.pdf',
        ]);
        $cases = [
            [2, 'descending', 'B', 'A', 'C'],
            [2, 'ascending', 'C', 'A', 'B'],
            [3, 'descending', 'C', 'A', 'B'],
            [3, 'ascending', 'B', 'A', 'C'],
        ];
        foreach ($cases as [$column, $direction, $first, $second, $last]) {
            $header = "table.working th:nth-child($column)";
            $url = $page->querySelector("$header a")->getAttribute('href');
            $page = $this->workingPage($url, ['ARC/Plans', "ARC/$first.pdf", "ARC/$second.pdf", "ARC/$last.pdf"]);
            $this->assertSame($direction, $page->querySelector($header)->getAttribute('aria-sort'));
            $this->assertCount(1, $page->querySelectorAll('table.working th[aria-sort]'));
        }
        $this->assertNotNull($page->querySelector('a[title="ARC/Plans"][href*="sort=size"]'));
        $this->assertNotNull($page->querySelector('#file-search input[name="direction"][value="asc"]'));
    }

    public function testModelFileIcons(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/Models']['Site.IFCZIP'] = 4;
        $this->scan(1000);
        $this->scan(1060);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=documents&all=1');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('symbol#cube path[d]'));
        foreach (['House.ifc', 'Site.IFCZIP'] as $name) {
            $selector = 'a.file[title="ARC/Models/' . $name . '"] svg use[href="#cube"]';
            $this->assertNotNull($page->querySelector($selector), $name);
        }
    }

    public function testWorkingSortWithSearchAndPreview(): void
    {
        $this->link();
        $base = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=documents&all=1&q=ifc';
        $paths = ['STR/Frame.ifc', 'ARC/Models/House.ifc'];
        $page = $this->workingPage($base, $paths);
        $page = $this->workingPage($page->querySelector('table.working th:nth-child(3) a')->getAttribute('href'), $paths);
        $this->get($page->querySelector('a[title="STR/Frame.ifc"]')->getAttribute('href'));
        $this->assertResponseOk();
        $preview = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $back = $preview->querySelector('.preview-footer a[href*="all=1"]')->getAttribute('href');
        $this->assertStringContainsString('q=ifc', $back);
        $this->assertStringContainsString('sort=size', $back);
        $this->assertStringContainsString('direction=desc', $back);
        $this->workingPage($back, $paths);
    }

    /**
     * Preview links must never skip file or stage authorization, even on a direct GET.
     */
    public function testWorkingFileViewer(): void
    {
        $this->link();
        $base = self::URL . 'preview/' . self::PROJECT . '/PZI?path=';
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC');
        $this->assertResponseContains('/preview/');
        $this->assertResponseContains('id="file-actions"');
        $this->assertResponseNotContains(__d('cde', 'View PDF'));
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(4, $page->querySelectorAll('table.working th'));
        $this->assertCount(4, $page->querySelectorAll('nav.views a'));
        $this->assertNull($page->querySelector('table.working button'));
        $this->assertNotNull($page->querySelector('#file-search[hidden] + button[aria-controls="file-search"]'));
        $this->assertResponseContains('/recycle/' . self::PROJECT . '/PZI/trash');
        $this->assertResponseContains('/register/' . self::PROJECT . '/PZI');
        $this->assertStringContainsString('/preview/', $page->querySelector('a[title="ARC/Plan.pdf"]')->getAttribute('href'));
        $this->assertStringContainsString('/index/', $page->querySelector('a[title="ARC/Models"]')->getAttribute('href'));
        $this->get($base . 'ARC%2FPlan.pdf&size=4&mtime=500');
        $this->assertResponseOk();
        $this->assertResponseContains('data-pdf="');
        $this->assertResponseContains('pdf.worker.min.mjs');
        $this->assertResponseContains('size=4&amp;mtime=500');
        $this->assertResponseContains('/submit-working/' . self::PROJECT . '/PZI');
        $this->assertResponseContains('/download/' . self::PROJECT . '/PZI');
        $this->assertResponseNotContains('nas.example.test');
        $this->assertResponseNotContains('← WIP');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.file-preview > h1 + .pdf-reader ~ .preview-footer'));
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=models&q=House');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $link = $page->querySelector('a[title="ARC/Models/House.ifc"]')->getAttribute('href');
        $this->assertStringContainsString('/preview/', $link);
        $this->get($link);
        $this->assertResponseOk();
        $this->assertResponseNotContains('data-pdf=');
        $this->assertResponseNotContains('pdf.worker.min.mjs');
        $this->assertResponseContains('tab=models');
        $this->assertResponseContains('q=House');
        $this->assertResponseContains(__d('cde', 'Download file'));
        $this->assertResponseContains('size=4&amp;mtime=500');
        $this->assertResponseContains('/download/' . self::PROJECT . '/PZI');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $footer = $page->querySelector('.file-preview > h1 + .ifc-reader ~ .preview-footer');
        $panel = $page->querySelector('.ifc-workspace > .ifc-view + .ifc-tools');
        $this->assertNotNull($panel->querySelector('.ifc-navigation > button[data-orbit][aria-pressed="true"]'));
        $this->assertNotNull($panel->querySelector('button[data-fit]:last-child'));
        $this->assertNotNull($panel->querySelector('button[data-walk][aria-pressed="false"][aria-keyshortcuts="R"]'));
        $this->assertNull($panel->querySelector('[data-ground]'));
        $this->assertNotNull($panel->querySelector('[data-edges][checked]'));
        $this->assertNull($panel->querySelector('[data-vivid]'));
        $this->assertNotNull($panel->querySelector('button[data-measure="distance"]'));
        $this->assertNotNull($panel->querySelector('button[data-measure="area"]'));
        foreach (['undo' => 'Undo', 'finish' => 'Finish', 'clear-measures' => 'Clear'] as $action => $label) {
            $button = $panel->querySelector(".measure-actions button[data-$action]");
            $this->assertNotNull($button->querySelector('svg[aria-hidden="true"] path'));
            $this->assertSame('', trim($button->textContent));
            $this->assertSame(__d('cde', $label), $button->getAttribute('aria-label'));
            $this->assertSame(__d('cde', $label), $button->getAttribute('title'));
        }
        $this->assertNull($panel->querySelector('[data-snap]'));
        $this->assertNotNull($panel->querySelector('[data-result]'));
        $this->assertNotNull($panel->querySelector('[data-transparent]:not([checked])'));
        $this->assertCount(4, $panel->querySelectorAll('input[name="ifc-axis"]'));
        $this->assertNotNull($panel->querySelector('[data-cut][disabled]'));
        $this->assertCount(6, $page->querySelectorAll('.walk-pad[hidden] [data-move]'));
        $this->assertStringContainsString(__d('cde', 'Working copy. This file may change.'), $footer->textContent);
        $this->assertSame(__d('cde', 'Download file'), $footer->querySelector('a')->textContent);
        $heading = $page->querySelector('.file-preview > h1');
        $this->assertSame(
            __d('cde', 'WIP preview') . ' ARC / Models / House.ifc',
            preg_replace('/\s+/', ' ', trim($heading->textContent)),
        );
        $folders = $heading->querySelectorAll('a');
        $this->assertCount(2, $folders);
        foreach (['ARC', 'ARC/Models'] as $index => $folder) {
            $href = $folders[$index]->getAttribute('href');
            parse_str(parse_url($href, PHP_URL_QUERY), $query);
            $this->assertSame(['stage' => 'PZI', 'tab' => 'documents', 'folder' => $folder], $query);
            $this->get($href);
            $this->assertResponseOk();
            $this->assertResponseContains('title="ARC/Models' . ($index ? '/House.ifc' : '') . '"');
        }
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get($base . 'ARC%2FPlan.pdf');
        $this->assertResponseCode(403);
        $this->get($link);
        $this->assertResponseCode(403);
    }

    public function testSiteGroupsOnlyMatchingReleasesByDiscipline(): void
    {
        $this->link();
        $this->tree[self::ROOT]['General.pdf'] = 4;
        $this->tree[self::ROOT . '/STR']['Frame.pdf'] = 4;
        $this->tree[self::ROOT . '/ARC']['Roof.pdf'] = 4;
        foreach (['General.pdf', 'STR/Frame.pdf', 'ARC/Plan.pdf', 'ARC/Roof.pdf'] as $path) {
            $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
                'path' => $path, 'size' => '4', 'mtime' => '500', 'purpose' => 'construction',
            ]);
            $document = $this->fetchTable('Cde.Documents')->find()->where(['path' => $path])->firstOrFail();
            $revision = $this->fetchTable('Cde.Revisions')->find()
                ->where(['document_id' => $document->id])->firstOrFail();
            $this->post(self::URL . 'decide/' . self::PROJECT . '/' . $revision->id, [
                'decision' => 'published', 'construction' => '1',
            ]);
            $this->assertRedirect();
        }
        $url = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=site';
        $this->get($url);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $groups = $page->querySelectorAll('.site-discipline');
        $this->assertCount(3, $groups);
        $this->assertSame('ARC', $groups[0]->querySelector('h3')->textContent);
        $this->assertCount(2, $groups[0]->querySelectorAll('article'));
        $this->assertSame('STR', $groups[1]->querySelector('h3')->textContent);
        $this->assertSame('Frame', $groups[1]->querySelector('strong')->textContent);
        $this->assertSame(__d('cde', 'No discipline'), $groups[2]->querySelector('h3')->textContent);
        $this->assertSame('General', $groups[2]->querySelector('strong')->textContent);
        $this->get($url . '&q=Frame');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertCount(1, $page->querySelectorAll('.site-discipline'));
        $this->assertSame('STR', $page->querySelector('.site-discipline h3')->textContent);
    }

    private function assertFileLinks(array $expected): HTMLDocument
    {
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('td a.file[href*="/preview/"]'));
        $this->assertNull($page->querySelector('td a.file .open-label'));
        $this->assertCount(count($expected), $page->querySelectorAll('.revision-states a'));
        foreach ($expected as [$revision, $states]) {
            $href = self::URL . 'review/' . self::PROJECT . '/' . $revision->id;
            $link = $page->querySelector('.revision-states a[href$="' . $href . '"]');
            $this->assertNotNull($link);
            $number = sprintf('R%02d', $revision->number);
            $this->assertNotNull($link->querySelector('svg use[href="#review"]'));
            $this->assertSame($number, trim($link->querySelector('.open-label')->textContent));
            $this->assertStringStartsWith(__d('cde', 'Review {0}', $number), $link->getAttribute('aria-label'));
            $tags = $link->querySelectorAll('.tag');
            $this->assertCount(count($states), $tags);
            foreach ($states as $i => $state) {
                $this->assertSame(__d('cde', $state), $tags[$i]->textContent);
            }
        }

        return $page;
    }

    /**
     * Direct submission never registers other WIP files, even when the working file is overwritten.
     */
    public function testWorkingSubmissionAndTransfer(): void
    {
        $this->link();
        $base = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $this->get($base . '&folder=ARC');
        $this->assertResponseOk();
        $this->assertResponseContains(__d('cde', 'Submit revision'));
        $this->assertResponseContains('name="purpose"');
        $this->assertResponseContains('name="reviewer_id"');
        $action = self::URL . 'submit-working/' . self::PROJECT . '/PZI';
        $this->assertResponseContains($action);
        $data = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'construction'];
        $this->post($action, ['mtime' => '499'] + $data);
        $this->assertRedirect($base . '&folder=ARC');
        $table = $this->fetchTable('Cde.Revisions');
        $this->assertSame(0, $table->find()->count());
        $this->post($action, $data);
        $first = $table->find()->firstOrFail();
        $review = self::URL . 'review/' . self::PROJECT . '/';
        $this->assertRedirect($review . $first->id);
        $this->get($review . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('data-direct-publish');
        $this->assertResponseContains('name="construction"');
        $this->assertSame(hash('sha256', 'data'), $first->checksum);
        $this->assertSame(0, $this->fetchTable('Cde.Entries')->find()->count());
        $this->assertSame(1, $this->fetchTable('Cde.Documents')->find()->count());
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'edit';
        $this->get(self::URL . 'snapshot/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseEquals('data');
        $release = self::URL . 'release/' . self::PROJECT . '/' . $first->id;
        $this->post($release . '/shared');
        $this->assertSame('data', $this->contents['/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf']);
        $this->post($release . '/published', ['construction' => '1']);
        $this->get(self::URL . 'review/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('data:image/svg+xml;base64,');
        $this->assertResponseContains('/check/' . self::PROJECT . '/' . $first->id);
        $this->get($base . '&tab=site');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNull($page->querySelector('nav.primary'));
        $this->assertNotNull($page->querySelector('.site-search:not([open]) .site-filter'));
        $this->assertSame('ARC', $page->querySelector('.site-discipline h3')->textContent);
        $row = $page->querySelector('.site-discipline > article');
        $this->assertSame($review . $first->id, $row->querySelector('.drawing')->getAttribute('href'));
        $this->assertSame('Plan.pdf', $row->querySelector('.drawing')->getAttribute('title'));
        $this->assertSame('Plan', $row->querySelector('strong')->textContent);
        $this->assertSame('R01', $row->querySelector('b')->textContent);
        $this->assertStringContainsString('PDF', $row->querySelector('small')->textContent);
        $this->assertStringNotContainsString('Plan.pdf', $row->textContent);
        foreach (['snapshot', 'check'] as $siteAction) {
            $href = self::URL . $siteAction . '/' . self::PROJECT . '/' . $first->id;
            $this->assertNotNull($row->querySelector('.site-actions a[href="' . $href . '"]'));
        }
        $filtered = $base . '&tab=site&q=Plan&discipline=ARC';
        $this->get($filtered);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.site-search[open] input[value="Plan"]'));
        $this->assertCount(1, $page->querySelectorAll('.site-home article'));
        $refresh = $page->querySelector('.site-home > div[data-result] ~ p[data-result]:last-child a');
        $this->assertSame($filtered, $refresh->getAttribute('href'));
        $transfer = self::URL . 'transfer/' . self::PROJECT . '/' . $first->id;
        $this->post($transfer, ['target' => 'PZI/copy/ARC']);
        $this->assertResponseCode(403);
        $this->post($transfer, ['target' => 'DGD/link']);
        $this->assertRedirect();
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=DGD&tab=overview');
        $this->assertResponseContains($first->id);
        $this->post($transfer, ['target' => 'DGD/copy/ARC']);
        $this->assertRedirect();
        $copy = $this->fetchTable('Cde.Documents')->find()->where(['stage' => 'DGD'])->firstOrFail();
        $this->assertSame($first->id, $copy->origin_revision_id);
        $this->assertNotSame($copy->id, $first->document_id);
        $this->assertSame(0, $copy->latest);
        $target = '/Projects/Building/02_DGD/01_WIP/ARC/Plan.pdf';
        $this->assertSame('data', $this->contents[$target]);
        $this->contents[$target] = 'test';
        $this->post($transfer, ['target' => 'DGD/copy/ARC']);
        $this->assertSame('test', $this->contents[$target]);
        $this->post($action, ['reissue' => $first->id] + $data);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $this->assertRedirect($review . $second->id);
        $this->assertSame($first->document_id, $second->document_id);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $first->storage_path]);
        $this->assertSame('edit', $this->contents['/Projects/Building/' . $second->storage_path]);
        $release = self::URL . 'release/' . self::PROJECT . '/' . $second->id;
        $this->get($base . '&folder=ARC');
        $this->assertFileLinks([[$second, ['In review']], [$first, ['Shared', 'Published']]]);
        $this->post($release . '/shared');
        foreach (['&folder=ARC', '&tab=catalog'] as $view) {
            $this->get($base . $view);
            $this->assertFileLinks([[$second, ['Shared']], [$first, ['Published']]]);
        }
        $this->post($release . '/published', ['construction' => '1']);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'viewer', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get(self::URL . 'check/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('R01');
        $this->assertResponseContains('R02');
        $this->assertResponseContains($second->id);
        $this->assertResponseNotContains('/snapshot/');
        $this->get(self::URL . 'snapshot/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseCode(403);
        $this->post($action, $data);
        $this->assertResponseCode(403);
    }

    /**
     * Check both directions of the storage reconciliation and prevent changes in paused stages.
     */
    public function testReadOnlyStageAndIntegrity(): void
    {
        $this->link();
        $action = self::URL . 'submit-working/' . self::PROJECT . '/PZI';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review'];
        $this->post($action, $data);
        $first = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $root = '/Projects/Building/';
        $this->tree[$root . '_CDE_STORAGE'] = ['PZI' => null, '_TRASH' => null];
        $this->tree[$root . '_CDE_STORAGE/PZI'] = ['ARC' => null];
        $this->tree[$root . '_CDE_STORAGE/PZI/ARC'] = ['Plan' => null];
        $this->tree[$root . '_CDE_STORAGE/PZI/ARC/Plan'] = ['R01' => null];
        foreach (['02_DGD', '03_PZI'] as $folder) {
            $this->tree[$root . $folder . '/02_SHARED'] = [];
            $this->tree[$root . $folder . '/03_PUBLISHED'] = [];
        }
        $spaces = $this->fetchTable('Cde.Spaces');
        $verify = self::URL . 'verify/' . self::PROJECT;
        $this->post($verify);
        $this->assertRedirect();
        $report = $spaces->get(self::PROJECT)->integrity_report;
        $this->assertSame(1, $report['checked'], json_encode($report));
        $this->assertSame(0, $report['count']);
        $this->contents[$root . $first->storage_path] = 'oops';
        $this->tree[$root . '_CDE_STORAGE/PZI']['unknown.pdf'] = 4;
        $this->post($verify);
        $this->assertSame(2, $spaces->get(self::PROJECT)->integrity_report['count']);
        $this->assertSame('oops', $this->contents[$root . $first->storage_path]);
        $space = $spaces->get(self::PROJECT);
        $this->post(self::URL . 'setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($space->stages, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => 'PZI', 'DGD' => 'DGD'], 'status' => ['PZI' => 'hold'],
            'disciplines' => array_map(static fn($stage) => $stage['disciplines'], $space->stages),
        ]);
        $this->assertSame('hold', $spaces->get(self::PROJECT)->stages['PZI']['status']);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC');
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseNotContains('submit-working');
        $this->post($action, $data);
        $this->assertResponseCode(403);
        $this->post(self::URL . 'release/' . self::PROJECT . '/' . $first->id . '/shared');
        $this->assertResponseCode(403);
    }

    /**
     * Exercise the actual FormHelper signatures across successive saves and the final decision.
     * IntegrationTestTrait's automatic test tokens hide mismatches in the rendered form.
     */
    public function testSignedAnnotationForms(): void
    {
        $this->link();
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
        $table = $this->fetchTable('Cde.Revisions');
        $revision = $table->find()->firstOrFail();
        $review = self::URL . 'review/' . self::PROJECT . '/' . $revision->id;
        $this->_securityToken = false;
        foreach (['', '', 'edit', 'move', 'remove', '', 'decide'] as $version => $operation) {
            $action = $operation === 'decide' ? 'decide' : 'mark';
            $this->get($review);
            $this->assertResponseOk();
            $html = (string)$this->_response->getBody();
            $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
            $form = $page->querySelector('[data-review-form="' . $action . '"]');
            $this->assertCount(4, $page->querySelectorAll('.review-tabs [role=tab]'));
            $count = [0, 1, 2, 2, 2, 1, 2][$version];
            $this->assertCount($count, $page->querySelectorAll('#review-notes [data-anchor]'));
            $this->assertCount($count, $page->querySelectorAll('[data-note-actions]'));
            if ($version >= 5) {
                $this->assertNull($page->querySelector('[data-number="1"], [data-jump="1"]'));
                $this->assertStringContainsString('Review 2', $page->querySelector('#review-history')->textContent);
                $this->assertNotNull($page->querySelector('[data-number="2"]'));
            }
            if ($version === 6) {
                $this->assertNotNull($page->querySelector('[data-number="3"]'));
            }
            $this->assertNotNull($page->querySelector('#review-decision [data-review-form="decide"]'));
            $this->assertNotNull($page->querySelector('#review-details [data-review-form="assign"]'));
            $this->assertNotNull($form);
            $values = [];
            foreach ($form->querySelectorAll('input[type=hidden]') as $field) {
                $name = $field->getAttribute('name');
                if (!in_array($name, ['_method', '_csrfToken'], true)) {
                    $values[$name] = $field->getAttribute('value');
                }
            }
            parse_str(http_build_query($values), $fields);
            $this->assertSame((string)$version, $fields['review_version']);
            $this->assertArrayHasKey('_Token', $fields);
            $fields['comment'] = 'Review ' . $version;
            if ($action === 'mark') {
                $fields['annotation_action'] = $operation;
                $fields['annotation_id'] = $operation === '' ? '' :
                    $page->querySelector('[data-number="1"]')->getAttribute('data-id');
                $fields['annotation'] = in_array($operation, ['edit', 'remove'], true) ? '' :
                    json_encode(['page' => $version + 1, 'x' => 0.3, 'y' => 0.5]);
                $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);
            } else {
                $fields['decision'] = 'returned';
            }
            $this->post($form->getAttribute('action'), $fields);
            $this->assertResponseCode($action === 'mark' ? 204 : 302);
        }
        $this->assertSame('returned', $table->get($revision->id)->review_result);
        $this->get($review);
        $this->assertResponseNotContains('data-note-actions');
    }

    public function testAnnotationChangesAndExport(): void
    {
        $this->link();
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $decide = self::URL . 'decide/' . $key;
        $export = self::URL . 'bcf/' . $key;
        $review = self::URL . 'review/' . $key;
        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        ob_start();
        imagepng(imagecreatetruecolor(5, 5));
        $png = ob_get_clean();
        $this->post($decide, [
            'decision' => 'comment', 'comment' => 'Original', 'review_version' => '0',
            'annotation' => json_encode(['page' => 1, 'x' => 0, 'y' => 1, 'snapshot' => base64_encode($png)]),
        ]);
        $files = $this->bcfFiles($export);
        $path = array_find(array_keys($files), fn($path) => str_ends_with($path, '/markup.bcf'));
        $events = $this->fetchTable('Cde.ReviewEvents');
        $id = $events->find()->where(['action' => 'comment'])->firstOrFail()->id;
        $edit = [
            'decision' => 'comment', 'comment' => 'Edited', 'annotation_id' => (string)$id,
            'annotation_action' => 'edit', 'annotation' => '', 'review_version' => '1',
        ];
        $events->updateAll(['actor_id' => USER_COMMON], ['id' => $id]);
        $this->get($review);
        $this->assertResponseContains('data-review-form="mark"');
        $this->assertResponseNotContains('data-note-actions');
        $this->post($decide, $edit);
        $this->assertResponseCode(403);
        $events->updateAll(['actor_id' => USER_ADMIN], ['id' => $id]);
        $this->configRequest($ajax);
        $this->post($decide, $edit);
        $this->assertResponseCode(204);
        $files = $this->bcfFiles($export);
        $this->assertSame('Edited', (string)simplexml_load_string($files[$path])->Comment->Comment);
        $this->assertSame($png, $files[dirname($path) . '/snapshot.png']);
        $this->configRequest($ajax);
        $this->post($decide, $edit);
        $this->assertResponseCode(422);
        $this->configRequest($ajax);
        $this->post($decide, [
            'annotation_action' => 'move', 'review_version' => '2',
            'annotation' => '{"page":4,"x":0.2,"y":0.3}',
        ] + $edit);
        $this->assertResponseCode(204);
        $files = $this->bcfFiles($export);
        $this->assertStringContainsString('Page 4', $files[$path]);
        $this->assertArrayNotHasKey(dirname($path) . '/snapshot.png', $files);
        $this->configRequest($ajax);
        $this->post($decide, ['annotation_action' => 'remove', 'review_version' => '3'] + $edit);
        $this->assertResponseCode(204);
        $this->get($export);
        $this->assertResponseCode(404);
        $this->get($review);
        $this->assertResponseContains('Original');
        $this->assertResponseContains('Edited');
        $this->assertResponseNotContains('data-anchor=');
        $this->configRequest($ajax);
        $this->post($decide, ['review_version' => '4'] + $edit);
        $this->assertResponseCode(422);
        $this->assertSame(4, $this->fetchTable('Cde.Revisions')->get($revision->id)->review_version);
    }

    public function testReviewAnnotations(): void
    {
        $this->link();
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
            'reviewer_id' => USER_COMMON,
        ]);
        $table = $this->fetchTable('Cde.Revisions');
        $revision = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $decide = self::URL . 'decide/' . $key;
        $review = self::URL . 'review/' . $key;
        $export = self::URL . 'bcf/' . $key;
        $this->get($export);
        $this->assertResponseCode(404);
        $note = ['decision' => 'comment', 'comment' => 'Check <roof> & façade'];
        $point = ['page' => 3, 'x' => 0.25, 'y' => 1];
        $this->post($decide, $note + ['annotation' => json_encode($point)]);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->get($review);
        $this->assertResponseContains('data-review-form="mark"');
        $invalid = [
            '{', [], '{"page":0,"x":1,"y":0}', '{"page":1,"x":"0","y":0}', '{"page":1,"x":2,"y":0}',
            '{"page":1,"x":1,"y":0,"snapshot":"bad"}', '{"point":[1,2,3],"eye":[4,5,6],"fov":42}',
        ];
        foreach ($invalid as $bad) {
            $this->post($decide, $note + ['annotation' => $bad]);
            $this->assertRedirect($review);
        }
        $this->assertSame(0, $table->get($revision->id)->review_version);
        ob_start();
        imagepng(imagecreatetruecolor(5, 5));
        $png = ob_get_clean();
        $first = $note + ['annotation' => json_encode($point + ['snapshot' => base64_encode($png)])];
        $ajax = ['headers' => ['X-Requested-With' => 'XMLHttpRequest']];
        $this->configRequest($ajax);
        $this->post($decide, $first);
        $this->assertResponseCode(204);
        $this->get($review);
        $this->assertResponseContains('data-anchor=');
        $this->assertResponseContains('Check &lt;roof&gt; &amp; façade');
        $this->configRequest($ajax);
        $this->post($decide, $first); // stale
        $this->assertResponseCode(422);
        $this->assertSame(1, $table->get($revision->id)->review_version);
        $this->post($decide, [
            'decision' => 'comment', 'review_version' => '1', 'comment' => 'Door',
            'annotation' => '{"page":1,"x":0.1,"y":0.4}',
        ]);
        $this->assertSame(2, $table->get($revision->id)->review_version);
        $this->assertNull($table->get($revision->id)->review_result);
        $this->get($review);
        $html = (string)$this->_response->getBody();
        $this->assertStringNotContainsString(base64_encode($png), $html);
        $pins = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('[data-anchor]');
        $this->assertCount(2, $pins);
        $this->assertSame('2', $pins[0]->getAttribute('data-number'));
        $this->assertSame('1', $pins[1]->getAttribute('data-number'));
        $this->assertSame($point, json_decode($pins[1]->getAttribute('data-anchor'), true));
        $this->post($decide, ['decision' => 'shared', 'review_version' => '2']);
        $this->assertRedirect();
        $this->get($review);
        $this->assertResponseNotContains('id="tab-decision"');
        $this->assertResponseContains('id="tab-notes"');
        $this->login(USER_ADMIN);
        $this->get($review);
        $this->assertResponseContains('Check &lt;roof&gt; &amp; façade');
        $this->assertResponseNotContains('data-review-form="mark"');
        $this->assertResponseContains('id="tab-decision"'); // A manager can still authorize publication.
        $this->assertResponseContains('id="tab-notes"');
        $files = $this->bcfFiles($export);
        $this->assertCount(6, $files);
        $this->assertSame('2.1', (string)simplexml_load_string($files['bcf.version'])['VersionId']);
        $topics = array_filter(array_keys($files), fn($path) => str_ends_with($path, '/markup.bcf'));
        $topic = simplexml_load_string($files[reset($topics)]);
        $this->assertArrayHasKey($topic->Topic['Guid'] . '/', $files);
        $this->assertSame($note['comment'], (string)$topic->Comment->Comment);
        $this->assertStringContainsString('Page 3', (string)$topic->Topic->Description);
        $this->assertSame($png, $files[$topic->Topic['Guid'] . '/snapshot.png']);
        $this->assertSame(array_keys($files), array_keys($this->bcfFiles($export)));
        $this->fetchTable('Projects.ProjectsUsers')->updateAll([
            'cde_role' => 'contributor', 'cde_discipline' => 'STR',
        ], ['user_id' => USER_COMMON]);
        $this->login(USER_COMMON);
        $this->get($review);
        $this->assertResponseOk();
        $this->assertResponseContains('data-anchor');
        $this->assertResponseNotContains('data-bcf');
        $this->assertResponseNotContains('/discuss/');
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=annotations');
        $this->assertResponseContains('Check &lt;roof&gt; &amp; façade');
        $this->post(self::URL . 'discuss/' . $key . '/1/resolve', ['review_version' => '3']);
        $this->assertResponseCode(403);
        $this->get($export);
        $this->assertResponseCode(403);
    }

    public function testProjectDiscussionsAndUnreadNotices(): void
    {
        $this->link();
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $submit = self::URL . 'submit-working/' . self::PROJECT . '/PZI';
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $fields = ['size' => '4', 'mtime' => '500', 'purpose' => 'review'];
        $this->login(USER_COMMON);
        $this->post($submit, ['path' => 'ARC/Plan.pdf'] + $fields);
        $table = $this->fetchTable('Cde.Revisions');
        $revision = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $this->login(USER_ADMIN);
        $this->post(self::URL . 'decide/' . $key, [
            'decision' => 'comment', 'comment' => 'Check the duct', 'annotation' => '{"page":2,"x":0.2,"y":0.5}',
        ]);
        $note = $this->fetchTable('Cde.ReviewEvents')->find()->where(['action' => 'comment'])->firstOrFail();
        $this->post($submit, ['path' => 'STR/Frame.ifc'] + $fields);
        $other = $table->find()->where(['id !=' => $revision->id])->firstOrFail();
        $this->post(self::URL . 'decide/' . self::PROJECT . '/' . $other->id, [
            'decision' => 'comment', 'comment' => 'Check the beam',
        ]);
        $this->get($index . 'annotations');
        $this->assertResponseOk();
        $this->assertResponseContains('Check the duct');
        $this->assertResponseContains('Check the beam');
        $this->assertResponseContains(__d('cde', 'Annotations') . ' (2)');
        $this->login(USER_COMMON);
        $this->get($index . 'annotations');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Check the beam');
        $this->assertResponseContains(__d('cde', 'Annotations') . ' (1)');
        $this->assertResponseContains('class="notice-count">1');
        $review = self::URL . 'review/' . $key . '?note=' . $note->id;
        $this->assertResponseContains($review);
        $this->get($index . 'notifications');
        $this->assertResponseContains($review);
        $this->assertResponseContains('data-notices="1"');
        $queue = $this->fetchTable('Cde.Notifications');
        $notice = $queue->find()->where(['user_id' => USER_COMMON])->firstOrFail();
        $this->post(self::URL . 'seen/' . self::PROJECT . '/PZI', ['activities' => (string)$notice->activity_id]);
        $this->assertRedirect();
        $this->assertNotNull($queue->get($notice->id)->seen_at);
        $this->assertNull($queue->get($notice->id)->acknowledged);
        $this->assertSame('pending', $queue->get($notice->id)->status);
        $this->get($index . 'documents&folder=ARC');
        $this->assertResponseNotContains('class="notice-count"');
        $this->assertResponseContains('class="note-count"');
        $this->get($review);
        $this->assertResponseContains('data-focus');
        $this->assertResponseNotContains('data-review-form="decide"');
        $action = self::URL . 'discuss/' . $key . '/' . $note->id . '/';
        $this->assertResponseContains($action . 'reply');
        $this->post($action . 'reply', ['comment' => 'Moved <duct>', 'review_version' => '1']);
        $this->assertRedirect($review);
        $this->post($action . 'resolve', ['review_version' => '1']);
        $this->assertSame(2, $table->get($revision->id)->review_version);
        $this->post($action . 'resolve', ['review_version' => '2']);
        $this->assertRedirect($review);
        $this->get($index . 'annotations');
        $this->assertResponseContains(__d('cde', 'Annotations') . ' (0)');
        $this->assertResponseNotContains('Check the duct');
        $this->get($index . 'annotations&status=resolved&q=Moved');
        $this->assertResponseContains('Check the duct');
        $this->get($index . 'catalog');
        $this->assertResponseContains(__d('cde', 'Annotations') . ' (0)');
        $this->assertResponseNotContains('class="note-count"');
        $this->get($index . 'documents&folder=ARC');
        $this->assertResponseNotContains('class="note-count"');
        $this->login(USER_ADMIN);
        $this->get($review);
        $this->assertResponseContains('Moved &lt;duct&gt;');
        $this->assertResponseContains($action . 'reopen');
        $this->assertResponseContains('class="thread-state resolved"');
        $this->assertResponseContains('class="note-card resolved"');
        $this->assertResponseContains('class="thread-replies">');
        $this->get($index . 'annotations&status=');
        $this->assertResponseContains('Check the duct');
        $this->assertResponseContains('Check the beam');
        $this->assertResponseContains(__d('cde', 'Annotations') . ' (1)');
        $this->post($action . 'reopen', ['review_version' => '3']);
        $this->assertRedirect($review);
        $this->get($index . 'annotations&status=open');
        $this->assertResponseContains(__d('cde', 'Annotations') . ' (2)');
        $this->assertResponseContains('Check the duct');
        $this->post(self::URL . 'discuss/' . self::PROJECT . '/' . $other->id . '/' . $note->id . '/resolve', [
            'review_version' => '1',
        ]);
        $this->assertResponseCode(403);
        $this->assertSame(1, $table->get($other->id)->review_version);
        $this->post(self::URL . 'decide/' . $key, [
            'decision' => 'comment', 'comment' => 'Second issue', 'review_version' => '4',
            'annotation' => '{"page":2,"x":0.7,"y":0.4}',
        ]);
        foreach (['Second reply', 'Latest response'] as $i => $reply) {
            $this->post($action . 'reply', ['comment' => $reply, 'review_version' => (string)($i + 5)]);
            $this->assertRedirect($review);
        }
        $this->get($review);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $cards = $page->querySelectorAll('.note-list .note-card');
        $this->assertCount(3, $page->querySelectorAll('#note-filter [data-status]'));
        $this->assertCount(2, $page->querySelectorAll('.reply button[type=button][data-cancel-reply]'));
        $this->assertSame('open', $page->querySelector('#note-filter [aria-pressed=true]')->getAttribute('data-status'));
        $this->assertCount(2, $cards);
        $this->assertSame('Check the duct', $cards[0]->querySelector('.note-body')->textContent);
        $replies = $cards[0]->querySelector('.thread-replies');
        $this->assertFalse($replies->hasAttribute('open'));
        $this->assertSame('Latest response', $replies->querySelector('li p')->textContent);
        $this->assertCount(3, $replies->querySelectorAll('li'));
        $this->assertNull($cards[1]->querySelector('.thread-replies'));
        $this->assertSame('Second issue', $cards[1]->querySelector('.note-body')->textContent);
        $this->assertNotNull($cards[0]->querySelector('.note-heading .note-author time'));
        $translator = I18n::getTranslator('cde', 'sl_SI');
        $this->assertSame('Odprta', $translator->translate('Open', ['_context' => 'annotation']));
        $this->get($index . 'documents&folder=ARC');
        $this->assertResponseContains(__d('cde', 'Annotations') . ' (3)');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertSame('2', trim($page->querySelector('.revision-states .note-count')->textContent));
        $this->get($index . 'catalog');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertSame('2', trim($page->querySelector('a[href*="' . $revision->id . '"] .note-count')->textContent));
    }

    private function bcfFiles(string $url): array
    {
        $this->get($url);
        $this->assertResponseOk();
        $this->assertContentType('application/zip');
        $file = tempnam(TMP, 'bcf');
        $zip = new ZipArchive();
        try {
            file_put_contents($file, (string)$this->_response->getBody());
            $this->assertTrue($zip->open($file));
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
            }
            $zip->close();

            return $files;
        } finally {
            unlink($file);
        }
    }

    public function testModelAnnotations(): void
    {
        $this->link();
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Models/House.ifc', 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $anchor = [
            'eye' => [500010, 500020, 13], 'point' => [500010, 500020, 3], 'guid' => '2fXc3KfK15AuRj1NL1aGcM',
            'fov' => 42, 'aspect' => 1.25, 'axis' => 'Z', 'cut' => 4.5, 'flip' => false,
        ];
        $note = ['decision' => 'comment', 'comment' => 'Floor opening'];
        foreach (['guid' => 'wrong', 'point' => [1], 'eye' => $anchor['point'], 'axis' => 'A', 'fov' => 0] as $k => $v) {
            $this->post(self::URL . 'decide/' . $key, $note + ['annotation' => json_encode([$k => $v] + $anchor)]);
        }
        $this->assertSame(0, $this->fetchTable('Cde.Revisions')->get($revision->id)->review_version);
        $this->post(self::URL . 'decide/' . $key, $note + ['annotation' => json_encode($anchor)]);
        $files = $this->bcfFiles(self::URL . 'bcf/' . $key);
        $this->assertCount(4, $files);
        $folder = array_keys($files)[1];
        $view = simplexml_load_string($files[$folder . 'viewpoint.bcfv']);
        $markup = simplexml_load_string($files[$folder . 'markup.bcf']);
        $this->assertSame((string)$markup->Viewpoints['Guid'], (string)$view['Guid']);
        $this->assertSame($anchor['guid'], (string)$view->Components->Selection->Component['IfcGuid']);
        $this->assertSame(500010, (int)$view->PerspectiveCamera->CameraViewPoint->X);
        $this->assertSame(-1, (int)$view->PerspectiveCamera->CameraDirection->Z);
        $this->assertEqualsWithDelta(51.27, (float)$view->PerspectiveCamera->FieldOfView, 0.1);
        $this->assertSame(4.5, (float)$view->ClippingPlanes->ClippingPlane->Location->Z);
        $this->assertEquals($anchor, ReviewAnnotation::parse('x.IFCZIP', json_encode($anchor))->anchor);
        $this->assertSame(0.5, ReviewAnnotation::parse('x.png', '{"page":1,"x":0.5,"y":0}')->anchor['x']);
    }

    public function testIfcLayerIdentityUsesLiveContents(): void
    {
        $this->link();
        $path = 'ARC/Models/House.ifc';
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => $path, 'size' => '4', 'mtime' => '500', 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $this->post(self::URL . 'release/' . self::PROJECT . '/' . $revision->id . '/shared');
        $url = '/' . self::PROJECT . '/PZI?path=' . rawurlencode($path) . '&size=4&mtime=500';
        $this->get(self::URL . 'preview' . $url);
        $this->assertResponseOk();
        $this->assertResponseContains('data-checksum="' . $revision->checksum . '"');
        $this->assertResponseContains('R01 · ' . __d('cde', 'Shared'));
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $primary = $page->querySelector('.ifc-info input[checked]');
        $this->assertSame($path . ' · ' . __d('cde', 'Working copy'), $primary->getAttribute('data-name'));
        $this->assertSame(
            __d('cde', 'Content matches revision {0} ({1}).', 'R01', __d('cde', 'Shared')),
            $page->querySelector('.ifc-info input[data-checksum] + .ifc-match[hidden]')->textContent,
        );
        $this->assertSame('Delovna kopija', I18n::getTranslator('cde', 'sl_SI')->translate('Working copy'));
        $this->get(self::URL . 'review/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('data-checksum=');

        // The NAS can report the same size and timestamp after replacing a file.
        foreach (['data', 'edit'] as $content) {
            $this->contents[self::ROOT . '/' . $path] = $content;
            $before = $this->downloads;
            $this->configRequest(['headers' => ['X-CDE-Preview' => 'ifc']]);
            $this->get(self::URL . 'download' . $url);
            $this->assertResponseEquals($content);
            $this->assertHeader('X-CDE-Checksum', hash('sha256', $content));
            $this->assertSame($before + 1, $this->downloads);
        }
    }

    /**
     * The export opens the live viewer. Its submission must open the exact immutable revision.
     */
    public function testNonPdfRevisionViewer(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['House.ifc' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $this->get($index . 'catalog');
        $this->assertResponseContains('/preview/');
        $this->assertResponseContains('/submit/');
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $review = self::URL . 'review/' . self::PROJECT . '/' . $revision->id;
        $this->get($index . 'activity');
        $this->assertResponseContains($review);
        $this->assertRevisionRows([$revision->id], true);
        $this->get(self::URL . 'preview-revision/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseOk();
        $this->assertResponseContains('class="ifc-reader"');
        $this->assertResponseNotContains('class="review-panel"');
        $this->get($review);
        $this->assertResponseOk();
        $this->assertResponseContains('class="ifc-reader"');
        $this->assertReviewLayout('ifc');
        $this->assertResponseContains('ifc/viewer.js');
        $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseNotContains('data-pdf=');
        $this->assertResponseContains('name="decision"');
    }

    private function assertRevisionRows(array $ids, bool $register = false): void
    {
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $rows = $page->querySelectorAll('table.document-register tbody tr');
        $this->assertCount(count($ids), $rows);
        $this->assertCount(1, $page->querySelectorAll('#file-actions[popover]'));
        foreach ($rows as $i => $row) {
            $review = '/review/' . self::PROJECT . '/' . $ids[$i];
            $target = $register ? '/preview-revision/' . self::PROJECT . '/' . $ids[$i] : $review;
            $href = $row->querySelector('a.file')->getAttribute('href');
            $this->assertStringEndsWith($target, parse_url($href, PHP_URL_PATH));
            $this->assertStringEndsWith($review, $row->querySelector('.revision-states a')->getAttribute('href'));
            $this->assertNotNull($row->querySelector('.row-tools a[href*="/document/"]'));
            $this->assertNotNull($row->querySelector('button[data-row-actions]'));
            $this->assertNotNull($row->querySelector('template'));
            $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $ids[$i]);
        }
        $this->assertResponseNotContains('/preview/');
        $this->assertResponseNotContains('/submit/');
    }

    private function assertReviewLayout(string $format): void
    {
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $grid = $page->querySelector('.file-preview > .review-grid:first-child');
        $this->assertNotNull($grid);
        $footer = $grid->querySelector(".review-preview:first-child > .$format-reader:first-child ~ .preview-footer");
        $this->assertNotNull($footer);
        $this->assertNotNull($footer->querySelector('a[href*="/snapshot/"]'));
        $this->assertNotNull($footer->querySelector('a[href*="/document/"]'));
        $this->assertNotNull($footer->querySelector('a[href*="tab=reviews"]'));
        $this->assertSame(
            __d('cde', 'Review {0}', 'R01'),
            trim($grid->querySelector('.review-panel h1 .open-label')->textContent),
        );
    }

    /**
     * Publishing a pending review takes the protected copy and leaves Shared independent.
     */
    public function testDirectPublication(): void
    {
        $this->link();
        $base = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $submit = self::URL . 'submit-working/' . self::PROJECT . '/PZI';
        $decide = self::URL . 'decide/' . self::PROJECT . '/';
        $read = self::URL . 'review/' . self::PROJECT . '/';
        $shared = '/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf';
        $published = '/Projects/Building/03_PZI/03_PUBLISHED/ARC/Plan.pdf';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500', 'purpose' => 'construction'];
        $table = $this->fetchTable('Cde.Revisions');
        $this->post($submit, $data);
        $first = $table->find()->firstOrFail();
        $this->get($read . $first->id);
        $this->assertResponseOk();
        $this->assertReviewLayout('pdf');
        $this->assertResponseContains(__d('cde', 'Approve for publication'));
        $this->assertResponseContains('data-direct-publish');
        $this->assertResponseContains('name="construction"');
        $this->post($decide . $first->id, ['decision' => 'published']);
        $this->assertNull($table->get($first->id)->published_at);
        $publish = ['decision' => 'published', 'construction' => '1', 'comment' => 'Checked plan'];
        $this->post($decide . $first->id, ['review_version' => '1'] + $publish);
        $this->assertArrayNotHasKey($published, $this->contents);
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'next';
        $this->post($decide . $first->id, $publish);
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[$published]);
        $this->assertArrayNotHasKey($shared, $this->contents);
        $this->get($base . '&tab=reviews');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Plan.pdf');
        $this->get($read . $first->id);
        $this->assertResponseNotContains('name="decision"');
        $this->assertResponseContains('Checked plan');
        $this->assertResponseContains('/check/' . self::PROJECT . '/' . $first->id);
        $this->post($decide . $first->id, $publish);
        $this->assertResponseCode(403);

        $this->post($submit, $data);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $this->post($decide . $second->id, ['decision' => 'shared']);
        $this->assertSame('next', $this->contents[$shared]);
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'last';
        $this->post($submit, ['purpose' => 'tender'] + $data);
        $third = $table->find()->where(['number' => 3])->firstOrFail();
        $this->get($read . $third->id);
        $this->assertResponseNotContains('name="construction"');
        $this->post($decide . $third->id, ['decision' => 'published']);
        $third = $table->get($third->id, contain: ['Documents']);
        $this->assertSame(2, $third->document->shared);
        $this->assertSame(3, $third->document->published);
        $this->get(self::URL . 'document/' . self::PROJECT . '/' . $third->document_id);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $button = $page->querySelector('.document-links > a:first-child.published-download');
        $this->assertStringContainsString('R03', $button->textContent);
        $this->assertStringContainsString('snapshot/' . self::PROJECT . '/' . $third->id, $button->getAttribute('href'));
        $this->assertNotNull($page->querySelector('.document-links a[href*="/download/"]'));
        $this->assertNull($third->shared_at);
        $this->assertNull($third->shared_by);
        $this->assertSame(USER_ADMIN, $third->published_by);
        $this->assertSame('tender', $third->suitability);
        $this->assertSame('next', $this->contents[$shared]);
        $this->assertSame('last', $this->contents[$published]);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $first->storage_path]);
        $this->get($base . '&folder=ARC');
        $page = $this->assertFileLinks([[$second, ['Shared']], [$third, ['Published']]]);
        $this->assertNull($page->querySelector('td.state a[href*="/document/"]'));
        $this->get($base . '&tab=archive');
        $this->assertResponseContains($read . $first->id);
        $this->assertResponseNotContains($read . $second->id);
        $this->post(self::URL . 'release/' . self::PROJECT . '/' . $second->id . '/published', ['construction' => '1']);
        $this->assertSame('last', $this->contents[$published]);
    }

    /**
     * A returned or rejected copy remains readable but cannot be approved or published.
     */
    public function testAssignedReviewAndReplacement(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['A101.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $submit = self::URL . 'submit/' . self::PROJECT . '/' . $entry->id;
        $data = ['purpose' => 'review', 'checksum' => $entry->checksum, 'reviewer_id' => USER_COMMON];
        $table = $this->fetchTable('Cde.Revisions');
        $this->post($submit, $data);
        $this->assertSame(0, $table->find()->count());
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->post($submit, $data);
        $first = $table->find()->firstOrFail();
        $this->assertSame(USER_COMMON, $first->reviewer_id);
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $read = self::URL . 'review/' . self::PROJECT . '/';
        $decide = self::URL . 'decide/' . self::PROJECT . '/';
        $release = self::URL . 'release/' . self::PROJECT . '/';
        $this->get($index . 'reviews');
        $this->assertResponseNotContains('A101.pdf');
        $this->post($release . $first->id . '/shared');
        $this->assertResponseCode(403);
        $this->post($decide . $first->id, ['decision' => 'published']);
        $this->assertResponseCode(403);
        $this->login(USER_COMMON);
        $this->get($index . 'reviews');
        $this->assertResponseContains('A101.pdf');
        $this->get($read . $first->id);
        $this->assertResponseOk();
        $this->assertResponseContains('data-pdf="');
        $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $first->id);
        $this->assertResponseContains('name="decision"');
        $this->assertResponseNotContains('name="reviewer_id"');
        $this->assertResponseNotContains(__d('cde', 'Approve for publication'));
        $this->post($decide . $first->id, ['decision' => 'published']);
        $this->assertResponseCode(403);
        $this->post($decide . $first->id, ['decision' => 'assigned', 'reviewer_id' => USER_ADMIN]);
        $this->assertResponseCode(403);
        $this->post($decide . $first->id, ['decision' => 'rejected', 'comment' => '  ']);
        $this->assertNull($table->get($first->id)->review_result);
        $this->post($decide . $first->id, ['decision' => 'comment', 'comment' => 'Check <roof>']);
        $this->assertSame(1, $table->get($first->id)->review_version);
        $this->get($read . $first->id);
        $this->assertResponseContains('Check &lt;roof&gt;');
        $this->post($decide . $first->id, ['decision' => 'shared', 'review_version' => '0']);
        $this->assertNull($table->get($first->id)->shared_at);
        $this->post($decide . $first->id, [
            'decision' => 'returned', 'comment' => 'Missing dimensions', 'review_version' => '1',
        ]);
        $this->assertSame('returned', $table->get($first->id)->review_result);
        $this->get($index . 'reviews');
        $this->assertResponseNotContains('A101.pdf');
        $this->post($release . $first->id . '/shared', ['review_version' => '2']);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->get($read . $first->id);
        $this->assertResponseContains('Missing dimensions');
        $this->assertResponseNotContains('name="decision"');
        $this->post($release . $first->id . '/published');
        $this->assertNull($table->get($first->id)->published_at);
        $this->contents[$folder . '/A101.pdf'] = 'edit';
        $this->post(self::URL . 'scan/' . self::PROJECT . '?stage=PZI');
        $this->assertTrue($this->fetchTable('Cde.Spaces')->get(self::PROJECT)->scan_requested);
        $args = new Arguments([self::PROJECT], [], ['project']);
        $this->assertSame(0, (new ScanCommand())->execute($args, $this->createStub(ConsoleIo::class)));
        $this->assertFalse($this->fetchTable('Cde.Spaces')->get(self::PROJECT)->scan_requested);
        $this->post($submit, ['checksum' => hash('sha256', 'edit')] + $data);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $this->assertSame($first->document_id, $second->document_id);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $first->storage_path]);
        $this->get($read . $first->id);
        $this->assertResponseContains('role="alert"');
        $this->get($read . $second->id);
        $this->assertResponseContains('name="reviewer_id"');
        $this->post($decide . $second->id, ['decision' => 'assigned', 'reviewer_id' => USER_ADMIN]);
        $this->login(USER_COMMON);
        $this->get($read . $second->id);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post($decide . $second->id, [
            'decision' => 'rejected', 'comment' => 'Wrong building', 'review_version' => '1',
        ]);
        $this->assertSame('rejected', $table->get($second->id)->review_result);
        $this->get($index . 'catalog&state=rejected');
        $this->assertResponseContains('R02');
        $this->get($index . 'archive');
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->get($index . 'activity&q=A101');
        $this->assertResponseContains('R01');
        $this->assertResponseContains('R02');
        $this->get($index . 'activity&state=archive');
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->get($index . 'archive&discipline=STR');
        $this->assertResponseNotContains('A101.pdf');
    }

    /**
     * @return void
     */
    public function testSubmissionAndIndependentReleases(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $source = $folder . '/A101.pdf';
        $this->tree[$folder] = ['A101.pdf' => 4];
        $this->contents[$source] = 'data';
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $this->get($index . 'catalog');
        $this->assertResponseOk();
        $this->assertResponseContains($entry->checksum);
        $submit = self::URL . 'submit/' . self::PROJECT . '/' . $entry->id;
        $data = ['purpose' => 'Coordination', 'checksum' => $entry->checksum];
        $this->contents[$source] = 'edit';
        $this->post($submit, $data);
        $this->assertRedirect($index . 'catalog');
        $revisions = $this->fetchTable('Cde.Revisions');
        $this->assertSame(0, $revisions->find()->count());
        $this->contents[$source] = 'data';
        $this->post($submit, $data);
        $first = $revisions->find()->firstOrFail();
        $this->assertRedirect(self::URL . 'review/' . self::PROJECT . '/' . $first->id);
        $this->assertSame('_CDE_STORAGE/PZI/ARC/A101/R01/A101.pdf', $first->storage_path);
        $this->assertSame(USER_ADMIN, $first->author_id);
        $this->assertSame(hash('sha256', 'data'), $first->checksum);
        $this->post($submit, $data);
        $this->assertSame(1, $revisions->find()->count());
        $this->contents[$source] = 'edit';
        $this->post(self::URL . 'scan/' . self::PROJECT . '?stage=PZI');
        $this->assertTrue($this->fetchTable('Cde.Spaces')->get(self::PROJECT)->scan_requested);
        $args = new Arguments([self::PROJECT], [], ['project']);
        $this->assertSame(0, (new ScanCommand())->execute($args, $this->createStub(ConsoleIo::class)));
        $this->assertFalse($this->fetchTable('Cde.Spaces')->get(self::PROJECT)->scan_requested);
        $this->assertSame(hash('sha256', 'edit'), $this->fetchTable('Cde.Entries')->get($entry->id)->checksum);
        $this->get($index . 'activity');
        $this->assertResponseOk();
        $this->assertResponseContains(__d('cde', 'Coordination'));
        $release = self::URL . 'release/' . self::PROJECT . '/';
        $shared = '/Projects/Building/03_PZI/02_SHARED/ARC/A101.pdf';
        $published = '/Projects/Building/03_PZI/03_PUBLISHED/ARC/A101.pdf';
        $this->tree[$folder]['A101.pdf'] = 5;
        $this->contents[$source] = 'draft';
        $this->post($release . $first->id . '/published');
        $this->assertArrayNotHasKey($published, $this->contents);
        $this->post($release . $first->id . '/shared');
        $this->assertRedirect();
        $this->assertSame('data', $this->contents[$shared]);
        $this->post($release . $first->id . '/published');
        $this->assertSame('data', $this->contents[$published]);
        $this->assertSame(0, $this->scan(1100));
        $this->assertSame(1, $this->scan(1160));
        $this->assertSame(1, $revisions->find()->count());
        $this->post($submit, $data);
        $this->assertSame(1, $revisions->find()->count());
        $data['checksum'] = hash('sha256', 'draft');
        $this->post($submit, $data);
        $second = $revisions->find()->where(['number' => 2])->firstOrFail();
        $this->assertSame($first->document_id, $second->document_id);
        $this->post($release . $second->id . '/shared');
        $this->assertSame('draft', $this->contents[$shared]);
        $this->assertSame('data', $this->contents[$published]);
        $this->get($index . 'published');
        $this->assertRevisionRows([$first->id]);
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->get($index . 'shared');
        $this->assertRevisionRows([$second->id]);
        $this->get($index . 'activity');
        $this->assertRevisionRows([$second->id, $first->id], true);
        $this->get($index . 'shared&discipline=STR');
        $this->assertResponseContains(__d('cde', 'No revisions to display.'));
        $this->post($release . $second->id . '/published');
        $this->post($release . $first->id . '/shared');
        $this->assertSame('draft', $this->contents[$shared]);
        $this->get($index . 'archive');
        $this->assertRevisionRows([$first->id], true);
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->assertSame(USER_ADMIN, $revisions->get($first->id)->published_by);
        unset($this->tree[$folder]['A101.pdf']);
        $this->scan(1220);
        $download = self::URL . 'snapshot/' . self::PROJECT . '/' . $first->id;
        $this->get($download);
        $this->assertResponseEquals('data');
        $this->contents['/Projects/Building/' . $first->storage_path] = 'oops';
        $this->get($download);
        $this->assertRedirect();
    }

    /**
     * @return void
     */
    public function testPublicLinkFollowsSharedRevisionOnly(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['Plan.pdf' => 4];
        $this->contents[$folder . '/Plan.pdf'] = 'data';
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $submit = self::URL . 'submit/' . self::PROJECT . '/' . $entry->id;
        $this->post($submit, ['purpose' => 'review', 'checksum' => $entry->checksum]);
        $revisions = $this->fetchTable('Cde.Revisions');
        $first = $revisions->find()->firstOrFail();
        $document = self::URL . 'document/' . self::PROJECT . '/' . $first->document_id;
        $link = self::URL . 'public-link/' . self::PROJECT . '/' . $first->id;
        $release = self::URL . 'release/' . self::PROJECT . '/';
        $this->post($link . '/create');
        $this->assertNull($this->fetchTable('Cde.Documents')->get($first->document_id)->public_link_nonce);
        $this->post($release . $first->id . '/shared');
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=shared');
        $this->assertResponseContains($document . '#public-link');
        $this->get($document);
        $this->assertResponseContains($link . '/create');
        $this->post($link . '/create');
        $this->assertRedirect($document . '#public-link');
        $url = $this->publicDownloadPath($document);
        $this->session(['Auth' => null]);
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseEquals('data');
        $this->assertHeaderContains('Cache-Control', 'no-store');
        $this->assertHeaderContains('Content-Disposition', 'Plan.pdf');
        $this->get(substr($url, 0, -64) . str_repeat('0', 64));
        $this->assertResponseCode(404);
        $this->login(USER_ADMIN);
        $this->tree[$folder]['Plan.pdf'] = 5;
        $this->contents[$folder . '/Plan.pdf'] = 'draft';
        $this->scan(1100);
        $this->scan(1160);
        $this->post($submit, ['purpose' => 'review', 'checksum' => hash('sha256', 'draft')]);
        $second = $revisions->find()->where(['number' => 2])->firstOrFail();
        $this->get($url);
        $this->assertResponseEquals('data');
        $this->post($release . $second->id . '/shared');
        $this->assertSame($url, $this->publicDownloadPath($document));
        $this->session(['Auth' => null]);
        $this->get($url);
        $this->assertResponseEquals('draft');
        $this->assertTrue($this->fetchTable('Cde.ActivityLogs')->exists([
            'action' => 'public_download', 'revision_id' => $second->id,
        ]));
        $this->contents['/Projects/Building/' . $second->storage_path] = 'wrong';
        $this->get($url);
        $this->assertResponseCode(503);
        $this->assertResponseEquals('');
        $this->login(USER_ADMIN);
        $this->post(self::URL . 'withdraw/' . self::PROJECT . '/' . $second->id . '/shared', [
            'review_version' => '1',
        ]);
        $this->assertNull($this->fetchTable('Cde.Documents')->get($first->document_id)->public_link_nonce);
        $this->get($url);
        $this->assertResponseCode(404);
    }

    /**
     * Read the absolute link displayed by the portal, then request it on the test host.
     */
    private function publicDownloadPath(string $document): string
    {
        $this->get($document);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $section = $page->querySelector('details.document-section#public-link');
        $this->assertNotNull($section);
        $this->assertFalse($section->hasAttribute('open'));
        $this->assertSame(__d('cde', 'Public link'), $section->querySelector('summary')->textContent);
        $url = $section->querySelector('#public-url')->getAttribute('value');
        $this->assertMatchesRegularExpression('~^https?://[^/]+/.+?/links/download/~', $url);

        return parse_url($url, PHP_URL_PATH);
    }

    /**
     * @return void
     */
    public function testPublicLinkManagementAndRevocation(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $key = self::PROJECT . '/' . $revision->id;
        $this->post(self::URL . 'release/' . $key . '/shared');
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $document = self::URL . 'document/' . self::PROJECT . '/' . $revision->document_id;
        $link = self::URL . 'public-link/' . $key;
        $this->login(USER_COMMON);
        $this->post($link . '/create');
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post($link . '/create');
        $url = $this->publicDownloadPath($document);
        $this->post($link . '/create');
        $this->assertSame($url, $this->publicDownloadPath($document));
        $this->login(USER_COMMON);
        $this->get($document);
        $this->assertResponseOk();
        $this->assertResponseNotContains($url);
        $this->post($link . '/revoke');
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post($link . '/revoke');
        $this->get($url);
        $this->assertResponseCode(404);
        $this->post($link . '/create');
        $this->assertNotSame($url, $this->publicDownloadPath($document));
        $this->get($url);
        $this->assertResponseCode(404);
    }

    /**
     * @return void
     */
    public function testRevisionAccessAndStageIsolation(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['A101.pdf' => 4];
        $this->tree['/Projects/Building/02_DGD/01_WIP/ARC/05_EXPORT'] = ['A101.pdf' => 4];
        $this->scan(1000);
        $this->assertSame(2, $this->scan(1060));
        $submit = self::URL . 'submit/' . self::PROJECT . '/';
        foreach ($this->fetchTable('Cde.Entries')->find() as $entry) {
            $data = ['purpose' => $entry->stage === 'PZI' ? 'construction' : 'review', 'checksum' => $entry->checksum];
            $this->post($submit . $entry->id, $data);
            $this->assertRedirect();
            $this->assertArrayHasKey(
                '/Projects/Building/_CDE_STORAGE/' . $entry->stage . '/ARC/A101/R01/A101.pdf',
                $this->contents,
            );
        }
        $this->assertSame(2, $this->fetchTable('Cde.Documents')->find()->count());
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $revisions = $this->fetchTable('Cde.Revisions')->find()->contain(['Documents'])
            ->all()->indexBy('document.stage')->toArray();
        $snapshot = self::URL . 'snapshot/' . self::PROJECT . '/';
        $release = self::URL . 'release/' . self::PROJECT . '/' . $revisions['PZI']->id;
        $this->get($snapshot . $revisions['PZI']->id);
        $this->assertResponseCode(403);
        $members = $this->fetchTable('Projects.ProjectsUsers');
        $members->updateAll(['cde_role' => 'reviewer'], ['user_id' => USER_COMMON]);
        $this->get($snapshot . $revisions['DGD']->id);
        $this->assertResponseCode(403);
        $this->post($release . '/shared');
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post(self::URL . 'decide/' . self::PROJECT . '/' . $revisions['PZI']->id, [
            'decision' => 'assigned', 'reviewer_id' => USER_COMMON,
        ]);
        $this->login(USER_COMMON);
        $this->post(self::URL . 'decide/' . self::PROJECT . '/' . $revisions['PZI']->id, [
            'decision' => 'shared', 'review_version' => '1', 'comment' => 'Internal approval note',
        ]);
        $this->assertRedirect();
        $this->assertSame(USER_COMMON, $this->fetchTable('Cde.Revisions')->get($revisions['PZI']->id)->shared_by);
        $this->post($release . '/published');
        $this->assertResponseCode(403);
        $members->updateAll(['cde_role' => 'contributor'], ['user_id' => USER_COMMON]);
        $this->get(self::URL . 'review/' . self::PROJECT . '/' . $revisions['PZI']->id);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Internal approval note');
        $this->assertResponseNotContains('/published"');
        $this->get($snapshot . $revisions['PZI']->id);
        $this->assertResponseEquals('data');
        $this->post($release . '/published');
        $this->assertResponseCode(403);
        $members->updateAll(['cde_role' => 'viewer'], ['user_id' => USER_COMMON]);
        $this->get($snapshot . $revisions['PZI']->id);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->get(self::URL . 'review/' . self::PROJECT . '/' . $revisions['PZI']->id);
        $this->assertResponseContains('Internal approval note');
        $this->assertResponseContains('/published"');
        $this->assertResponseContains('name="construction"');
        $this->post($release . '/published');
        $this->assertNull($this->fetchTable('Cde.Revisions')->get($revisions['PZI']->id)->published_at);
        $this->post($release . '/published', ['construction' => '1']);
        $this->login(USER_COMMON);
        $this->get(self::URL . 'review/' . self::PROJECT . '/' . $revisions['PZI']->id);
        $this->assertResponseOk();
        $this->assertResponseContains('data-pdf="');
        $this->assertResponseNotContains('Internal approval note');
    }

    /**
     * @return void
     */
    public function testRegisterMetadataAndRelink(): void
    {
        $this->link();
        $register = self::URL . 'register/' . self::PROJECT . '/PZI';
        $catalog = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog';
        $this->get($catalog);
        $this->assertResponseOk();
        $this->assertResponseNotContains('Plan.pdf');
        $this->post($register, ['path' => 'ARC/Plan.pdf']);
        $table = $this->fetchTable('Cde.Documents');
        $doc = $table->find()->firstOrFail();
        $url = self::URL . 'document/' . self::PROJECT . '/' . $doc->id;
        $this->assertRedirect($url);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&folder=ARC');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $link = $page->querySelector('td.state a');
        $this->assertSame(__d('cde', 'Registered'), $link->textContent);
        $this->assertStringContainsString($url, $link->getAttribute('href'));
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('name="document_no"');
        $this->assertResponseContains('value="Plan"');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('.metadata-fields label + input[name=document_no]'));
        $title = $page->querySelector('.metadata-fields input[name=title]');
        $this->assertFalse($title->hasAttribute('required'));
        $this->assertSame('', $title->getAttribute('value') ?? '');
        $this->assertSame('Plan', $page->querySelector('.document-card h1')->textContent);
        $thumbnail = $page->querySelector('.document-thumbnail');
        $this->assertStringContainsString('download/' . self::PROJECT . '/PZI', $thumbnail->getAttribute('data-pdf'));
        $this->assertStringContainsString('preview/' . self::PROJECT, $thumbnail->getAttribute('href'));
        $this->assertSame(__d('cde', 'WIP preview'), trim($thumbnail->querySelector('strong')->textContent));
        $this->assertNull($page->querySelector('details[open] .metadata'));
        $this->assertNull($page->querySelector('.published-download'));
        $this->assertNotNull($page->querySelector('.metadata-fields label + select[name=document_type]'));
        $data = [
            'edit_version' => '0', 'document_no' => 'A101', 'title' => 'Ground floor',
            'location' => 'North wing', 'responsible_id' => USER_ADMIN, 'document_type' => 'drawing',
        ];
        $this->post($url, $data + ['latest' => 80, 'project_id' => self::OTHER, 'stage' => 'DGD']);
        $this->assertRedirect();
        $saved = $table->get($doc->id);
        $this->assertSame(self::PROJECT, $saved->project_id);
        $this->assertSame(0, $saved->latest);
        $this->assertSame('PZI', $saved->stage);
        $this->assertSame(USER_ADMIN, $saved->responsible_id);
        $this->get($catalog . '&q=north&discipline=ARC&type=drawing&state=wip');
        $this->assertResponseOk();
        $this->assertResponseContains('Ground floor');
        $this->get($catalog . '&q=A101&discipline=STR');
        $this->assertResponseNotContains('Ground floor');
        $this->get($catalog . '&state=published');
        $this->assertResponseNotContains('Ground floor');
        $this->post($url, ['title' => 'Stale'] + $data);
        $this->assertSame('Ground floor', $table->get($doc->id)->title);
        $data['edit_version'] = '1';
        foreach (
            [
            ['path' => 'ARC/Missing.pdf'], ['path' => 'STR/Other.pdf'], ['document_type' => 'invalid'],
            ['responsible_id' => self::OTHER], ['document_no' => ' '], ['reference_revision_id' => self::OTHER],
            ] as $invalid
        ) {
            $this->post($url, $invalid + $data);
            $this->assertResponseOk();
            $this->assertSame(1, $table->get($doc->id)->edit_version);
        }
        unset($this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->tree[self::ROOT . '/ARC']['Moved.pdf'] = 4;
        $this->post($url, ['path' => 'ARC/Moved.pdf', 'title' => ''] + $data);
        $this->assertRedirect();
        $this->assertSame('', $table->get($doc->id)->title);
        $this->post($register, ['path' => 'ARC/Moved.pdf']);
        $this->assertRedirect($url);
        $this->assertSame(1, $table->find()->count());
        $this->assertSame('ARC/Moved.pdf', $table->get($doc->id)->path);
        $this->get(self::URL . 'download/' . self::PROJECT . '/PZI?path=ARC/Moved.pdf');
        $this->assertResponseEquals('data');
        $this->assertSame(0, $this->fetchTable('Cde.Revisions')->find()->count());
        $this->get(self::URL . 'document/' . self::OTHER . '/' . $doc->id);
        $this->assertResponseCode(404);
    }

    /**
     * Snapshot labels, release paths and private sources stay independent of subsequent draft edits.
     */
    public function testSourceLinksAndRevisionMetadata(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC']['Design.pln'] = 4;
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Plan.pdf' => 4];
        $register = self::URL . 'register/' . self::PROJECT . '/PZI';
        $base = self::URL . 'document/' . self::PROJECT . '/';
        $table = $this->fetchTable('Cde.Documents');
        $this->post($register, ['path' => 'ARC/Design.pln']);
        $source = $table->find()->firstOrFail();
        $this->post($register, ['path' => 'ARC/05_EXPORT/Plan.pdf']);
        $doc = $table->find()->where(['path' => 'ARC/05_EXPORT/Plan.pdf'])->firstOrFail();
        $data = [
            'edit_version' => '0', 'document_no' => 'A101', 'title' => 'Issued title',
            'source_document_id' => $source->id, 'document_type' => 'drawing',
        ];
        $this->post($base . $doc->id, ['source_document_id' => $doc->id] + $data);
        $this->assertResponseOk();
        $this->post($base . $doc->id, $data);
        $this->assertRedirect();
        $this->get($base . $source->id);
        $this->assertResponseContains('Issued title');
        $this->scan(1000);
        $this->scan(1060);
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'Tender', 'checksum' => $entry->checksum,
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $this->assertSame('Issued title', $revision->document_metadata['title']);
        $this->assertSame($source->id, $revision->document_metadata['source_document_id']);
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['Renamed.pdf' => 4];
        $this->post($base . $doc->id, [
            'edit_version' => '1', 'title' => 'Draft title', 'path' => 'ARC/05_EXPORT/Renamed.pdf',
        ] + $data);
        $this->assertRedirect();
        $this->get($base . $doc->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Draft title');
        $this->assertResponseContains('Issued title');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $thumbnail = $page->querySelector('.document-thumbnail');
        $this->assertStringContainsString('snapshot/' . self::PROJECT . '/' . $revision->id, $thumbnail->getAttribute('data-pdf'));
        $this->assertStringContainsString('review/' . self::PROJECT . '/' . $revision->id, $thumbnail->getAttribute('href'));
        $this->assertSame(__d('cde', 'Review {0}', 'R01'), trim($thumbnail->querySelector('strong')->textContent));
        $this->post(self::URL . 'release/' . self::PROJECT . '/' . $revision->id . '/shared');
        $this->assertSame('data', $this->contents['/Projects/Building/03_PZI/02_SHARED/ARC/Plan.pdf']);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog&state=shared');
        $this->assertResponseContains('Issued title');
        $this->assertResponseNotContains('Draft title');
        $this->post(self::URL . 'register/' . self::PROJECT . '/DGD', ['path' => 'Other.pdf']);
        $other = $table->find()->where(['stage' => 'DGD'])->firstOrFail();
        $this->post($base . $other->id, [
            'source_document_id' => '', 'reference_revision_id' => $revision->id,
        ] + $data);
        $this->assertRedirect();
        $this->assertSame($revision->id, $table->get($other->id)->reference_revision_id);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog');
        $this->assertResponseOk();
        $this->assertResponseContains('Issued title');
        $this->assertResponseNotContains('Draft title');
        $this->assertResponseNotContains('Design.pln');
        $this->assertResponseNotContains('/preview/');
        $this->assertResponseNotContains('/submit/');
        $this->assertResponseNotContains('/download/');
        $this->get($base . $doc->id);
        $this->assertResponseOk();
        $this->assertResponseContains('Issued title');
        $this->assertResponseNotContains('Renamed.pdf');
        $this->assertResponseNotContains('name="document_no"');
        $this->get($base . $source->id);
        $this->assertResponseCode(403);
        $this->post($base . $doc->id, $data);
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testMembershipAndDirectFileRequests(): void
    {
        $this->link();
        $this->scan(1000);
        $this->scan(1060);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'user_id' => USER_COMMON, 'cde_role' => 'contributor', 'cde_discipline' => 'ARC', 'cde_stages' => ['PZI'],
        ]);
        $this->assertRedirect();
        $this->get('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON);
        $this->assertResponseOk();
        $this->assertResponseContains('value="PZI" selected="selected"');
        $this->login(USER_COMMON);
        $this->get('/projects/projects/view/' . self::PROJECT);
        $this->assertResponseOk();
        $this->assertResponseContains('/cde/documents/index/' . self::PROJECT);
        $this->get(self::URL . 'index/' . self::PROJECT . '?all=1');
        $this->assertResponseOk();
        $this->assertResponseContains('House.ifc');
        $this->assertResponseNotContains('Frame.ifc');
        $this->assertResponseNotContains('Other.pdf');
        $this->get(self::URL . 'index/' . self::PROJECT . '?tab=models');
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertSame('WIP', $page->querySelector('.primary [aria-current]')->textContent);
        $this->assertSame(__d('cde', 'Models'), $page->querySelector('.views [aria-current]')->textContent);
        $this->assertResponseContains('House.ifc');
        $this->assertResponseNotContains('Plan.pdf');
        $this->assertResponseNotContains('Frame.ifc');
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=DGD');
        $this->assertResponseCode(403);
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => 'STR/Frame.ifc']);
        $this->assertResponseCode(403);
        $this->get(self::URL . 'download/' . self::PROJECT . '/PZI?path=STR/Frame.ifc&size=4&mtime=500');
        $this->assertResponseCode(403);
        $this->get(self::URL . 'download/' . self::PROJECT . '/PZI?path=ARC/Plan.pdf&size=4&mtime=500');
        $this->assertResponseOk();
        $this->assertResponseEquals('data');
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = 8;
        $this->get(self::URL . 'download/' . self::PROJECT . '/PZI?path=ARC/Plan.pdf&size=4&mtime=500');
        $this->assertRedirect();
        $this->post(self::URL . 'upload/' . self::PROJECT . '/PZI', ['folder' => 'ARC/../STR']);
        $this->assertResponseCode(403);
        $this->fetchTable('Projects.ProjectsUsers')->updateAll(['cde_role' => 'reviewer'], ['user_id' => USER_COMMON]);
        $this->get(self::URL . 'download/' . self::PROJECT . '/PZI?path=ARC/Plan.pdf&size=4&mtime=500');
        $this->assertResponseCode(403);
    }

    /**
     * @return void
     */
    public function testAssignmentsAreExplicitAndRestricted(): void
    {
        $this->login(USER_COMMON);
        $this->get(self::URL . 'index/' . self::PROJECT);
        $this->assertResponseCode(403);
        $this->login(USER_ADMIN);
        $this->post(self::URL . 'setup/' . self::PROJECT, ['folder' => '../Private', 'stages' => ['PZI']]);
        $this->assertRedirect();
        $this->assertEmpty($this->created);
        $members = $this->fetchTable('Projects.ProjectsUsers');
        $invalidAssignments = [
            ['cde_role' => 'contributor', 'cde_stages' => ['PZI']],
            ['cde_role' => 'manager', 'cde_stages' => ['bogus']],
            ['cde_role' => 'invalid', 'cde_stages' => ['PZI']],
            ['cde_role' => 'viewer', 'cde_stages' => []],
        ];
        foreach ($invalidAssignments as $invalid) {
            $member = $members->find()->where(['user_id' => USER_COMMON])->firstOrFail();
            $this->assertFalse($members->save($members->patchEntity($member, $invalid)));
        }
        $this->assertNull($members->find()->where(['user_id' => USER_COMMON])->firstOrFail()->cde_role);
    }

    /**
     * @return void
     */
    public function testTrashRestorationAndPermissions(): void
    {
        $this->link();
        $base = self::URL . 'recycle/' . self::PROJECT . '/PZI/';
        $list = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=trash';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => '4', 'mtime' => '500'];
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => $data['path']]);
        $doc = $this->fetchTable('Cde.Documents')->find()->firstOrFail();
        $this->get($base . 'trash');
        $this->assertResponseCode(405);
        $this->post($base . 'trash', ['mtime' => '400'] + $data);
        $this->assertArrayHasKey('Plan.pdf', $this->tree[self::ROOT . '/ARC']);
        $this->post($base . 'trash', ['path' => 'ARC/Models'] + $data);
        $this->assertArrayHasKey('Models', $this->tree[self::ROOT . '/ARC']);
        $this->post($base . 'trash', $data);
        $this->assertRedirect();
        $this->assertArrayNotHasKey('Plan.pdf', $this->tree[self::ROOT . '/ARC']);
        $this->assertSame(4, $this->tree[self::TRASH . '/ARC']['Plan.pdf']);
        $this->get($list);
        $this->assertResponseOk();
        $this->assertResponseContains('Plan.pdf');
        $this->assertResponseContains($base . 'restore');
        $this->assertResponseNotContains('aria-controls="upload"');
        $this->assertResponseNotContains($base . 'trash');
        $this->assertResponseNotContains('/register/');
        $this->get(self::URL . 'preview/' . self::PROJECT . '/PZI?path=ARC%2FPlan.pdf&from=trash');
        $this->assertResponseContains('trash=1');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertStringContainsString('tab=trash', $page->querySelector('h1 a')->getAttribute('href'));
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = 7;
        $this->post($base . 'restore', ['from' => 'trash'] + $data);
        $this->assertSame(7, $this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->assertSame(4, $this->tree[self::TRASH . '/ARC']['Plan.pdf']);
        unset($this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'contributor', 'cde_discipline' => 'STR', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get($list);
        $this->assertResponseNotContains('Plan.pdf');
        foreach (['trash', 'restore'] as $action) {
            $this->post($base . $action, $data);
            $this->assertResponseCode(403);
        }
        $this->login(USER_ADMIN);
        $this->post($base . 'restore', ['from' => 'trash'] + $data);
        $this->assertRedirect();
        $this->assertSame(4, $this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->assertArrayNotHasKey('Plan.pdf', $this->tree[self::TRASH . '/ARC']);
        $this->assertSame($data['path'], $this->fetchTable('Cde.Documents')->get($doc->id)->path);
        $events = $this->fetchTable('Cde.ActivityLogs')->find()->where(['document_id' => $doc->id])->orderByAsc('id');
        $this->assertSame(['registered', 'trashed', 'restored'], $events->all()->extract('action')->toList());
    }

    /**
     * @return void
     */
    public function testUploadCardAndDestination(): void
    {
        $this->link();
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI';
        $this->get($index);
        $this->assertResponseOk();
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('button[aria-controls="upload"][aria-expanded="false"]'));
        $this->assertNotNull($page->querySelector('#upload.upload-notice[hidden]'));
        $this->assertNull($page->querySelector('form#upload'));
        $this->assertResponseContains(__d('cde', 'You cannot upload directly to WIP. Open a subfolder first.'));
        $this->post(self::URL . 'upload/' . self::PROJECT . '/PZI', ['folder' => '']);
        $this->assertResponseCode(403);
        $this->get($index . '&all=1');
        $this->assertResponseNotContains('class="dropzone"');
        $this->assertResponseContains('class="message upload-notice"');
        $this->get($index . '&folder=ARC/Models');
        $this->assertResponseContains('WIP / ARC / Models');
        $this->assertResponseContains('value="ARC/Models"');
        $this->get($index . '&folder=ARC');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $this->assertNotNull($page->querySelector('form#upload[hidden] .dropzone[data-accept=".pdf"]'));
        $this->assertNull($page->querySelector('input[type="file"]'));
        $this->assertNull($page->querySelector('#upload select'));
        $this->assertNotNull($page->querySelector('#upload input[type=hidden][name=folder][value=ARC]'));
        $stream = new Stream('php://temp', 'w+b');
        $stream->write('data');
        $stream->rewind();
        $file = new UploadedFile($stream, 4, UPLOAD_ERR_OK, 'New.pdf');
        $this->configRequest(['files' => ['file' => $file]]);
        $this->post(self::URL . 'upload/' . self::PROJECT . '/PZI', ['folder' => 'ARC', 'file' => $file]);
        $this->assertRedirect(['action' => 'index', self::PROJECT, '?' => ['stage' => 'PZI', 'folder' => 'ARC']]);
        $this->assertSame('data', $this->contents[self::ROOT . '/ARC/New.pdf']);
    }

    /**
     * @return void
     */
    public function testFileStationRenewsOnlyRejectedRequest(): void
    {
        $calls = [];
        $logins = 0;
        $http = new MockHttpClient(function ($method, $url, $options) use (&$calls, &$logins) {
            $this->assertStringNotContainsString('?', $url);
            $body = $options['body'];
            if (is_callable($body)) {
                $this->assertSame(['Cookie: id=s' . $logins], $options['normalized_headers']['cookie']);
                $parts = '';
                while (($chunk = $body(8192)) !== '') {
                    $parts .= $chunk;
                }
                $this->assertStringContainsString('test content', $parts);
                $action = 'upload';
            } else {
                parse_str($body, $params);
                $action = $params['method'];
                if ($action === 'login') {
                    $this->assertArrayNotHasKey('_sid', $params);
                    $logins++;
                } else {
                    $this->assertSame('s' . $logins, $params['_sid']);
                }
            }
            $calls[] = $action;
            if (in_array($action, ['upload', 'download', 'list'], true) && array_count_values($calls)[$action] === 1) {
                return new MockResponse('{"success":false,"error":{"code":119}}');
            }
            if ($action === 'download') {
                return new MockResponse('data', ['response_headers' => ['Content-Disposition: attachment']]);
            }
            $data = match ($action) {
                'login' => ['sid' => 's' . $logins],
                'list' => ['total' => 0, 'offset' => 0, 'files' => []],
                default => [],
            };

            return new MockResponse(json_encode(['success' => true, 'data' => $data], JSON_THROW_ON_ERROR));
        });
        (new FileStation($http))->run(function (FileStation $fs): void {
            $this->assertSame([], iterator_to_array($fs->listing('/Folder')));
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, 'test content');
            rewind($stream);
            $fs->uploadStream('/Folder', 'Test.pdf', $stream);
            fclose($stream);
            $download = $fs->download('/Folder/File.pdf', 4, null);
            $this->assertSame('data', stream_get_contents($download));
            fclose($download);
        });
        $this->assertSame([
            'login', 'list', 'login', 'list', 'upload', 'login', 'upload', 'download', 'login', 'download', 'logout',
        ], $calls);
    }

    public function testFileStationLimitsSessionRetry(): void
    {
        $login = '{"success":true,"data":{"sid":"session"}}';
        $missing = '{"success":false,"error":{"code":119}}';
        $http = new MockHttpClient([
            new MockResponse($login), new MockResponse($missing),
            new MockResponse($login), new MockResponse($missing), new MockResponse('{"success":true}'),
        ]);
        $this->expectException(StorageException::class);
        $this->expectExceptionCode(119);
        (new FileStation($http))->run(fn($fs) => $fs->metadata('/Folder/Test.pdf'));
    }

    public function testMultipartUpload(): void
    {
        $stream = new Stream('php://temp', 'w+b');
        $stream->write('data');
        $stream->rewind();
        $file = new UploadedFile($stream, 4, UPLOAD_ERR_OK, 'Plan.pdf');
        (new FileStation())->run(fn($fs) => $fs->upload(self::ROOT . '/ARC', $file));
        $this->assertStringContainsString('filename="Plan.pdf"', $this->multipart);
        $this->assertStringNotContainsString('session-id', $this->multipart);
        $this->assertStringNotContainsString('name="_sid"', $this->multipart);
        $this->assertStringContainsString(self::ROOT . '/ARC', $this->multipart);
        $this->assertStringNotContainsString('name="overwrite"', $this->multipart);
        foreach ([414, 1805] as $code) {
            $this->existsCode = $code;
            $stream = new Stream('php://temp', 'w+b');
            $stream->write('edit');
            $stream->rewind();
            $file = new UploadedFile($stream, 4, UPLOAD_ERR_OK, 'Plan.pdf');
            try {
                (new FileStation())->run(fn($fs) => $fs->upload(self::ROOT . '/ARC', $file));
                $this->fail('An existing file must not be overwritten.');
            } catch (StorageException $e) {
                $this->assertSame(414, $e->getCode());
                $this->assertSame(__d('cde', 'A file already exists at the destination.'), $e->getMessage());
            }
            $this->assertSame('data', $this->contents[self::ROOT . '/ARC/Plan.pdf']);
        }
    }

    public function testStageSettingsSurviveDisabling(): void
    {
        $this->link();
        $spaces = $this->fetchTable('Cde.Spaces');
        $space = $spaces->get(self::PROJECT);
        $layout = $space->stages;
        $layout['PZI']['exports'] = ['ARC/05_EXPORT'];
        $layout['PZI']['excluded'] = ['GEO'];
        $spaces->updateAll(['stages' => $layout], ['project_id' => self::PROJECT]);
        $selection = array_column($layout, 'disciplines');
        $disciplines = array_combine(array_keys($layout), $selection);
        (new FileStation())->run(function ($fs) use ($spaces, $disciplines, $layout): void {
            $register = new Register($fs, new Location(COMPANY_FIRST));
            $register->updateStages($spaces->get(self::PROJECT), ['PZI' => '0'], $disciplines);
            $this->assertArrayNotHasKey('PZI', $spaces->get(self::PROJECT)->stages);
            $register->updateStages($spaces->get(self::PROJECT), ['PZI' => 'PZI'], $disciplines);
            $this->assertEquals($layout['PZI'], $spaces->get(self::PROJECT)->stages['PZI']);
        });
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $this->post(self::URL . 'release/' . self::PROJECT . '/' . $revision->id . '/shared');
        $this->post(self::URL . 'setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($spaces->get(self::PROJECT)->stages, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI' => '0'], 'disciplines' => $disciplines,
        ]);
        $this->assertArrayHasKey('PZI', $spaces->get(self::PROJECT)->stages);
    }

    public function testLocationRecoveryAndInvalidPlan(): void
    {
        $this->link();
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review',
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $old = FileStation::baseUrl() . '/Projects/Building';
        $spaces = $this->fetchTable('Cde.Spaces');
        $key = $spaces->get(self::PROJECT)->location_key;
        Configure::write('Cde.roots.' . COMPANY_FIRST, '/New');
        $this->tree['/New/Building/_CDE_STORAGE'] = [];
        $this->tree['/New/Building/03_PZI/01_WIP'] = [];
        $this->tree['/New/Building/02_DGD/01_WIP'] = [];
        // No project matches the new root, so existing grants must stay untouched.
        try {
            (new SyncPlan())->company(COMPANY_FIRST);
            $this->fail('A company-wide mismatch must not produce a plan.');
        } catch (StorageException $e) {
            $this->assertSame(__d('cde', 'Check the project folder configuration.'), $e->getMessage());
        }
        // With another valid project, only the mismatched one loses its grants.
        $other = $spaces->newEmptyEntity();
        $other->patch([
            'project_id' => self::OTHER, 'folder' => 'Other', 'stages' => $spaces->get(self::PROJECT)->stages,
            'location_key' => (new Location(COMPANY_FIRST))->key('Other'),
        ]);
        $spaces->saveOrFail($other);
        $plan = array_column((new SyncPlan())->company(COMPANY_FIRST)['projects'], null, 'id');
        $this->assertArrayNotHasKey('invalid', $plan[self::OTHER]);
        $project = $plan[self::PROJECT];
        $this->assertFalse($project['enabled']);
        $this->assertTrue($project['invalid']);
        $this->assertSame([], (array)$project['groups']);
        $command = new RelocateCommand();
        $io = $this->createStub(ConsoleIo::class);
        $names = ['project', 'previous'];
        $this->assertSame(1, $command->execute(new Arguments([self::PROJECT, 'bad'], [], $names), $io));
        $this->assertSame(0, $command->execute(new Arguments([self::PROJECT, $old], [], $names), $io));
        $this->assertSame($key, $spaces->get(self::PROJECT)->location_key);
        $args = new Arguments([self::PROJECT, $old], ['apply' => true], $names);
        $new = '/New/Building/' . $revision->storage_path;
        $this->contents[$new] = 'oops';
        $this->assertSame(1, $command->execute($args, $io));
        $this->assertSame($key, $spaces->get(self::PROJECT)->location_key);
        $this->contents[$new] = 'data';
        $this->assertSame(0, $command->execute($args, $io));
        $space = $spaces->get(self::PROJECT);
        $this->assertSame('/New/Building', (new Location(COMPANY_FIRST))->project($space));
        $this->assertFalse($space->smb_sync);
        $this->assertTrue($space->scan_requested);
    }

    public function testScanSkipsBrokenFilesAndSuggestsMoves(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $this->tree[$folder] = ['Plan.pdf' => 4, 'Bad.pdf' => 4];
        $this->httpErrors = [$folder . '/Bad.pdf'];
        $this->mtime = 9000;
        $this->assertSame(0, $this->scan(1000));
        $this->assertSame(1, $this->scan(1060));
        $docs = $this->fetchTable('Cde.Documents');
        $doc = $docs->find()->firstOrFail();
        $catalog = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=catalog';
        $this->get($catalog);
        $this->assertResponseContains('Bad.pdf');
        $this->post(self::URL . 'submit-working/' . self::PROJECT . '/PZI', [
            'path' => $doc->path, 'size' => 4, 'mtime' => 9000, 'purpose' => 'review',
        ]);
        $this->assertSame(1, $docs->get($doc->id)->latest);
        $this->tree[$folder] = ['Sub' => null];
        $this->tree[$folder . '/Sub'] = ['Plan.pdf' => 4];
        $this->scan(1100);
        $this->scan(1160);
        $this->assertSame(1, $docs->find()->count());
        $path = 'ARC/05_EXPORT/Sub/Plan.pdf';
        $this->get($catalog);
        $this->assertResponseContains($path);
        $url = self::URL . 'document/' . self::PROJECT . '/' . $doc->id;
        $this->get($url . '?relink=' . rawurlencode($path));
        $this->assertResponseContains('value="' . $path . '"');
        $this->contents[$folder . '/Sub/Plan.pdf'] = 'edit';
        $this->mtime++;
        $this->scan(1200);
        $this->scan(1260);
        $this->assertSame(2, $docs->find()->count());
        $this->post($url, [
            'edit_version' => '0', 'document_no' => 'A', 'document_type' => 'drawing', 'path' => $path,
        ]);
        $this->assertRedirect();
        $this->assertSame(1, $docs->find()->count());
        $this->assertSame($path, $docs->get($doc->id)->path);
        $this->assertSame(1, $docs->get($doc->id)->latest);
        $this->tree[$folder]['Plan.pdf'] = 4;
        $this->scan(1300);
        $this->scan(1360);
        $this->get($catalog);
        $this->assertResponseContains(__d('cde', 'Release name also used by {0}', $path));
    }

    public function testScanStopsDuringOutage(): void
    {
        $this->linkLegacy();
        $folder = self::ROOT . '/ARC/05_EXPORT';
        $names = ['A.pdf', 'B.pdf', 'C.pdf', 'D.pdf', 'E.pdf'];
        $this->tree[$folder] = array_fill_keys($names, 4);
        $paths = array_map(fn($name) => $folder . '/' . $name, $names);
        $this->scan(1000);
        $entries = $this->fetchTable('Cde.Entries');
        $spaces = $this->fetchTable('Cde.Spaces');
        $spaces->updateAll(['scan_requested' => true], ['project_id' => self::PROJECT]);
        $generation = $spaces->get(self::PROJECT)->generation;
        $this->outages = $paths;
        $before = $this->downloads;
        try {
            $this->scan(1060);
            $this->fail('An outage must stop the scan.');
        } catch (StorageException $e) {
            $this->assertSame(__d('cde', 'File Station is unavailable. Try again later.'), $e->getMessage());
        }
        $this->assertSame(3, $this->downloads - $before);
        $this->assertSame($generation, $spaces->get(self::PROJECT)->generation);
        $this->assertTrue($spaces->get(self::PROJECT)->scan_requested);
        $this->assertSame(0, $entries->find()->where(['read_failed' => true])->count());

        // Two interrupted downloads, or any number of refused files, do not block the other exports.
        $this->outages = array_slice($paths, 0, 2);
        $this->httpErrors = [];
        $this->assertSame(3, $this->scan(1120));
        $this->outages = [];
        $this->httpErrors = array_slice($paths, 0, 4);
        $entries->updateAll(['checksum' => null], ['project_id' => self::PROJECT]);
        $this->assertSame(1, $this->scan(1180));
        $this->assertSame(4, $entries->find()->where(['read_failed' => true])->count());
    }

    public function testUnlistedMetadataAndNumericPaths(): void
    {
        $this->link();
        $this->tree[self::ROOT]['12345'] = 4;
        foreach (['tab=models', 'q=12345'] as $query) {
            $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI&' . $query);
            $this->assertResponseOk();
        }
        $this->post(self::URL . 'register/' . self::PROJECT . '/PZI', ['path' => 'ARC/Plan.pdf']);
        $docs = $this->fetchTable('Cde.Documents');
        $doc = $docs->find()->firstOrFail();
        $keys = ['source_document_id', 'reference_revision_id', 'responsible_id'];
        $docs->updateAll(array_fill_keys($keys, self::OTHER), ['id' => $doc->id]);
        $url = self::URL . 'document/' . self::PROJECT . '/' . $doc->id;
        $this->get($url);
        $this->assertResponseContains(__d('cde', 'Keep current value (no longer available)'));
        $values = ['document_no' => 'B', 'document_type' => 'drawing', 'title' => 'New'];
        $this->post($url, $values + ['edit_version' => '0', 'reference_revision_id' => self::OTHER]);
        $this->assertRedirect();
        foreach ($keys as $key) {
            $this->assertSame(self::OTHER, $docs->get($doc->id)->get($key));
        }
        $this->post($url, $values + ['edit_version' => '1'] + array_fill_keys($keys, ''));
        foreach ($keys as $key) {
            $this->assertNull($docs->get($doc->id)->get($key));
        }
    }

    public function testRecoveryAndRepeatedReview(): void
    {
        $this->link();
        $url = self::URL . 'submit-working/' . self::PROJECT . '/PZI';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'review'];
        $copy = '/Projects/Building/_CDE_STORAGE/PZI/ARC/Plan/R01/Plan.pdf';
        $this->contents[$copy] = 'oops';
        $table = $this->fetchTable('Cde.Revisions');
        // Documented for uploads (1805) and as the common File Station code (414).
        foreach ([414, 1805] as $code) {
            $this->existsCode = $code;
            $this->enableRetainFlashMessages();
            $this->post($url, $data);
            $this->assertFlashMessage(__d(
                'cde',
                'Existing file could not be verified. Ask an administrator to reconcile {0} before retrying.',
                substr($copy, strlen('/Projects/Building/')),
            ));
            $this->assertSame(0, $table->find()->count());
            $this->assertSame('oops', $this->contents[$copy]);
        }
        $this->contents[$copy] = 'data';
        $this->post($url, $data);
        $first = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $first->id;
        $this->post(self::URL . 'release/' . $key . '/shared');
        $this->post($url, $data);
        $this->assertSame(1, $table->find()->count());
        $this->post(self::URL . 'withdraw/' . $key . '/shared', ['review_version' => '1']);
        $this->post($url, $data);
        foreach (['returned', 'rejected'] as $index => $decision) {
            $last = $table->find()->where(['number' => $index + 2])->firstOrFail();
            $this->post(self::URL . 'decide/' . self::PROJECT . '/' . $last->id, [
                'decision' => $decision, 'comment' => 'Review again',
            ]);
            $this->post($url, $data + ['reissue' => $last->id]);
        }
        $this->assertSame(4, $table->find()->count());
        $this->assertSame('data', $this->contents[$copy]);
        $this->httpErrors = [$copy];
        $this->post(self::URL . 'verify/' . self::PROJECT);
        $report = $this->fetchTable('Cde.Spaces')->get(self::PROJECT)->integrity_report;
        $this->assertSame(3, $report['checked']);
        $this->assertContains(['unreadable', $first->storage_path], $report['issues']);
    }

    public function testOlderPublicationAndIndependentReview(): void
    {
        $this->link();
        $spaces = $this->fetchTable('Cde.Spaces');
        $layout = $spaces->get(self::PROJECT)->stages;
        $this->post(self::URL . 'setup/' . self::PROJECT, [
            'version' => hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR)),
            'stages' => ['PZI', 'DGD'], 'independent_review' => '1',
            'disciplines' => ['PZI' => ['ARC'], 'DGD' => ['ARC']],
        ]);
        $this->assertTrue($spaces->get(self::PROJECT)->independent_review);
        $url = self::URL . 'submit-working/' . self::PROJECT . '/PZI';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500, 'purpose' => 'construction'];
        $this->post($url, $data);
        $table = $this->fetchTable('Cde.Revisions');
        $first = $table->find()->firstOrFail();
        $key = self::PROJECT . '/' . $first->id;
        $release = self::URL . 'release/' . $key;
        $this->post($release . '/shared');
        $this->assertResponseCode(403);
        $this->post(self::URL . 'decide/' . $key, ['decision' => 'published', 'construction' => '1']);
        $this->assertResponseCode(403);
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'manager', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->post($release . '/shared');
        $this->assertNotNull($table->get($first->id)->shared_at);
        $this->login(USER_ADMIN);
        $this->post($release . '/published', ['construction' => '1']);
        $this->assertResponseCode(403);
        $this->contents[self::ROOT . '/ARC/Plan.pdf'] = 'next';
        $this->post($url, $data);
        $second = $table->find()->where(['number' => 2])->firstOrFail();
        $this->login(USER_COMMON);
        $secondKey = self::PROJECT . '/' . $second->id;
        $this->post(self::URL . 'decide/' . $secondKey, ['decision' => 'published', 'construction' => '1']);
        $this->post(self::URL . 'withdraw/' . $secondKey . '/published', [
            'review_version' => '1', 'comment' => 'Incorrect',
        ]);
        $this->get(self::URL . 'review/' . $key);
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
        $box = $page->querySelector('input[type=checkbox][name=confirm_older]');
        $this->assertSame('2', $box->getAttribute('value'));
        $this->assertFalse($box->hasAttribute('checked'));
        $this->post($release . '/published', ['construction' => '1']);
        $this->assertNull($table->get($first->id)->published_at);
        $this->post($release . '/published', ['confirm_older' => '2']);
        $this->assertNull($table->get($first->id)->published_at);
        $this->post($release . '/published', ['construction' => '1', 'confirm_older' => '2']);
        $this->assertNotNull($table->get($first->id)->published_at);
    }

    public function testInactiveProjectAndRepeatedTrash(): void
    {
        $this->link();
        $url = self::URL . 'recycle/' . self::PROJECT . '/PZI/';
        $data = ['path' => 'ARC/Plan.pdf', 'size' => 4, 'mtime' => 500];
        $this->post($url . 'trash', $data);
        $this->tree[self::ROOT . '/ARC']['Plan.pdf'] = 5;
        $this->post($url . 'trash', ['size' => 5] + $data);
        $folder = array_key_last($this->tree[self::TRASH . '/ARC']);
        $this->assertStringStartsWith('_CDE_TRASH_', $folder);
        $this->post($url . 'restore', ['path' => 'ARC/' . $folder . '/Plan.pdf', 'size' => 5] + $data);
        $this->assertSame(5, $this->tree[self::ROOT . '/ARC']['Plan.pdf']);
        $this->assertSame(4, $this->tree[self::TRASH . '/ARC']['Plan.pdf']);
        $this->fetchTable('Projects.Projects')->updateAll(['active' => false], ['id' => self::PROJECT]);
        $this->get(self::URL . 'index/' . self::PROJECT . '?stage=PZI');
        $this->assertResponseOk();
        $this->assertResponseNotContains($url . 'trash');
        $this->post($url . 'trash', $data);
        $this->assertResponseCode(403);
        $this->post(self::URL . 'scan/' . self::PROJECT);
        $this->assertResponseCode(403);
        $args = new Arguments([self::PROJECT], [], ['project']);
        $io = $this->createMock(ConsoleIo::class);
        $io->expects($this->never())->method('out');
        (new ScanCommand())->execute($args, $io);
    }
}
