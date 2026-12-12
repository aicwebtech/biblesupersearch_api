<?php

namespace Tests\Feature\Console\Commands;

use App\Console\Commands\AppInstall;
use App\Models\Bible;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/*
 * Covers the admin account prompt requirements (BSS-275) that the CLI
 * installer collects: name, username, email, password + confirmation.
 */
class AppInstallTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $data
     */
    private function passes(array $data): bool
    {
        $rules = (new AppInstall())->adminUserValidationRules();

        return Validator::make($data, $rules)->passes();
    }

    public function testValidAdminDetailsPass(): void
    {
        $this->assertTrue($this->passes([
            'name'                  => 'Site Admin',
            'username'              => 'admin_user',
            'email'                 => 'admin@example.com',
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]));
    }

    public function testNameIsRequired(): void
    {
        $this->assertFalse($this->passes([
            'name'                  => '',
            'username'              => 'admin_user',
            'email'                 => 'admin@example.com',
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]));
    }

    public function testUsernameMustBeAtLeastEightAlphaDashChars(): void
    {
        $this->assertFalse($this->passes([
            'name'                  => 'Site Admin',
            'username'              => 'admin',
            'email'                 => 'admin@example.com',
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]));

        $this->assertFalse($this->passes([
            'name'                  => 'Site Admin',
            'username'              => 'has spaces',
            'email'                 => 'admin@example.com',
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]));
    }

    public function testEmailMustBeValid(): void
    {
        $this->assertFalse($this->passes([
            'name'                  => 'Site Admin',
            'username'              => 'admin_user',
            'email'                 => 'not-an-email',
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]));
    }

    public function testWeakPasswordIsRejected(): void
    {
        $this->assertFalse($this->passes([
            'name'                  => 'Site Admin',
            'username'              => 'admin_user',
            'email'                 => 'admin@example.com',
            'password'              => 'short',
            'password_confirmation' => 'short',
        ]));
    }

    public function testMismatchedPasswordConfirmationIsRejected(): void
    {
        $this->assertFalse($this->passes([
            'name'                  => 'Site Admin',
            'username'              => 'admin_user',
            'email'                 => 'admin@example.com',
            'password'              => 'Password123!',
            'password_confirmation' => 'Different123!',
        ]));
    }

    /**
     * An install that can't install the default Bible must be able to be run again: not marked
     * installed, and no admin user left behind (they are created together, see AppInstallWithoutMigrating).
     */
    public function testAFailedDefaultBibleCanBeRetried(): void
    {
        $module = 'test_no_file_' . bin2hex(random_bytes(3));
        $this->deferCleanup(fn() => Bible::where('module', $module)->delete());
        $default = config('bss.defaults.bible');

        try {
            config(['app.installed' => FALSE, 'bss.defaults.bible' => $module]);

            foreach(['not found', 'could not be installed'] as $expected) {
                $Command = new AppInstallWithoutMigrating();
                $Command->setLaravel($this->app);
                $Output = new BufferedOutput();

                $status = $Command->run(new ArrayInput(['--bypass-prompts' => TRUE]), $Output);

                $this->assertSame(AppInstall::FAILURE, $status, $expected);
                $output = $Output->fetch();
                $this->assertStringContainsString($expected, $output);
                $this->assertStringContainsString(' installer', $output);
                $this->assertFalse($Command->marked_installed, $expected);
                $this->assertFalse(config('app.installed'), $expected);

                // Next time round, the Bible exists but has no module file
                if(!Bible::findByModule($module)) {
                    $Bible = new Bible();
                    $Bible->module     = $module;
                    $Bible->name       = 'Install Fixture ' . $module;
                    $Bible->shortname  = $module;
                    $Bible->year       = '2000';
                    $Bible->lang_short = 'en';
                    $Bible->save();
                }
            }
        }
        finally {
            config(['app.installed' => TRUE, 'bss.defaults.bible' => $default]);
        }
    }
}

/**
 * The installer, without the steps that change the database these tests run against
 */
class AppInstallWithoutMigrating extends AppInstall
{
    public bool $marked_installed = FALSE;

    protected function prepareDatabase(): void
    {
    }

    protected function createAdminUserAndMarkInstalled(array $adminUser): void
    {
        $this->marked_installed = TRUE;
    }
}
