<?php

namespace Tests\Support\Fakes;

class FakeDatabase
{
    private string $databaseName = 'database';
    private array $tableNames = [];
    /**
     * @var array<string,array>
     */
    private array $columns = [];
    private $delegate;

    public function __construct($delegate = null)
    {
        $this->delegate = $delegate;
    }

    public function setDelegate($delegate): void
    {
        $this->delegate = $delegate;
    }

    public function setDatabaseName(string $name): void
    {
        $this->databaseName = $name;
    }

    public function setTables(array $names): void
    {
        $this->tableNames = array_values($names);
    }

    public function setColumns(string $table, array $columns): void
    {
        $this->columns[$table] = $columns;
    }

    public function select(string $query)
    {
        if ($query === 'SHOW TABLES') {
            $key = "Tables_in_{$this->databaseName}";
            return array_map(fn($name) => (object) [$key => $name], $this->tableNames);
        }

        if (preg_match('/SHOW COLUMNS FROM\s+(.+)/i', $query, $matches)) {
            $table = trim($matches[1], '`');
            return $this->columns[$table] ?? [];
        }

        return [];
    }

    public function connection($name = null)
    {
        if ($this->delegate && method_exists($this->delegate, 'connection')) {
            return $this->delegate->connection($name);
        }
        return $this;
    }

    public function getSchemaBuilder()
    {
        if ($this->delegate && method_exists($this->delegate, 'getSchemaBuilder')) {
            return $this->delegate->getSchemaBuilder();
        }
        return $this;
    }

    public function getDatabaseName(): string
    {
        return $this->databaseName;
    }

    public function __call($method, $parameters)
    {
        if ($this->delegate && method_exists($this->delegate, $method)) {
            return $this->delegate->{$method}(...$parameters);
        }
        throw new \BadMethodCallException("Method {$method} is not available on FakeDatabase.");
    }
}
