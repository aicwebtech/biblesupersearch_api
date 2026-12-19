<?php

namespace Tests\Unit\Importers;

use App\Importers\Usfm;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Imports excerpts of real USFM files (tests/fixtures/usfm, see its README) in each form they
 * reach the importer in, and compares the verses with the expected output stored beside them.
 */
class UsfmFixtureTest extends TestCase
{
    private const FIXTURE_DIR = __DIR__ . '/../../fixtures/usfm/';

    /**
     * Usfm subclass that records the formatted verses in memory instead of the database.
     */
    private function makeImporter(): Usfm
    {
        return new class extends Usfm {
            /** @var array<string, string> formatted text, keyed "book chapter:verse" */
            public array $recorded = [];

            protected function _echoIfConsole(string $message): void
            {
            }

            protected function _addVerse($book, $chapter, $verse, $text, $format_text = FALSE)
            {
                if(!(int) $book || !(int) $chapter || !(int) $verse || empty($text)) {
                    return;
                }

                $this->recorded[(int) $book . ' ' . (int) $chapter . ':' . (int) $verse] = $this->_formatText($text);
            }

            public function callImportContents(string $bib, string $filename): bool
            {
                return $this->_importContents($bib, $filename);
            }

            public function callZipImportHelper(ZipArchive $Zip, string $filename): bool
            {
                return $this->_zipImportHelper($Zip, $filename);
            }

            public function callFormatText(string $text): string
            {
                return $this->_formatText($text);
            }
        };
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fixtureDataProvider(): array
    {
        $fixtures = [];

        foreach(glob(self::FIXTURE_DIR . '*.usfm') as $path) {
            $fixtures[basename($path)] = [basename($path)];
        }

        return $fixtures;
    }

    /**
     * @return array<string, string>
     */
    private function expected(string $fixture): array
    {
        $json = file_get_contents(self::FIXTURE_DIR . preg_replace('/\.usfm$/', '.expected.json', $fixture));

        return json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The same file in each form it can arrive in: as saved, with Windows line endings, and as UTF-16
     *
     * @return array<string, string>
     */
    private function encodings(string $usfm): array
    {
        $crlf = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $usfm));

        return [
            'UTF-8'                  => $usfm,
            'UTF-8 with BOM, CRLF'   => "\xEF\xBB\xBF" . $crlf,
            'UTF-16LE with BOM'      => "\xFF\xFE" . mb_convert_encoding($crlf, 'UTF-16LE', 'UTF-8'),
            'UTF-16BE with BOM'      => "\xFE\xFF" . mb_convert_encoding($usfm, 'UTF-16BE', 'UTF-8'),
            'UTF-16LE without BOM'   => mb_convert_encoding($crlf, 'UTF-16LE', 'UTF-8'),
        ];
    }

    #[DataProvider('fixtureDataProvider')]
    public function testFixtureImportsAsExpectedInEveryEncoding(string $fixture): void
    {
        $expected = $this->expected($fixture);
        $this->assertNotEmpty($expected);

        foreach($this->encodings(file_get_contents(self::FIXTURE_DIR . $fixture)) as $encoding => $contents) {
            $imp = $this->makeImporter();

            $this->assertTrue($imp->callImportContents($contents, $fixture), $encoding);
            $this->assertSame($expected, $imp->recorded, $encoding);
        }
    }

    /**
     * The importer formats each verse twice (_addVerse() is given $format_text = TRUE, then
     * formats again), so formatting must not change text it has already formatted.
     */
    #[DataProvider('fixtureDataProvider')]
    public function testFormattingTwiceChangesNothing(string $fixture): void
    {
        $imp = $this->makeImporter();

        foreach($this->expected($fixture) as $reference => $text) {
            $this->assertSame($text, $imp->callFormatText($text), $reference);
        }
    }

    #[DataProvider('fixtureDataProvider')]
    public function testFixtureImportsFromAZipEntryWithAnUpperCaseExtension(string $fixture): void
    {
        $usfm = file_get_contents(self::FIXTURE_DIR . $fixture);
        $entry = strtoupper(pathinfo($fixture, PATHINFO_FILENAME)) . '.SFM';
        $path = tempnam(sys_get_temp_dir(), 'usfm_fixture_');

        try {
            $Zip = new ZipArchive();
            $Zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $Zip->addFromString($entry, $this->encodings($usfm)['UTF-16LE with BOM']);
            $Zip->close();

            $Zip = new ZipArchive();
            $this->assertTrue($Zip->open($path));

            $imp = $this->makeImporter();
            $this->assertTrue($imp->callZipImportHelper($Zip, $entry));
            $this->assertSame($this->expected($fixture), $imp->recorded);

            $Zip->close();

            $upload = $this->makeImporter();
            $this->assertTrue(
                $upload->checkUploadedFile(new UploadedFile($path, 'BIBLE.ZIP', null, null, TRUE)),
                implode(' ', $upload->getErrors())
            );
        }
        finally {
            unlink($path);
        }
    }

    #[DataProvider('fixtureDataProvider')]
    public function testFixtureIsAcceptedAsAnUploadInEveryEncoding(string $fixture): void
    {
        foreach($this->encodings(file_get_contents(self::FIXTURE_DIR . $fixture)) as $encoding => $contents) {
            $path = tempnam(sys_get_temp_dir(), 'usfm_fixture_');
            file_put_contents($path, $contents);

            $imp = $this->makeImporter();

            try {
                $this->assertTrue(
                    $imp->checkUploadedFile(new UploadedFile($path, 'BIBLE.SFM', null, null, TRUE)),
                    $encoding . ': ' . implode(' ', $imp->getErrors())
                );
            }
            finally {
                unlink($path);
            }
        }
    }

    /**
     * All fixtures as one whole-Bible file, as Paratext exports it: each book's state (its
     * last verse, an open heading, a pending paragraph) must not carry into the next.
     */
    public function testAllFixturesAsOneMultiBookFile(): void
    {
        $usfm = '';
        $expected = [];

        foreach(array_keys(self::fixtureDataProvider()) as $fixture) {
            $usfm .= rtrim(file_get_contents(self::FIXTURE_DIR . $fixture)) . "\n";
            $expected += $this->expected($fixture);
        }

        foreach($this->encodings($usfm) as $encoding => $contents) {
            $imp = $this->makeImporter();

            $this->assertTrue($imp->callImportContents($contents, 'sfm_all.sfm'), $encoding);
            $recorded = $imp->recorded;
            ksort($recorded);
            ksort($expected);

            $this->assertSame($expected, $recorded, $encoding);
        }
    }
}
