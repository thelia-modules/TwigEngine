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

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Model\ConfigQuery;
use Twig\Extension\AbstractExtension;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\TwigFunction;
use TwigEngine\Extension\URLExtension;

/**
 * The functions that read the shop, as an inline template gets them:
 *  - config() without the protected settings, the secret ones, nor what is not a setting;
 *  - loop() and loopCount() without the loops that read something else than the shop, and rows
 *    made of the values InlineTemplateSandbox lets a variable hold;
 *  - path() without the parameters of the current request.
 *
 * Registered on the sandboxed environment alone, after the extensions theme files read these
 * functions from, which it takes the place of. It is not a service: tagged as an extension of
 * the application environment, it would restrict the themes too.
 *
 * @internal
 */
#[Exclude]
final class InlineShopExtension extends AbstractExtension
{
    /**
     * Loops that read any table, the settings of the modules, the rights of the visitor, a remote
     * address, the files of the server or the tools of the back office. Every other loop is allowed,
     * those of the modules included: what their rows hold is filtered.
     */
    private const REFUSED_LOOPS = [
        'archiver', 'auth', 'export', 'export-category', 'feed', 'generic', 'hook', 'import', 'import-category',
        'module-config', 'module-hook', 'profile', 'resource', 'serializer', 'template',
    ];

    /**
     * The identity of the shop, written on its invoices. Some of them are marked as protected on
     * shops that never saved them in the back office: a setting is, unless its creation says otherwise.
     */
    private const PUBLIC_SETTINGS = [
        'store_address1', 'store_address2', 'store_address3', 'store_ape_code', 'store_business_id', 'store_city',
        'store_country', 'store_description', 'store_email', 'store_eori', 'store_fax', 'store_legal_mentions',
        'store_name', 'store_phone', 'store_registration_exempt', 'store_siret', 'store_vat_exempt',
        'store_vat_intracom', 'store_zipcode',
    ];

    private const CONFIG_LOOP = 'config';

    /**
     * The link of the message that confirms a new account is made of it, in the themes too.
     */
    private const CONFIRMATION_COLUMN = 'CONFIRMATION_TOKEN';

    /** @var \Closure(string): ?bool */
    private readonly \Closure $isProtected;

    /**
     * @param array<string, \Closure>        $functions    the functions of the application, by name
     * @param \Closure(mixed, string): mixed $allowedValue what a message may hold of a value, given its name
     * @param \Closure(string): ?bool|null   $isProtected  whether a stored setting is protected, null when the shop has no such setting
     */
    public function __construct(
        private readonly array $functions,
        private readonly \Closure $allowedValue,
        ?\Closure $isProtected = null,
    ) {
        $this->isProtected = $isProtected ?? self::isProtectedInDatabase(...);
    }

    public function getFunctions(): array
    {
        $functions = [
            'config' => $this->config(...),
            'loop' => $this->loop(...),
            'loopCount' => $this->loopCount(...),
        ];

        $path = $this->functions['path'] ?? null;
        $urlExtension = null === $path ? null : (new \ReflectionFunction($path))->getClosureThis();

        if ($urlExtension instanceof URLExtension) {
            $functions['path'] = $urlExtension->pathWithoutRequest(...);
        }

        return array_map(
            static fn (string $name, \Closure $function): TwigFunction => new TwigFunction($name, $function),
            array_keys(array_intersect_key($functions, $this->functions)),
            array_values(array_intersect_key($functions, $this->functions)),
        );
    }

    public function config(string $key, mixed $default = null): mixed
    {
        // The name of a setting is also looked up in the environment of the process. A name the
        // shop stores no setting under would only ever read that environment.
        return $this->isReadableSetting($key) ? ($this->functions['config'])($key, $default) : $default;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<int, array<string, mixed>>
     */
    public function loop(string $name, string $type, array $params = []): array
    {
        $loopType = $this->allowedLoopType($type);
        $rows = [];

        foreach (($this->functions['loop'])($name, $type, $params) as $position => $row) {
            if (self::CONFIG_LOOP === $loopType) {
                $this->isReadableSetting((string) ($row['NAME'] ?? ''));
            }

            foreach ($row as $column => $value) {
                // Emptied and not refused: the filters that take the rows as a whole keep working.
                $rows[$position][$column] = $this->isRefusedColumn((string) $column)
                    ? null
                    : ($this->allowedValue)($value, $name.'.'.$column);
            }

            $rows[$position] ??= [];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function loopCount(string $type, array $params = []): int
    {
        $this->allowedLoopType($type);

        return ($this->functions['loopCount'])($type, $params);
    }

    /**
     * The type in the form the registry of the loops knows it by.
     */
    private function allowedLoopType(string $type): string
    {
        $loopType = str_replace('_', '-', strtolower($type));

        if (\in_array($loopType, self::REFUSED_LOOPS, true)) {
            throw new SecurityNotAllowedFunctionError(\sprintf('The loop "%s" is not allowed in a message edited in the back office.', $type), 'loop');
        }

        return $loopType;
    }

    /**
     * A credential, or where a file is on the server.
     */
    private function isRefusedColumn(string $column): bool
    {
        return self::CONFIRMATION_COLUMN !== $column
            && (SecretName::matchesColumn($column) || 1 === preg_match('/(^|_)PATH(_|$)/i', $column));
    }

    /**
     * Whether the shop stores the setting.
     *
     * @throws SecurityNotAllowedFunctionError when it is protected
     */
    private function isReadableSetting(string $key): bool
    {
        $isProtected = ($this->isProtected)($key);

        // Nothing to protect, whatever its name: the message gets its default value.
        if (null === $isProtected) {
            return false;
        }

        if (($isProtected || SecretName::matches($key)) && !\in_array($key, self::PUBLIC_SETTINGS, true)) {
            throw new SecurityNotAllowedFunctionError(\sprintf('The setting "%s" is protected: it cannot be read from a message edited in the back office.', $key), 'config');
        }

        return true;
    }

    private static function isProtectedInDatabase(string $key): ?bool
    {
        $config = ConfigQuery::create()->findOneByName($key);

        // The database compares names without their case, the environment does not.
        if (null === $config || $config->getName() !== $key) {
            return null;
        }

        // The list of the secret settings exists since Thelia 3.5.
        return (bool) $config->getSecured()
            || (method_exists(ConfigQuery::class, 'isSecretName') && ConfigQuery::isSecretName($key));
    }
}
