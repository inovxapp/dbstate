<?php

namespace Tests\Support\Fakes;

use Illuminate\Support\Collection;

class FakeInformationSchemaQuery
{
    /**
     * @var array<int,array<string,mixed>>
     */
    private array $rows;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function select(...$columns): self
    {
        return $this;
    }

    public function where(...$conditions): self
    {
        return $this;
    }

    public function orderBy(...$order): self
    {
        return $this;
    }

    public function get(): Collection
    {
        $rows = array_map(static function ($row) {
            return (object) $row;
        }, $this->rows);

        return collect($rows);
    }
}
