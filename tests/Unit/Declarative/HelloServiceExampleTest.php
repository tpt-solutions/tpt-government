<?php

declare(strict_types=1);

namespace TPT\Tests\Unit\Declarative;

use PHPUnit\Framework\TestCase;

/** The hello-service example runs without a database and shows the workflow rules. */
final class HelloServiceExampleTest extends TestCase
{
    public function testTheExampleWalksTheWorkflowAndRefusesAnIllegalMove(): void
    {
        $script = ROOT_PATH . '/examples/hello-service/run.php';
        $output = [];
        $exit = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $exit);
        $text = implode("\n", $output);

        self::assertSame(0, $exit, $text);
        self::assertStringContainsString("starts in 'received'", $text);
        self::assertStringContainsString("Moved to 'answered'. Email: HELLO-1 has an answer", $text);
        self::assertStringContainsString("Refused: 'answered' cannot move to 'withdrawn'", $text);
        self::assertStringContainsString("Final state: answered", $text);
    }

    public function testTheExampleDefinitionIsValid(): void
    {
        $definition = \Core\Declarative\ServiceDefinition::fromFile(ROOT_PATH . '/examples/hello-service/service.json');
        self::assertSame('received', $definition->initialState());
        self::assertTrue($definition->allows('received', 'answered'));
    }
}
