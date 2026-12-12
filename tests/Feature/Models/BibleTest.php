<?php

namespace Tests\Feature\Models;

use Illuminate\Database\Connection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

use Tests\TestCase;
use App\ImportManager;
use App\Importers\Csv;
use App\Importers\ImporterAbstract;
use App\Models\Bible;
use App\User;

class BibleTest extends TestCase 
{

    private $runInstallTest = FALSE; // installation test can slow things down

    public function testBibleAndVerses() 
    {
        $kjv = Bible::findByModule('kjv');
        $Verses = $kjv->verses();
        // The verses class exists for this one
        $this->assertTrue($Verses->classFileExists());
        $this->assertEquals('App\Models\Verses\Kjv', get_class($Verses));
    }

    public function testNonExistantBible() 
    {
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $niv = Bible::findByModule('dne1', TRUE); // Will throw an exception when not found
    }

    /**
     * Test installation of a Bible
     */
    public function testInstall() 
    {
        if(!$this->runInstallTest) {
            $this->assertTrue(TRUE);
            return;
        }

        echo(PHP_EOL . 'Installation test - offiical module' . PHP_EOL);

        $Bible = Bible::findByModule('kjv');
        $Bible->uninstall();
        $this->assertEquals(0, $Bible->installed);
        $Bible->install();
        $this->assertEquals(1, $Bible->installed);
        $this->assertTrue( Schema::hasTable('verses_kjv') );
        $Bible->enabled = 1;
        $Bible->save();
    }

    /**
     * BSS-279: module_version must round-trip from the module file's info.json into the DB
     * (it is fillable), instead of being overwritten with the app version on install.
     */
    public function testModuleVersionRoundTripsFromModuleFile()
    {
        $module = $this->fixtureModule('bss279rt_');
        $path   = Bible::getModulePath() . $module . '.zip';
        $this->deferCleanup(fn() => $this->removeBibleModuleFixture($module, TRUE));
        $this->writeTestModuleZip($path, '6.1.0', $module);

        try {
            $Bible = Bible::createFromModuleFile($module);
            $this->assertNotFalse($Bible);
            // Previously null (not fillable); now loaded from info.json.
            $this->assertEquals('6.1.0', $Bible->module_version);
        }
        finally {
            Bible::where('module', $module)->delete();
            if (is_file($path)) { unlink($path); }
        }
    }

    /**
     * BSS-279: needsUpdate() must detect a newer module file pulled in from git (mtime moves),
     * ignore an unchanged file cheaply, and not false-flag on an equal-version rebuild.
     */
    public function testNeedsUpdateDetection()
    {
        $module = $this->fixtureModule('bss279det_');
        $path   = Bible::getModulePath() . $module . '.zip';
        $this->deferCleanup(fn() => $this->removeBibleModuleFixture($module, TRUE));
        $this->writeTestModuleZip($path, '6.0.0', $module);

        $Bible = Bible::createFromModuleFile($module);
        $Bible->installed    = 1;
        $Bible->installed_at = date('Y-m-d H:i:s', time() - 60);
        $Bible->needs_update = 0;
        $Bible->save();

        try {
            // Cheap gate: file older than install -> no update, zip not consulted.
            $this->touchModule($path, time() - 120);
            $this->assertFalse($Bible->fresh()->needsUpdate());

            // File newer but same version (e.g. fresh clone resets mtimes) -> no false positive.
            $this->writeTestModuleZip($path, '6.0.0', $module);
            $this->touchModule($path, time() + 10);
            $this->assertFalse($Bible->fresh()->needsUpdate());
            $this->assertEquals(0, $Bible->fresh()->needs_update);

            // File newer AND higher version -> update detected and flag persisted.
            $this->writeTestModuleZip($path, '6.5.0', $module);
            $this->touchModule($path, time() + 10);
            $this->assertTrue($Bible->fresh()->needsUpdate());
            $this->assertEquals(1, $Bible->fresh()->needs_update);

            // Cheap gate returns the persisted flag without re-reading the zip: version on disk
            // is equal (would compute FALSE) yet flag stays 1 because the file predates install.
            $this->writeTestModuleZip($path, '6.0.0', $module);
            $this->touchModule($path, time() - 300);
            $B = $Bible->fresh();
            $B->installed_at = date('Y-m-d H:i:s');
            $B->needs_update = 1;
            $B->save();
            $this->assertTrue($B->fresh()->needsUpdate());
        }
        finally {
            Bible::where('module', $module)->delete();
            if (is_file($path)) { unlink($path); }
        }
    }

    /**
     * BSS-279: a module file whose info.json carries no module_version must land in the DB with
     * the current app version rather than NULL, so later version comparisons have a baseline.
     */
    public function testModuleVersionDefaultsToAppVersionWhenMissing()
    {
        $module = $this->fixtureModule('bss279def_');
        $path   = Bible::getModulePath() . $module . '.zip';
        $this->deferCleanup(fn() => $this->removeBibleModuleFixture($module, TRUE));
        $this->writeTestModuleZip($path, NULL, $module);

        try {
            $Bible = Bible::createFromModuleFile($module);
            $this->assertNotFalse($Bible);
            $this->assertEquals(config('app.version'), $Bible->module_version);
        }
        finally {
            Bible::where('module', $module)->delete();
            if (is_file($path)) { unlink($path); }
        }
    }

    /**
     * BSS-279: syncing on-disk metadata to the DB (updateMetaInfo) makes the module current, so a
     * stale needs_update flag must be cleared -- otherwise needsUpdate()'s cheap mtime gate keeps
     * returning the stale flag without re-inspecting the zip.
     */
    public function testUpdateMetaInfoClearsStaleNeedsUpdate()
    {
        $module = $this->fixtureModule('bss279meta_');
        $path   = Bible::getModulePath() . $module . '.zip';
        $this->deferCleanup(fn() => $this->removeBibleModuleFixture($module, TRUE));
        $this->writeTestModuleZip($path, '6.0.0', $module);

        $Bible = Bible::createFromModuleFile($module);
        $Bible->installed    = 1;
        $Bible->installed_at = date('Y-m-d H:i:s');
        $Bible->needs_update = 1;
        $Bible->save();

        try {
            $Bible->updateMetaInfo();
            $this->assertEquals(0, $Bible->fresh()->needs_update);
        }
        finally {
            Bible::where('module', $module)->delete();
            if (is_file($path)) { unlink($path); }
        }
    }

    /**
     * BSS-279: a module file that changed on disk (mtime moved past install) but whose info.json is
     * missing or corrupt tells us nothing about the on-disk version, so the persisted needs_update
     * flag must be preserved rather than cleared to 0.
     */
    public function testNeedsUpdatePreservesFlagWhenInfoJsonUnreadable()
    {
        $module = $this->fixtureModule('bss279bad_');
        $path   = Bible::getModulePath() . $module . '.zip';
        $this->deferCleanup(fn() => $this->removeBibleModuleFixture($module, TRUE));
        $this->writeTestModuleZip($path, '6.0.0', $module);

        $Bible = Bible::createFromModuleFile($module);
        $Bible->installed    = 1;
        $Bible->installed_at = date('Y-m-d H:i:s', time() - 60);
        $Bible->needs_update = 1;
        $Bible->save();

        try {
            // Module file changed on disk (newer mtime) but info.json is unparseable.
            $this->writeCorruptInfoModuleZip($path, $module);
            $this->touchModule($path, time() + 10);

            $this->assertTrue($Bible->fresh()->needsUpdate());
            $this->assertEquals(1, $Bible->fresh()->needs_update);
        }
        finally {
            Bible::where('module', $module)->delete();
            if (is_file($path)) { unlink($path); }
        }
    }

