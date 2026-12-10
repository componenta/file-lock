<?php

declare(strict_types=1);

namespace Componenta\FileLock\Tests;

require_once __DIR__ . '/Check.php';

/** Bounded child-process harness. File barriers also work on Windows. */
final class Child
{
    /** @var resource|null */
    private $process;
    private readonly string $stdout;
    private readonly string $stderr;

    /** @param list<string> $arguments
     * @param list<string> $phpOptions
     */
    public function __construct(string $directory, array $arguments, array $phpOptions = [], ?string $worker = null)
    {
        $base = $directory . '/child-' . bin2hex(random_bytes(8));
        $this->stdout = $base . '.out';
        $this->stderr = $base . '.err';
        $this->process = proc_open(
            [PHP_BINARY, ...$phpOptions, ($worker ?? dirname(__DIR__) . '/worker.php'), ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['file', $this->stdout, 'w'], 2 => ['file', $this->stderr, 'w']],
            $pipes,
            options: ['bypass_shell' => true],
        );
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Cannot start PHP child.');
        }
        fclose($pipes[0]);
    }

    public function ready(string $marker): void
    {
        $this->poll(function () use ($marker): bool {
            clearstatcache(true, $marker);
            if (is_file($marker)) {
                return true;
            }
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                throw new \RuntimeException('Child exited before barrier: ' . $this->output());
            }
            return false;
        });
    }

    public function wait(bool $success = true, string $expectedOutput = ''): void
    {
        if (!is_resource($this->process)) {
            throw new \LogicException('Child already closed.');
        }
        $status = null;
        $this->poll(function () use (&$status): bool {
            $status = proc_get_status($this->process);
            return !$status['running'];
        });
        $process = $this->process;
        $this->process = null;
        $code = proc_close($process);
        if ($success) {
            if ($code !== 0 && ($status['exitcode'] ?? -1) !== 0) {
                throw new \RuntimeException('Child failed: ' . $this->output());
            }
            $stderr = file_get_contents($this->stderr);
            if ($stderr !== '') {
                throw new \RuntimeException('Child produced unexpected diagnostics: ' . $this->output());
            }
            // Compare the actual child output, including empty output, in
            // both the portable runner and PHPUnit/Pest.
            Check::same($expectedOutput, file_get_contents($this->stdout));
        }
    }

    public function kill(): void
    {
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running'] && !proc_terminate($this->process, 9)) {
                throw new \RuntimeException('Cannot terminate child.');
            }
            $this->wait(false);
        }
    }

    private function poll(\Closure $finished): void
    {
        $started = hrtime(true);
        while (!$finished()) {
            if (hrtime(true) - $started > 15_000_000_000) {
                throw new \RuntimeException('Child barrier timed out: ' . $this->output());
            }
            usleep(1000);
        }
    }

    private function output(): string
    {
        return (string) file_get_contents($this->stdout) . "\n" . (string) file_get_contents($this->stderr);
    }

    public function __destruct()
    {
        try {
            $this->kill();
        } catch (\Throwable) {
        }
    }
}
