<?php
/**
 * Unit tests for Core\Setup\EnvFile (bin/tpt setup).
 */

namespace TPT\Tests\Unit\Setup;

use Core\Setup\EnvFile;
use PHPUnit\Framework\TestCase;

class EnvFileTest extends TestCase
{
    private const EXAMPLE = "# Application\nAPP_NAME=\"TPT Government Platform\"\nAPP_ENV=production\nAPP_DEBUG=false\n\n# Database\nDB_HOST=mysql\nDB_PASSWORD=your_secure_db_password_here\nKEEP_ME=unchanged\n";

    public function testReplacesKnownKeysAndKeepsComments(): void
    {
        $out = EnvFile::render(self::EXAMPLE, ['APP_ENV' => 'local', 'DB_HOST' => '127.0.0.1']);

        $this->assertStringContainsString("# Application\n", $out);
        $this->assertStringContainsString("\nAPP_ENV=local\n", $out);
        $this->assertStringContainsString("\nDB_HOST=127.0.0.1\n", $out);
        $this->assertStringContainsString("\nKEEP_ME=unchanged", $out);
        $this->assertStringNotContainsString('production', $out);
    }

    public function testQuotesValuesThatNeedIt(): void
    {
        $out = EnvFile::render(self::EXAMPLE, ['APP_NAME' => 'Ministry of Works']);
        $this->assertStringContainsString("APP_NAME=\"Ministry of Works\"", $out);

        $out = EnvFile::render(self::EXAMPLE, ['APP_URL' => 'https://gov.example.test']);
        $this->assertStringContainsString('APP_URL=https://gov.example.test', $out);
    }

    public function testAddsKeysTheExampleDoesNotHave(): void
    {
        $out = EnvFile::render(self::EXAMPLE, ['ADMIN_EMAIL' => 'ops@example.test']);
        $this->assertStringContainsString('# Added by bin/tpt setup', $out);
        $this->assertStringContainsString("\nADMIN_EMAIL=ops@example.test", $out);
    }

    public function testRefusesValuesTheLoaderCannotReadBack(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EnvFile::quote('back\slash');
    }

    public function testRefusesLineBreaksAndBadKeys(): void
    {
        try {
            EnvFile::render(self::EXAMPLE, ['APP_NAME' => "a\nb"]);
            $this->fail('line break should be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('line break', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        EnvFile::render(self::EXAMPLE, ['lower_case' => 'x']);
    }

    public function testRoundTripsThroughTheProjectLoader(): void
    {
        require_once APP_ROOT . '/src/php/bootstrap/env.php';
        $file = tempnam(sys_get_temp_dir(), 'tpt-env-');
        file_put_contents($file, EnvFile::render(self::EXAMPLE, ['APP_NAME' => 'Dept of Things', 'APP_ENV' => 'demo']));

        // the loader never overwrites a variable that is already set, so clear the probe names first
        putenv('APP_NAME');
        putenv('APP_ENV');
        tpt_load_env($file);

        $this->assertSame('Dept of Things', getenv('APP_NAME'));
        $this->assertSame('demo', getenv('APP_ENV'));
        unlink($file);
    }
}
