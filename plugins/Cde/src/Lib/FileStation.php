<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Core\Configure;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * One short-lived File Station session per operation. Keep credentials and session IDs out of URLs.
 */
final class FileStation
{
    private HttpClientInterface $http;
    private string $url;
    private string $sid = '';

    /**
     * Use verified HTTPS, including for the initial login.
     */
    public function __construct(?HttpClientInterface $http = null)
    {
        $this->http = $http ?? Configure::read('Cde.http') ?? HttpClient::create();
        $this->url = self::baseUrl();
        if (
            !filter_var($this->url, FILTER_VALIDATE_URL) || !str_starts_with($this->url, 'https://') ||
            array_intersect(['user', 'pass', 'query', 'fragment'], array_keys((array)parse_url($this->url))) ||
            !Configure::read('Cde.account') || !Configure::read('Cde.password')
        ) {
            throw new StorageException(__d('cde', 'Check the File Station HTTPS URL and service account.'));
        }
    }

    /**
     * Accept a bare NAS hostname with an optional port. Never downgrade to HTTP.
     */
    public static function baseUrl(): string
    {
        $url = rtrim(trim((string)Configure::read('Cde.url')), '/');
        if (preg_match('/^[a-z0-9.-]+(?::[0-9]+)?$/iD', $url)) {
            return 'https://' . $url;
        }

        return $url;
    }

    /**
     * Sign in once for a complete operation and release the session even on failure.
     */
    public function run(callable $operation): mixed
    {
        try {
            $this->login();

            return $operation($this);
        } catch (ExceptionInterface) {
            throw new StorageException(__d('cde', 'File Station is unavailable. Try again later.'));
        } finally {
            if ($this->sid !== '') {
                try {
                    $this->call('SYNO.API.Auth', 'logout', ['session' => 'FileStation']);
                } catch (ExceptionInterface | StorageException) {
                    // A logout failure must not report a completed upload as failed.
                }
                $this->sid = '';
            }
        }
    }

    /**
     * Discard a rejected SID before requesting a fresh session.
     */
    private function login(): void
    {
        $this->sid = '';
        $data = $this->call('SYNO.API.Auth', 'login', [
            'account' => Configure::read('Cde.account'),
            'passwd' => Configure::read('Cde.password'),
            'format' => 'sid',
            'session' => 'FileStation',
        ]);
        $this->sid = (string)($data['sid'] ?? '');
        if ($this->sid === '') {
            throw new StorageException(__d('cde', 'File Station login failed.'));
        }
    }

    /**
     * Authenticate uploads before DSM parses the multipart body. Never put the SID in a URL.
     */
    private function request(string $api, string $method, array $params): ResponseInterface
    {
        $auth = $api === 'SYNO.API.Auth';
        $version = $auth || $api === 'SYNO.FileStation.CopyMove' ? 3 : 2;
        $body = ['api' => $api, 'version' => $version, 'method' => $method];
        $headers = [];
        if ($api === 'SYNO.FileStation.Upload') {
            // Some DSM versions check for a session before reading multipart fields (119).
            $headers['Cookie'] = 'id=' . rawurlencode($this->sid);
        } elseif ($this->sid !== '') {
            $body['_sid'] = $this->sid;
        }

        return $this->http->request('POST', $this->url . '/webapi/' . ($auth ? 'auth.cgi' : 'entry.cgi'), [
            'headers' => $headers,
            'body' => $body + $params,
            'max_redirects' => 0,
            'timeout' => 45,
            'buffer' => false,
        ]);
    }

