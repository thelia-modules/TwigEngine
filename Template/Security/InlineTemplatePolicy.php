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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedPropertyError;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityNotAllowedTestError;
use Twig\Sandbox\SecurityPolicyInterface;

/**
 * Security policy for the template sources that do not come from a theme directory: an e-mail
 * subject or body edited in the back-office and stored in database, compiled by
 * TwigParser::renderString().
 *
 * A theme file is written by whoever deploys the shop, an e-mail message by whoever holds the
 * back-office permission on it, so the two do not get the same reach. A message writes text: it
 * gets the variables it was sent with, the conditions and loops of the language, and what
 * presents a date, a number, a text, a list, a translation, an address of the shop or an image,
 * and it reads the records of the shop through loops.
 *
 * Everything is allowed by name, and what is not listed is refused, including what a module
 * brings tomorrow. A project or a module extends the list with InlineTemplateAllowanceInterface.
 *
 * Twig asks the policy about the methods and the properties of an object, never about looping
 * over it: isAllowedVariable() is what InlineTemplateSandbox filters the variables with, and a
 * method declared to return a class that is not listed is refused, so that no such object
 * reaches a template in the first place.
 */
final class InlineTemplatePolicy implements SecurityPolicyInterface
{
    /**
     * Without extends, include, embed and use: the layout of a message is one of its settings,
     * and a file of the shop is not a part of a message. import and from reach the macros of the
     * message itself, the sandbox having no file to load. Without trans: it prints its variables
     * out of the sight of the sandbox. The filter of the same name does not.
     */
    private const ALLOWED_TAGS = [
        'apply', 'autoescape', 'block', 'do', 'for', 'from', 'if', 'import', 'macro', 'set', 'with',
        'trans_default_domain',
    ];

    private const ALLOWED_FILTERS = [
        // Text
        'capitalize', 'convert_encoding', 'default', 'e', 'escape', 'format', 'humanize', 'lower', 'nl2br', 'plural',
        'raw', 'replace', 'sanitize_html', 'singular', 'slug', 'spaceless', 'split', 'striptags', 'title', 'trim', 'u',
        'upper', 'url_encode',
        // Numbers and quantities
        'abs', 'format_*_number', 'format_currency', 'format_currency_number', 'format_decimal_number',
        'format_duration_number', 'format_exact_quantity', 'format_number', 'format_ordinal_number',
        'format_percent_number', 'format_quantity', 'format_scientific_number', 'format_spellout_number',
        'number_format', 'round',
        // Dates
        'date', 'date_modify', 'format_date', 'format_datetime', 'format_time',
        // Lists
        'batch', 'column', 'filter', 'find', 'first', 'format_list', 'join', 'json_encode', 'keys', 'last', 'length',
        'map', 'merge', 'reduce', 'reverse', 'shuffle', 'slice', 'sort',
        // Translations and names of the world
        'country_name', 'currency_name', 'currency_symbol', 'language_name', 'locale_name', 'timezone_name', 'trans',
        // Images
        'imagine_filter',
    ];

    private const ALLOWED_FUNCTIONS = [
        // Language: attribute() goes through the same checks as the dot
        'attribute', 'block', 'cycle', 'date', 'max', 'min', 'random', 'range',
        // Settings and records of the shop, as InlineShopExtension gives them
        'config', 'loop', 'loopCount',
        // Presentation
        'format_address', 'format_date', 'format_money', 'format_number', 'lang_direction',
        // Addresses and images of the shop
        'absolute_url', 'asset', 'media_url', 'path', 'thelia_url', 'url',
    ];

    private const ALLOWED_TESTS = [
        'defined', 'divisible by', 'empty', 'even', 'false', 'iterable', 'mapping', 'none', 'null', 'odd', 'same as',
        'sequence', 'true',
    ];

