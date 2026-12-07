<?php

namespace App\Models\Concerns;

trait HasMeta
{
    /**
     * Get all metadata.
     */
    public function get_meta(): array
    {
        $meta = $this->attributes['meta'] ?? [];

        if (is_string($meta)) {
            $meta = json_decode($meta, true) ?? [];
        }

        return is_array($meta) ? $meta : [];
    }
    public function __get($key)
    {
        if ($key === 'get_meta') {
            return new \App\Support\Meta($this);
        }

        return parent::__get($key);
    }
    /**
     * Get a specific metadata value.
     */
    public function get_meta_value(string $key, mixed $default = null): mixed
    {
        return data_get($this->get_meta(), $key, $default);
    }

    /**
     * Set metadata without replacing other keys.
     */

    public function set_meta(string $key, mixed $value): static
    {
        $meta = $this->get_meta();

        // Append to an existing or new array.
        if (str_ends_with($key, '[]')) {
            $key = substr($key, 0, -2);

            $items = data_get($meta, $key, []);

            if (!is_array($items)) {
                $items = [];
            }

            $items[] = $value;

            data_set($meta, $key, $items);
        } else {
            data_set($meta, $key, $value);
        }

        $this->attributes['meta'] = json_encode($meta);

        return $this;
    }

    public function remove_meta(string $key, mixed $value = null): static
    {
        $meta = $this->get_meta();

        // Remove an item from an array by matching value.
        if (str_ends_with($key, '[]')) {
            $key = substr($key, 0, -2);

            $items = data_get($meta, $key, []);

            if (!is_array($items)) {
                return $this;
            }

            $items = array_filter(
                $items,
                fn($item) => $item !== $value
            );

            data_set($meta, $key, array_values($items));
        } else {
            // Remove a specific nested key or index.
            data_forget($meta, $key);
        }

        $this->attributes['meta'] = json_encode($meta);

        return $this;
    }


    /**
     * Remove a metadata key.
     */
    public function forget_meta(string $key): static
    {
        $meta = $this->get_meta();

        data_forget($meta, $key);

        $this->attributes['meta'] = json_encode($meta);

        return $this;
    }

    /**
     * Replace all metadata intentionally.
     */
    public function replace_meta(array $meta): static
    {
        $this->attributes['meta'] = json_encode($meta);

        return $this;
    }
}
