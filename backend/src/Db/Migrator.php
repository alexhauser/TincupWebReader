<?php
declare(strict_types=1);

namespace Tincup\Db;

final class Migrator
{
    public function __construct(private readonly Db $db, private readonly string $dir)
    {
    }

    /** Names of migrations not applied yet. @return string[] */
    public function pending(): array
    {
        return array_map('basename', $this->pendingFiles());
    }

    /** Applies all pending migrations. Returns the list of applied files. @return string[] */
    public function migrate(): array
    {
        $applied = [];
        foreach ($this->pendingFiles() as $file) {
            $name = basename($file);
            $sql = file_get_contents($file);
            foreach (self::splitStatements($sql) as $stmt) {
                $this->db->pdo->exec($stmt);
            }
            $this->db->insert('schema_migrations', ['name' => $name, 'applied_at' => time()]);
            $applied[] = $name;
        }
        return $applied;
    }

    /** @return string[] */
    private function pendingFiles(): array
    {
        $this->db->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(190) NOT NULL PRIMARY KEY, applied_at BIGINT NOT NULL)');
        $done = array_flip($this->db->column('SELECT name FROM schema_migrations'));
        $files = glob($this->dir . '/' . ($this->db->isSqlite() ? 'sqlite' : 'mysql') . '/*.sql') ?: [];
        sort($files);
        return array_values(array_filter($files, static fn($f) => !isset($done[basename($f)])));
    }

    /** @return string[] */
    public static function splitStatements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        return array_values(array_filter(array_map('trim', explode(';', $sql)), static fn($s) => $s !== ''));
    }
}
