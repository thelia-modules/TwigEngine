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

use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicyInterface;

/**
 * Asks a policy about each tag, filter, function and test of a source and keeps every refusal,
 * where the policy alone stops at the first one. For checking a source, never for rendering it.
 *
 * @internal
 */
final class RefusalCollector implements SecurityPolicyInterface
{
    /** @var array<string, string> */
    private array $refusals = [];

    public function __construct(
        private readonly SecurityPolicyInterface $policy,
    ) {
    }

    /**
     * @return list<string> the refusals since the last call
     */
    public function takeRefusals(): array
    {
        $refusals = array_values($this->refusals);
        $this->refusals = [];

        return $refusals;
    }

    /**
     * @param array<string> $tags
     * @param array<string> $filters
     * @param array<string> $functions
     * @param array<string> $tests
     */
    public function checkSecurity($tags, $filters, $functions, array $tests = []): void
    {
        foreach ([$tags, $filters, $functions, $tests] as $kind => $names) {
            foreach ($names as $name) {
                $used = [[], [], [], []];
                $used[$kind] = [$name];

                try {
                    $this->policy->checkSecurity(...$used);
                } catch (SecurityError $refusal) {
                    $this->refusals[$refusal->getRawMessage()] = $refusal->getRawMessage();
                }
            }
        }
    }

    public function checkMethodAllowed($obj, $method): void
    {
        $this->policy->checkMethodAllowed($obj, $method);
    }

    public function checkPropertyAllowed($obj, $property): void
    {
        $this->policy->checkPropertyAllowed($obj, $property);
    }
}
