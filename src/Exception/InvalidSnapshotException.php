<?php

declare(strict_types=1);

namespace Dev1\Pey\Exception;

/**
 * Thrown by FakePeyClient::fromSnapshot() when the snapshot is not one that
 * FakePeyClient::snapshot() wrote: invalid JSON, another format or version,
 * or a record that is missing a field, has the wrong type or breaks a rule.
 *
 * The message names the field path but never its value, which may be personal
 * data.
 */
final class InvalidSnapshotException extends PeyException
{
    private const PREFIX = 'Invalid FakePeyClient snapshot: ';

    public static function malformed(): self
    {
        return new self(self::PREFIX . 'it is not a JSON object.');
    }

    public static function unsupportedFormat(): self
    {
        return new self(self::PREFIX . 'it was not written by FakePeyClient::snapshot().');
    }

    /**
     * @param int $supported the latest version this SDK reads; it reads every earlier one too
     */
    public static function unsupportedVersion(int $supported): self
    {
        return new self(\sprintf(self::PREFIX . 'its format version is not supported; this SDK reads versions 1 to %d.', $supported));
    }

    public static function missingField(string $path): self
    {
        return new self(\sprintf(self::PREFIX . 'field "%s" is missing.', $path));
    }

    /**
     * @param string $path the object that has the extra field; the field's own name is not echoed
     */
    public static function unexpectedField(string $path): self
    {
        return new self(\sprintf(self::PREFIX . '"%s" has a field that is not part of the format.', $path === '' ? 'the snapshot' : $path));
    }

    /**
     * @param string $expected what the value must be, for example "a string"
     */
    public static function invalidField(string $path, string $expected): self
    {
        return new self(\sprintf(self::PREFIX . 'field "%s" must be %s.', $path, $expected));
    }

    /**
     * @param list<string> $fields the request fields that broke a rule
     */
    public static function invalidRequest(string $path, array $fields): self
    {
        return new self(\sprintf(self::PREFIX . '"%s" breaks the request rules for: %s.', $path, implode(', ', $fields)));
    }
}