    /**
     * Downloads return a stream on success and a JSON error on session loss.
     * Retry only an explicit SID rejection, never the surrounding workflow or a transport failure.
     *
     * @return ($api is 'SYNO.FileStation.Download' ? \Symfony\Contracts\HttpClient\ResponseInterface : array)
     */
    private function call(string $api, string $method, array $params, bool $retry = true): array|ResponseInterface
    {
        $upload = $params['file'] ?? null;
        $offset = $upload ? ftell($upload) : null;
        $result = $this->request($api, $method, $params);
        if ($api === 'SYNO.FileStation.Download' && isset($result->getHeaders()['content-disposition'])) {
            return $result;
        }
        $response = $result->toArray();
        if (($response['success'] ?? false) !== true) {
            $code = (int)($response['error']['code'] ?? 0);
            if ($code === 119) {
                if ($retry && $api !== 'SYNO.API.Auth' && $this->sid !== '') {
                    if ($upload && ($offset === false || !is_resource($upload) || fseek($upload, $offset) !== 0)) {
                        throw new StorageException(__d('cde', 'Could not open the uploaded file.'));
                    }
                    $this->login();

                    return $this->call($api, $method, $params, false);
                }
                $message = __d('cde', 'File Station could not find the session (119). Try again.');

                throw new StorageException($message, $code);
            }
            if ($api === 'SYNO.FileStation.List' && $code === 408) {
                throw new StorageException(__d('cde', 'File Station could not find the path (408).'), $code);
            }
            if (
                ($api === 'SYNO.FileStation.CopyMove' && in_array($code, [414, 1003], true)) ||
                ($api === 'SYNO.FileStation.Upload' && in_array($code, [414, 1805], true))
            ) {
                // Each API reports an existing name differently. Callers recognize only the common code.
                throw new StorageException(__d('cde', 'A file already exists at the destination.'), 414);
            }
            throw new StorageException(__d('cde', 'File Station failed ({0}).', $code));
        }

        if ($api === 'SYNO.FileStation.Download') {
            throw new StorageException(__d('cde', 'File Station could not return the file.'));
        }

        return $response['data'] ?? [];
    }

    /**
     * Refuse partial listings so an interrupted crawl cannot look like mass deletion.
     *
     * @return iterable<array>
     */
    public function listing(string $folder, bool $directoriesOnly = false): iterable
    {
        $seen = [];
        $offset = 0;
        $total = null;
        do {
            $data = $this->call('SYNO.FileStation.List', 'list', [
                'folder_path' => json_encode($folder, JSON_THROW_ON_ERROR),
                'additional' => '["size","time"]',
                'offset' => $offset,
                'limit' => 500,
            ]);
            $total ??= $data['total'] ?? null;
            if (
                !is_int($total) || $total < 0 || ($data['total'] ?? null) !== $total ||
                ($data['offset'] ?? null) !== $offset || !is_array($data['files'] ?? null) ||
                (!$data['files'] && $offset < $total) || count($data['files']) + $offset > $total
            ) {
                throw new StorageException(__d('cde', 'Incomplete File Station listing. Retry the scan.'));
            }
            foreach ($data['files'] as $item) {
                $name = $item['name'] ?? null;
                if (
                    !is_string($name) || !is_bool($item['isdir'] ?? null) || isset($seen[$name]) ||
                    ($item['path'] ?? null) !== $folder . '/' . $name
                ) {
                    throw new StorageException(__d('cde', 'Unexpected File Station entry.'));
                }
                $seen[$name] = true;
                $offset++;
                if (Location::validName($name) && (!$directoriesOnly || $item['isdir'])) {
                    yield $item;
                }
            }
        } while ($offset < $total);
    }

    /**
     * A new project must never reuse a pre-existing directory or create a missing company root.
     */
    public function createProjectFolder(string $root, string $name): void
    {
        $this->call('SYNO.FileStation.CreateFolder', 'create', [
            'folder_path' => json_encode([$root], JSON_THROW_ON_ERROR),
            'name' => json_encode([$name], JSON_THROW_ON_ERROR),
            'force_parent' => 'false',
        ]);
    }

    /**
     * Parents precede children so a newly created subtree needs no additional NAS lookups.
     *
     * @return list<string>
     */
    private function stagePaths(array $stage): array
    {
        $folder = $stage['folder'];
        $paths = [$folder, $folder . '/01_WIP', $folder . '/02_SHARED', $folder . '/03_PUBLISHED'];
        foreach ($stage['disciplines'] as $discipline) {
            $paths[] = $folder . '/01_WIP/' . $discipline;
            $paths[] = $folder . '/02_SHARED/' . $discipline;
        }

        return $paths;
    }

