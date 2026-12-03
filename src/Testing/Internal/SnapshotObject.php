<?php

declare(strict_types=1);

namespace Dev1\Pey\Testing\Internal;

use Dev1\Pey\Exception\InvalidSnapshotException;
use Dev1\Pey\Exception\ValidationException;
use Dev1\Pey\Money\Amount;

/**
 * One JSON object of a FakePeyClient snapshot, read strictly: it must have
 * every field the format defines and no other, and each value must have the
 * exact type. Errors name the field path, never the value.
 *
 * @internal
 */
final class SnapshotObject
{
    /**
     * @param array<array-key, mixed> $data
     */
    private function __construct(
        #[\SensitiveParameter]
        private readonly array $data,
        private readonly string $path,
    ) {}

    /**
     * @param array<array-key, mixed> $data   the decoded snapshot
     * @param list<string>            $fields every field the snapshot must have, and the only ones it may have
     *
     * @throws InvalidSnapshotException
     */
    public static function root(#[\SensitiveParameter] array $data, array $fields): self
    {
        return self::withFields($data, '', $fields);
    }

    /**
     * The path of one of this object's fields, as error messages show it.
     */
    public function field(string $key): string
    {
        return $this->path === '' ? $key : $this->path . '.' . $key;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function string(string $key): string
    {
        $value = $this->value($key);

        return \is_string($value) ? $value : throw InvalidSnapshotException::invalidField($this->field($key), 'a string');
    }

    public function nullableString(string $key): ?string
    {
        return $this->value($key) === null ? null : $this->string($key);
    }

    /**
     * A non-negative integer.
     */
    public function int(string $key): int
    {
        $value = $this->value($key);

        return \is_int($value) && $value >= 0 ? $value : throw InvalidSnapshotException::invalidField($this->field($key), 'a non-negative integer');
    }

    public function nullableInt(string $key): ?int
    {
        return $this->value($key) === null ? null : $this->int($key);
    }

    public function bool(string $key): bool
    {
        $value = $this->value($key);

        return \is_bool($value) ? $value : throw InvalidSnapshotException::invalidField($this->field($key), 'a boolean');
    }

    /**
     * An amount written as snapshot() writes it: a decimal string with exactly
     * two places, such as "150.00".
     */
    public function amount(string $key): Amount
    {
        $value = $this->value($key);

        if (\is_string($value)) {
            try {
                $amount = Amount::fromString($value);
                if ($amount->toDecimalString() === $value) {
                    return $amount;
                }
            } catch (ValidationException) {
                // Reported below, without the value.
            }
        }

        throw InvalidSnapshotException::invalidField($this->field($key), 'a non-negative amount with two decimals, such as "150.00"');
    }

    public function nullableAmount(string $key): ?Amount
    {
        return $this->value($key) === null ? null : $this->amount($key);
    }

    /**
     * Unix seconds.
     */
    public function timestamp(string $key): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->int($key));
    }

    public function nullableTimestamp(string $key): ?\DateTimeImmutable
    {
        return $this->value($key) === null ? null : $this->timestamp($key);
    }

    /**
     * @param list<string> $fields every field the object must have, and the only ones it may have
     */
    public function object(string $key, array $fields): self
    {
        $value = $this->value($key);

        if (!self::isObject($value)) {
            throw InvalidSnapshotException::invalidField($this->field($key), 'an object');
        }

        return self::withFields($value, $this->field($key), $fields);
    }

    /**
     * @param list<string> $fields every field the object must have, and the only ones it may have
     */
    public function nullableObject(string $key, array $fields): ?self
    {
        return $this->value($key) === null ? null : $this->object($key, $fields);
    }

    /**
     * A list of objects that all have the same fields.
     *
     * @param list<string> $fields every field each object must have, and the only ones it may have
     *
     * @return list<self>
     */
    public function objects(string $key, array $fields): array
    {
        $value = $this->value($key);

        if (!\is_array($value) || !array_is_list($value)) {
            throw InvalidSnapshotException::invalidField($this->field($key), 'a list');
        }

        $objects = [];
        foreach ($value as $index => $item) {
            $path = \sprintf('%s[%d]', $this->field($key), $index);
            if (!self::isObject($item)) {
                throw InvalidSnapshotException::invalidField($path, 'an object');
            }
            $objects[] = self::withFields($item, $path, $fields);
        }

        return $objects;
    }

    /**
     * An object whose values are all strings, such as metadata as Pey returns it.
     *
     * @return array<string, string>
     */
    public function stringMap(string $key): array
    {
        $value = $this->value($key);

        if (!self::isObject($value)) {
            throw InvalidSnapshotException::invalidField($this->field($key), 'an object of strings');
        }

        $map = [];
        foreach ($value as $name => $item) {
            if (!\is_string($item)) {
                throw InvalidSnapshotException::invalidField($this->field($key), 'an object of strings');
            }
            $map[(string) $name] = $item;
        }

        return $map;
    }

    /**
     * One of the enum's documented values. `Unknown` is rejected: snapshot()
     * never writes it.
     *
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T
     */
    public function enum(string $key, string $enum): \BackedEnum
    {
        $value = $this->value($key);
        $case = \is_string($value) && $value !== '' ? $enum::tryFrom($value) : null;

        return $case ?? throw InvalidSnapshotException::invalidField($this->field($key), 'one of the documented values');
    }

    /**
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T|null
     */
    public function nullableEnum(string $key, string $enum): ?\BackedEnum
    {
        return $this->value($key) === null ? null : $this->enum($key, $enum);
    }

    /**
     * Every field read here was checked to be present when the object was
     * created (see withFields()).
     */
    private function value(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    /**
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private static function isObject(mixed $value): bool
    {
        // An empty JSON object decodes to [], like an empty list.
        return \is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $fields
     */
    private static function withFields(#[\SensitiveParameter] array $data, string $path, array $fields): self
    {
        $object = new self($data, $path);

        foreach ($fields as $field) {
            if (!\array_key_exists($field, $data)) {
                throw InvalidSnapshotException::missingField($object->field($field));
            }
        }

        if (\count($data) !== \count($fields)) {
            throw InvalidSnapshotException::unexpectedField($path);
        }

        return $object;
    }
}