    /**
     * The shop data a message may be sent with, by model, with the lists each one opens on.
     *
     * Every relation of a model reads both ways: the title of a customer also leads to all the
     * customers who bear it. A model therefore only gives the lists named here, which are its
     * own lines, and the records it points at.
     */
    private const SHOP_MODELS = [
        'Thelia\\Model\\Address' => [],
        'Thelia\\Model\\Brand' => [],
        'Thelia\\Model\\Cart' => ['getcartitems'],
        'Thelia\\Model\\CartItem' => [],
        'Thelia\\Model\\Category' => [],
        'Thelia\\Model\\Content' => [],
        'Thelia\\Model\\Country' => [],
        'Thelia\\Model\\Coupon' => [],
        'Thelia\\Model\\Currency' => [],
        'Thelia\\Model\\Customer' => ['getaddresses', 'getorders'],
        'Thelia\\Model\\CustomerTitle' => [],
        'Thelia\\Model\\Folder' => [],
        'Thelia\\Model\\Lang' => [],
        'Thelia\\Model\\Newsletter' => [],
        'Thelia\\Model\\Order' => ['getordercoupons', 'getorderproducts', 'getorderreturns', 'getordershipments'],
        'Thelia\\Model\\OrderAddress' => [],
        'Thelia\\Model\\OrderCoupon' => [],
        'Thelia\\Model\\OrderProduct' => ['getorderproductattributecombinations', 'getorderproducttaxes'],
        'Thelia\\Model\\OrderProductAttributeCombination' => [],
        'Thelia\\Model\\OrderProductTax' => [],
        'Thelia\\Model\\OrderReturn' => ['getorderreturnlines'],
        'Thelia\\Model\\OrderReturnLine' => [],
        'Thelia\\Model\\OrderReturnReason' => [],
        'Thelia\\Model\\OrderReturnStatus' => [],
        'Thelia\\Model\\OrderShipment' => [],
        'Thelia\\Model\\OrderStatus' => [],
        'Thelia\\Model\\Product' => ['getproductsaleelementss'],
        'Thelia\\Model\\ProductSaleElements' => ['getproductprices'],
        'Thelia\\Model\\ProductPrice' => [],
        'Thelia\\Model\\Quote' => [],
        'Thelia\\Model\\State' => [],
        'Thelia\\Model\\Subscription' => [],
        'Thelia\\Model\\Supplier' => [],
        'Thelia\\Model\\SupplierOrder' => ['getsupplierorderlines'],
        'Thelia\\Model\\SupplierOrderLine' => [],
    ];

    /**
     * Objects that answer these methods and nothing else.
     */
    private const ALLOWED_METHODS = [
        'DateInterval' => ['format'],
        'DateTimeInterface' => ['format', 'getoffset', 'gettimestamp', 'gettimezone'],
        'DateTimeZone' => ['getname'],
        'Propel\\Runtime\\Collection\\Collection' => ['count', 'get', 'getfirst', 'getlast', 'isempty', 'offsetexists', 'offsetget'],
        'Symfony\\Component\\String\\AbstractString' => ['__tostring', 'length'],
        'Thelia\\Model\\Admin' => ['getemail', 'getfirstname', 'getid', 'getlastname', 'getlocale', 'getlogin', 'getusername'],
        'Thelia\\Model\\Module' => ['getchapo', 'getcode', 'getdescription', 'getid', 'getpostscriptum', 'gettitle'],
        'Twig\\Markup' => ['__tostring', 'count'],
        'UnitEnum' => [],
    ];

    /**
     * Objects whose properties are what they are made of.
     */
    private const CLASSES_WITH_READABLE_PROPERTIES = [
        'DateInterval',
        'Propel\\Runtime\\Collection\\Collection',
        'UnitEnum',
    ];

    private const READ_ACCESSOR_PREFIXES = ['get', 'is', 'has', 'can'];

    /**
     * Accessors that read a model by the name or the position of a column, whatever the column,
     * and what the shop pays its suppliers.
     */
    private const REFUSED_ACCESSORS = [
        'getbyname', 'getbyposition', 'getpurchaseprice', 'getunitcost', 'getvirtualcolumn', 'getvirtualcolumns',
    ];

    /** @var array{functions: list<string>, filters: list<string>, classes: list<class-string>}|null */
    private ?array $allowances = null;

    /**
     * @param iterable<InlineTemplateAllowanceInterface> $extensions what the project and the modules allow
     */
    public function __construct(
        #[AutowireIterator(InlineTemplateAllowanceInterface::TAG)]
        private readonly iterable $extensions = [],
    ) {
    }

    /**
     * @param array<string> $tags
     * @param array<string> $filters
     * @param array<string> $functions
     * @param array<string> $tests
     */
    public function checkSecurity($tags, $filters, $functions, array $tests = []): void
    {
        foreach ($tags as $tag) {
            if (!\in_array($tag, self::ALLOWED_TAGS, true)) {
                throw new SecurityNotAllowedTagError($this->refusal('tag', (string) $tag), (string) $tag);
            }
        }

        foreach ($filters as $filter) {
            if (!\in_array($filter, self::ALLOWED_FILTERS, true) && !\in_array($filter, $this->allowances()['filters'], true)) {
                throw new SecurityNotAllowedFilterError($this->refusal('filter', (string) $filter), (string) $filter);
            }
        }

        foreach ($functions as $function) {
            if (!\in_array($function, self::ALLOWED_FUNCTIONS, true) && !\in_array($function, $this->allowances()['functions'], true)) {
                throw new SecurityNotAllowedFunctionError($this->refusal('function', (string) $function), (string) $function);
            }
        }

        // Only the versions of Twig that have this error name the tests.
        foreach ($tests as $test) {
            if (!\in_array($test, self::ALLOWED_TESTS, true)) {
                throw new SecurityNotAllowedTestError($this->refusal('test', (string) $test), (string) $test);
            }
        }
    }

