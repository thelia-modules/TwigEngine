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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * What a project or a module adds to the list InlineTemplatePolicy allows in the messages edited
 * in the back office. Implementing it is enough: the service is found by its interface.
 *
 * Whoever may edit a message may then call what is listed here, with any argument.
 */
#[AutoconfigureTag(self::TAG)]
interface InlineTemplateAllowanceInterface
{
    public const TAG = 'twig_engine.inline_template_allowance';

    /**
     * @return iterable<string> names of Twig functions
     */
    public function getAllowedFunctions(): iterable;

    /**
     * @return iterable<string> names of Twig filters
     */
    public function getAllowedFilters(): iterable;

    /**
     * @return iterable<class-string> classes whose public properties and read accessors (get, is, has, can) answer
     */
    public function getAllowedClasses(): iterable;
}
