<?php

namespace App;
use Illuminate\Http\Request;
use App\Models\Bible;
use App\Models\Language;
use App\Models\LanguageAttr;
use App\Models\Feature;
use App\Models\Volume;
use App\Models\VolumeTypes\Strongs;
use Artisan;
use App\ConfigManager;

/**
 * Description of InstallManager
 *
 * @author Computer
 */
class InstallManager 
{
    static protected $checklist = [
        'php_version' => null, // Pulled from composer.json
        'php_extensions_required' => [
            'OpenSSL',
            'PDO',
            'Mbstring',
            'Tokenizer',
            'XML',
            'Zip',
            'Ctype',
            'JSON',
            'BCMath',
            'gd',
            'Fileinfo',
            'SQLite3',
        ],
        'php_extensions_recommended' => [],
        'database' => [
            'mysql'  => 'MySQL',
            // 'sqlite' => 'SQLite', // not supported
            // 'sqlsrv' => 'Microsoft SQL Server / SQL Azure', // not supported
            // 'pgsql'  => 'PostgreSQL' // not supported
        ],

        // These directories and files need to be writable
        'writable' => [
            'storage/app', 
            'storage/framework', 
            'storage/logs', 
            'storage/logs/laravel.log', 
            'bootstrap/cache', 
            'bibles', 
            'bibles/modules', 
            'bibles/unofficial', 
            'bibles/rendered', 
            'bibles/misc',

            // Where the Bible manager stores an upload while an import is being checked.
            // One per importer that is reachable over HTTP (App\ImportManager's type map).
            // They ship in the repository, so an upgrade that leaves them owned by the
            // deploying user rather than the web server breaks importing from the GUI,
            // with nothing else on this list catching it.
            //
            // App\Importers\BibleSuperSearch is absent on purpose: it opts out of an
            // uploads subdirectory with an empty $upload_dir_short and stores into
            // bibles/unofficial itself, which is already listed above.
            'bibles/analyzer/uploads',
            'bibles/misc/uploads',
            'bibles/mysword/uploads',
            'bibles/unbound/uploads',
            'bibles/usfm/uploads',
            // 'public/index.php', // For future use (Automatic Upgrades)
        ]
    ];

    static protected $checklist_init = false;

    /**
     * Name of the file, inside storage/app, that claims the one-time install.
     */
    static protected $install_lock_file = 'install.lock';

    /**
     * How long a claim on disk is believed, in seconds.
     *
     * install() gives itself 600 seconds and then another 300, so nothing legitimate can still
     * be holding a claim older than that. Past this age the claim is treated as leaked by a
     * crashed attempt and reclaimed - without it, one timeout would wedge the installer for good
     * on a server whose owner has no shell to delete the file with.
     */
    static protected $install_lock_ttl = 1200;

    /**
     * Path of the claim this process currently holds, or NULL when it holds none.
     *
     * Tracked so the shutdown release below cannot drop a claim that has since been released and
     * handed to somebody else.
     */
    static protected $install_lock_held_path = NULL;

    static protected $install_lock_shutdown_registered = FALSE;

    /**
     * Outcomes of install(). Anything other than INSTALL_SUCCESS is a failure the caller has to
     * report - the installer used to return a bare FALSE for all of them, which the controller
     * turned into a blank 200.
     */
    const INSTALL_SUCCESS           = 'success';
    const INSTALL_FAILED            = 'failed';
    const INSTALL_IN_PROGRESS       = 'in_progress';
    const INSTALL_ALREADY_INSTALLED = 'already_installed';

    /**
     * The database holds accounts but does not say it is installed.
     *
     * Kept apart from INSTALL_ALREADY_INSTALLED, which it used to share: that one means the
     * site is up and the installer has nothing to do, where this one means app.installed is
     * missing and nothing else on the site works. Telling the operator the application is
     * already installed in that state sends them looking for a working site that is not there.
     */
    const INSTALL_NOT_FRESH         = 'not_fresh';

    /**
     * The Strong's dictionary a new installation gets, as the Strong's default
     */
    const DEFAULT_STRONGS_MODULE = Strongs::DEFAULT_MODULE;

    /**
     * Seconds of the post-migration steps after which the default Strong's dictionary is left
     * for the admin to install from the Features page, so it cannot push the install past its
     * time limit
     */
    const DEFAULT_STRONGS_TIME_BUDGET = 120;
    
