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

/**
 * Tells the names under which a value is a credential: a password, a token, a key.
 *
 * A name that only looks like one is refused too. That costs a message a word, the other way
 * round costs the shop a secret.
 *
 * @internal
 */
final class SecretName
{
    /**
     * Looked for in the name in lower case and without its separators.
     */
    private const PATTERN = '/passw|motdepasse|passphrase|passcode|pwd|secret|token|credential|authorization|signature|hmac|certificate|recoverycode|dsn|databaseurl|salt|serial$|algo$|apikey|privatekey/';

    /**
     * The name of a setting, a variable or an accessor.
     */
    public static function matches(string $name): bool
    {
        return self::matchesColumn($name) || str_ends_with(strtolower($name), 'key');
    }

    /**
     * The name of a column of a loop, where a key alone is the name of a value.
     */
    public static function matchesColumn(string $name): bool
    {
        return 1 === preg_match(self::PATTERN, preg_replace('/[^a-z0-9]/', '', strtolower($name)) ?? '');
    }
}
