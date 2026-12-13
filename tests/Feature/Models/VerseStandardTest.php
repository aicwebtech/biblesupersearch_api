<?php

namespace Tests\Feature\Models;

use Tests\TestCase;

use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

use App\Console\Commands\TestCleanup;
use App\Models\Bible;
use App\Passage;
use App\Search;
use App\Models\Verses\VerseStandard;
use App\Models\Verses\VerseAbstract;

class VerseStandardTest extends TestCase
{

    public function testVerseStandardFromBible()
    {
        $Bible = Bible::findByModule('kjv');
        $Verses = $Bible->verses();

        $this->assertInstanceOf(VerseStandard::class, $Verses);
        $this->assertInstanceOf(VerseAbstract::class, $Verses);
    }

    /**
     * exportData() must read the table the instance was pointed at. Modules without a dedicated
     * App\Models\Verses class - everything the importer creates - are served by a plain
     * VerseStandard with setModule($module, TRUE), whose table would otherwise fall back to the
     * class-derived 'verses_verse_standard'.
     */
    public function testExportDataReadsTheModuleTableNotTheClassTable()
    {
        $Verses = new VerseStandard();
        $Verses->setModule('kjv', TRUE);

        $this->assertEquals('verses_kjv', $Verses->getTable());

        $data = $Verses->exportData();

        $this->assertCount(31102, $data);

        $first = reset($data);
        $this->assertEquals(1, $first->book);
        $this->assertEquals(1, $first->chapter);
        $this->assertEquals(1, $first->verse);
        $this->assertStringContainsString('In the beginning God', $first->text);
    }

    public function testLookupQuery() 
    {
        $Bible = Bible::findByModule('kjv');
        $Verses = $Bible->verses();

        $this->assertInstanceOf(VerseStandard::class, $Verses);

        $Passages = Passage::parseReferences('Rom 1:1-10');
        $VC = $Bible->getSearch($Passages);
        $VC2 = $Verses->getSearch($Passages);
        //$Verses = $Verses_Collection->all();

        $this->assertCount(10, $VC);
        $this->assertCount(10, $VC2);
        // $this->assertContainsOnlyInstancesOf('App\Models\Verses\Kjv', $VC);

        $this->assertEquals(45, $VC[0]->book);
        $this->assertEquals(1, $VC[0]->chapter);

        for($i = 1; $i <= 10; $i++) {
            $this->assertEquals($i, $VC[$i - 1]->verse);
        }

        $Passages = Passage::parseReferences('Matt. 1:1');
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(1, $VC);
        $this->assertEquals(40, $VC[0]->book);
        $this->assertEquals(1, $VC[0]->chapter);
        $this->assertEquals(1, $VC[0]->verse);

        $Passages = Passage::parseReferences('Mark 6:4,4:2');
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(2, $VC);
        $this->assertEquals(41, $VC[0]->book);
        // The output should be in the Scriptural order, even though the references aren't
        $this->assertEquals(6,  $VC[1]->chapter);
        $this->assertEquals(4,  $VC[1]->verse);

        $Passages = Passage::parseReferences('Ps 111:8-113:2');
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(15, $VC);
        $this->assertEquals(112, $VC[3]->chapter);
        $this->assertEquals(1, $VC[3]->verse);

        $Passages = Passage::parseReferences('Ps 111');
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(10, $VC);

        $Passages = Passage::parseReferences('Ps 110-112');
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(27, $VC);

        // Todo - indefinite ranges aren't working!!!
        $Passages = Passage::parseReferences('Ps 110-112:3');
        $expected_parse = array( array('cst' => 110, 'vst' => NULL, 'cen' => 112, 'ven' => 3, 'type' => 'range') );
        $this->assertEquals($expected_parse, $Passages[0]->chapter_verse_parsed);
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(20, $VC);

        $Passages = Passage::parseReferences('Ps 110:6-112:');
        $expected_parse = array( array('cst' => 110, 'vst' => 6, 'cen' => 112, 'ven' => NULL, 'type' => 'range') );
        $this->assertEquals($expected_parse, $Passages[0]->chapter_verse_parsed);
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(22, $VC);

        // This query tells it to get vs 6 - 112 of Ch 110, not 110:6 through chapter 112
        // Only returns 2 verses
        $Passages = Passage::parseReferences('Ps 110:6-112');
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(2, $VC);

        $Passages = Passage::parseReferences('Ps 12:6-7,Rom 3:5-9');
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(7, $VC);

        // Implicit and explicit chapters
        $expected_parse = array( array('c' => 1, 'v' => NULL, 'type' => 'single') );
        $Passages = Passage::parseReferences('Jn 1');
        $this->assertEquals($expected_parse, $Passages[0]->chapter_verse_parsed);
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(51, $VC);
        $Passages = Passage::parseReferences('Jn'); // Implied chapter 1
        $this->assertEquals($expected_parse, $Passages[0]->chapter_verse_parsed);
        $VC = $Bible->getSearch($Passages);
        $this->assertCount(51, $VC);
    }