    static function getChecklist() 
    {
        if(!static::$checklist_init) {
            static::$checklist_init = true;

            // Read in composer settings
            $composer_txt = file_get_contents(base_path() . '/composer.json');
            $composer     = json_decode($composer_txt);
            static::$checklist['php_version'] = substr($composer->require->php, 2);
        }
        
        
        return static::$checklist;
    }
    
    /**
     * Whether the application has already been installed.
     *
     * config('app.installed') is normally authoritative, but LoadSoftConfiguration returns early
     * whenever bootstrap/cache/config.php exists, so a config cache built before the install
     * freezes this at its config/app.php default of FALSE - which leaves the installer live on a
     * site that is in fact installed and populated. When the cached answer is FALSE and a config
     * cache is in play, ask the database rather than trust the frozen value.
     */
    static function isInstalled() 
    {
        if(config('app.installed')) {
            return TRUE;
        }

        if(!app()->configurationIsCached()) {
            return FALSE;
        }

        return static::isInstalledInDatabase();
    }

    /**
     * Reads the installed flag straight from the soft config tables.
     *
     * A genuine first run has no config tables at all, and on shared hosting the database
     * credentials may not even be valid yet, so anything short of an explicit TRUE means not
     * installed - this must never throw its way out of the installer's own gate.
     */
    static function isInstalledInDatabase(): bool 
    {
        try {
            if(!\Schema::hasTable('configs') || !\Schema::hasTable('config_values')) {
                return FALSE;
            }

            $configs = ConfigManager::getGlobalConfigs();

            return !empty($configs['app.installed']);
        }
        catch (\Throwable $e) {
            return FALSE;
        }
    }

    /**
     * Claims the exclusive, one-time right to run the installer.
     *
     * The installed flag cannot do this on its own: it is written more than forty lines and
     * several minutes after the guard that reads it - key:generate, migrate, the Bible table and
     * the feature sync all run in between - and on a first run there is no config table to
     * compare and set against, because migrate has not run yet. fopen()'s 'x' mode is an atomic
     * O_EXCL create, so exactly one concurrent request wins the claim.
     *
     * A cache lock would not do: the store may be unusable before migration, and an 'array'
     * driver would silently reduce the lock to a per-process no-op.
     *
     * @param  string|null $dir directory to claim in, defaulting to storage/app
     * @return bool TRUE when this process now holds the claim
     */
    static function claimInstallLock($dir = NULL): bool
    {
        $path = static::getInstallLockPath($dir);

        // Only to keep the ordinary "already claimed" case quiet; fopen()'s 'x' below is still
        // what makes the claim atomic when two requests genuinely race for it.
        if(file_exists($path)) {
            if(!static::installLockIsStale($path)) {
                return FALSE;
            }

            // Leaked by an attempt that died without running its finally. Dropping it reopens
            // the race for a moment, but the atomic create below still admits only one winner.
            @unlink($path);
        }

        $handle = @fopen($path, 'x');

        if($handle === FALSE) {
            return FALSE;
        }

        fclose($handle);

        static::$install_lock_held_path = $path;

        static::registerInstallLockShutdownRelease();

        return TRUE;
    }

    /**
     * Whether a claim on disk is too old to belong to a running install.
     *
     * @param  string $path
     */
    static function installLockIsStale(string $path): bool
    {
        $mtime = @filemtime($path);

        // An unreadable timestamp says nothing; leaving the claim alone is the safe answer.
        if($mtime === FALSE) {
            return FALSE;
        }

        return (time() - $mtime) > static::$install_lock_ttl;
    }

    /**
     * Whether a claim exists on disk.
     *
     * Lets the caller tell "somebody else is installing" apart from "the claim could not be
     * created at all", which is a permissions or disk problem wearing the wrong error message.
     */
    static function installLockExists($dir = NULL): bool
    {
        return file_exists(static::getInstallLockPath($dir));
    }

    /**
     * Drops the install claim so a failed attempt can be retried.
     */
    static function releaseInstallLock($dir = NULL): bool
    {
        $path = static::getInstallLockPath($dir);

        if(static::$install_lock_held_path === $path) {
            static::$install_lock_held_path = NULL;
        }

        return (!file_exists($path)) ? TRUE : @unlink($path);
    }

