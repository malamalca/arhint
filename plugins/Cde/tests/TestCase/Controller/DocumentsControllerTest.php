<?php
declare(strict_types=1);

namespace Cde\Test\TestCase\Controller;

use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\I18n\I18n;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Cde\Command\NotifyCommand;
use Cde\Command\ScanCommand;
use Cde\Lib\FileStation;
use Cde\Lib\Location;
use Cde\Lib\Register;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Dom\HTMLDocument;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class DocumentsControllerTest extends TestCase
{
    use EmailTrait;
    use IntegrationTestTrait;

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
            self::ROOT => ['ARC' => null, 'STR' => null, 'draft.tmp' => 5, '~pending.pdf' => 8],
            self::ROOT . '/ARC' => ['Plan.pdf' => 4, 'Models' => null],
            self::ROOT . '/ARC/Models' => ['House.ifc' => 4],
            self::ROOT . '/STR' => ['Frame.ifc' => 4],
            '/Projects/Building/02_DGD/01_WIP' => ['Other.pdf' => 4],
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
                return new MockResponse('{"success":false,"error":{"code":414}}');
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
                    }
                    $this->created[] = $folder . '/' . json_decode($params['name'])[$i];
                    if ($folder === self::TRASH) {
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
                        'name' => $name, 'path' => $folder . '/' . $name, 'isdir' => $size === null,
                        'additional' => ['size' => $size, 'time' => ['mtime' => 500]],
                    ];
                }
                $offset = (int)($params['offset'] ?? 0);
                $data = ['offset' => $offset, 'total' => count($files), 'files' => array_slice($files, $offset, 2)];
                break;
            case 'download':
                $path = json_decode($params['path'])[0];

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
        $this->assertResponseContains('class="export-badge"');
        $this->assertResponseContains('export-folder/');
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
        $this->assertSame('Register', $page->querySelector('.primary [aria-current]')->textContent);
        $this->assertSame(__d('cde', 'Revision history'), $page->querySelector('.views [aria-current]')->textContent);
        $this->assertCount(3, $page->querySelectorAll('.views a'));
        $this->assertSame('Registriraj', I18n::getTranslator('cde', 'sl_SI')->translate('Register file'));
        $this->assertSame('Register', I18n::getTranslator('cde', 'sl_SI')->translate('Register'));

        $all = ['documents', 'exports', 'catalog', 'reviews', 'shared', 'published'];
        $roles = [
            'administrator' => $all,
            'manager' => $all,
            'contributor' => ['documents', 'exports', 'catalog', 'shared', 'published'],
            'reviewer' => ['catalog', 'reviews', 'shared', 'published'],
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
        $this->get($index . 'exports');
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
        $this->assertResponseContains('/download/' . self::PROJECT . '/PZI');
        $this->assertResponseNotContains('nas.example.test');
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
        $this->post('/projects/projects/user/' . self::PROJECT . '/' . USER_COMMON, [
            'cde_role' => 'reviewer', 'cde_stages' => ['PZI'],
        ]);
        $this->login(USER_COMMON);
        $this->get($base . 'ARC%2FPlan.pdf');
        $this->assertResponseCode(403);
        $this->get($link);
        $this->assertResponseCode(403);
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
        $this->assertRedirect();
        $table = $this->fetchTable('Cde.Revisions');
        $this->assertSame(0, $table->find()->count());
        $this->post($action, $data);
        $this->assertRedirect();
        $first = $table->find()->firstOrFail();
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
        $this->assertResponseContains('Plan.pdf');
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
        $this->assertSame($first->document_id, $second->document_id);
        $this->assertSame('data', $this->contents['/Projects/Building/' . $first->storage_path]);
        $this->assertSame('edit', $this->contents['/Projects/Building/' . $second->storage_path]);
        $release = self::URL . 'release/' . self::PROJECT . '/' . $second->id;
        $this->get($base . '&folder=ARC');
        $this->assertResponseContains(__d('cde', 'In review') . ' R02');
        $this->assertResponseContains(__d('cde', 'Shared') . ' R01');
        $this->assertResponseContains(__d('cde', 'Published') . ' R01');
        $this->post($release . '/shared');
        foreach (['&folder=ARC', '&tab=catalog'] as $view) {
            $this->get($base . $view);
            $this->assertResponseContains(__d('cde', 'Shared') . ' R02');
            $this->assertResponseContains(__d('cde', 'Published') . ' R01');
            $this->assertResponseNotContains(__d('cde', 'In review') . ' R02');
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
     * The export opens the live viewer. Its submission must open the exact immutable revision.
     */
    public function testNonPdfRevisionViewer(): void
    {
        $this->linkLegacy();
        $this->tree[self::ROOT . '/ARC/05_EXPORT'] = ['House.ifc' => 4];
        $this->scan(1000);
        $this->scan(1060);
        $index = self::URL . 'index/' . self::PROJECT . '?stage=PZI&tab=';
        $this->get($index . 'exports');
        $this->assertResponseContains('/preview/');
        $this->assertResponseContains('id="file-actions"');
        $entry = $this->fetchTable('Cde.Entries')->find()->firstOrFail();
        $this->post(self::URL . 'submit/' . self::PROJECT . '/' . $entry->id, [
            'purpose' => 'review', 'checksum' => $entry->checksum,
        ]);
        $revision = $this->fetchTable('Cde.Revisions')->find()->firstOrFail();
        $review = self::URL . 'review/' . self::PROJECT . '/' . $revision->id;
        $this->get($index . 'activity');
        $this->assertResponseContains($review);
        $this->assertResponseNotContains('/snapshot/');
        $this->get($review);
        $this->assertResponseOk();
        $this->assertResponseContains('class="ifc-reader"');
        $this->assertResponseContains('ifc/viewer.js');
        $this->assertResponseContains('/snapshot/' . self::PROJECT . '/' . $revision->id);
        $this->assertResponseNotContains('data-pdf=');
        $this->assertResponseContains('name="decision"');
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
        $this->assertResponseContains(__d('cde', 'Shared') . ' R02');
        $this->assertResponseContains(__d('cde', 'Published') . ' R03');
        $page = HTMLDocument::createFromString((string)$this->_response->getBody(), LIBXML_NOERROR);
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
        $this->get($index . 'exports');
        $this->assertResponseOk();
        $this->assertResponseContains($entry->checksum);
        $submit = self::URL . 'submit/' . self::PROJECT . '/' . $entry->id;
        $data = ['purpose' => 'Coordination', 'checksum' => $entry->checksum];
        $this->contents[$source] = 'edit';
        $this->post($submit, $data);
        $this->assertRedirect();
        $revisions = $this->fetchTable('Cde.Revisions');
        $this->assertSame(0, $revisions->find()->count());
        $this->contents[$source] = 'data';
        $this->post($submit, $data);
        $this->assertRedirect();
        $first = $revisions->find()->firstOrFail();
        $this->assertSame('_CDE_STORAGE/PZI/ARC/A101/R01/A101.pdf', $first->storage_path);
        $this->assertSame(USER_ADMIN, $first->author_id);
        $this->assertSame(hash('sha256', 'data'), $first->checksum);
        $this->post($submit, $data);
        $this->assertSame(1, $revisions->find()->count());
        $this->contents[$source] = 'edit';
        $this->post(self::URL . 'scan/' . self::PROJECT . '?stage=PZI');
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
        $this->assertResponseContains('R01');
        $this->assertResponseNotContains('R02');
        $this->post($release . $second->id . '/published');
        $this->post($release . $first->id . '/shared');
        $this->assertSame('draft', $this->contents[$shared]);
        $this->get($index . 'archive');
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
    }
}
