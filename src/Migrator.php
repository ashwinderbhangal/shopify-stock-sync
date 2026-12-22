<?php

declare(strict_types=1);

namespace StockSync;

use mysqli;

/** Runs each .sql file once, in name order. MySQL cannot roll back CREATE or ALTER, so keep each file small. */
final class Migrator
{
    public function __construct(
        private readonly mysqli $db,
        private readonly string $folder,
    ) {
    }

    /** @return list<string> the files that were run now */
    public function run(): array
    {
        $this->db->query(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                file VARCHAR(190) NOT NULL PRIMARY KEY, run_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $done = array_column($this->db->query('SELECT file FROM schema_migrations')->fetch_all(), 0);

        $ran = [];
        foreach (glob($this->folder . '/*.sql') ?: [] as $path) {
            $file = basename($path);
            if (in_array($file, $done, true)) {
                continue;
            }
            $this->db->multi_query((string) file_get_contents($path));
            while ($this->db->more_results()) {
                $this->db->next_result();   // throws if a later statement in the file fails
            }
            $this->db->execute_query('INSERT INTO schema_migrations (file) VALUES (?)', [$file]);
            $ran[] = $file;
        }

        return $ran;
    }
}
