<?php
declare(strict_types=1);

namespace Tincup\Db;

use PDO;

/** Thin PDO wrapper supporting MySQL/MariaDB (production) and SQLite (development, tests). */
final class Db
{
    public readonly PDO $pdo;
    public readonly string $driver;
    private int $txDepth = 0;

    public function __construct(string $dsn, ?string $user = null, ?string $password = null)
    {
        $this->pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $this->driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
        } elseif ($this->driver === 'mysql') {
            $this->pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00'");
        }
    }

    public function isSqlite(): bool
    {
        return $this->driver === 'sqlite';
    }

    /** @return array<int, array<string, mixed>> */
    public function all(string $sql, array $params = []): array
    {
        $st = $this->run($sql, $params);
        return $st->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $st = $this->run($sql, $params);
        $row = $st->fetch();
        $st->closeCursor();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $st = $this->run($sql, $params);
        $v = $st->fetchColumn();
        $st->closeCursor();
        return $v === false ? null : $v;
    }

    /** @return array<int, mixed> */
    public function column(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Executes a statement and returns the number of affected rows. */
    public function exec(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    public function run(string $sql, array $params = []): \PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $key = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $st->bindValue($key, is_bool($v) ? (int)$v : $v, $type);
        }
        $st->execute();
        return $st;
    }

    /** Inserts a row and returns the new id. */
    public function insert(string $table, array $data, bool $ignore = false): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            '%s INTO %s (%s) VALUES (%s)',
            $ignore ? $this->insertIgnore() : 'INSERT',
            $table,
            implode(', ', $cols),
            implode(', ', array_map(static fn($c) => ':' . $c, $cols))
        );
        $this->run($sql, $data);
        return (int)$this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $sets = [];
        $params = [];
        foreach ($data as $col => $val) {
            $sets[] = "$col = :set_$col";
            $params["set_$col"] = $val;
        }
        return $this->exec("UPDATE $table SET " . implode(', ', $sets) . " WHERE $where", array_merge($params, $whereParams));
    }

    /**
     * Multi-row upsert. $rows share the same columns; on conflict on $keyCols, $updateCols are overwritten.
     * @param array<int, array<string, mixed>> $rows
     * @param string[] $keyCols
     * @param string[] $updateCols
     */
    public function upsertMany(string $table, array $rows, array $keyCols, array $updateCols): void
    {
        if ($rows === []) {
            return;
        }
        $cols = array_keys($rows[0]);
        $rowPh = '(' . self::placeholders(count($cols)) . ')';
        foreach (array_chunk($rows, 300) as $chunk) {
            $params = [];
            foreach ($chunk as $r) {
                foreach ($cols as $c) {
                    $params[] = $r[$c];
                }
            }
            $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES '
                . implode(', ', array_fill(0, count($chunk), $rowPh));
            if ($this->isSqlite()) {
                $sql .= ' ON CONFLICT(' . implode(', ', $keyCols) . ') DO '
                    . ($updateCols ? 'UPDATE SET ' . implode(', ', array_map(static fn($c) => "$c = excluded.$c", $updateCols)) : 'NOTHING');
            } else {
                $upd = $updateCols ?: [$keyCols[0]];
                $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn($c) => "$c = VALUES($c)", $upd));
            }
            $this->run($sql, $params);
        }
    }

    public function insertIgnore(): string
    {
        return $this->isSqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    }

    /** Returns "?, ?, ?" for $n parameters. */
    public static function placeholders(int $n): string
    {
        return implode(', ', array_fill(0, max(1, $n), '?'));
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        if ($this->txDepth === 0) {
            $this->pdo->beginTransaction();
        }
        $this->txDepth++;
        try {
            $result = $fn();
            $this->txDepth--;
            if ($this->txDepth === 0) {
                $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            $this->txDepth--;
            if ($this->txDepth === 0 && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
