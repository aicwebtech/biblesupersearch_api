<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Str;
use App\Models\Bible;
use App\Models\Language;
use App\Models\LanguageAttr;
use App\Models\Feature;
use App\ConfigManager;
use App\User;

class AppInstall extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:install  {--bypass-prompts}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Install the application to database.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->line(config('app.name') . ' v' . config('app.version') . ' installer');
    
        if(config('app.installed')) {
            $this->error('Application is already installed.');
            return;
        }

        $bypass = $this->option('bypass-prompts');

        if(!$bypass) {
            if (!$this->confirm('This will install the application to the database. Do you wish to continue?')) {
                $this->info('Installation cancelled.');
                return;
            }

            $adminUser = $this->promptForAdminUser();
        } else {
            $adminUser = [
                'name'     => 'Admin',
                'username' => 'admin_' . Str::random(4),
                'email'    => 'admin@example.com',
                'password' => Str::password(16),
            ];
        }

        // :todo make a shared installer with InstallManager
        // This is a basic installer
        $this->prepareDatabase();

        $post_migration_started = microtime(TRUE);

        // Install default Bible (usally KJV)
        $Bible = Bible::findByModule(config('bss.defaults.bible'));
        
        if (!$Bible) {
            $this->error("Default Bible module '" . config('bss.defaults.bible') . "' not found.");
            return self::FAILURE;
        }
        
        if(!$Bible->install(FALSE, TRUE)) {
            $this->error('The default Bible could not be installed: ' . implode('; ', $Bible->getErrors()));
            return self::FAILURE;
        }

        // Set up book lists for EN language
        \App\Models\Books\BookAbstract::createTableAndMigrateFromCsv('en');
        $EN = Language::findByCode('en');
        $EN->setAttr('book_list', 1);   
        
        // English common words. This is used for the common words feature, which helps to improve search results by identifying common words in each language that should be ignored or treated differently in searches.
        // :todo this should be part of the language CSV. 
        $EN->common_words = "a\nan\nand\nare\nas\nat\nbe\nby\nfor\nhe\nhis\nin\nis\nit\nof\non\nor\nthat\nthe\nthey\nto\nwas\nwith\nyou";
        $EN->save();

        // Optional: a skip or failure is logged, and it can be installed from the Features page
        if(!\App\InstallManager::installDefaultStrongs($post_migration_started)) {
            $this->warn('The default Strong\'s dictionary was not installed; see the log.  Install it from the Features page.');
        }

        // Last, so that an install that failed above can be run again
        $this->createAdminUserAndMarkInstalled($adminUser);

        if(!config('app.installed')) {
            $this->error('Installation failed. Please check the logs for details.');
            return self::FAILURE;
        }

        if($bypass) {
            $this->warn('Admin user created, set password immediately using php artisan user:password ' . $adminUser['username'] . ' <new_password>');
        }

        $this->info('Application installed successfully!');
        return self::SUCCESS;
    }

    /**
     * Build the database tables, and fill the lists of Bibles and features
     */
    protected function prepareDatabase(): void
    {
        $this->call('migrate', ['--force' => true]);

        // Populate the Bible table
        Bible::populateBibleTable();

        // Populate the Features table
        Feature::syncFeatures();
    }

    /**
     * Create the admin user and set the installed flag together, so neither exists without the other
     *
     * @param  array{name: string, username: string, email: string, password: string}  $adminUser
     */
    protected function createAdminUserAndMarkInstalled(array $adminUser): void
    {
        DB::transaction(function() use ($adminUser) {
            $this->createAdminUser($adminUser);
            ConfigManager::setConfigs(['app.installed' => TRUE]);
        });
    }

    /**
     * Interactively prompt the installer for the admin account details,
     * re-prompting on each field until valid input is provided.
     *
     * @return array{name: string, username: string, email: string, password: string}
     */
    protected function promptForAdminUser(): array
    {
        $this->info('Create the administrator account:');

        $rules    = $this->adminUserValidationRules();
        $name     = $this->askValidated('name', 'Name', $rules['name']);
        $username = $this->askValidated('username', 'Username', $rules['username']);
        $email    = $this->askValidated('email', 'Email address', $rules['email']);

        $this->line('Password requirements: at least 10 characters, including upper and lower case letters, numbers, and symbols.');
        $password = $this->askValidatedPassword();

        return [
            'name'     => $name,
            'username' => $username,
            'email'    => $email,
            'password' => $password,
        ];
    }

    /**
     * The validation rules applied to the admin account prompts. These mirror
     * the web installer (App\Http\Controllers\Admin\InstallController).
     *
     * @return array<string, array<int, mixed>>
     */
    public function adminUserValidationRules(): array
    {
        return [
            'name'     => ['required'],
            'username' => ['required', 'min:8', 'alpha_dash'],
            'email'    => ['required', 'email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ];
    }

    /**
     * Ask for a single field, re-prompting until it passes the given rules.
     *
     * @param  array<int, mixed>  $rules
     */
    protected function askValidated(string $field, string $prompt, array $rules): string
    {
        while (true) {
            $value     = (string) $this->ask($prompt);
            $validator = Validator::make([$field => $value], [$field => $rules]);

            if ($validator->passes()) {
                return $value;
            }

            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
        }
    }

    /**
     * Ask for the password (hidden) and its confirmation, re-prompting until
     * the password meets the requirements and both entries match.
     */
    protected function askValidatedPassword(): string
    {
        while (true) {
            $password = (string) $this->secret('Password');
            $confirm  = (string) $this->secret('Confirm password');

            $validator = Validator::make([
                'password'              => $password,
                'password_confirmation' => $confirm,
            ], [
                'password' => $this->adminUserValidationRules()['password'],
            ]);

            if ($validator->passes()) {
                return $password;
            }

            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
        }
    }

    /**
     * Persist the admin user with full (100) access level.
     *
     * @param  array{name: string, username: string, email: string, password: string}  $data
     */
    protected function createAdminUser(array $data): void
    {
        $User           = new User;
        $User->name     = $data['name'];
        $User->username = $data['username'];
        $User->email    = $data['email'];
        $User->password = bcrypt($data['password']);
        $User->save();

        $User->access_level = 100;
        $User->save();
    }
}
