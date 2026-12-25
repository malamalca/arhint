<?php
declare(strict_types=1);

namespace Documents\Lib;

use Cake\Http\ServerRequest;
use Cake\Utility\Text;
use Cake\Validation\Validation;

/** Isolate each pending import until the new invoice and its attachment commit. */
final class InvoiceImports
{
    private const TTL = 86400;

    /** Use the session and identity of the importing request. */
    public function __construct(private ServerRequest $request)
    {
    }

    /** Stage one parsed invoice and return the token for its edit form. */
    public function stage(string $counter, array $data, ?array $pdf = null): string
    {
        $session = $this->request->getSession();
        foreach ((array)$session->read('InvoiceImports') as $key => $entry) {
            if ($entry['expires'] <= time()) {
                $this->discard($key);
            }
        }
        // Also expire files whose sessions have already been collected.
        foreach (glob(TMP . 'import_pdf' . DS . '*.pdf') ?: [] as $path) {
            if (Validation::uuid(pathinfo($path, PATHINFO_FILENAME)) && filemtime($path) < time() - self::TTL) {
                unlink($path);
            }
        }

        $token = Text::uuid();
        $session->write('InvoiceImports.' . $token, [
            'user' => $this->request->getAttribute('identity')->id,
            'counter' => $counter,
            'expires' => time() + self::TTL,
            'data' => $data,
            'pdf' => $pdf,
        ]);

        return $token;
    }

    /** Return only a pending import for this user and counter. */
    public function read(string $token, string $counter): ?array
    {
        if (!Validation::uuid($token)) {
            return null;
        }
        $entry = $this->request->getSession()->read('InvoiceImports.' . $token);
        $user = $this->request->getAttribute('identity');
        if (!$entry || $entry['counter'] !== $counter || $entry['user'] !== $user->id) {
            return null;
        }
        if ($entry['expires'] <= time()) {
            $this->discard($token);

            return null;
        }

        return $entry;
    }

    /** Remove the staged data and any temporary PDF after commit or expiry. */
    public function discard(string $token): void
    {
        $entry = $this->request->getSession()->consume('InvoiceImports.' . $token);
        $path = $entry['pdf']['path'] ?? '';
        if ($path && dirname($path) === TMP . 'import_pdf' && is_file($path)) {
            unlink($path);
        }
    }
}
