<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal {
    // Fault injection at the native flock boundary; other calls use the kernel.
    function flock(mixed $stream, int $operation, mixed &$wouldBlock = null): bool
    {
        if ($operation === LOCK_UN && ($GLOBALS['failUnlock'] ?? false)) {
            return false;
        }
        if (($GLOBALS['failAcquire'] ?? false) && $operation !== LOCK_UN) {
            $wouldBlock = 0;
            return false;
        }
        $result = \flock($stream, $operation, $wouldBlock);
        if ($result && $operation !== LOCK_UN && ($GLOBALS['replaceOnAcquire'] ?? false)) {
            // In the private fixture only: force post-acquisition identity failure.
            rename($GLOBALS['replacePath'], $GLOBALS['replacePath'] . '.old');
            file_put_contents($GLOBALS['replacePath'], 'replacement');
        }
        return $result;
    }
}

namespace Componenta\Stdlib {
    if ($argv[2] === 'directory') {
        function realpath(string $path): never
        {
            throw new \RuntimeException('Directory lookup failed.');
        }
    }
    if ($argv[2] === 'pid') {
        function getmypid(): false
        {
            return false;
        }
    }
}

namespace {
    use Componenta\Stdlib\FileLockManager;
    use Componenta\Lock\IndeterminateLockException;
    use Componenta\Lock\LockException;
    use Componenta\Stdlib\Exception\FileLockCleanupException;
    use Componenta\Stdlib\Exception\FileLockFailureException;

    require dirname(__DIR__) . '/bootstrap.php';
    if (getenv('COMPONENTA_FILE_LOCK_COVERAGE_DIR') !== false) {
        require dirname(__DIR__) . '/Support/CollectCoverage.php';
    }
    if ($argv[2] === 'directory') {
        try {
            new FileLockManager($argv[1]);
        } catch (LockException $error) {
            if ($error::class !== LockException::class || $error->getPrevious()?->getMessage() !== 'Directory lookup failed.') {
                throw new RuntimeException('Lost directory lookup failure.', previous: $error);
            }
            echo 'directory failure';
            exit(0);
        }
        throw new RuntimeException('Unexpected success resolving the directory.');
    }
    $manager = new FileLockManager($argv[1]);
    if ($argv[2] === 'pid') {
        try {
            $manager->tryAcquire('fault');
        } catch (LockException $error) {
            if ($error::class !== LockException::class || !$error->getPrevious() instanceof LockException
                || $error->getPrevious()->getMessage() !== 'Cannot identify the current process.') {
                throw new RuntimeException('Lost process lookup failure.', previous: $error);
            }
            echo 'process failure';
            exit(0);
        }
        throw new RuntimeException('Unexpected acquisition without a process ID.');
    }
    if ($argv[2] === 'acquire') {
        $GLOBALS['failAcquire'] = true;
        try {
            $manager->tryAcquire('fault');
        } catch (LockException $error) {
            if ($error instanceof IndeterminateLockException || !$error->getPrevious() instanceof FileLockFailureException) {
                throw new RuntimeException('Wrong acquisition error mapping.', previous: $error);
            }
            echo 'acquisition failure';
            exit(0);
        }
        throw new RuntimeException('Native error was not propagated.');
    }
    if ($argv[2] === 'cleanup') {
        $GLOBALS['replacePath'] = $argv[1] . DIRECTORY_SEPARATOR . 'componenta-lock-v1-' . hash('sha256', 'fault') . '.lock';
        $GLOBALS['replaceOnAcquire'] = true;
        $GLOBALS['failUnlock'] = true;
        try {
            $manager->tryAcquire('fault');
        } catch (LockException $error) {
            if ($error::class !== IndeterminateLockException::class || !$error->getPrevious() instanceof FileLockCleanupException) {
                throw new RuntimeException('Expected an indeterminate acquisition with the original composite native failure.', previous: $error);
            }
            echo 'indeterminate acquisition';
            exit(0);
        }
        throw new RuntimeException('Expected an indeterminate acquisition, but no error was raised.');
    }
    $handle = $manager->tryAcquire('fault');
    if ($handle === null) {
        throw new RuntimeException('Fixture acquisition failed.');
    }
    $GLOBALS['failUnlock'] = true;
    foreach ([$handle->release(...), $handle->isHeld(...), $handle->release(...)] as $operation) {
        try {
            $operation();
        } catch (IndeterminateLockException $error) {
            if (!$error->getPrevious() instanceof FileLockFailureException) {
                throw new RuntimeException('Lost native failure.', previous: $error);
            }
            continue;
        }
        throw new RuntimeException('Unconfirmed release was reported as definite.');
    }
    $GLOBALS['failUnlock'] = false;
    $next = $manager->tryAcquire('fault');
    if ($next === null || !$next->release()) {
        throw new RuntimeException('Native descriptor was not closed.');
    }
    echo 'indeterminate release';
}