    /**
     * Arranges for a held claim to come off when the process dies.
     *
     * install()'s finally does not run on an uncatchable fatal, and a fatal is exactly what a
     * multi-minute migration invites: a max execution time, a memory_limit exhaustion. Shutdown
     * functions do run for those, so the claim is released rather than leaked. The TTL in
     * claimInstallLock() covers what shutdown functions cannot - a SIGKILL or a PHP-FPM
     * request_terminate_timeout.
     */
    static protected function registerInstallLockShutdownRelease(): void
    {
        if(static::$install_lock_shutdown_registered) {
            return;
        }

        static::$install_lock_shutdown_registered = TRUE;

        register_shutdown_function(function() {
            if(static::$install_lock_held_path === NULL) {
                return;
            }

            @unlink(static::$install_lock_held_path);

            static::$install_lock_held_path = NULL;
        });
    }

    static function getInstallLockPath($dir = NULL): string 
    {
        $dir = ($dir === NULL) ? storage_path('app') : rtrim($dir, '/');

        return $dir . '/' . static::$install_lock_file;
    }

    static function modRewriteEnabled()
    {
        $enabled = true;

        if(function_exists('apache_get_modules')) {
            $enabled = in_array('mod_rewrite', apache_get_modules());
        } 

        return $enabled;
    }

