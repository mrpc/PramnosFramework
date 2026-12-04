<?php

declare(strict_types=1);

namespace Pramnos\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Pramnos\Console\Commands\Init;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A Tailwind/daisyUI project gets a dedicated administration theme — a navigation rail
 * instead of the site theme's top nav, per the contract in
 * `docs/Pramnos_Theme_Admin_Guide.md` — and the generated config points the area at it.
 *
 * Bootstrap and plain-css projects are deliberately left as before: the area keeps using
 * the site theme, because neither UI system has the rail layout this generates from yet.
 */
#[CoversClass(Init::class)]
class InitAdminThemeTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/pramnos-admin-theme-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        file_put_contents($this->tmpDir . '/composer.json', json_encode(['name' => 'test/app']));
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->tmpDir);
    }

    private function scaffold(string $uiSystem): void
    {
        $command = new Init();
        $command->targetBaseDir = $this->tmpDir;
        $command->skipDockerRun = true;

        $app = new Application();
        $app->add($command);
        (new CommandTester($command))->execute([
            '--app-name'    => 'Admin Theme App',
            '--no-install'  => true,
            '--no-download' => true,
            '--namespace'   => 'AdminThemeApp',
            '--features'    => 'auth,authserver,queue',
            '--ui-system'   => $uiSystem,
            '--docker'      => 'n',
            '--libraries'   => '',
            '--db-type'     => 'mysql',
            '--db-host'     => 'localhost',
            '--db-name'     => 'admin_theme_db',
            '--db-user'     => 'admin',
            '--db-pass'     => 'pass',
            '--db-prefix'   => '',
        ], ['interactive' => false]);
    }

    /**
     * Every file `docs/Pramnos_Theme_Admin_Guide.md` requires of an admin theme is written,
     * and `app.php` points `admin.theme` at it — both halves, because a theme on disk the
     * config does not select is never loaded, and a `theme` key with nothing on disk 404s.
     */
    public function testTailwindProjectsGetTheAdminThemeWiredIn(): void
    {
        // Act
        $this->scaffold('tailwind');

        // Assert — the files the guide's checklist requires.
        foreach (['theme.html.php', 'head.php', 'header.php', 'footer.php', 'sidebar.php'] as $file) {
            $this->assertFileExists(
                $this->tmpDir . '/app/themes/admin/' . $file,
                "the admin theme guide requires $file"
            );
        }

        // Assert — the layout keeps the two markers every admin theme must have.
        $layout = (string) file_get_contents($this->tmpDir . '/app/themes/admin/theme.html.php');
        $this->assertStringContainsString('[MODULE]', $layout);
        $this->assertStringContainsString('<body>', $layout);

        // Assert — and the config selects it, or none of this loads.
        $config = require $this->tmpDir . '/app/app.php';
        $this->assertSame('admin', $config['admin']['theme'] ?? null);
    }

    /**
     * Plain-css is unaffected: no rail layout is generated for it, and the area keeps
     * reading the site theme (no `theme` key), exactly as before this change.
     */
    public function testPlainCssProjectsAreUnaffected(): void
    {
        // Act
        $this->scaffold('plain-css');

        // Assert
        $this->assertDirectoryDoesNotExist($this->tmpDir . '/app/themes/admin');
        $config = require $this->tmpDir . '/app/app.php';
        $this->assertArrayNotHasKey('theme', $config['admin'] ?? []);
    }
}