    /**
     * Only request missing directories. Remember which standard paths CDE can later clean up.
     */
    public function provision(string $project, array $stages, ?array $existing = null): array
    {
        $common = ['00_PROJECT', '04_CONSTRUCTION', '06_HANDOVER', '_CDE_STORAGE'];
        $candidates = $existing === null ? array_fill_keys($common, null) : [];
        foreach ($stages as $code => $stage) {
            $paths = $this->stagePaths($stage);
            $previous = isset($existing[$code]) ? $this->stagePaths($existing[$code]) : [];
            $stages[$code]['managed'] = array_values(array_intersect($existing[$code]['managed'] ?? [], $paths));
            foreach (array_diff($paths, $previous) as $path) {
                $candidates[$path] = $code;
            }
        }
        $listings = $missing = [];
        foreach ($candidates as $path => $code) {
            $full = $project . '/' . $path;
            $parent = dirname($full);
            if (!isset($listings[$parent])) {
                $listings[$parent] = [];
                foreach ($this->listing($parent) as $entry) {
                    $listings[$parent][mb_strtolower($entry['name'])] = $entry;
                }
            }
            $entry = $listings[$parent][mb_strtolower(basename($full))] ?? null;
            if ($entry !== null) {
                if (!$entry['isdir'] || $entry['path'] !== $full) {
                    throw new StorageException(__d('cde', 'Unexpected File Station entry.'));
                }
                continue;
            }
            $listings[$full] = [];
            $missing[] = $full;
            if ($code !== null) {
                $stages[$code]['managed'][] = $path;
            }
        }
        foreach (array_chunk($missing, 30) as $batch) {
            $parents = $names = [];
            foreach ($batch as $path) {
                $parents[] = dirname($path);
                $names[] = basename($path);
            }
            $this->call('SYNO.FileStation.CreateFolder', 'create', [
                'folder_path' => json_encode($parents, JSON_THROW_ON_ERROR),
                'name' => json_encode($names, JSON_THROW_ON_ERROR),
                'force_parent' => 'true',
            ]);
        }

        return $stages;
    }

    /**
     * Visit only previously configured directories, children first. Never enumerate arbitrary
     * subtrees for removal or touch project-wide folders.
     */
    public function removeUnusedFolders(string $project, array $previous, array $stages): void
    {
        foreach ($previous as $code => $old) {
            $known = array_intersect($this->stagePaths($old), $old['managed'] ?? []);
            $keep = isset($stages[$code]) ? $this->stagePaths($stages[$code]) : [];
            $removed = array_diff($known, $keep);
            usort($removed, static fn($a, $b) => substr_count($b, '/') <=> substr_count($a, '/'));
            foreach ($removed as $path) {
                $this->removeEmptyFolder($project . '/' . $path);
            }
        }
    }

    /**
     * Use the unfiltered listing including hidden and temporary files. File Station must also
     * reject deletion if a file appears between the listing and the delete request.
     */
    private function removeEmptyFolder(string $path): void
    {
        try {
            $listing = $this->call('SYNO.FileStation.List', 'list', [
                'folder_path' => json_encode($path, JSON_THROW_ON_ERROR),
                'offset' => 0, 'limit' => 1,
            ]);
        } catch (StorageException $e) {
            if ($e->getCode() === 408) {
                return;
            }

            throw $e;
        }
        if (($listing['total'] ?? null) !== 0 || ($listing['files'] ?? null) !== []) {
            return;
        }
        $this->call('SYNO.FileStation.Delete', 'delete', [
            'path' => json_encode([$path], JSON_THROW_ON_ERROR),
            'recursive' => 'false',
        ]);
    }

    /**
     * Move one current file without replacement. Omit overwrite so DSM reports collisions
     * instead of silently skipping the file. Never fall back to a separate delete.
     */
    public function moveFile(string $source, string $destination, int $size, int $mtime): void
    {
        $this->checkFile($source, $size, $mtime);
        try {
            foreach ($this->listing($destination) as $entry) {
                if ($entry['name'] === basename($source)) {
                    throw new StorageException(__d('cde', 'A file already exists at the destination.'), 414);
                }
            }
        } catch (StorageException $e) {
            if ($e->getCode() !== 408) {
                throw $e;
            }
            $this->call('SYNO.FileStation.CreateFolder', 'create', [
                'folder_path' => json_encode([dirname($destination)], JSON_THROW_ON_ERROR),
                'name' => json_encode([basename($destination)], JSON_THROW_ON_ERROR),
                'force_parent' => 'true',
            ]);
        }
        $task = $this->call('SYNO.FileStation.CopyMove', 'start', [
            'path' => json_encode([$source], JSON_THROW_ON_ERROR),
            'dest_folder_path' => json_encode($destination, JSON_THROW_ON_ERROR),
            'remove_src' => 'true',
        ]);
        if (!empty($task['taskid']) && is_string($task['taskid'])) {
            $deadline = microtime(true) + 10;
            do {
                $status = $this->call('SYNO.FileStation.CopyMove', 'status', [
                    'taskid' => json_encode($task['taskid'], JSON_THROW_ON_ERROR),
                ]);
                if (($status['finished'] ?? false) === true) {
                    [$movedSize] = $this->metadata($destination . '/' . basename($source));
                    if ($movedSize === $size) {
                        return;
                    }
                    break;
                }
                usleep(200000);
            } while (microtime(true) < $deadline);
        }
        throw new StorageException(__d('cde', 'Move not confirmed. Refresh WIP and Trash.'));
    }

