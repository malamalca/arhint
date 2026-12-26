<?php
declare(strict_types=1);

namespace Crm\Lib;

use Cake\Database\Connection;

/**
 * Cake drops afterCommit callbacks on rollback. Keep the new file only when
 * the outer transaction commits, even when a nested save already succeeded.
 */
final class PendingUpload
{
    private bool $committed = false;

    /**
     * Constructor
     *
     * @param \Cake\Database\Connection $connection Connection with the outer transaction.
     * @param string $path Path of the uploaded file.
     */
    public function __construct(Connection $connection, private string $path)
    {
        $connection->afterCommit(function (): void {
            $this->committed = true;
        });
    }

    /**
     * Removes the file when the transaction did not commit.
     */
    public function __destruct()
    {
        if (!$this->committed && is_file($this->path)) {
            unlink($this->path);
        }
    }
}
