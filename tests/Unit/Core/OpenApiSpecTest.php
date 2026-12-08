<?php

declare(strict_types=1);

namespace TPT\Tests\Unit\Core;

use Core\Application;
use Core\OpenAPIDocumentationGenerator;
use PHPUnit\Framework\TestCase;

/** The checked-in API description (docs/api/openapi.json) matches the registered routes. */
final class OpenApiSpecTest extends TestCase
{
    private function generated(): array
    {
        $generator = new OpenAPIDocumentationGenerator();
        return $generator->generateDocumentation([], (new Application())->getRouter()->getRoutes());
    }

    public function testEveryRegisteredRouteAppearsInTheSpec(): void
    {
        $spec = $this->generated();

        self::assertStringStartsWith('3.', $spec['openapi']);
        self::assertArrayHasKey('/api/auth/login', $spec['paths']);
        self::assertArrayHasKey('post', $spec['paths']['/api/auth/login']);
        self::assertArrayHasKey('/api/health', $spec['paths']);
    }

    public function testTheCheckedInFileListsTheSamePaths(): void
    {
        $file = ROOT_PATH . '/docs/api/openapi.json';
        self::assertFileExists($file, 'Run: php bin/tpt openapi');

        $checkedIn = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $generated = $this->generated();

        self::assertSame(array_keys($generated['paths']), array_keys($checkedIn['paths']),
            'docs/api/openapi.json is out of date. Run: php bin/tpt openapi');
    }
}