    private function writeCorruptInfoModuleZip($path, $module)
    {
        if (is_file($path)) {
            unlink($path);
        }

        $Zip = new \ZipArchive();
        $res = $Zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $this->assertTrue($res === TRUE, 'Failed to create corrupt test module zip at: ' . $path);
        $Zip->addFromString('info.json', '{ this is not valid json');
        $Zip->addFromString('verses.txt', '# test');
        $Zip->close();
        clearstatcache(TRUE, $path);
    }

    private function writeTestModuleZip($path, $version, $module)
    {
        if (is_file($path)) {
            unlink($path);
        }

        $info = [
            'name'           => 'BSS279 ' . $module,
            'shortname'      => strtoupper($module),
            'module'         => $module,
            'year'           => '2020',
            'lang'           => 'English',
            'lang_short'     => 'en',
            'official'       => 1,
        ];

        if ($version !== NULL) {
            $info['module_version'] = $version;
        }

        $info = json_encode($info);
        $this->assertNotFalse($info, 'Failed to json_encode test module info.json');

        $Zip = new \ZipArchive();
        $res = $Zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $this->assertTrue($res === TRUE, 'Failed to create test module zip at: ' . $path);
        $Zip->addFromString('info.json', $info);
        $Zip->addFromString('verses.txt', '# test');
        $Zip->close();
        clearstatcache(TRUE, $path);
    }

    private function touchModule($path, $timestamp)
    {
        touch($path, $timestamp);
        clearstatcache(TRUE, $path);
    }

    /**
     * Test installation of an Unofficial Bible module
     */
    public function testInstallUnofficial()
    {
       if(!$this->runInstallTest) {
            $this->assertTrue(TRUE);
            return;
        }

        echo(PHP_EOL . 'Installation test - UNoffiical module' . PHP_EOL);

        $Bible = Bible::findByModule('kjv');
        $Bible->uninstall();
        $Bible->official = 0;
        $Bible->save();
        $Bible->migrateModuleFile();

        $this->assertEquals(0, $Bible->installed);

        $Bible->install();
        $this->assertEquals(1, $Bible->installed);
        $this->assertTrue( Schema::hasTable('verses_kjv') );
        $this->testLookupQuery();

        $Bible->official = 1;
        $Bible->save();
        $Bible->migrateModuleFile();

        $Bible->enabled = 1;
        $Bible->save();
    }

    public function testAddBible() 
    {
        $module = $this->fixtureModule('bobs_test_bible_');
        $this->deferCleanup(fn() => $this->removeBibleModuleFixture($module));

        Bible::create([
            'module' => $module,
            'shortname' => $module,
            'name' => 'Bobs Bible Version',
            'year' => '2016',
            'lang' => 'Spanish',
            'lang_short' => 'es',
            'copyright' => 1,
        ]);

        $Bible = Bible::findByModule($module);

        $this->assertEquals(1, $Bible->copyright);
        $this->assertEquals(0, $Bible->installed);

        // Can't set enabled unless Bible is installed
        $Bible->enabled = 1;
        $this->assertEquals(0, $Bible->enabled);

        $Bible->install(TRUE);
        $this->assertFalse($Bible->hasErrors());
        $this->assertEquals(1, $Bible->installed);

        $Bible->enabled = 1;
        $this->assertEquals(1, $Bible->enabled);

        $class_name = $Bible->getVerseClassName();
        $this->assertEquals('App\Models\Verses\\' . studly_case($module), $class_name);

        $this->assertTrue(Schema::hasTable('verses_' . $module));

        $Bible->uninstall();

        $this->assertEquals(0, $Bible->installed);
        $this->assertEquals(0, $Bible->enabled);
        $this->assertFalse(Schema::hasTable('verses_' . $module));
        $Bible->forceDelete();
    }

    /* PUBLIC METHOD TESTS */
    public function testMethodGetVerseClassNameByModule() 
    {
        // We don't test if the module value would make a valid class
        $class_name = Bible::getVerseClassNameByModule('kjv');
        $this->assertEquals('App\Models\Verses\Kjv', $class_name);
    }

    public function testMethodGetVerseClassName() 
    {
        $kjv = Bible::findByModule('kjv');
        $class_name = $kjv->getVerseClassName();
        $this->assertEquals('App\Models\Verses\Kjv', $class_name);

        $Bible = Bible::where('module', '<>', 'kjv')->where('installed', '=', 1)->first();

        if($Bible) {
            $class_name = $Bible->getVerseClassName();
            $module = $Bible->module;
            $this->assertEquals('App\Models\Verses\\' . studly_case($module), $class_name);
        }
    }

    public function testBibleTable() 
    {
        // Raw queries require us to include the db prefix
        $prefix = DB::getTablePrefix();
        $bibles = DB::select(sprintf('SELECT * FROM %sbibles LIMIT 1', $prefix));

        $this->assertCount(1, $bibles);
        $this->assertInstanceOf('stdClass', $bibles[0]);

        // Generic query builder - no prefix needed
        $Bible = DB::table('bibles')->first();
        $this->assertInstanceOf('stdClass', $Bible);

        // Bible model query builder - no prefix needed
        $Bible = Bible::first();
        $this->assertInstanceOf('App\Models\Bible', $Bible);
    }

    public function testBibleMigrate() 
    {
        $kjv = Bible::findByModule('kjv');
        $of_path = Bible::getModulePath() . $kjv->getModuleFileName();
        $un_path = Bible::getUnofficialModulePath() . $kjv->getModuleFileName();

        // This moves the real KJV module file and flips its official flag: both are put back
        // however the test ends
        $this->restoreColumnsLater($kjv, ['official']);
        $un_existed = is_file($un_path);

        $this->deferCleanup(function() use ($of_path, $un_path, $un_existed) {
            if(!is_file($of_path) && is_file($un_path)) {
                rename($un_path, $of_path);
            }
            elseif(!$un_existed && is_file($un_path) && is_file($of_path)) {
                unlink($un_path);
            }
        });

        // Attempt to migrate, it won't need it.
        $kjv->migrateModuleFile();
        $this->assertEquals($kjv->migrate_code, 0);
        $path = $kjv->getModuleFilePath(TRUE);
        $this->assertEquals($kjv->getModuleFilePath(), $of_path); // KJV is always official
        $this->assertTrue(is_file($of_path));

        // Temporarily make KJV unofficial and migrate it
        $kjv->official = 0;
        $kjv->save();
        $this->assertEquals($kjv->getModuleFilePath(), $un_path);
        $kjv->migrateModuleFile();
        $this->assertEquals($kjv->migrate_code, 2);
        $this->assertTrue(is_file($un_path));

        // Make KJV official and migrate it back
        $kjv->official = 1;
        $kjv->save();
        $this->assertEquals($kjv->getModuleFilePath(), $of_path);
        $kjv->migrateModuleFile();
        $this->assertEquals($kjv->migrate_code, 2);
        $this->assertTrue(is_file($of_path));
    }

    public function testBibleChapterVerse() 
    {
        $kjv = Bible::findByModule('kjv');

        $counts = $kjv->getChapterVerseCount();
        $this->assertCount(66, $counts);
        $this->assertEquals(150, $counts[19]['chapters']);
        $this->assertEquals(176, $counts[19]['chapter_verses'][119]);
        $this->assertEquals(2,   $counts[19]['chapter_verses'][117]);
        $this->assertEquals(28,  $counts[06]['chapter_verses'][18]);
        $this->assertEquals(27,  $counts[40]['chapter_verses'][17]); // Matt 17 - missing v 21 in Critical Text
        $this->assertEquals(20,  $counts[41]['chapter_verses'][16]); // Matt 16 - missing v 9-20 in Critical Text

        // Verbose
        $counts = $kjv->getChapterVerseCount(TRUE);

        $this->assertCount(66, $counts);
        $this->assertEquals(150, $counts[19]['chapters']);
        $this->assertEquals(150, $counts[19]['chapters_max']);
        $this->assertEquals(176, $counts[19]['chapter_verses'][119]['verses']);
        $this->assertEquals(2,   $counts[19]['chapter_verses'][117]['verses']);
        $this->assertEquals(28,  $counts[06]['chapter_verses'][ 18]['verses']);       
        $this->assertEquals(27,  $counts[40]['chapter_verses'][ 17]['verses']); // Matt 17 - missing v 21 in Critical Text
        $this->assertEquals(20,  $counts[41]['chapter_verses'][ 16]['verses']); // Matt 16 - missing v 9-20 in Critical Text 
        $this->assertEquals(176, $counts[19]['chapter_verses'][119]['verses_max']);
        $this->assertEquals(2,   $counts[19]['chapter_verses'][117]['verses_max']);
        $this->assertEquals(28,  $counts[06]['chapter_verses'][ 18]['verses_max']);
        $this->assertEquals(27,  $counts[40]['chapter_verses'][ 17]['verses_max']); // Matt 17 - missing v 21 in Critical Text
        $this->assertEquals(20,  $counts[41]['chapter_verses'][ 16]['verses_max']); // Matt 16 - missing v 9-20 in Critical Text
    }