    /**
     * Check the same file restrictions for uploads and previews of an MCP upload.
     */
    public static function validateUpload(UploadedFileInterface $file): void
    {
        $name = (string)$file->getClientFilename();
        if (
            $file->getError() !== UPLOAD_ERR_OK || !Location::validName($name) ||
            !$file->getSize() || $file->getSize() > Configure::read('Cde.maxUploadBytes') ||
            !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), (array)Configure::read('Cde.extensions'), true)
        ) {
            throw new StorageException(__d('cde', 'Check the file name, type and upload size.'));
        }
    }

    /**
     * Send a validated file as the final part of a multipart upload.
     */
    public function upload(string $folder, UploadedFileInterface $file): void
    {
        self::validateUpload($file);
        $name = (string)$file->getClientFilename();
        $stream = $file->getStream()->detach();
        if (!is_resource($stream)) {
            throw new StorageException(__d('cde', 'Could not open the uploaded file.'));
        }
        try {
            $this->uploadStream($folder, $name, $stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     */
    public function uploadStream(
        string $folder,
        string $name,
        $stream,
        bool $parents = false,
        bool $replace = false,
    ): void {
        stream_context_set_option($stream, 'http', 'filename', $name);
        // Omit overwrite to make an existing name an error. File Station requires file last.
        $this->call('SYNO.FileStation.Upload', 'upload', [
            'path' => $folder,
            'create_parents' => $parents ? 'true' : 'false',
            ...($replace ? ['overwrite' => 'true'] : []),
            'file' => $stream,
        ]);
    }

    /**
     * Confirm the working file still matches the stable scan.
     */
    public function metadata(string $path): array
    {
        $paths = json_encode([$path], JSON_THROW_ON_ERROR);
        $info = $this->call('SYNO.FileStation.List', 'getinfo', [
            'path' => $paths, 'additional' => '["size","time"]',
        ])['files'][0] ?? [];
        if (
            ($info['path'] ?? null) !== $path || ($info['isdir'] ?? true) ||
            !is_int($info['additional']['size'] ?? null) || $info['additional']['size'] <= 0 ||
            !is_int($info['additional']['time']['mtime'] ?? null)
        ) {
            throw new StorageException(__d('cde', 'Missing File Station metadata.'));
        }

        return [$info['additional']['size'], $info['additional']['time']['mtime']];
    }

    /**
     * Refuse a stale selection or an edit during a transfer.
     */
    public function checkFile(string $path, int $size, int $mtime): void
    {
        if ($this->metadata($path) !== [$size, $mtime]) {
            throw new StorageException(__d('cde', 'The working file changed. Refresh and try again.'));
        }
    }

    /**
     * Archived copies are checked by checksum instead of working modification time.
     *
     * @return resource
     */
    public function download(string $path, int $size, ?int $mtime)
    {
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }
        $response = $this->call('SYNO.FileStation.Download', 'download', [
            'path' => json_encode([$path], JSON_THROW_ON_ERROR), 'mode' => '"download"',
        ]);
        $stream = tmpfile();
        if (!$stream) {
            throw new StorageException(__d('cde', 'File Station could not return the file.'));
        }
        foreach ($this->http->stream($response) as $chunk) {
            $bytes = $chunk->getContent();
            if (fwrite($stream, $bytes) !== strlen($bytes) || ftell($stream) > $size) {
                throw new StorageException(__d('cde', 'Download interrupted.'));
            }
        }
        if (ftell($stream) !== $size) {
            throw new StorageException(__d('cde', 'Download interrupted.'));
        }
        if ($mtime !== null) {
            $this->checkFile($path, $size, $mtime);
        }
        rewind($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    public static function checksum($stream, int $size): string
    {
        $hash = hash_init('sha256');
        if (hash_update_stream($hash, $stream) !== $size || !rewind($stream)) {
            throw new StorageException(__d('cde', 'Download interrupted.'));
        }

        return hash_final($hash);
    }
}