    /**
     * How many accounts the users table already holds.
     *
     * Answers 0 for a genuine first run, where the table does not exist yet and the database
     * credentials may not even be valid - like isInstalledInDatabase(), this must never throw
     * its way out of the installer's own gate.
     *
     * @return int
     */
    static protected function existingUserCount(): int
    {
        try {
            if(!\Schema::hasTable('users')) {
                return 0;
            }

            return (int) User::count();
        }
        catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Installs the application.
     *
     * @return string one of the INSTALL_* codes; only INSTALL_SUCCESS means the app is installed
     */
    static function install(Request $request) 
    {
        if(static::isInstalled()) {
            return static::INSTALL_ALREADY_INSTALLED;
        }

        // Claimed before anything is written. The installed flag is far too late to serialise on
        // - see claimInstallLock().
        if(!static::claimInstallLock()) {
            // No claim on disk means the create itself failed - storage/app is not writable, the
            // disk is full, open_basedir is in the way. Reporting that as "already running"
            // would send the operator looking for an install that does not exist.
            if(!static::installLockExists()) {
                \Log::error('Install aborted: could not create the install claim at ' . static::getInstallLockPath() . '. Check that storage/app is writable by the web server user.');

                return static::INSTALL_FAILED;
            }

            return static::INSTALL_IN_PROGRESS;
        }

        // Ensures that this installer can run even when not on CLI
        if(!defined('STDIN')) {
            define('STDIN', fopen('php://stdin', 'r'));
        }

        $ep = error_reporting();

        error_reporting(E_ERROR | E_PARSE); // Workaround for deprecation warning

        try {
            set_time_limit(600); // 10 minute time limit for installation process

            // isInstalled() above can be answered from a config cache built before another
            // request finished the install, so the database gets the last word before anything
            // is written. key:generate would otherwise rotate APP_KEY on a live site - the flag
            // is only read here, no table is required, and a genuine first run answers FALSE.
            if(static::isInstalledInDatabase()) {
                return static::INSTALL_ALREADY_INSTALLED;
            }

            // The flag is not the only evidence of a live site, and it is the one most easily
            // lost - a restored dump, a hand-cleared config value. A genuine first run has no
            // users table at all, so any account whatsoever means this database is not a first
            // run and the installer has no business writing to it. Refused here, above
            // key:generate, because rotating APP_KEY is itself destructive on such a site.
            //
            // This can no longer be tripped by an install of its own that died half way: the
            // administrator row and the installed flag are written together and last, so there
            // is no longer a window in which one exists without the other - see
            // createAdministratorAndMarkInstalled().
            $user_count = static::existingUserCount();

            if($user_count > 0) {
                \Log::error('Install aborted: the users table already holds ' . $user_count . ' account(s), so this database is not a fresh installation. Restore the app.installed config value rather than re-running the installer, or point the application at an empty database.');

                return static::INSTALL_NOT_FRESH;
            }

            // Generate application key
            Artisan::call('key:generate');

            // Set up database // --force Allows migration to run in production
            $exit_code = Artisan::call('migrate', array('--force' => TRUE));

            // Reported rather than ignored. A migration that fails on missing grants, a lock
            // timeout or a partially applied schema used to fall through into the steps below,
            // where it surfaced as an unrelated framework exception and a raw 500 - the blank,
            // unexplained response the rest of this rewrite exists to remove.
            if((int) $exit_code !== 0) {
                \Log::error('Install failed: migrate exited with code ' . $exit_code . '. The database user may not have the grants needed to create tables, or the schema may be partially applied.');

                return static::INSTALL_FAILED;
            }

            set_time_limit(300); // 5 minute time limit for post-migration processes (like populating the Bible table)
            $post_migration_started = microtime(TRUE);

            // Both guards above ran against a database that may not have been readable at all,
            // where isInstalledInDatabase() answers FALSE and existingUserCount() answers 0 by
            // design. Migrate has since proved the connection, so they are asked again - here,
            // before the Bible table and the feature list are written, rather than after.
            if(static::isInstalledInDatabase()) {
                return static::INSTALL_ALREADY_INSTALLED;
            }

            // The installer must never take over an account that is already there and hand it
            // access_level 100: it is unauthenticated by nature, so an application whose
            // app.installed flag has gone missing would otherwise let anyone who reaches this
            // page rewrite the real administrator's username, email and password and lock the
            // owner out of their own site.
            $user_count = static::existingUserCount();

            if($user_count > 0) {
                \Log::error('Install aborted after migration: the users table holds ' . $user_count . ' account(s), so this database is not a fresh installation. The installer will not take over an existing account.');

                return static::INSTALL_NOT_FRESH;
            }

            // Populate the Bible table
            Bible::populateBibleTable();

            // Populate the Features table
            Feature::syncFeatures();

            // Install default Bible (usually KJV)
            $Bible = Bible::findByModule(config('bss.defaults.bible'));
            if (!$Bible) {
                \Log::error('Install failed: the default Bible module \'' . config('bss.defaults.bible') . '\' was not found.');

                return static::INSTALL_FAILED;
            }

            // The site can't work without it, and the installer can't be run again once the
            // app is marked installed
            if(!$Bible->install(FALSE, TRUE)) {
                \Log::error('Install failed: the default Bible could not be installed: ' . implode('; ', $Bible->getErrors()));

                return static::INSTALL_FAILED;
            }

            // Set up book lists for EN language
            \App\Models\Books\BookAbstract::createTableAndMigrateFromCsv('en');
            $EN = Language::findByCode('en');

            // Null here would raise an Error past the try, and the operator would get a raw
            // framework 500 instead of the installer's own failure page.
            if(!$EN) {
                \Log::error('Install failed: the \'en\' language row is missing after migration.');

                return static::INSTALL_FAILED;
            }

            $EN->setAttr('book_list', 1);
            // English common words. This is used for the common words feature, which helps to improve search results by identifying common words in each language that should be ignored or treated differently in searches.
            // :todo this should be part of the language CSV.
            $EN->common_words = "a\nan\nand\nare\nas\nat\nbe\nby\nfor\nhe\nhis\nin\nis\nit\nof\non\nor\nthat\nthe\nthey\nto\nwas\nwith\nyou";
            $EN->save();

            // Optional: never fails the install
            static::installDefaultStrongs($post_migration_started);

            // Last, and together. Written any earlier, a failure below would leave the flag TRUE
            // on a site with no Bible and no book lists: InstalledRedirect would send the retry
            // offered by install.error to the docs page, and the install could never be
            // completed. Written apart, a failure between them would leave an administrator the
            // user count guard then refuses to install over.
            static::createAdministratorAndMarkInstalled($request);

            // Set Application URL
            $server_url = static::getServerUrl();
            ConfigManager::setConfigs(['app.url' => $server_url]);

            // Set Application Email (System Mail Address)
            ConfigManager::setConfigs(['mail.from.address' => $request->input('email')]);

            // After all three writes, so a rebuilt cache carries the URL and mail address too -
            // a cache rebuilt in between would freeze those at their pre-install defaults.
            static::refreshConfigCache();

            return static::INSTALL_SUCCESS;
        }
        // Every step above can throw, and several of them do so by design: the Bible and
        // feature writes, the transaction in createAdministratorAndMarkInstalled(), and the
        // book list build, which raises a RuntimeException on a short write. Uncaught, they
        // would pass this method and reach the operator as a raw framework 500 - the blank,
        // unexplained response the rest of this rewrite exists to remove - and the @return
        // above would not hold. The detail goes to the log, where install.error already sends
        // the operator, rather than to the browser: this page is unauthenticated, and the
        // message can carry connection strings and paths.
        catch (\Throwable $e) {
            \Log::error('Install failed: ' . $e->getMessage(), ['exception' => $e]);

            return static::INSTALL_FAILED;
        }
        finally {
            error_reporting($ep);

            // Once the flag is written it is the durable guard; until then the claim has to come
            // off so a failed attempt can be retried.
            static::releaseInstallLock();
        }
    }

    /**
     * Installs and enables the default Strong's dictionary and makes it the Strong's default,
     * unless the install has already used DEFAULT_STRONGS_TIME_BUDGET of its post-migration
     * time.  Never fails the install: a skip or a failure is logged, and the dictionary can be
     * installed from the Features page.
     *
     * @param float $started microtime(TRUE) when the post-migration steps began
     * @param float|null $now Defaults to the current time
     * @param string $module The dictionary; another one only for tests, which must not write
     *     to the real one
     * @return bool TRUE when the dictionary is installed and the default
     */
    public static function installDefaultStrongs(float $started, ?float $now = NULL, string $module = self::DEFAULT_STRONGS_MODULE): bool
    {
        $elapsed = ($now ?? microtime(TRUE)) - $started;

        if($elapsed > static::DEFAULT_STRONGS_TIME_BUDGET) {
            \Log::info('Install: the default Strong\'s dictionary was skipped, as the install has taken ' . (int) $elapsed
                . ' seconds.  Install it from the Features page.');

            return FALSE;
        }

        try {
            $Volume = Strongs::findByModule($module)
                ?? Volume::createFromModuleFile('strongs', $module);

            if(!$Volume) {
                \Log::warning('Install: the default Strong\'s dictionary \'' . $module . '\' has no module file.');
                return FALSE;
            }

            if(!$Volume->installed && !$Volume->install(FALSE, TRUE)) {
                \Log::warning('Install: the default Strong\'s dictionary could not be installed: ' . implode('; ', $Volume->getErrors()));
                return FALSE;
            }

            if(!$Volume->enabled && !$Volume->enable()) {
                \Log::warning('Install: the default Strong\'s dictionary could not be enabled: ' . implode('; ', $Volume->getErrors()));
                return FALSE;
            }

            if(!Volume::getDefault('strongs') && !$Volume->makeDefault()) {
                \Log::warning('Install: the default Strong\'s dictionary could not be made the default: ' . implode('; ', $Volume->getErrors()));
                return FALSE;
            }

            return TRUE;
        }
        catch(\Throwable $e) {
            \Log::warning('Install: the default Strong\'s dictionary failed: ' . $e->getMessage(), ['exception' => $e]);
            return FALSE;
        }
    }

    /**
     * Creates the administrator and marks the application installed, as one database write.
     *
     * These two are the last steps of the install and they cannot be allowed to happen apart.
     * An administrator without the flag wedges the site for good: existingUserCount() sees the
     * orphan and refuses every retry, while InstallRedirect pins every other URL to /install,
     * so the only page that loads is the one that will not run. The flag without an
     * administrator is a site nobody can log in to. Everything that can time out - the default
     * Bible, the book lists - has already run by the time this is reached, so the only failures
     * left are these two statements, and a transaction makes them one.
     *
     * No DDL may be moved in here: MySQL commits implicitly on CREATE TABLE, which would end
     * the transaction underneath these writes.
     *
     * NOTE: access_level is deliberately not mass assignable (see App\User), so it is set
     * explicitly below rather than passed to fill().
     */
    static protected function createAdministratorAndMarkInstalled(Request $request): void
    {
        \DB::transaction(function() use ($request) {
            $User = new User();

            $User->fill([
                'name'          => $request->input('name'),
                'username'      => $request->input('username'),
                'email'         => $request->input('email'),
                'password'      => bcrypt( $request->input('password') ),
            ]);

            $User->access_level = 100;
            $User->save();

            static::markInstalled();
        });
    }

    /**
     * Writes the installed flag.
     *
     * Split out so the transaction above can be shown to roll the administrator back, which is
     * not otherwise reachable without running a real install against a live database.
     */
    static protected function markInstalled(): void
    {
        ConfigManager::setConfigs(['app.installed' => TRUE]);
    }

    /**
     * Rebuilds the config cache so it agrees with the installed flag just written.
     *
     * Without this a cache built before the install keeps app.installed frozen at its default of
     * FALSE, which is precisely what leaves the installer reachable on an installed site. Same
     * handling as Admin\ConfigController::store().
     */
    static function refreshConfigCache(): void 
    {
        if(!app()->configurationIsCached()) {
            return;
        }

        Artisan::call('config:clear');

        if(config('app.config_cache')) {
            Artisan::call('config:cache');
        }
    }

    static function checkSettings() 
    {
        $checklist_raw = static::getChecklist();
        
        // Check PHP version
        $php_version = $checklist_raw['php_version'];
        $php_success = (version_compare(phpversion(), $checklist_raw['php_version'], '>=') == -1);
        $conname = config('database.default');
        $db_info = config('database.connections.' . $conname);
        $sqlite_required = ($db_info['driver'] == 'sqlite');

        $checklist = [];
        $installed_php_parts = explode('.', PHP_VERSION);
        $installed_php = $installed_php_parts[0] . '.' . $installed_php_parts[1] . '.' . intval($installed_php_parts[2]);


        // TODO - MAKE SURE SENDMAIL IS INSTALLED!

        $checklist[] = ['type' => 'header', 'label' => 'Configuration'];
        $env = (is_file(base_path('.env')) && is_writable(base_path('.env')));
        $checklist[] = ['type' => 'item', 'label' => '.env config file exists and is writable', 'success' => $env];
        
        // TODO - detect dedicated (sub) domain!
        $host = request()->getHost();

        $subdomain = $subdomain_pub_dir = false;
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $uri_parts = explode('/', trim($uri, '/'));

        if($uri_parts[0] == 'public') {
            $subdomain = true;
            $subdomain_pub_dir = false;
        }
        else if(in_array('public', $uri_parts)) {
            $subdomain = false;
            $subdomain_pub_dir = false;
        } else {
            $subdomain = true;
            $subdomain_pub_dir = true;
        }

        $has_domain_error = (!$subdomain || !$subdomain_pub_dir);
        $has_domain_error = false;

        $subdomain_pub_dir = $subdomain ? $subdomain_pub_dir : null;

        $allowed_uri = [
            '/install/check'
        ];

        $checklist[] = ['type' => 'item', 'label' => 'Has dedicated domain or sub-domain (HIGHLY recommended!)', 'success' => $subdomain ?: null];
        
        if($subdomain) {
            $checklist[] = ['type' => 'item', 'label' => 'Dedicated domain or sub-domain pointed to public directory in API', 'success' => $subdomain_pub_dir];
        }

        // if(!$subdomain) {
        //     $checklist[] = ['type' => 'error', 'label' => 'You appear to have the API running inside your main website.  This won\'t work, and you will need to set up a dedicated sub-domain.'];
        //     $checklist[] = ['type' => 'error', 'label' => 'Please be sure to point your sub-domain to path/to/api/public'];
        // }
    
        if($subdomain && !$subdomain_pub_dir) {
            $checklist[] = ['type' => 'error', 'label' => 'Your sub-domain needs to be pointed to the public directory inside the API.'];
            $checklist[] = ['type' => 'error', 'label' => 'Please point your sub-domain to path/to/api/public NOT path/to/api!'];
        }

        if($has_domain_error) {
            $checklist[] = ['type' => 'error', 'label' => 'You will notice that this page isn\'t formatted nicely, along with all kinds of errors in the console.'];
            $checklist[] = ['type' => 'error', 'label' => 'Please configure the sub-domain properly, and these issues will resolve themselves!'];
        }

        $checklist[] = ['type' => 'hr'];


        $checklist[] = ['type' => 'header', 'label' => 'Software'];
        $checklist[] = ['type' => 'item', 'label' => 'PHP Version >= ' . $php_version . ' (Current = ' . $installed_php . ')', 'success' => $php_success];

        // $extensions = ['OpenSSL', 'PDO', 'Mbstring', 'Tokenizer', 'XML', 'Zip', 'Ctype', 'JSON', 'BCMath', 'gd', 'Fileinfo'];
        // $rec_extensions = [];

        $req_extensions = $checklist_raw['php_extensions_required'];
        $rec_extensions = $checklist_raw['php_extensions_recommended'];

        sort($req_extensions);
        sort($rec_extensions);

        foreach($req_extensions as $ext) {
            $checklist[] = ['type' => 'item', 'label' => 'PHP Extension: ' . $ext, 'success' => extension_loaded($ext)];
        }

        foreach($rec_extensions as $ext) {
            $checklist[] = ['type' => 'item', 'label' => 'PHP Extension: ' . $ext . ' (recommended)', 'success' => extension_loaded($ext) ?: NULL];
        }

        $checklist[] = ['type' => 'hr'];
        $checklist[] = ['type' => 'header', 'label' => 'Database'];

        if(empty($db_info)) {
            $checklist[] = ['type' => 'item', 'label' => 'Unknown DB_CONNECTION: ' . $conname, 'success' => FALSE];
        }

        $pdo_driver = 'PDO_' . strtoupper($db_info['driver']);

        $db_type_map = $checklist_raw['database'];

        if(isset($db_type_map[$db_info['driver']])) {
            $checklist[] = ['type' => 'item', 'label' => 'Selected Database Type: ' . $db_type_map[$db_info['driver']], 'success' => TRUE];
        }
        else {
            $checklist[] = ['type' => 'item', 'label' => 'Unsupported Database Type: ' . $db_info['driver'], 'success' => FALSE];
        }

        $file = ($db_info['driver'] == 'sqlite');


        $checklist[] = ['type' => 'item', 'label' => 'Database PDO Driver: ' . $pdo_driver, 'success' => extension_loaded($pdo_driver)];

        // attempt to connect to db
        $able_to_connect = TRUE;
        $db_connect_msg = null;

        try {
            \DB::connection()->getPdo();

            if($db_info['driver'] == 'sqlite') {
                $rows = \DB::select('SELECT * FROM sqlite_master');
            }
        }
        catch (\Exception $e) {
            $able_to_connect = FALSE;
            $msg = $e->getMessage();
            
            // User-friendly unable-to-connect messages
            $db_connect_msg = '';

            if(stripos($msg, 'unknown database') !== false) {
                $db_connect_msg .= 'Unknown database "' . $db_info['database'] . '"';
            }
            else if(stripos($msg, 'access denied') !== false) {
                $db_connect_msg .= 'Access denied: DB_USERNAME and / or DB_PASSWORD are incorrect.';
            }            
            else if(stripos($msg, 'Name or service not known') !== false) {
                $db_connect_msg .= 'Unable to find DB_HOST of "' . $db_info['host'] . '"';
            }            
            else if(stripos($msg, 'Connection timed out') !== false) {
                $db_connect_msg .= 'Connection timed out; Is your DB_HOST correct?';
            }
            else {
                // The raw PDO message carries the server version, socket path and host, and this
                // runs before there is anyone to authenticate. Keep the detail in the log.
                \Log::error('Installer database connection failed: ' . $msg);
                $db_connect_msg = 'Unable to connect. See the application log for the details.';
            }
        }

        if(!$file) {
            // Each credential row is green only when that value is configured AND the connection
            // it feeds actually came up. The two tests used to sit inside one empty(), which read
            // as though it asked about the value alone, and the trailing '|| $file' decided
            // nothing: $file is FALSE for the whole of this branch.
            $checklist[] = ['type' => 'item', 'label' => 'DB_HOST ('. $db_info['host'] . ')', 'success' => (!empty($db_info['host']) && $able_to_connect)];
            $checklist[] = ['type' => 'item', 'label' => 'DB_DATABASE ('. $db_info['database'] . ')', 'success' => (!empty($db_info['database']) && $able_to_connect)];
            $checklist[] = ['type' => 'item', 'label' => 'DB_USERNAME ('. $db_info['username'] . ')', 'success' => (!empty($db_info['username']) && $able_to_connect)];
            // Never the value: this page is reachable unauthenticated before the install, and the
            // DB_USERNAME row above plus the 'Able to Connect' row below already tell the operator
            // everything they need in order to fix a bad password.
            $pw_set = (!empty($db_info['password'])) ? 'set' : 'not set';
            $checklist[] = ['type' => 'item', 'label' => 'DB_PASSWORD (' . $pw_set . ')', 'success' => (!empty($db_info['password']) && $able_to_connect)];
        }
        else {
            $db_file = database_path('database.' . $db_info['driver']);
            $db_file_writable = is_writable($db_file);
            $db_dir = database_path();
            $db_dir_writable = is_writable($db_dir);
            $checklist[] = ['type' => 'item', 'label' => 'DB file is writable: ' . $db_file, 'success' => $db_file_writable];
            $checklist[] = ['type' => 'item', 'label' => 'DB directory is writable: ' . $db_dir, 'success' => $db_dir_writable];
        }

        $checklist[] = ['type' => 'item', 'label' => 'DB_PREFIX ('. $db_info['prefix'] . ')', 'success' => (!empty($db_info['prefix'])) ? TRUE : NULL];


        $checklist[] = ['type' => 'item', 'label' => 'Able to Connect', 'success' => $able_to_connect];

        if(!$able_to_connect) {
            $checklist[] = ['type' => 'error', 'label' => 'Unable to connect to database:', 'detail' => $db_connect_msg];
        }

        $checklist[] = ['type' => 'hr'];
        $checklist[] = ['type' => 'header', 'label' => 'Directories and Files that need to be Writable'];

        @touch( base_path('storage/logs/laravel.log') ); // Create the log file if it doesn't exist.

        $dir = $checklist_raw['writable'];

        foreach($dir as $d) {
           $checklist[] = ['type' => 'item', 'label' => 'Is Writable: ' . $d, 'success' => is_writable(base_path($d))];
        }

        $test = FALSE;

        if($test) {
            $checklist[] = ['type' => 'hr'];
            $checklist[] = ['type' => 'header', 'label' => 'PHP Extensions'];
            $checklist[] = ['type' => 'item', 'label' => 'Good thingy ', 'success' => TRUE];
            $checklist[] = ['type' => 'item', 'label' => 'OK thingy ', 'success' => NULL];
            $checklist[] = ['type' => 'item', 'label' => 'Bad thingy ', 'success' => FALSE];

            $rs = rand(1,3);
            $rsb = ($rs == 1);
            $rsb = ($rs == 3) ? NULL : $rsb;
            $checklist[] = ['type' => 'item', 'label' => 'Randomly thingy ', 'success' => $rsb];
        }

        $success = TRUE;

        foreach($checklist as $row) {
            if($row['type'] == 'item' && $row['success'] === FALSE) {
                $success = FALSE;
                break;
            }
        }

        return array($checklist, $success);
    }

    static function getServerUrl() 
    {
        if(array_key_exists('HTTP_HOST', $_SERVER)) {
            $current_domain = $_SERVER['HTTP_HOST'];
        }
        elseif(array_key_exists('SERVER_NAME', $_SERVER)) {
            $current_domain = $_SERVER['SERVER_NAME'];
        }
        else {
            $current_domain = 'example.com';
        }

        $http   = (array_key_exists('HTTPS', $_SERVER) && !empty($_SERVER['HTTPS'])) ? 'https://' : 'http://';
        $server = $http . $current_domain;
        return $server;
    }

    static function getImportableDir() 
    {
        return [
            'Models\Books',
            'Models\Verses',
            'Models\Misc',
            'Traits',
            'Renderers\Extras',
        ];
    }

    static function uninstall(Request $request) 
    {
        if(!defined('STDIN')) {
            define('STDIN', fopen('php://stdin', 'r'));
        }

        $InstalledBibles = Bible::where('installed', 1)->get();
        $success = TRUE;

        foreach($InstalledBibles as $B) {
            $B->uninstall();
            $success = ($B->hasErrors()) ? FALSE : $success;
        }

        // Remove all language-specific tables
        $languages = LanguageAttr::groupBy('code')->pluck('code');

        foreach($languages as $l) {
            $Lang = Language::findByCode($l);
            $Lang && $Lang->denitLanguage();
        }

        // Uninstall features
        $InstalledFeatures = Feature::where('installed', 1)->get(); 
        
        foreach($InstalledFeatures as $Feature) {
            $Feature->uninstall();
        }

        $exit_code = Artisan::call('migrate:reset', array('--force' => TRUE)); // Roll back ALL DB migrations

        if(\Schema::hasTable('migrations')) {
            \Schema::drop('migrations');
        }

        return $success;
    }
}
