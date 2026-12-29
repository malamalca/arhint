<?php
declare(strict_types=1);

namespace App\Lib;

use Cake\Core\Configure;
use RuntimeException;

/**
 * Thin wrapper around the Poppler command line utilities.
 */
class PopplerTools
{
    /**
     * Seconds the process may run.
     */
    private const TIMEOUT = 60;

    /**
     * Returns the pdftotext executable (a program name or a full path).
     *
     * @return string
     */
    public function getExecutable(): string
    {
        return (string)Configure::read('Poppler.pdftotext', 'pdftotext') ?: 'pdftotext';
    }

    /**
     * Render only the first page, preserving its aspect ratio.
     *
     * @param resource $stream Seekable PDF, positioned at the start.
     */
    public function thumbnail($stream): string
    {
        $directory = dirname($this->getExecutable());
        $default = ($directory === '.' ? '' : $directory . DIRECTORY_SEPARATOR) . 'pdftoppm';
        $executable = (string)Configure::read('Poppler.pdftoppm', $default);
        if ($executable === '' || !function_exists('proc_open')) {
            throw new RuntimeException('PDF thumbnail rendering unavailable.');
        }
        $png = $this->run([
            $executable, '-singlefile', '-f', '1', '-l', '1', '-scale-to', '480', '-png', '-',
        ], $stream);
        if (!str_starts_with($png, "\x89PNG\r\n\x1a\n") || !str_ends_with($png, "IEND\xaeB\x60\x82")) {
            throw new RuntimeException('Invalid PDF thumbnail.');
        }

        return $png;
    }

    /**
     * Extracts text of all pages of a PDF file.
     *
     * @param string $filePath Path to PDF file.
     * @param bool $layout Preserve the physical layout (useful for tables).
     * @return array<int, string> UTF-8 text of each page, indexed from 1.
     * @throws \RuntimeException When pdftotext cannot be started or fails.
     */
    public function extractPages(string $filePath, bool $layout = true): array
    {
        $command = [$this->getExecutable(), '-enc', 'UTF-8'];
        if ($layout) {
            $command[] = '-layout';
        }
        // "-" as output writes the text to stdout.
        $command[] = $filePath;
        $command[] = '-';

        // pdftotext ends every page, including the last one, with a form feed character.
        $pages = explode("\f", $this->run($command));
        if (end($pages) === '') {
            array_pop($pages);
        }

        return array_combine(range(1, max(1, count($pages))), $pages ?: ['']);
    }

    /**
     * Run a command without a shell and return its stdout.
     *
     * @param list<string> $command Executable followed by its arguments.
     * @param resource|null $input Standard input.
     * @return string
     * @throws \RuntimeException When the process cannot be started, times out or exits with an error.
     */
    protected function run(array $command, $input = null): string
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        if ($input !== null) {
            $descriptors[0] = $input;
        }
        // A missing executable can also emit a warning on Windows. Report it via the exception below.
        // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . basename($command[0]) . '.');
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = time() + self::TIMEOUT;
        do {
            $stdout .= (string)stream_get_contents($pipes[1]);
            $stderr .= (string)stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (time() > $deadline) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                throw new RuntimeException(basename($command[0]) . ' timed out.');
            }
            usleep(20000);
        } while (true);

        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        // proc_get_status() reports the real exit code only on the first call after exit.
        if ($status['exitcode'] > 0) {
            $reason = trim($stderr !== '' ? $stderr : 'exit code ' . $status['exitcode']);

            throw new RuntimeException(basename($command[0]) . ' failed: ' . $reason);
        }

        return $stdout;
    }
}
