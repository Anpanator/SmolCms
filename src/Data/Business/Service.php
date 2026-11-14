<?php

declare(strict_types=1);

namespace SmolCms\Data\Business;


use InvalidArgumentException;

final class Service
{
    /**
     * @param string|null $identifier Registry key. When omitted, it is derived from the class and optional name.
     * @param string|null $class Optional if the identifier is the fully qualified classname.
     * @param array<int|string, mixed> $parameters Constructor arguments. Integer keys are positional, string
     *                                            keys are mapped to constructor parameter names.
     * @param string|null $name Optional instance name for a class used multiple times. It is appended to the
     *                          derived identifier (Class.name) but does not change an explicit identifier.
     */
    public function __construct(
        private ?string $identifier = null,
        private ?string $class = null,
        private array $parameters = [],
        private ?string $name = null,
    ) {
        $this->class = $class ?? $identifier;
        if ($this->class === null || $this->class === '') {
            throw new InvalidArgumentException('A service needs an identifier or a class.');
        }
        if (!class_exists($this->class)) {
            throw new InvalidArgumentException("Class {$this->class} could not be found.");
        }
        $this->identifier ??= self::identifierFor($this->class, $this->name);
    }

    /**
     * Builds the registry key for one named instance of a class.
     */
    public static function identifierFor(string $class, ?string $name = null): string
    {
        return $name === null || $name === '' ? $class : $class . '.' . $name;
    }

    /**
     * @return string
     */
    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    /**
     * @return string|null
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * @return string
     */
    public function getClass(): string
    {
        return $this->class;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }
}
