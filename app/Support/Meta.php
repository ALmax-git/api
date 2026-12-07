<?php

namespace App\Support;

use ArrayAccess;

class Meta implements ArrayAccess
{
    public function __construct(
        protected $model
    ) {}

    public function __get(string $key): mixed
    {
        $value = $this->model->get_meta_value($key);

        return is_array($value)
            ? new self(new MetaProxy($value))
            : $value;
    }

    public function __isset(string $key): bool
    {
        return $this->model->get_meta_value($key) !== null;
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->__isset((string) $offset);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->__get((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('Use set_meta() to modify metadata.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('Use forget_meta() to remove metadata.');
    }
}

class MetaProxy
{
    public function __construct(
        protected array $value
    ) {}

    public function get_meta_value(string $key): mixed
    {
        return $this->value[$key] ?? null;
    }
}