    /**
     * Throwaway Bibles other tests create, install and drop again. Under paratest one can be
     * marked installed in the moment between its table being dropped and its row being
     * deleted, so the installed / enabled scans below must not judge them.
     */
    protected function isFixtureBible(Bible $Bible): bool
    {
        foreach(TestCleanup::BIBLE_PREFIXES as $prefix) {
            if(str_starts_with($Bible->module, $prefix)) {
                return TRUE;
            }
        }

        return FALSE;
    }

    /**
     * Tests all installed Bibles to make sure they're properly installed
     */
    public function testVersesOfInstalledBibles() 
    {
        $Bibles = Bible::where('installed', 1)->get(); // query does NOT work inside data provider apparently

        foreach($Bibles as $Bible) {
            if($this->isFixtureBible($Bible)) {
                continue;
            }

            $Verses = $Bible->verses();
            $this->assertTrue( Schema::hasTable($Verses->getTable()), 'No table for module: ' . $Bible->module . ', table:' . $Verses->getTable() );
            $verses_class_static = Bible::getVerseClassNameByModule($Bible->module);
            $verses_class = $Bible->getVerseClassName();
            $this->assertInstanceOf('App\Models\Bible', $Bible);
            $this->assertEquals($verses_class_static, $verses_class, 'Static and dynamic verses classes do not match.');

            // Grab a few verses from the database
            $verses = $Verses->orderBy('id', 'asc')->take(10)->get();
            $this->assertCount(10, $verses, $Bible->module . ' has empty table');
            $this->assertGreaterThanOrEqual(1, $verses[0]->book);
            $this->assertLessThanOrEqual(66, $verses[0]->book);
            $this->assertEquals(1, $verses[0]->id, $Bible->module . ' verses are misnumbered');
            $this->assertNotEmpty($verses[0]->text);
        }
    }

    /**
     * Tests all enabled Bibles to make sure they're properly installed
     */
    public function testVersesOfEnabledBibles() 
    {
        $Bibles = Bible::where('enabled', 1)->get(); // query does NOT work inside data provider apparently

        foreach($Bibles as $Bible) {
            if($this->isFixtureBible($Bible)) {
                continue;
            }

            // Make sure it's installed and the verses table exists
            $Verses = $Bible->verses();
            $this->assertEquals(1, $Bible->installed, $Bible->module . ' is enabled but NOT installed.');
            $this->assertTrue( Schema::hasTable($Verses->getTable()), 'No table for module: ' . $Bible->module . ', table:' . $Verses->getTable() );
        }
    }

    #[DataProvider('getDistinctBooksDataProvider')]
    public function testGetDistinctBooks($module, $expected_books) 
    {
        $Bible = Bible::findByModule($module);
        $Verses = $Bible->verses();

        $this->assertInstanceOf(VerseStandard::class, $Verses);

        $books = $Verses->getDistinctBooks();
        $this->assertCount(count($expected_books), $books);
        $this->assertEquals($expected_books, $books);
    }

