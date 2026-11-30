<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

/** Mode of a whole-file lock. Waiting policy is a separate concern. */
enum LockMode
{
    case Shared;
    case Exclusive;
}