    public function testGetBookList(): void
    {
        $kjv = Bible::findByModule('kjv');

        // Clear any previously cached value so we exercise the generation path
        Bible::where('module', 'kjv')->update(['book_list' => null]);
        $kjv->book_list = null;

        $bookList = $kjv->getBookList();
        $this->assertSame('entire', $bookList);

        // Assert persisted to DB
        $fresh = Bible::findByModule('kjv');
        $this->assertSame('entire', $fresh->book_list);

        // Assert cached path returns the same value without regenerating
        $this->assertSame('entire', $fresh->getBookList());
    }

    /**
     * Every NOT NULL column on `bibles` without a default is set; see OfficialFlagWorkflowTest.
     */
    protected function makeRaceFixture(): Bible
    {
        $suffix = bin2hex(random_bytes(3));

        $Bible = new Bible();
        $Bible->module     = 'race_' . $suffix;
        $Bible->name       = 'Uninstall Race Fixture ' . $suffix;
        $Bible->shortname  = 'Race ' . $suffix;
        $Bible->year       = '2000';
        $Bible->lang_short = 'en';
        $Bible->save();

        return $Bible;
    }

    protected function removeRaceFixture(?Bible $Bible): void
    {
        if(!$Bible) {
            return;
        }

        $table = $Bible->verses()->getTable();

        if(Schema::hasTable($table)) {
            Schema::drop($table);
        }

        $Bible->forceDelete();
    }

    /**
     * A Bible with no module file can't be installed, and trying - twice, as a bulk Install
     * might - must neither mark it installed nor leave an empty verses table behind.
     */
    public function testInstallWithoutModuleFileFailsCleanly(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $table = $Bible->verses()->getTable();
            $this->assertFalse($Bible->hasModuleFile());

            foreach([1, 2] as $attempt) {
                $Bible->resetErrors();
                $Bible->install();
                $Bible->refresh();

                $this->assertSame(0, (int) $Bible->installed, 'Marked installed on attempt ' . $attempt);
                $this->assertFalse(Schema::hasTable($table), 'Verses table left behind on attempt ' . $attempt);
                $this->assertStringContainsString('no module file', implode(' ', $Bible->getErrors()));
            }

            // An empty table left by an older failed install is not treated as installed either
            $Bible->verses()->install(TRUE);
            $this->assertTrue(Schema::hasTable($table));
            $Bible->install();
            $Bible->refresh();

            $this->assertSame(0, (int) $Bible->installed);
            $this->assertFalse(Schema::hasTable($table));
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A second install of a Bible while one is running must fail, not drop the first install's
     * table (which made the verses load twice, or the first install fail).
     */
    public function testInstallFailsWhileAnotherInstallIsRunning(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;
        $Other = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $table = $Bible->verses()->getTable();

            // The running install: another process (connection) holds the lock and has created
            // its table, not yet filled
            $Other = $this->holdInstallLock($Bible);
            $Bible->verses()->install(TRUE);

            $Bible->install();
            $Bible->refresh();

            $this->assertSame(0, (int) $Bible->installed);
            $this->assertTrue(Schema::hasTable($table), 'The running install\'s table was dropped');
            $this->assertStringContainsString('already being installed', implode(' ', $Bible->getErrors()));

            // A process that dies releases the lock with its connection, so it can't block
            // later installs
            $Other->disconnect();
            $Other = NULL;
            $Bible->resetErrors();
            $Bible->install(TRUE);
            $Bible->refresh();

            $this->assertSame(1, (int) $Bible->installed);
            $this->assertSame([], $Bible->getErrors());
        }
        finally {
            $Other && $Other->disconnect();
            $this->removeRaceFixture($Bible);
        }
    }