    public static function getDistinctBooksDataProvider() 
    {
        return [
            'entire bible' => ['kjv', range(1, 66)], // Has all 66 books
            'ot only' => ['wlc', range(1, 39)], // Only has OT
            'nt only' => ['tr', range(40, 66)], // Only has NT
            'misc books tyndale' => ['tyndale', [...range(1,5), 32, ...range(40,66)]], // Only has Torah, Jonah, and NT
        ];
    }

    /**
     * The audio grid's rows for KJV Jude, by audio structure.  The Bible is changed in memory
     * only; KJV has no audio rows, so every has_audio is 0.
     *
     * @param array<string, mixed> $parameters
     * @return array<int, object>
     */
    protected function judeAudioRows(string $structure, array $parameters = []): array
    {
        $Bible = Bible::findByModule('kjv');
        $Bible->audio_structure = $structure;

        return $Bible->getAudioAll(['book_name' => 'Jude'] + $parameters)->all();
    }

    /**
     * Runs on MySQL and SQLite (CI): has_audio and type were MySQL-only (IF(), and a
     * double-quoted string that SQLite reads as the chapter column)
     */
    public function testGetAudioAllByChapter(): void
    {
        $rows = $this->judeAudioRows('chapters');

        $this->assertCount(1, $rows);
        $this->assertSame('chapter', $rows[0]->type);
        $this->assertSame(1, (int) $rows[0]->chapter);
        $this->assertNull($rows[0]->verse);
        $this->assertSame(0, (int) $rows[0]->has_audio);
    }

    public function testGetAudioAllByVerse(): void
    {
        $rows = $this->judeAudioRows('verses');

        $this->assertCount(25, $rows);
        $this->assertSame(['verse'], array_values(array_unique(array_column($rows, 'type'))));
        $this->assertSame(range(1, 25), array_map(fn($value) => (int) $value, array_column($rows, 'verse')));
        $this->assertSame([0], array_values(array_unique(array_map(fn($value) => (int) $value, array_column($rows, 'has_audio')))));
    }

    public function testGetAudioAllBothAndFilters(): void
    {
        $this->assertCount(26, $this->judeAudioRows('both'));
        $this->assertCount(26, $this->judeAudioRows('both', ['has_audio' => 0]));
        $this->assertCount(0, $this->judeAudioRows('both', ['has_audio' => 1]));
        $this->assertCount(25, $this->judeAudioRows('both', ['type' => 1]));
        $this->assertCount(1, $this->judeAudioRows('both', ['type' => 0]));

        // Paginated, as the admin audio grid asks: 26 rows, 10 a page
        $this->assertCount(6, $this->judeAudioRows('both', ['rows_per_page' => 10, 'page' => 3]));

        $rows = $this->judeAudioRows('both', ['sidx' => 'verse', 'sord' => 'DESC']);
        $this->assertSame(25, (int) $rows[0]->verse);

        // The type label agrees with the type filter: chapter rows have no verse
        $this->assertSame(['chapter'], array_values(array_unique(array_column($this->judeAudioRows('both', ['type' => 0]), 'type'))));
        $this->assertSame(['verse'], array_values(array_unique(array_column($this->judeAudioRows('both', ['type' => 1]), 'type'))));

        // Sorted by type, the chapter row comes first
        $rows = $this->judeAudioRows('both', ['sidx' => 'type', 'sord' => 'ASC']);
        $this->assertNull($rows[0]->verse);
    }

    /**
     * A verse filter matches verse rows only: a chapter row (whole chapter, no verse) matched
     * whenever its chapter had that verse
     */
    public function testGetAudioAllVerseFilterLeavesOutChapterRows(): void
    {
        $rows = $this->judeAudioRows('both', ['verse' => 3]);

        $this->assertCount(1, $rows);
        $this->assertSame(3, (int) $rows[0]->verse);
        $this->assertSame('verse', $rows[0]->type);

        $this->assertCount(0, $this->judeAudioRows('chapters', ['verse' => 3]));
        $this->assertCount(1, $this->judeAudioRows('verses', ['verse' => 3]));
    }
}
