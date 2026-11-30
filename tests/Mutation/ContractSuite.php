<?php

declare(strict_types=1);

namespace Componenta\FileLock\Tests\Mutation;

use PHPUnit\Framework\TestCase;

/** Coverage baseline for the AST mutation generator; same contracts as Pest. */
final class ContractSuite extends TestCase
{
    public function testContracts(): void
    {
        $cases = require dirname(__DIR__) . '/cases.php';
        self::assertNotEmpty($cases);
        foreach ($cases as $case) {
            $case();
        }
    }
}
