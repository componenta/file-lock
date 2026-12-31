<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use function preg_match;
use function rtrim;
use function str_replace;
use function str_starts_with;

/** @internal Windows basename policy, independent of the host filesystem. */
final class WindowsLockName
{
    /** Reject device namespaces and drive-relative paths before resolving a directory. */
    public static function validatePath(string $path): void
    {
        $normalized = str_replace('\\', '/', $path);
        if (str_starts_with($normalized, '//./')
            || str_starts_with($normalized, '//?/')
            || preg_match('~\A[A-Za-z]:(?!/)~', $normalized) === 1) {
            throw new \InvalidArgumentException('Unsupported Windows lock-file path.');
        }
    }

    public static function validate(string $name): void
    {
        // Win32 also reserves superscript digits 1, 2 and 3. Support
        // UTF-8 and the corresponding single-byte legacy code pages.
        if (preg_match('/[<>:"|?*\x00-\x1f]/', $name) !== 0
            || rtrim($name, '. ') !== $name
            || preg_match('/^(?:CON|PRN|AUX|NUL|(?:COM|LPT)(?:[1-9]|\xC2[\xB2\xB3\xB9]|[\xB2\xB3\xB9])|CONIN\$|CONOUT\$)(?:[ .]*\.|\z)/i', $name) !== 0) {
            throw new \InvalidArgumentException('Invalid Windows lock-file name.');
        }
    }
}
