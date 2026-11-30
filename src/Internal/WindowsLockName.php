<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

/** @internal Windows basename policy, independent of the host filesystem. */
final class WindowsLockName
{
    public static function validate(string $name): void
    {
        // Win32 also reserves superscript digits 1, 2 and 3. Support
        // UTF-8 and the corresponding single-byte legacy code pages.
        if (preg_match('/[<>:"|?*\x00-\x1f]/', $name) !== 0
            || rtrim($name, '. ') !== $name
            || preg_match('/^(?:CON|PRN|AUX|NUL|(?:COM|LPT)(?:[1-9]|\xC2[\xB2\xB3\xB9]|[\xB2\xB3\xB9])|CONIN\$|CONOUT\$)(?:\.|$)/i', $name) !== 0) {
            throw new \InvalidArgumentException('Invalid Windows lock-file name.');
        }
    }
}