    protected function skipUnlessInstallLockSupported(): void
    {
        if(!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], TRUE)) {
            $this->markTestSkipped('The install lock is a MySQL named lock; other drivers install unlocked');
        }
    }

    /**
     * Hold a Bible's install lock as another process would, until the connection is closed.
     */
    protected function holdInstallLock(Bible $Bible): Connection
    {
        $Other = DB::connectUsing('race_install_lock', config('database.connections.' . config('database.default')), TRUE);
        $this->assertSame(1, (int) $Other->selectOne('SELECT GET_LOCK(?, 0) AS got', [$Bible->getInstallLockName()])->got);

        return $Other;
    }

    /**
     * An uninstall - by itself, or as part of deleting the Bible - must not touch a Bible that
     * another request is installing or uninstalling.
     */
    public function testUninstallFailsWhileAnotherInstallIsRunning(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;
        $Other = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->install(TRUE, TRUE);
            $table = $Bible->verses()->getTable();
            $Other = $this->holdInstallLock($Bible);

            $this->assertFalse($Bible->uninstall());
            $this->assertStringContainsString('already being installed or uninstalled', implode(' ', $Bible->getErrors()));
            $Bible->refresh();

            $this->assertSame(1, (int) $Bible->installed);
            $this->assertSame(1, (int) $Bible->enabled);
            $this->assertTrue(Schema::hasTable($table));

            $this->artisan('bible:uninstall', ['--module' => $Bible->module, '--hard' => TRUE])->assertFailed();
            $this->assertNotNull(Bible::find($Bible->id), 'Bible deleted while being installed');
            $this->assertTrue(Schema::hasTable($table));

            $response = $this->actingAs(User::find(1))->deleteJson('/admin/bibles/' . $Bible->id);

            $response->assertStatus(200)->assertJson(['success' => FALSE]);
            $this->assertNotNull(Bible::find($Bible->id), 'Bible deleted while being installed');
            $this->assertTrue(Schema::hasTable($table));

            $Other->disconnect();
            $Other = NULL;

            $this->artisan('bible:uninstall', ['--module' => $Bible->module])->assertSuccessful();
            $this->assertFalse(Schema::hasTable($table));
        }
        finally {
            $Other && $Other->disconnect();
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * The lock must cover saving the installed flag and dropping the table, not just loading
     * the verses: another install could otherwise slip in between the two.
     */
    public function testInstallLockCoversTheFlagsAndTheTable(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $table = $Bible->verses()->getTable();
            $lock  = $Bible->getInstallLockName();
            $id    = $Bible->id;
            $steps = [];

            DB::listen(function($query) use ($table, $lock, $id, &$steps) {
                $step = NULL;

                if(preg_match('/^(create|drop) table/i', $query->sql, $match) && str_contains($query->sql, $table)) {
                    $step = strtolower($match[1]);
                }
                elseif(preg_match('/^update \S*bibles\S* /i', $query->sql) && in_array($id, $query->bindings)) {
                    $step = 'flags';
                }

                if($step) {
                    $free = (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$lock])->free;
                    $steps[] = $step . ($free ? ' unlocked' : ' locked');
                }
            });

            $this->assertTrue($Bible->install(TRUE));
            $this->assertSame(['create locked', 'flags locked'], $steps);

            $steps = [];
            $this->assertTrue($Bible->uninstall());
            $this->assertSame(['flags locked', 'drop locked'], $steps);

            $this->assertSame(1, (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$lock])->free, 'Lock not released');
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A model loaded before another request installed or uninstalled the Bible must act on what
     * the database says now.
     */
    public function testInstallAndUninstallIgnoreStaleFlags(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $table = $Bible->verses()->getTable();
            $StaleInstall   = Bible::findOrFail($Bible->id);
            $StaleUninstall = Bible::findOrFail($Bible->id);

            $this->assertTrue($Bible->install(TRUE, TRUE));
            DB::table($table)->insert(['book' => 1, 'chapter' => 1, 'verse' => 1, 'chapter_verse' => 1001, 'text' => 'Installed']);

            // Loaded before the install: doesn't rebuild the table
            $this->assertTrue($StaleInstall->install());
            $this->assertStringContainsString('Already installed', implode(' ', $StaleInstall->getErrors()));
            $this->assertSame(1, DB::table($table)->count());

            // Loaded before the install: still uninstalls it, saving the flags
            $this->assertTrue($StaleUninstall->uninstall());
            $this->assertFalse($StaleUninstall->hasErrors());
            $this->assertFalse(Schema::hasTable($table));

            $flags = DB::table('bibles')->where('id', $Bible->id)->first(['installed', 'enabled']);
            $this->assertSame(0, (int) $flags->installed);
            $this->assertSame(0, (int) $flags->enabled);

            // Loaded before the uninstall: installs it again, saving the flags
            $this->assertSame(1, (int) $Bible->installed);
            $this->assertTrue($Bible->install(TRUE, TRUE));

            $flags = DB::table('bibles')->where('id', $Bible->id)->first(['installed', 'enabled']);
            $this->assertSame(1, (int) $flags->installed);
            $this->assertSame(1, (int) $flags->enabled);
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * Write a module file for an unofficial race fixture.
     *
     * @param array<string, string> $files contents by file name
     * @return string path to the file
     */
    protected function makeRaceModuleFile(Bible $Bible, array $files): string
    {
        $Bible->official = 0;
        $Bible->save();

        $path = $Bible->getModuleFilePath();
        $this->assertFalse(is_file($path));

        $Zip = new \ZipArchive();
        $this->assertTrue($Zip->open($path, \ZipArchive::CREATE));

        foreach($files as $name => $contents) {
            $Zip->addFromString($name, $contents);
        }

        $Zip->close();

        return $path;
    }

    /**
     * Record whether a Bible's install lock is held when each matching query runs.
     *
     * @param array<int, string> $patterns regular expressions
     * @return \ArrayObject<int, bool> TRUE for each query run under the lock
     */
    protected function watchInstallLock(Bible $Bible, array $patterns): \ArrayObject
    {
        $lock = $Bible->getInstallLockName();
        $Held = new \ArrayObject();

        DB::listen(function($query) use ($patterns, $lock, $Held) {
            foreach($patterns as $pattern) {
                if(preg_match($pattern, $query->sql)) {
                    $Held[] = !DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$lock])->free;
                }
            }
        });

        return $Held;
    }

    /**
     * A module file with no verses in it must not leave a Bible marked installed with no verses,
     * and the command must report the failure.
     */
    public function testInstallWithoutVersesFails(): void
    {
        $Bible = NULL;
        $file  = NULL;
        $info  = ['info.json' => json_encode(['delimiter' => '|', 'fields' => Bible::getExportFields()])];

        try {
            $Bible = $this->makeRaceFixture();

            $modules = [
                'no verses file' => $info,
                'empty'          => $info + ['verses.txt' => ''],
                'only comments'  => $info + ['verses.txt' => "# nothing here\n"],
            ];

            foreach($modules as $label => $files) {
                $file = $this->makeRaceModuleFile($Bible, $files);

                $this->artisan('bible:install', ['--module' => $Bible->module, '--enable' => TRUE])->assertFailed();
                $Bible->refresh();

                $this->assertSame(0, (int) $Bible->installed, $label);
                $this->assertSame(0, (int) $Bible->enabled, $label);
                $this->assertFalse(Schema::hasTable($Bible->verses()->getTable()), $label);
                unlink($file);
            }
        }
        finally {
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * The command must install and enable under one lock, or an uninstall in between could leave
     * a Bible enabled with no verses.  It must also enable a Bible that is already installed.
     */
    public function testInstallCommandEnablesUnderTheInstallLock(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;

        try {
            foreach(['new' => FALSE, 'already installed' => TRUE] as $label => $installed) {
                $Bible = $this->makeRaceFixture();
                $file  = $this->makeRaceModuleFile($Bible, [
                    'info.json'  => json_encode(['delimiter' => '|', 'fields' => Bible::getExportFields()]),
                    'verses.txt' => '1|1|1|Verse text||',
                ]);

                try {
                    $installed && $this->assertTrue($Bible->install());
                    $Held = $this->watchInstallLock($Bible, ['/^update \S*bibles\b/i']);

                    $this->artisan('bible:install', ['--module' => $Bible->module, '--enable' => TRUE])->assertSuccessful();
                    $Bible->refresh();

                    $this->assertSame(1, (int) $Bible->enabled, $label);
                    $this->assertNotEmpty((array) $Held, $label);
                    $this->assertNotContains(FALSE, (array) $Held, $label);
                }
                finally {
                    unlink($file);
                }

                $this->removeRaceFixture($Bible);
                $Bible = NULL;
            }
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * An update that can't read the Bible's settings from the module file isn't complete, so it
     * must still be offered.
     */
    public function testUpdateThatCannotRevertMetaInfoIsNotMarkedUpdated(): void
    {
        $Bible = NULL;
        $file  = NULL;
        $watch = TRUE;

        try {
            $Bible = $this->makeRaceFixture();
            $files = [
                'info.json'  => json_encode(['delimiter' => '|', 'fields' => Bible::getExportFields()]),
                'verses.txt' => '1|1|1|Verse text||',
            ];
            $file  = $this->makeRaceModuleFile($Bible, $files);
            touch($file, time() - 3600);
            $this->assertTrue($Bible->install());
            $Bible->needs_update = 1;
            $Bible->save();

            // The module file goes missing once the new verses have been read from it
            DB::listen(function($query) use (&$watch, $file) {
                if($watch && str_contains($query->sql, 'verses_stg_') && stripos($query->sql, 'insert') === 0 && is_file($file)) {
                    unlink($file);
                }
            });

            $response = $this->actingAs(User::find(1))->postJson('/admin/bibles/update/' . $Bible->id);
            $watch = FALSE;

            $this->assertFalse(is_file($file), 'The module file should have been removed partway');
            $response->assertStatus(200)->assertJson(['success' => FALSE]);
            $Bible->refresh();
            $this->assertSame(1, (int) $Bible->needs_update);
            $this->assertSame(1, (int) $Bible->installed);

            // And it can be updated once the file is back
            $this->makeRaceModuleFile($Bible, $files);
            touch($file, time() - 3600);
            $this->actingAs(User::find(1))->postJson('/admin/bibles/update/' . $Bible->id)->assertJson(['success' => TRUE]);
            $this->assertSame(0, (int) $Bible->fresh()->needs_update);
        }
        finally {
            $watch = FALSE;
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * Deleting a Bible must hold the lock until it is gone, and an install that was waiting on it
     * must not build a verses table for a Bible that no longer exists.
     */
    public function testDeleteHoldsTheInstallLock(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->official = 0;
            $Bible->save();
            $Bible->install(TRUE);
            $table = $Bible->verses()->getTable();
            $Stale = Bible::findOrFail($Bible->id);
            $Held  = $this->watchInstallLock($Bible, ['/^drop table \S*' . $table . '/i', '/^delete from \S*bibles\b/i']);

            $this->actingAs(User::find(1))->postJson('/admin/bibles/delete/' . $Bible->id)
                ->assertStatus(200)
                ->assertJson(['success' => TRUE]);

            $this->assertSame([TRUE, TRUE], $Held->getArrayCopy());
            $this->assertNull(Bible::find($Bible->id));

            $this->assertFalse($Stale->install(TRUE));
            $this->assertStringContainsString('no longer exists', implode(' ', $Stale->getErrors()));
            $this->assertFalse(Schema::hasTable($table));
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * An uninstall of a Bible deleted by another request must not drop the verses table of a
     * Bible since re-created with the same module.
     */
    public function testUninstallOfDeletedBibleKeepsRecreatedTable(): void
    {
        $Bible = NULL;
        $Recreated = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $this->assertTrue($Bible->install(TRUE));
            $table = $Bible->verses()->getTable();
            $Stale = Bible::findOrFail($Bible->id);

            $this->assertTrue($Bible->uninstall());
            $Bible->delete();

            $Recreated = $Stale->replicate();
            $Recreated->installed = 0;
            $Recreated->save();
            $this->assertTrue($Recreated->install(TRUE));

            $this->assertFalse($Stale->uninstall());
            $this->assertStringContainsString('no longer exists', implode(' ', $Stale->getErrors()));
            $this->assertTrue(Schema::hasTable($table));
            $this->assertSame(1, (int) $Recreated->fresh()->installed);
        }
        finally {
            $this->removeRaceFixture($Recreated ?? $Bible);
        }
    }

    /**
     * Updating a module uninstalls and installs it under one lock, keeping it enabled.
     */
    public function testUpdateModuleHoldsOneInstallLock(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;
        $Other = NULL;
        $file  = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $file  = $this->makeRaceModuleFile($Bible, [
                'info.json'  => json_encode(['delimiter' => '|', 'fields' => Bible::getExportFields()]),
                'verses.txt' => '1|1|1|Verse text||',
            ]);
            touch($file, time() - 3600);

            $this->assertTrue($Bible->install(FALSE, TRUE));
            $Bible->needs_update = 1;
            $Bible->save();

            $table = $Bible->verses()->getTable();
            $url   = '/admin/bibles/update/' . $Bible->id;
            $Admin = User::find(1);

            // Another request has the lock: refused, and nothing changes
            $Other = $this->holdInstallLock($Bible);
            $response = $this->actingAs($Admin)->postJson($url);
            $response->assertStatus(200)->assertJson(['success' => FALSE]);
            $this->assertStringContainsString('already being installed or uninstalled', implode(' ', $response->json('errors')));
            $Bible->refresh();
            $this->assertSame(1, (int) $Bible->enabled);
            $this->assertSame(1, (int) $Bible->needs_update);
            $Other->disconnect();
            $Other = NULL;

            $locks = 0;

            DB::listen(function($query) use (&$locks) {
                $locks += (int) str_contains($query->sql, 'GET_LOCK');
            });

            $Held = $this->watchInstallLock($Bible, ['/^(?:create|drop|rename|alter) table /i', '/^update \S*bibles\b/i']);

            $this->actingAs($Admin)->postJson($url)->assertStatus(200)->assertJson(['success' => TRUE]);

            $this->assertSame(1, $locks, 'The lock was released and taken again partway');
            $this->assertNotContains(FALSE, $Held->getArrayCopy());
            $this->assertGreaterThan(3, count($Held));

            $Bible->refresh();
            $this->assertSame(1, (int) $Bible->installed);
            $this->assertSame(1, (int) $Bible->enabled);
            $this->assertSame(0, (int) $Bible->needs_update);
            $this->assertSame(1, DB::table($table)->count());
        }
        finally {
            $Other && $Other->disconnect();
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * An importer that writes one verse, in place of reading a file.
     */
    protected function makeRaceImporter(Bible $Bible): ImporterAbstract
    {
        $Importer = new class extends ImporterAbstract {
            public int $runs = 0;

            protected function _importHelper(Bible &$Bible): bool
            {
                $this->runs ++;
                $this->saveBible();
                $this->_addVerse(1, 1, 1, 'Imported');
                $this->_insertVerses();

                return TRUE;
            }

            public function checkUploadedFile(UploadedFile $File): bool
            {
                return TRUE;
            }
        };

        $Importer->module = $Bible->module;
        $Importer->insert_into_bible_table = FALSE;

        return $Importer;
    }

    /**
     * An import must not add its verses to a Bible another request is installing.
     */
    public function testImportFailsWhileAnInstallIsRunning(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;
        $Other = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->verses()->install(TRUE);
            $table = $Bible->verses()->getTable();
            $Other = $this->holdInstallLock($Bible);

            $Importer = $this->makeRaceImporter($Bible);
            $this->assertFalse($Importer->import());
            $this->assertSame(0, $Importer->runs);
            $this->assertStringContainsString('already being installed or uninstalled', implode(' ', $Importer->getErrors()));
            $this->assertSame(0, DB::table($table)->count());
        }
        finally {
            $Other && $Other->disconnect();
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * An import that can't start must not delete the Bible, as one that fails does: another
     * request is installing it.
     */
    public function testImportManagerKeepsBibleWhileAnInstallIsRunning(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;
        $Other = NULL;
        $file  = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $name  = $Bible->module . '.csv';
            $file  = (new Csv())->getImportDir() . $name;
            file_put_contents($file, '');
            $Other = $this->holdInstallLock($Bible);

            $Manager = new ImportManager();
            $result  = $Manager->importFile([
                '_importer' => 'csv',
                '_file'     => $name,
                '_settings' => json_encode([]),
                'module'    => $Bible->module,
            ], Bible::findOrFail($Bible->id));

            $this->assertFalse($result);
            $this->assertStringContainsString('already being installed or uninstalled', implode(' ', $Manager->getErrors()));
            $this->assertNotNull(Bible::find($Bible->id), 'Bible deleted while being installed');
        }
        finally {
            $Other && $Other->disconnect();
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * The lock must be held until the imported verses are in, not just while the table is built.
     */
    public function testImportHoldsTheInstallLock(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->install(TRUE);
            $table = $Bible->verses()->getTable();
            $Held  = $this->watchInstallLock($Bible, ['/^(?:create|drop) table \S*' . $table . '/i', '/^insert into \S*' . $table . '/i']);

            $Importer = $this->makeRaceImporter($Bible);
            $this->assertTrue($Importer->import(), implode(' ', $Importer->getErrors()));

            // The base saveBible() uninstalls and reinstalls the table: drop, create, then insert
            $this->assertSame([TRUE, TRUE, TRUE], $Held->getArrayCopy());
            $this->assertSame(1, DB::table($table)->count());
            $this->assertSame(1, (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$Bible->getInstallLockName()])->free, 'Lock not released');
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * An install that fails partway through loading the verses must not leave the part-filled
     * table behind: the next install would take it for an installed Bible.
     */
    public function testInstallFailingPartwayLeavesNoTable(): void
    {
        $Bible = NULL;
        $file  = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->official = 0;
            $Bible->save();

            $table = $Bible->verses()->getTable();
            $file  = $Bible->getModuleFilePath();
            $this->assertFalse(is_file($file));

            // More lines than one insert batch, so a batch is already in the table when the
            // load fails
            $lines = [];

            for($i = 0; $i < 1005; $i ++) {
                $lines[] = '1|' . (intdiv($i, 200) + 1) . '|' . ($i % 200 + 1) . '|Verse text||';
            }

            $Zip = new \ZipArchive();
            $this->assertTrue($Zip->open($file, \ZipArchive::CREATE));
            $Zip->addFromString('info.json', json_encode(['delimiter' => '|', 'fields' => Bible::getExportFields()]));
            $Zip->addFromString('verses.txt', implode("\n", $lines));
            $Zip->close();

            // A database error (lost connection, packet too large ...) after the first batch
            // has been inserted; only the first install attempt fails
            $failed = FALSE;

            $rows_at_failure = NULL;

            DB::listen(function($query) use ($table, &$failed, &$rows_at_failure) {
                // QueryExecuted fires after the insert has run, so its rows are in the table
                if(!$failed && str_starts_with($query->sql, 'insert into') && str_contains($query->sql, $table)) {
                    $failed = TRUE;
                    $rows_at_failure = DB::table($table)->count();
                    throw new \RuntimeException('Simulated database error');
                }
            });

            $Bible->install();
            $Bible->refresh();

            $this->assertTrue($failed);
            $batch_size = \App\Helpers::getInsertChunkSize(count(Bible::getExportFields()) + 1, $Bible->verses()->getConnectionName());
            $this->assertSame($batch_size, $rows_at_failure, 'The load did not fail partway');
            $this->assertSame(0, (int) $Bible->installed);
            $this->assertFalse(Schema::hasTable($table), 'Part-filled table left behind');
            $this->assertStringContainsString('Could not install Bible table', implode(' ', $Bible->getErrors()));

            // An install killed partway (no chance to clean up) leaves part of the verses
            $Bible->verses()->install(TRUE);
            DB::table($table)->insert(['book' => 1, 'chapter' => 1, 'verse' => 1, 'chapter_verse' => 1001, 'text' => 'Leftover']);

            // Installing again rebuilds the whole Bible, not just what a failed attempt left
            $Bible->resetErrors();
            $Bible->install();
            $Bible->refresh();

            $this->assertSame(1, (int) $Bible->installed);
            $this->assertSame(1005, DB::table($table)->count());
        }
        finally {
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A concurrent request decides which verses tables to query from the enabled / installed
     * flags, so they must already be cleared in the database when the table is dropped.
     */
    public function testUninstallClearsFlagsBeforeDroppingTable(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->install(TRUE, TRUE); // structure only - an empty table is enough here
            $Bible->refresh();
            $this->assertSame(1, (int) $Bible->enabled);

            $table = $Bible->verses()->getTable();
            $flagsAtDrop = NULL;

            DB::listen(function($query) use ($Bible, $table, &$flagsAtDrop) {
                if($flagsAtDrop === NULL && stripos($query->sql, 'drop table') !== FALSE && str_contains($query->sql, $table)) {
                    $flagsAtDrop = (array) DB::table('bibles')->where('id', $Bible->id)->first(['installed', 'enabled']);
                }
            });

            $Bible->uninstall();

            $this->assertNotNull($flagsAtDrop, 'Verses table was never dropped');
            $this->assertSame(0, (int) $flagsAtDrop['installed'], 'Bible still marked installed when its table was dropped');
            $this->assertSame(0, (int) $flagsAtDrop['enabled'], 'Bible still marked enabled when its table was dropped');
            $this->assertFalse(Schema::hasTable($table));
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A model loaded just before a concurrent uninstall still says installed; the book list must
     * not fail the request, nor cache the empty answer.
     */
    public function testGetBookListWhenVersesTableIsMissing(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->installed = 1;
            $Bible->save();

            $this->assertFalse(Schema::hasTable($Bible->verses()->getTable()));
            $this->assertSame('', $Bible->getBookList());
            $this->assertNull(Bible::find($Bible->id)->book_list, 'Empty book list must not be persisted');
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A module file that won't load must not take the Bible it would update offline.
     */
    public function testFailedModuleUpdateKeepsTheBible(): void
    {
        $Bible = NULL;
        $file  = NULL;
        $spare = $this->spareVersesTables();

        try {
            $Bible = $this->makeRaceFixture();
            $info  = json_encode(['delimiter' => '|', 'fields' => Bible::getExportFields()]);
            $file  = $this->makeRaceModuleFile($Bible, ['info.json' => $info, 'verses.txt' => '1|1|1|Old text||']);
            $this->assertTrue($Bible->install(FALSE, TRUE));
            $table = $Bible->verses()->getTable();

            $bad = [
                'no verses file'  => ['info.json' => $info],
                'no verses'       => ['info.json' => $info, 'verses.txt' => "# nothing here\n"],
                'not a zip file'  => NULL,
            ];

            foreach($bad as $label => $files) {
                unlink($file);
                $files ? $this->makeRaceModuleFile($Bible, $files) : file_put_contents($file, 'not a zip');
                touch($file, time() - 3600);
                $Bible->needs_update = 1;
                $Bible->save();

                $this->actingAs(User::find(1))->postJson('/admin/bibles/update/' . $Bible->id)
                    ->assertStatus(200)
                    ->assertJson(['success' => FALSE]);

                $Bible->refresh();
                $this->assertSame(1, (int) $Bible->installed, $label);
                $this->assertSame(1, (int) $Bible->enabled, $label);
                $this->assertSame(1, (int) $Bible->needs_update, $label);
                $this->assertSame(['Old text'], DB::table($table)->pluck('text')->all(), $label);
            }

            // And a good one replaces the verses
            unlink($file);
            $this->makeRaceModuleFile($Bible, ['info.json' => $info, 'verses.txt' => '1|1|1|New text||']);
            touch($file, time() - 3600);

            $this->actingAs(User::find(1))->postJson('/admin/bibles/update/' . $Bible->id)->assertJson(['success' => TRUE]);
            $Bible->refresh();
            $this->assertSame(1, (int) $Bible->enabled);
            $this->assertSame(0, (int) $Bible->needs_update);
            $this->assertSame(['New text'], DB::table($table)->pluck('text')->all());
            $this->assertSame($spare, $this->spareVersesTables());
        }
        finally {
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A failed import over an existing Bible must leave it as it was: settings, flags and verses.
     */
    public function testFailedImportOverExistingBibleKeepsIt(): void
    {
        $Bible = NULL;
        $file  = NULL;
        $spare = $this->spareVersesTables();

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->install(TRUE, TRUE);
            $table = $Bible->verses()->getTable();
            DB::table($table)->insert(['book' => 1, 'chapter' => 1, 'verse' => 1, 'chapter_verse' => 1001, 'text' => 'Old text']);

            $name = $Bible->module . '.csv';
            $file = (new Csv())->getImportDir() . $name;
            $good = ['col_A' => 'b', 'col_B' => 'c', 'col_C' => 'v', 'col_D' => 't', 'first_row_data' => 2];
            file_put_contents($file, ''); // Empty, so the importer fails - after dropping the old verses
            $before = (array) DB::table('bibles')->find($Bible->id);

            $import = function(array $settings) use ($Bible, $name): array {
                $Manager = new ImportManager();
                $result  = $Manager->importFile([
                    '_importer' => 'csv',
                    '_file'     => $name,
                    '_settings' => json_encode($settings),
                    'module'    => $Bible->module,
                    'name'      => $Bible->name . ' changed',
                ], Bible::findOrFail($Bible->id));

                return [$result, implode(' ', $Manager->getErrors())];
            };

            foreach(['rejected settings' => [], 'unreadable file' => $good] as $label => $settings) {
                [$result, $errors] = $import($settings);

                $this->assertFalse($result, $label);
                $this->assertNotSame('', $errors, $label);
                $this->assertEquals($before, (array) DB::table('bibles')->find($Bible->id), $label);
                $this->assertSame(['Old text'], DB::table($table)->pluck('text')->all(), $label);
            }

            $this->assertStringContainsString('Could not open file', $errors);

            // Not installed: nothing to put back, and nothing must be left behind
            $Bible->refresh()->uninstall();
            [$result] = $import($good);
            $this->assertFalse($result);
            $this->assertSame(0, (int) $Bible->fresh()->installed);
            $this->assertFalse(Schema::hasTable($table));

            // And one that works replaces the Bible
            $Bible->install(TRUE);
            file_put_contents($file, "Book,Chapter,Verse,Text\n1,1,1,New text\n");
            [$result, $errors] = $import($good);
            $this->assertTrue($result, $errors);
            $this->assertStringEndsWith(' changed', $Bible->fresh()->name);
            $this->assertSame(['New text'], DB::table($table)->pluck('text')->all());
            $this->assertSame($spare, $this->spareVersesTables());
        }
        finally {
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * Restoring from a backup that is gone must fail without dropping the verses table.
     */
    public function testRestoreFromMissingBackupKeepsVerses(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->verses()->install(TRUE);
            $table = $Bible->verses()->getTable();
            DB::table($table)->insert(['book' => 1, 'chapter' => 1, 'verse' => 1, 'chapter_verse' => 1001, 'text' => 'Kept text']);

            $this->assertFalse($Bible->verses()->restoreFromBackup('verses_bak_0000000000'));
            $this->assertSame(['Kept text'], DB::table($table)->pluck('text')->all());

            // And one that exists is put back, then dropped
            $backup = $Bible->verses()->backup();
            DB::table($table)->update(['text' => 'Changed text']);

            $this->assertTrue($Bible->verses()->restoreFromBackup($backup));
            $this->assertSame(['Kept text'], DB::table($table)->pluck('text')->all());
            $this->assertFalse(Schema::hasTable($backup));
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * Backup, staging and retired verses tables.
     *
     * @return array<int, string>
     */
    protected function spareVersesTables(): array
    {
        $prefix = DB::connection()->getTablePrefix() . 'verses_';
        $tables = DB::connection()->getDriverName() == 'sqlite'
            ? DB::select("SELECT name FROM sqlite_master WHERE type = 'table'")
            : DB::select('SHOW TABLES');

        $names = array_map(fn($row) => (string) current((array) $row), $tables);

        return array_values(preg_grep('/^' . $prefix . '(stg|old|bak)_[0-9a-f]{10}$/', $names));
    }

    /**
     * A rename holds the install locks of both names, and runs nothing while either is held
     * elsewhere.
     */
    public function testRunWithRenameLockNeedsBothLocks(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;
        $Other = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $New   = new Bible();
            $New->module = $Bible->module . '_new';

            // The new name in capitals, as a form may send it: the lock is that of the name saved
            foreach(['old name' => $Bible, 'new name' => $New] as $label => $Locked) {
                $Other = $this->holdInstallLock($Locked);
                $ran   = FALSE;

                $this->assertNull($Bible->runWithRenameLock(strtoupper($New->module), function() use (&$ran): bool {
                    $ran = TRUE;
                    return TRUE;
                }), $label);

                $this->assertFalse($ran, $label);
                $Other->disconnect();
                $Other = NULL;
            }

            $free = fn(Bible $Locked): int => (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$Locked->getInstallLockName()])->free;

            $this->assertFalse($Bible->runWithRenameLock($New->module, function() use ($Bible, $New, $free): bool {
                $this->assertSame(0, $free($Bible));
                $this->assertSame(0, $free($New));
                return FALSE;
            }));

            $this->assertSame(1, $free($Bible), 'Old name lock not released');
            $this->assertSame(1, $free($New), 'New name lock not released');
        }
        finally {
            $Other && $Other->disconnect();
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A model loaded before the Bible was renamed takes the old name's lock, which no longer
     * guards it: installing from it would build a table under the old name and mark the renamed
     * Bible installed.
     */
    public function testInstallFailsOnAModelLoadedBeforeARename(): void
    {
        $Bible = NULL;

        try {
            $Bible   = $this->makeRaceFixture();
            $Stale   = Bible::findOrFail($Bible->id);
            $renamed = $Bible->module . '_new';
            $Bible->module = $renamed;
            $Bible->save();

            $this->assertFalse($Stale->install(TRUE));
            $this->assertStringContainsString('has been renamed', implode(' ', $Stale->getErrors()));
            $this->assertFalse(Schema::hasTable($Stale->verses()->getTable()), 'Table built under the old name');
            $this->assertFalse(Schema::hasTable($Bible->verses()->getTable()));
            $this->assertSame(0, (int) $Bible->fresh()->installed);
        }
        finally {
            if($Bible && isset($Stale)) {
                Schema::dropIfExists($Stale->verses()->getTable());
            }

            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * Validation refuses to rename an installed Bible, but checks before the import takes its
     * locks: a Bible installed since then must not be renamed by the import either.
     */
    public function testImportManagerWontRenameABibleInstalledSinceValidation(): void
    {
        $Bible = NULL;
        $file  = NULL;

        try {
            $Bible  = $this->makeRaceFixture();
            $module = $Bible->module;
            $name   = $module . '.csv';
            $file   = (new Csv())->getImportDir() . $name;
            file_put_contents($file, '');

            $Stale = Bible::findOrFail($Bible->id); // Loaded uninstalled, as validation saw it
            $Bible->install(TRUE);

            $Manager = new ImportManager();
            $result  = $Manager->importFile([
                '_importer' => 'csv',
                '_file'     => $name,
                '_settings' => json_encode(['first_row_data' => 1, 'col_A' => 'bn', 'col_B' => 'c', 'col_C' => 'v', 'col_D' => 't']),
                'module'    => $module . '_new',
            ], $Stale);

            $this->assertFalse($result);
            $this->assertStringContainsString('cannot be changed while the Bible is installed', implode(' ', $Manager->getErrors()));
            $this->assertSame($module, $Bible->fresh()->module);
            $this->assertSame(1, (int) $Bible->fresh()->installed);
            $this->assertTrue(Schema::hasTable($Bible->verses()->getTable()));
        }
        finally {
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * Nothing runs under the install lock for a Bible another request has deleted: a save would
     * update no rows, and an install leave a verses table belonging to no Bible.
     */
    public function testLockedOperationsRefuseADeletedBible(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Stale = Bible::findOrFail($Bible->id);
            Bible::whereKey($Bible->id)->toBase()->delete();
            $ran = FALSE;

            $this->assertFalse($Stale->runWithInstallLock(function() use (&$ran): bool {
                $ran = TRUE;
                return TRUE;
            }));

            $this->assertFalse($ran);
            $this->assertStringContainsString('no longer exists', implode(' ', $Stale->getErrors()));

            // Nor a rename, which runs under the old name's lock and the new one's
            $this->assertFalse($Stale->runWithRenameLock($Stale->module . '_new', function() use (&$ran): bool {
                $ran = TRUE;
                return TRUE;
            }));

            $this->assertFalse($ran);
            $this->assertFalse($Stale->enable());
            $this->assertFalse(Schema::hasTable($Stale->verses()->getTable()));
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A model loaded while the Bible was installed must not enable it once another request has
     * uninstalled it: it would be enabled with no verses table.
     */
    public function testEnableRefusesABibleUninstalledSinceLoaded(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $this->assertTrue($Bible->install(TRUE));
            $Stale = Bible::findOrFail($Bible->id);
            $this->assertSame(1, (int) $Stale->installed);

            $this->assertTrue($Bible->uninstall());

            $this->assertFalse($Stale->enable());
            $this->assertContains('Cannot enable, Bible is not installed.', $Stale->getErrors());
            $this->assertSame(0, (int) $Bible->fresh()->enabled);
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * enable() and disable() change the flag of an installed Bible, and release the lock after.
     */
    public function testEnableAndDisable(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $this->assertFalse($Bible->enable(), 'Enabled while not installed');
            $this->assertTrue($Bible->install(TRUE));

            $this->assertTrue($Bible->enable());
            $this->assertSame(1, (int) $Bible->fresh()->enabled);

            $this->assertTrue($Bible->disable());
            $this->assertSame(0, (int) $Bible->fresh()->enabled);

            if(in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], TRUE)) {
                $this->assertSame(1, (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$Bible->getInstallLockName()])->free, 'Lock not released');
            }
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * Enabling or disabling must wait for an install or uninstall of the Bible to finish.
     */
    public function testEnableAndDisableFailWhileAnInstallIsRunning(): void
    {
        $this->skipUnlessInstallLockSupported();

        $Bible = NULL;
        $Other = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $this->assertTrue($Bible->install(TRUE));
            $Other = $this->holdInstallLock($Bible);

            $this->assertFalse($Bible->enable());
            $this->assertFalse($Bible->disable());
            $this->assertStringContainsString('already being installed or uninstalled', implode(' ', $Bible->getErrors()));
            $this->assertSame(0, (int) $Bible->fresh()->enabled);
        }
        finally {
            $Other && $Other->disconnect();
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * bible:enable reports a Bible it can't enable, but --all, which covers every Bible, leaves
     * the uninstalled ones alone as it always has.
     */
    public function testEnableCommandReportsAnUninstalledBible(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();

            $this->artisan('bible:enable', ['--module' => $Bible->module])
                ->expectsOutputToContain('Cannot enable, Bible is not installed.')
                ->assertFailed();

            $this->assertSame(0, (int) $Bible->fresh()->enabled);
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A Bible marked installed whose verses table has gone has no verses to back up.  A failed
     * import over it must not mark it installed again, with no table.
     */
    public function testFailedImportOverABibleWithNoTableLeavesItUninstalled(): void
    {
        $Bible = NULL;
        $file  = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $this->assertTrue($Bible->install(TRUE, TRUE));
            $table = $Bible->verses()->getTable();
            Schema::drop($table);

            $name = $Bible->module . '.csv';
            $file = (new Csv())->getImportDir() . $name;
            file_put_contents($file, ''); // Empty, so the importer fails

            $Manager = new ImportManager();
            $result  = $Manager->importFile([
                '_importer' => 'csv',
                '_file'     => $name,
                '_settings' => json_encode(['first_row_data' => 2, 'col_A' => 'b', 'col_B' => 'c', 'col_C' => 'v', 'col_D' => 't']),
                'module'    => $Bible->module,
            ], Bible::findOrFail($Bible->id));

            $this->assertFalse($result);
            $Bible->refresh();
            $this->assertSame(0, (int) $Bible->installed);
            $this->assertSame(0, (int) $Bible->enabled);
            $this->assertFalse(Schema::hasTable($table));
        }
        finally {
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * reinstall() puts the new table in place of the old in one statement on MySQL: the Bible
     * stays installed, and a search between two separate renames would find no verses table.
     */
    public function testReinstallSwapsTheTablesAtOnce(): void
    {
        $Bible = NULL;
        $file  = NULL;
        $spare = $this->spareVersesTables();

        try {
            $Bible = $this->makeRaceFixture();
            $file  = $this->makeRaceModuleFile($Bible, [
                'info.json'  => json_encode(['delimiter' => '|', 'fields' => Bible::getExportFields()]),
                'verses.txt' => '1|1|1|New text||',
            ]);

            $this->assertTrue($Bible->install(FALSE, TRUE));
            $table = $Bible->verses()->getTable();
            DB::table($table)->update(['text' => 'Old text']);

            $renames = [];

            DB::listen(function($query) use (&$renames) {
                if(preg_match('/^rename table |^alter table \S+ rename /i', $query->sql)) {
                    $renames[] = $query->sql;
                }
            });

            $this->assertTrue($Bible->verses()->reinstall());

            if(in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], TRUE)) {
                $this->assertCount(1, $renames, implode(PHP_EOL, $renames));
                $this->assertSame(2, substr_count(strtoupper($renames[0]), ' TO '), $renames[0]);
            }

            $this->assertSame(['New text'], DB::table($table)->pluck('text')->all());
            $this->assertSame($spare, $this->spareVersesTables());
        }
        finally {
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * An importer asks for an empty table to fill.  A table left by an import that failed must
     * not be reused: the new verses would be added to the stale ones.
     */
    public function testStructureOnlyInstallRebuildsALeftoverTable(): void
    {
        $Bible = NULL;

        try {
            $Bible = $this->makeRaceFixture();
            $Bible->verses()->install(TRUE);
            $table = $Bible->verses()->getTable();
            DB::table($table)->insert(['book' => 1, 'chapter' => 1, 'verse' => 1, 'chapter_verse' => 1001, 'text' => 'Stale text']);

            $this->assertTrue($Bible->install(TRUE));
            $this->assertTrue(Schema::hasTable($table));
            $this->assertSame(0, DB::table($table)->count());
            $this->assertSame(1, (int) $Bible->fresh()->installed);
        }
        finally {
            $this->removeRaceFixture($Bible);
        }
    }

    /**
     * A new Bible whose import fails is deleted, and so is the table the import started filling.
     */
    public function testFailedNewImportLeavesNoTable(): void
    {
        $module = 'race_' . bin2hex(random_bytes(3));
        $name   = $module . '.csv';
        $file   = (new Csv())->getImportDir() . $name;
        $table  = (new Bible(['module' => $module]))->verses()->getTable();

        try {
            file_put_contents($file, ''); // Empty, so the importer fails - after creating the table

            $Manager = new ImportManager();
            $result  = $Manager->importFile([
                '_importer'    => 'csv',
                '_file'        => $name,
                '_settings'    => json_encode(['first_row_data' => 2, 'col_A' => 'b', 'col_B' => 'c', 'col_C' => 'v', 'col_D' => 't']),
                'module'       => $module,
                'name'         => 'Failed Import Fixture ' . $module,
                'shortname'    => 'Failed ' . $module,
                'year'         => '2000',
                'lang_short'   => 'en',
                'copyright_id' => 1,
            ]);

            $this->assertFalse($result, 'The import was expected to fail');
            $this->assertNull(Bible::findByModule($module));
            $this->assertFalse(Schema::hasTable($table), 'Table left behind by a failed import');
        }
        finally {
            is_file($file) && unlink($file);
            Schema::dropIfExists($table);
            Bible::withoutGlobalScopes()->where('module', $module)->forceDelete();
        }
    }

    /**
     * A Bible SuperSearch archive imported over an installed Bible must not cost it its verses
     * when the new archive can't be loaded: they stay until the new ones are in.
     */
    public function testBibleSuperSearchImportKeepsTheVersesOfABadArchive(): void
    {
        $Bible = NULL;
        $file  = NULL;
        $info  = json_encode(['delimiter' => '|', 'fields' => Bible::getExportFields()]);

        try {
            $Bible = $this->makeRaceFixture();
            $file  = $this->makeRaceModuleFile($Bible, ['info.json' => $info, 'verses.txt' => '1|1|1|Old text||']);
            $this->assertTrue($Bible->install(FALSE, TRUE));
            $table = $Bible->verses()->getTable();

            $import = function(string $verses) use ($Bible, $file, $info): array {
                unlink($file);
                $this->makeRaceModuleFile($Bible, ['info.json' => $info, 'verses.txt' => $verses]);

                $Importer = new \App\Importers\BibleSuperSearch();
                $Importer->module = $Bible->module;

                return [$Importer->import(), implode(' ', $Importer->getErrors())];
            };

            // No verses in the new archive
            [$result, $errors] = $import('');
            $this->assertFalse($result);
            $this->assertStringContainsString('current verses were left in place', $errors);
            $this->assertSame(['Old text'], DB::table($table)->pluck('text')->all());
            $Bible->refresh();
            $this->assertSame(1, (int) $Bible->installed);
            $this->assertSame(1, (int) $Bible->enabled);

            // And a good one replaces them
            [$result, $errors] = $import('1|1|1|New text||');
            $this->assertTrue($result, $errors);
            $this->assertSame(['New text'], DB::table($table)->pluck('text')->all());
            $this->assertSame(1, (int) $Bible->fresh()->installed);
        }
        finally {
            $file && is_file($file) && unlink($file);
            $this->removeRaceFixture($Bible);
        }
    }
}
