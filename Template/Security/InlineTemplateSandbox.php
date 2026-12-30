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

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireCallable;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Extension\EscaperExtension;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\RuntimeLoader\RuntimeLoaderInterface;
use Twig\Sandbox\Sandbox;
use Twig\Sandbox\SandboxInterface;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityPolicyInterface;

/**
 * Renders a template source that does not come from a theme directory, in practice a message
 * stored in database, under InlineTemplatePolicy.
 *
 * The message gets an environment of its own, sandboxed for good, whatever the version of Twig.
 * It is built from the application one: same extensions, runtimes, formats and escaping, so what
 * the policy allows works as it does in a theme. Three things differ:
 *  - it loads no file: a message is made of its own source;
 *  - its variables, the globals of the application among them, are the plain values and the shop
 *    data the policy knows. Any other object is replaced with a RefusedVariable;
 *  - its functions that read the shop leave out what is not for a message, see InlineShopExtension.
 *
 * Callables added straight to the application environment, outside an extension, are not carried
 * over: Twig does not expose them.
 */
final class InlineTemplateSandbox
{
    /** Deeper than any data a message is sent with, short of an array that holds itself. */
    private const MAXIMUM_DEPTH = 16;

    /** SandboxInterface since Twig 3.29, an environment carrying the sandbox extension before. */
    private SandboxInterface|Environment|null $sandbox = null;

    private ?Environment $checkingEnvironment = null;

    private readonly RefusalCollector $refusals;

    public function __construct(
        private readonly Environment $twig,
        private readonly InlineTemplatePolicy $policy,
        #[Autowire(service: 'twig.runtime_loader')]
        private readonly ?RuntimeLoaderInterface $runtimeLoader = null,
        #[AutowireCallable(service: 'twig.configurator.environment', method: 'configure')]
        private readonly ?\Closure $configureEnvironment = null,
        private readonly ?LoggerInterface $logger = null,
        /** @var (\Closure(string): ?bool)|null see InlineShopExtension */
        private readonly ?\Closure $isProtectedSetting = null,
    ) {
        $this->refusals = new RefusalCollector($policy);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws SecurityError when the source uses something InlineTemplatePolicy does not allow
     */
    public function render(string $source, array $context = []): string
    {
        $this->sandbox ??= $this->createSandbox($this->policy);

        try {
            return $this->sandbox->createTemplate($source)->render($this->withoutRefusedValues($context));
        } catch (SecurityError $refusal) {
            // The caller reports the failure in its own words, a mail that did not leave or a
            // preview that did not show: this line says what to change in the message.
            $this->logger?->error(\sprintf(
                'A text edited in the back office was not rendered. %s A project allows more functions with a service implementing %s.',
                $refusal->getRawMessage(),
                InlineTemplateAllowanceInterface::class
            ));

            throw $refusal;
        }
    }

    /**
     * Why render() would refuse the source whatever its variables are, without rendering it: the
     * tags, filters and functions it may not use, or the error that keeps it from compiling.
     *
     * @return list<string>
     */
    public function refusalsOf(string $source): array
    {
        if (null === $this->checkingEnvironment) {
            $this->checkingEnvironment = $this->createEnvironment();
            $this->checkingEnvironment->addExtension(new SandboxExtension($this->refusals, true));
        }

        try {
            $template = $this->checkingEnvironment->createTemplate($source)->unwrap($this->checkingEnvironment);

            // Older versions of Twig already did it when the template was built.
            if (method_exists($template, 'checkSecurity')) {
                $template->checkSecurity();
            }
        } catch (Error $error) {
            return $this->refusals->takeRefusals() ?: [$error->getRawMessage()];
        }

        return $this->refusals->takeRefusals();
    }

    /**
     * Drops the sandboxed environment, which keeps the globals of the day it was built.
     * The next render builds it again.
     */
    public function forgetEnvironment(): void
    {
        $this->sandbox = null;
    }

    private function createSandbox(SecurityPolicyInterface $policy): SandboxInterface|Environment
    {
        $environment = $this->createEnvironment();

        if (class_exists(Sandbox::class)) {
            return new Sandbox($environment, $policy);
        }

        $environment->addExtension(new SandboxExtension($policy, true));

        return $environment;
    }

    private function createEnvironment(): Environment
    {
        $escaper = $this->twig->getExtension(EscaperExtension::class);

        $environment = new Environment(new ArrayLoader(), [
            'debug' => $this->twig->isDebug(),
            'charset' => $this->twig->getCharset(),
            'strict_variables' => $this->twig->isStrictVariables(),
            'autoescape' => static fn (string $templateName): string|false => $escaper->getDefaultStrategy($templateName),
            'cache' => $this->twig->getCache(false),
            'auto_reload' => $this->twig->isAutoReload(),
            'use_yield' => $this->twig->useYield(),
        ]);

        foreach ($this->twig->getExtensions() as $extension) {
            // The core, escaper and optimizer extensions come with every environment, and the
            // sandbox registers its own SandboxExtension.
            if ($extension instanceof SandboxExtension || $environment->hasExtension($extension::class)) {
                continue;
            }

            $environment->addExtension($extension);
        }

        // Last, so that its functions take the place of those of the application.
        $environment->addExtension(new InlineShopExtension(
            $this->functionsReadingTheShop(),
            $this->allowedValue(...),
            $this->isProtectedSetting
        ));

        if (null !== $this->runtimeLoader) {
            $environment->addRuntimeLoader($this->runtimeLoader);
        }

        foreach ($this->twig->getGlobals() as $name => $value) {
            $name = (string) $name;
            $environment->addGlobal($name, SecretName::matches($name) ? new RefusedVariable($name) : $this->allowedValue($value, $name));
        }

        // Date and number formats, timezone, component lexer: what the framework sets on the
        // application environment.
        if (null !== $this->configureEnvironment) {
            ($this->configureEnvironment)($environment);
        }

        return $environment;
    }

    /**
     * The functions of the application, read from its extensions: asking the environment for them
     * would initialize it, and it takes no new global from then on.
     *
     * @return array<string, \Closure>
     */
    private function functionsReadingTheShop(): array
    {
        $functions = [];

        foreach ($this->twig->getExtensions() as $extension) {
            foreach ($extension->getFunctions() as $function) {
                $callable = $function->getCallable();
                // A function served by a runtime cannot be called from here: refused, not left as it is.
                $functions[$function->getName()] = \is_callable($callable)
                    ? $callable(...)
                    : static fn (): never => throw new SecurityNotAllowedFunctionError(\sprintf('The function "%s" is not available in a message edited in the back office.', $function->getName()), $function->getName());
            }
        }

        return array_intersect_key($functions, array_flip(['config', 'loop', 'loopCount', 'path']));
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function withoutRefusedValues(array $context): array
    {
        foreach ($context as $name => $value) {
            $context[$name] = $this->allowedValue($value, (string) $name);
        }

        return $context;
    }

    private function allowedValue(mixed $value, string $name, int $depth = 0): mixed
    {
        if (\is_array($value)) {
            if (self::MAXIMUM_DEPTH === $depth) {
                return new RefusedVariable($name);
            }

            $allowedValues = [];

            foreach ($value as $key => $item) {
                $allowedValues[$key] = $this->allowedValue($item, $name.'.'.$key, $depth + 1);
            }

            return $allowedValues;
        }

        if (!\is_object($value) || $this->policy->isAllowedVariable($value)) {
            return $value;
        }

        return new RefusedVariable($name);
    }
}
