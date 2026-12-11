<?php

namespace Tests\Unit;

use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class ModuleEnvironmentSetupTest extends TestCase
{
    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixture = sys_get_temp_dir().DIRECTORY_SEPARATOR.'getms_environment_test_'.bin2hex(random_bytes(8));
        foreach (['scripts', 'vendor', 'modules/GLPS'] as $directory) {
            mkdir($this->fixture.'/'.$directory, 0700, true);
        }
        $this->fixture = realpath($this->fixture);
        copy(dirname(__DIR__, 2).'/scripts/ensure-module-environment.php', $this->fixture.'/scripts/ensure-module-environment.php');
        file_put_contents($this->fixture.'/vendor/autoload.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';');
        file_put_contents($this->fixture.'/.env.example', <<<'ENV'
APP_URL=http://127.0.0.1:8004
APP_KEY=
GLPS_APP_KEY=
GLPS_APP_URL=http://127.0.0.1:8004/modules/GLPS/public
GLPS_DB_CONNECTION=mysql
GLPS_DB_DATABASE=example_default
GLPS_DB_PASSWORD=
ENV);
        file_put_contents($this->fixture.'/modules/GLPS/.env', <<<'ENV'
APP_KEY=base64:bmF0aXZlLWdscHMta2V5
APP_URL=http://127.0.0.1:8006
DB_CONNECTION=mariadb
DB_HOST=192.0.2.10
DB_DATABASE=native_custom_database
DB_PASSWORD='a$literal# "quoted"\path'
ENV);
    }

    protected function tearDown(): void
    {
        // Only remove files under this test's explicitly created temporary fixture.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->fixture, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->fixture);

        parent::tearDown();
    }

    public function test_existing_root_values_and_native_reference_are_preserved(): void
    {
        file_put_contents($this->fixture.'/.env', <<<'ENV'
APP_URL=http://portal.example.test:9000
APP_KEY=existing-portal-key
GLPS_APP_KEY=existing-root-glps-key
GLPS_APP_URL=http://portal.example.test:9000/custom-glps
GLPS_DB_CONNECTION=mysql
GLPS_DB_DATABASE=existing_root_database
GLPS_DB_PASSWORD=existing-root-password
ENV);
        $nativeBefore = file_get_contents($this->fixture.'/modules/GLPS/.env');

        $environment = $this->runSetup();

        $this->assertSame('existing-portal-key', $environment['APP_KEY']);
        $this->assertSame('existing-root-glps-key', $environment['GLPS_APP_KEY']);
        $this->assertSame('http://portal.example.test:9000/custom-glps', $environment['GLPS_APP_URL']);
        $this->assertSame('existing_root_database', $environment['GLPS_DB_DATABASE']);
        $this->assertSame('existing-root-password', $environment['GLPS_DB_PASSWORD']);
        $this->assertSame('192.0.2.10', $environment['GLPS_DB_HOST']);
        $this->assertSame($nativeBefore, file_get_contents($this->fixture.'/modules/GLPS/.env'));
        $this->assertIdempotent();
    }

    public function test_new_root_imports_native_settings_over_fresh_example_defaults(): void
    {
        $environment = $this->runSetup();

        $this->assertSame('mariadb', $environment['GLPS_DB_CONNECTION']);
        $this->assertSame('native_custom_database', $environment['GLPS_DB_DATABASE']);
        $this->assertSame('a$literal# "quoted"\\path', $environment['GLPS_DB_PASSWORD']);
        $this->assertSame('base64:bmF0aXZlLWdscHMta2V5', $environment['GLPS_APP_KEY']);
        $this->assertSame('http://127.0.0.1:8004/modules/GLPS/public', $environment['GLPS_APP_URL']);
        $this->assertSame('gateway_glps_session', $environment['GLPS_SESSION_COOKIE']);
        $this->assertSame('/modules/GLPS/public', $environment['GLPS_SESSION_PATH']);
        $this->assertStringStartsWith('base64:', $environment['APP_KEY']);
        $this->assertSame(32, strlen(base64_decode(substr($environment['APP_KEY'], 7), true)));
        $this->assertIdempotent();
    }

    public function test_blank_existing_module_key_imports_native_key_without_changing_other_values(): void
    {
        file_put_contents($this->fixture.'/.env', "APP_KEY=existing-portal-key\nGLPS_APP_KEY=\nGLPS_DB_DATABASE=existing_root_database\n");

        $environment = $this->runSetup();

        $this->assertSame('existing-portal-key', $environment['APP_KEY']);
        $this->assertSame('base64:bmF0aXZlLWdscHMta2V5', $environment['GLPS_APP_KEY']);
        $this->assertSame('existing_root_database', $environment['GLPS_DB_DATABASE']);
        $this->assertIdempotent();
    }

    public function test_relative_sqlite_database_is_resolved_inside_the_native_module(): void
    {
        file_put_contents($this->fixture.'/modules/GLPS/.env', "DB_CONNECTION=sqlite\nDB_DATABASE=database/custom.sqlite\n");

        $environment = $this->runSetup();

        $this->assertSame('sqlite', $environment['GLPS_DB_CONNECTION']);
        $this->assertSame($this->fixture.'/modules/GLPS/database/custom.sqlite', $environment['GLPS_DB_DATABASE']);
        $this->assertIdempotent();
    }

    private function runSetup(): array
    {
        $process = new Process([PHP_BINARY, $this->fixture.'/scripts/ensure-module-environment.php', 'GLPS'], $this->fixture);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return Dotenv::parse(file_get_contents($this->fixture.'/.env'));
    }

    private function assertIdempotent(): void
    {
        $contents = file_get_contents($this->fixture.'/.env');
        $this->runSetup();
        $this->assertSame($contents, file_get_contents($this->fixture.'/.env'));
    }
}