    public function checkMethodAllowed($obj, $method): void
    {
        if ($obj instanceof RefusedVariable) {
            throw new SecurityNotAllowedMethodError($obj->refusal()->getRawMessage(), RefusedVariable::class, (string) $method);
        }

        if (!$this->isMethodAllowed($obj, strtolower((string) $method))) {
            throw new SecurityNotAllowedMethodError(\sprintf('Reading "%s" is not allowed in a message edited in the back office.', $method), $obj::class, (string) $method);
        }
    }

    public function checkPropertyAllowed($obj, $property): void
    {
        if ($obj instanceof RefusedVariable) {
            throw $obj->refusal();
        }

        if (!$this->isPropertyAllowed($obj, (string) $property)) {
            throw new SecurityNotAllowedPropertyError(\sprintf('Reading "%s" is not allowed in a message edited in the back office.', $property), $obj::class, (string) $property);
        }
    }

    /**
     * Whether a message may hold this object at all, be it to read it, print it or loop over it.
     */
    public function isAllowedVariable(object $object): bool
    {
        return $this->isAllowedClass($object::class);
    }

    private function isMethodAllowed(object $object, string $methodName): bool
    {
        foreach (self::ALLOWED_METHODS as $class => $methodNames) {
            if ($object instanceof $class && \in_array($methodName, $methodNames, true)) {
                return true;
            }
        }

        if (!$this->isReadAccessor($methodName) || SecretName::matches($methodName) || \in_array($methodName, self::REFUSED_ACCESSORS, true)) {
            return false;
        }

        foreach (self::SHOP_MODELS as $class => $listAccessors) {
            if ($object instanceof $class) {
                return $this->returnsAllowedValue($object, $methodName)
                    && (\in_array($methodName, $listAccessors, true) || !$this->readsAReverseRelation($object, $methodName));
            }
        }

        return $this->isInstanceOfAny($object::class, $this->allowances()['classes'])
            && $this->returnsAllowedValue($object, $methodName);
    }

    private function isPropertyAllowed(object $object, string $property): bool
    {
        if (SecretName::matches($property)) {
            return false;
        }

        return $this->isInstanceOfAny($object::class, self::CLASSES_WITH_READABLE_PROPERTIES)
            || $this->isInstanceOfAny($object::class, $this->allowances()['classes']);
    }

    private function isAllowedClass(string $className): bool
    {
        return $this->isInstanceOfAny($className, array_keys(self::ALLOWED_METHODS))
            || $this->isInstanceOfAny($className, array_keys(self::SHOP_MODELS))
            || $this->isInstanceOfAny($className, $this->allowances()['classes']);
    }

    /**
     * @param array<string> $allowedClasses
     */
    private function isInstanceOfAny(string $className, array $allowedClasses): bool
    {
        foreach ($allowedClasses as $allowedClass) {
            if (is_a($className, $allowedClass, true)) {
                return true;
            }
        }

        return false;
    }

    private function isReadAccessor(string $methodName): bool
    {
        foreach (self::READ_ACCESSOR_PREFIXES as $prefix) {
            if (str_starts_with($methodName, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every class the method declares to return is one a message may hold.
     */
    private function returnsAllowedValue(object $object, string $methodName): bool
    {
        if (!method_exists($object, $methodName)) {
            return false;
        }

        $method = new \ReflectionMethod($object, $methodName);

        foreach ($this->namedTypes($method->getReturnType()) as $type) {
            $typeName = $type->getName();

            if ($type->isBuiltin() || \in_array($typeName, ['self', 'static'], true)) {
                continue;
            }

            if (!$this->isAllowedClass($typeName)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<\ReflectionNamedType>
     */
    private function namedTypes(?\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionNamedType) {
            return [$type];
        }

        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            return array_merge(...array_map($this->namedTypes(...), $type->getTypes()));
        }

        return [];
    }

    /**
     * The accessors Propel generates for the records that point at a model take the criteria to
     * select them with; the ones that read a column or the record the model points at do not.
     */
    private function readsAReverseRelation(object $object, string $methodName): bool
    {
        foreach ((new \ReflectionMethod($object, $methodName))->getParameters() as $parameter) {
            if ('criteria' === $parameter->getName()) {
                return true;
            }

            foreach ($this->namedTypes($parameter->getType()) as $type) {
                if (Criteria::class === $type->getName()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{functions: list<string>, filters: list<string>, classes: list<class-string>}
     */
    private function allowances(): array
    {
        if (null !== $this->allowances) {
            return $this->allowances;
        }

        $allowances = ['functions' => [], 'filters' => [], 'classes' => []];

        foreach ($this->extensions as $extension) {
            foreach ($extension->getAllowedFunctions() as $function) {
                $allowances['functions'][] = $function;
            }

            foreach ($extension->getAllowedFilters() as $filter) {
                $allowances['filters'][] = $filter;
            }

            foreach ($extension->getAllowedClasses() as $class) {
                $allowances['classes'][] = $class;
            }
        }

        return $this->allowances = $allowances;
    }

    private function refusal(string $kind, string $name): string
    {
        return \sprintf('The %s "%s" is not allowed in a message edited in the back office.', $kind, $name);
    }
}
