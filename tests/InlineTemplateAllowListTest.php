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

namespace TwigEngine\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityError;
use Twig\TwigFilter;
use Twig\TwigFunction;
use TwigEngine\Template\Security\InlineTemplateAllowanceInterface;
use TwigEngine\Template\Security\InlineTemplatePolicy;
use TwigEngine\Template\Security\InlineTemplateSandbox;

/**
 * A message edited in the back office uses what the policy lists and nothing else: neither the
 * functions, filters and tags a module brings, nor the objects of the application, nor the
 * protected settings of the shop.
 */
class InlineTemplateAllowListTest extends TestCase
{
    #[DataProvider('whatAMessageUses')]
    public function testWhatAMessageUsesIsAllowed(string $expected, string $source): void
    {
        $this->assertSame($expected, $this->sandbox()->render($source, [
            'order_ref' => 'ORD1',
            'summary' => [['label' => 'Total', 'value' => 10], ['label' => 'Tax', 'value' => 2]],
            'sent_at' => new \DateTimeImmutable('2026-12-30 10:00:00'),
        ]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function whatAMessageUses(): iterable
    {
        yield 'a variable' => ['ORD1', '{{ order_ref }}'];
        yield 'a setting of the shop' => ['Thelia shop', '{{ config("store_name") }}'];
        yield 'the address of a shop that never saved it' => ['the value of store_city', '{{ config("store_city") }}'];
        yield 'a setting the shop does not store, named after a secret' => ['none', '{{ config("shop\'s missing key", "none") }}'];
        yield 'a condition and a loop' => ['Total: 10, Tax: 2', '{% if summary %}{% for line in summary %}{{ line.label }}: {{ line.value }}{% if not loop.last %}, {% endif %}{% endfor %}{% endif %}'];
        yield 'a date' => ['30/12/2026', '{{ sent_at|date("d/m/Y") }}'];
        yield 'an object that is a date' => ['2026', '{{ sent_at.format("Y") }}'];
        yield 'a list' => ['12', '{{ summary|map(line => line.value)|reduce((total, value) => total + value, 0) }}'];
        yield 'a text' => ['ord1 none', '{{ order_ref|lower }} {{ missing|default("none") }}'];
        yield 'a macro of the message' => ['<b>ORD1</b>', '{% macro strong(text) %}<b>{{ text }}</b>{% endmacro %}{% import _self as macros %}{{ macros.strong(order_ref) }}'];
        yield 'a tag that sets a variable' => ['ORD1!', '{% set line = order_ref ~ "!" %}{{ line }}'];
    }

    #[DataProvider('whatIsNotListed')]
    public function testWhatIsNotListedIsRefused(string $source): void
    {
        $this->expectException(SecurityError::class);
        $this->expectExceptionMessageMatches('/is not allowed in a message edited in the back office/');

        $this->sandbox()->render($source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whatIsNotListed(): iterable
    {
        yield 'a function a module brings' => ['{{ brought_by_a_module() }}'];
        yield 'a filter a module brings' => ['{{ "text"|brought_by_a_module }}'];
        yield 'a function of the language that leaves the message' => ['{{ constant("PHP_VERSION") }}'];
        yield 'a function that loads a file' => ['{{ include("layout.html.twig") }}'];
        yield 'a tag that loads a file' => ['{% include "layout.html.twig" %}'];
        yield 'a layout' => ['{% extends "layout.html.twig" %}'];
    }

    #[DataProvider('usesOfAnApplicationObject')]
    public function testAnObjectOfTheApplicationIsRefusedHoweverItIsUsed(string $source): void
    {
        $this->expectException(SecurityError::class);
        $this->expectExceptionMessageMatches('/The variable "(app|page\.items|a_global)" is not available/');

        $this->sandbox()->render($source, self::applicationObjects());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function usesOfAnApplicationObject(): iterable
    {
        yield 'read' => ['{{ app.name }}'];
        yield 'read as an array' => ['{{ app["name"] }}'];
        yield 'printed' => ['{{ app }}'];
        yield 'looped over' => ['{% for item in app %}{{ item }}{% endfor %}'];
        yield 'joined' => ['{{ app|join }}'];
        yield 'counted' => ['{{ app|length }}'];
        yield 'held by an array' => ['{% for item in page.items %}{{ item }}{% endfor %}'];
        yield 'a global of the application' => ['{% for item in a_global %}{{ item }}{% endfor %}'];
        yield 'a global read from a macro' => ['{% macro read() %}{{ a_global|join }}{% endmacro %}{{ _self.read() }}'];
    }

    public function testAMessageThatLeavesTheApplicationObjectsAloneRenders(): void
    {
        $this->assertSame('ORD1', $this->sandbox()->render('{{ order_ref }}', ['order_ref' => 'ORD1'] + self::applicationObjects()));
    }

    #[DataProvider('protectedSettings')]
    public function testAProtectedSettingIsRefused(string $key): void
    {
        $this->expectException(SecurityError::class);
        $this->expectExceptionMessage(\sprintf('The setting "%s" is protected', $key));

        $this->sandbox()->render('{{ config(key) }}', ['key' => $key]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedSettings(): iterable
    {
        yield 'marked as protected' => ['protected_setting'];
        yield 'named after a secret' => ['form.secret'];
        yield 'named after a password' => ['smtp.password'];
    }

    public function testANameTheShopStoresNoSettingUnderReadsAsItsDefault(): void
    {
        $this->assertSame('none', $this->sandbox()->render('{{ config("not_a_setting", "none") }}'));
    }

    public function testALoopGivesTheValuesOfItsRows(): void
    {
        $this->assertSame(
            'Fish, bank: Lilas 2026',
            $this->sandbox()->render('{% for row in loop("name", "bank_information") %}{{ row.TITLE }}, {{ row.KEY }}: {{ row.VALUE }} {{ row.SENT_AT|date("Y") }}{% endfor %}')
        );
    }

    public function testALoopEmptiesACredentialAndAPlaceOnTheServer(): void
    {
        $this->assertSame('[] [] 1', $this->sandbox()->render(
            '{% set rows = loop("name", "image") %}{% for row in rows %}[{{ row.ACCESS_TOKEN }}] [{{ row.ORIGINAL_IMAGE_PATH }}]{% endfor %} {{ rows|length }}'
        ));
    }

    #[DataProvider('whatALoopKeeps')]
    public function testALoopKeepsWhatIsNotForAMessage(string $source): void
    {
        $this->expectException(SecurityError::class);

        $this->sandbox()->render($source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whatALoopKeeps(): iterable
    {
        yield 'an object of the application, read' => ['{% for row in loop("name", "bank_information") %}{{ row.REQUEST.name }}{% endfor %}'];
        yield 'an object of the application, looped over' => ['{% for row in loop("name", "bank_information") %}{% for item in row.REQUEST %}{{ item }}{% endfor %}{% endfor %}'];
        yield 'a protected setting' => ['{% for row in loop("name", "config") %}{{ row.NAME }}{% endfor %}'];
        yield 'any table' => ['{% for row in loop("name", "generic") %}row{% endfor %}'];
        yield 'any table, spelled another way' => ['{% for row in loop("name", "Generic") %}row{% endfor %}'];
        yield 'the settings of a module' => ['{% for row in loop("name", "module_config") %}row{% endfor %}'];
        yield 'the rights of the visitor' => ['{% for row in loop("name", "auth") %}row{% endfor %}'];
        yield 'a remote address, counted' => ['{{ loopCount("feed") }}'];
    }

    public function testTheTranslationTagIsRefused(): void
    {
        $this->expectException(SecurityError::class);
        $this->expectExceptionMessageMatches('/tag "trans" is not allowed/');

        (new InlineTemplatePolicy([]))->checkSecurity(['trans'], [], []);
    }

    public function testEveryRefusalOfASourceIsListedWithoutRenderingIt(): void
    {
        $refusals = $this->sandbox()->refusalsOf('{% if order_ref %}{% include "layout.html.twig" %}{% endif %}{{ brought_by_a_module() }}{{ "text"|brought_by_a_module|upper }}');

        $this->assertCount(3, $refusals);
        $this->assertStringContainsString('tag "include"', $refusals[0]);
        $this->assertStringContainsString('filter "brought_by_a_module"', $refusals[1]);
        $this->assertStringContainsString('function "brought_by_a_module"', $refusals[2]);
    }

    public function testASourceThatDoesNotCompileIsListedAndTheNextOneIsNot(): void
    {
        $sandbox = $this->sandbox();

        $this->assertCount(1, $sandbox->refusalsOf('{{ order_ref '));
        $this->assertSame([], $sandbox->refusalsOf('{{ order_ref|upper }}'));
    }

    public function testARefusalIsLoggedWithWhatToChange(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level.' '.$message;
            }
        };

        try {
            $this->sandbox(logger: $logger)->render('{{ brought_by_a_module() }}');
            $this->fail('The message should have been refused.');
        } catch (SecurityError) {
        }

        $this->assertCount(1, $logger->lines);
        $this->assertStringStartsWith('error ', $logger->lines[0]);
        $this->assertStringContainsString('brought_by_a_module', $logger->lines[0]);
    }

    public function testAProjectAllowsItsOwnFunctionFilterAndClass(): void
    {
        $this->assertSame('module TEXT 12 rue des Lilas', $this->sandbox([new AllowListTestAllowance()])->render(
            '{{ brought_by_a_module() }} {{ "text"|brought_by_a_module }} {{ address.street }}',
            ['address' => new AllowListTestAddress()]
        ));
    }

    public function testAnAllowanceIsFoundByItsInterface(): void
    {
        $container = new ContainerBuilder();

        foreach ([AllowListTestAllowance::class, InlineTemplatePolicy::class] as $class) {
            $container->register($class)->setAutowired(true)->setAutoconfigured(true);
        }

        $container->getDefinition(InlineTemplatePolicy::class)->setPublic(true);
        $container->registerForAutoconfiguration(InlineTemplateAllowanceInterface::class)->addTag(InlineTemplateAllowanceInterface::TAG);
        $container->compile();

        $container->get(InlineTemplatePolicy::class)->checkSecurity([], [], ['brought_by_a_module']);
        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function applicationObjects(): array
    {
        $application = new \ArrayObject(['name' => 'application']);

        return ['app' => $application, 'page' => ['items' => $application]];
    }

    /**
     * @param list<InlineTemplateAllowanceInterface> $allowances
     */
    private function sandbox(array $allowances = [], ?AbstractLogger $logger = null): InlineTemplateSandbox
    {
        $twig = new Environment(new ArrayLoader(['layout.html.twig' => 'layout']), ['cache' => false]);
        $twig->addGlobal('a_global', new \ArrayObject(['name' => 'application']));
        $twig->addExtension(new class extends AbstractExtension {
            public function getFunctions(): array
            {
                return [
                    new TwigFunction('config', static fn (string $key, mixed $default = null): string => 'store_name' === $key ? 'Thelia shop' : 'the value of '.$key),
                    new TwigFunction('loop', static fn (string $name, string $type, array $params = []): array => match ($type) {
                        'config' => [['NAME' => 'protected_setting', 'VALUE' => 'value']],
                        'image' => [['ORIGINAL_IMAGE_PATH' => 'path', 'ACCESS_TOKEN' => 'value']],
                        default => [[
                            'TITLE' => 'Fish', 'KEY' => 'bank', 'VALUE' => 'Lilas', 'SENT_AT' => new \DateTimeImmutable('2026-12-30'),
                            'REQUEST' => new \ArrayObject(['name' => 'request']),
                        ]],
                    }),
                    new TwigFunction('loopCount', static fn (string $type, array $params = []): int => 1),
                    new TwigFunction('brought_by_a_module', static fn (): string => 'module'),
                ];
            }

            public function getFilters(): array
            {
                return [new TwigFilter('brought_by_a_module', strtoupper(...))];
            }
        });

        return new InlineTemplateSandbox(
            $twig,
            new InlineTemplatePolicy($allowances),
            logger: $logger,
            isProtectedSetting: static fn (string $key): ?bool => ['store_name' => false, 'store_city' => true, 'protected_setting' => true, 'form.secret' => false, 'smtp.password' => false][$key] ?? null,
        );
    }
}

class AllowListTestAddress
{
    public function getStreet(): string
    {
        return '12 rue des Lilas';
    }
}

class AllowListTestAllowance implements InlineTemplateAllowanceInterface
{
    public function getAllowedFunctions(): iterable
    {
        return ['brought_by_a_module'];
    }

    public function getAllowedFilters(): iterable
    {
        return ['brought_by_a_module'];
    }

    public function getAllowedClasses(): iterable
    {
        return [AllowListTestAddress::class];
    }
}
