<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace TwigEngine\Template\Security;

use Twig\Sandbox\SecurityNotAllowedPropertyError;

/**
 * Stands for a variable an inline template may not use: the request, the session, a service.
 *
 * A message that does not touch it renders as usual. One that reads it, prints it, counts it or
 * loops over it is refused with the name of the variable, instead of rendering a silent blank.
 *
 * @internal
 *
 * @implements \ArrayAccess<mixed, never>
 * @implements \IteratorAggregate<never, never>
 */
final class RefusedVariable implements \ArrayAccess, \Countable, \IteratorAggregate, \JsonSerializable, \Stringable
{
    public function __construct(
        private readonly string $name,
    ) {
    }

    public function refusal(): SecurityNotAllowedPropertyError
    {
        return new SecurityNotAllowedPropertyError(
            \sprintf('The variable "%s" is not available in a message edited in the back office.', $this->name),
            self::class,
            $this->name
        );
    }

    /**
     * @param array<mixed> $arguments
     */
    public function __call(string $method, array $arguments): never
    {
        throw $this->refusal();
    }

    public function __toString(): string
    {
        throw $this->refusal();
    }

    public function count(): int
    {
        throw $this->refusal();
    }

    public function getIterator(): \Traversable
    {
        throw $this->refusal();
    }

    public function jsonSerialize(): never
    {
        throw $this->refusal();
    }

    public function offsetExists(mixed $offset): bool
    {
        throw $this->refusal();
    }

    public function offsetGet(mixed $offset): never
    {
        throw $this->refusal();
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw $this->refusal();
    }

    public function offsetUnset(mixed $offset): void
    {
        throw $this->refusal();
    }
}
