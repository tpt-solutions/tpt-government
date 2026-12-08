<?php
/**
 * Unit tests for Core\Scaffold\ModuleScaffolder (bin/tpt make:module).
 */

namespace TPT\Tests\Unit\Scaffold;

use Core\Scaffold\ModuleScaffolder;
use PHPUnit\Framework\TestCase;

class ModuleScaffolderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/tpt-scaffold-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testGeneratesAModuleAndTestThatParse(): void
    {
        $files = (new ModuleScaffolder($this->root))->make('ParkingPermits');

        $this->assertSame([
            'src/php/modules/ParkingPermits/ParkingPermitsModule.php',
            'tests/Unit/Modules/ParkingPermitsModuleTest.php',
        ], $files);
        foreach ($files as $file) {
            $this->assertFileExists($this->root . '/' . $file);
            exec('php -l ' . escapeshellarg($this->root . '/' . $file) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
        }
    }

    public function testGeneratedModuleIsExperimentalAndLoads(): void
    {
        (new ModuleScaffolder($this->root))->make('ScaffoldProbe');
        require_once $this->root . '/src/php/modules/ScaffoldProbe/ScaffoldProbeModule.php';

        $class = 'Modules\ScaffoldProbe\ScaffoldProbeModule';
        $this->assertTrue(class_exists($class));
        $module = new $class([]);
        $this->assertSame('experimental', $module->getMetadata()['status']);
    }

    public function testNeverOverwritesAnExistingFile(): void
    {
        $scaffolder = new ModuleScaffolder($this->root);
        $scaffolder->make('Existing');

        $this->expectException(\RuntimeException::class);
        $scaffolder->make('Existing');
    }

    public function testRejectsBadNames(): void
    {
        $scaffolder = new ModuleScaffolder($this->root);
        foreach (['lower', 'Has Space', '../evil', 'A', '1Start'] as $bad) {
            try {
                $scaffolder->make($bad);
                $this->fail("'{$bad}' should be refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('CamelCase', $e->getMessage());
            }
        }
        $this->assertDirectoryDoesNotExist($this->root . '/src');
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
