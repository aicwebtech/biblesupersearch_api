<?php

namespace Tests\Unit\Importers;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Importers\Usfm;
use ZipArchive;

class UsfmTest extends TestCase
{
    /**
     * Concrete Usfm subclass that records verses in memory (no DB) and exposes
     * the protected formatting hooks for direct assertion.
     */
    private function makeImporter(): Usfm
    {
        return new class extends Usfm {
            /** @var array<int, array{book:int, chapter:int, verse:int, text:string, raw:string}> */
            public array $recorded = [];

            protected function _addVerse($book, $chapter, $verse, $text, $format_text = FALSE)
            {
                // Mirror the base guard: skip empty flushes at EOF / marker boundaries.
                if(!(int) $book || !(int) $chapter || !(int) $verse || empty($text)) {
                    return;
                }

                $this->recorded[] = [
                    'book'    => (int) $book,
                    'chapter' => (int) $chapter,
                    'verse'   => (int) $verse,
                    'text'    => $this->_formatText($text),
                    'raw'     => $text,
                ];
            }

            public function callZipImportHelper(ZipArchive &$Zip, string $filename)
            {
                return $this->_zipImportHelper($Zip, $filename);
            }

            public function callImportContents(string $bib, string $filename): bool
            {
                return $this->_importContents($bib, $filename);
            }

            public function callFormatText(string $text): string
            {
                return $this->_formatText($text);
            }

            public function getBookMetas(): array
            {
                return $this->book_metas;
            }

            public function getBibleAttributes(): array
            {
                return $this->bible_attributes;
            }
        };
    }

    /**
     * Builds a single-entry zip in the system temp dir and returns [ZipArchive, entryName, path].
     *
     * @return array{0: ZipArchive, 1: string, 2: string}
     */
    private function makeZip(string $entryName, string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        if($path === false) {
            $this->fail('Failed to create temporary file for USFM zip test.');
        }
        $Zip  = new ZipArchive();
        $Zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $Zip->addFromString($entryName, $content);
        $Zip->close();

        $Zip = new ZipArchive();
        $Zip->open($path);

        return [$Zip, $entryName, $path];
    }

    private function cleanup(ZipArchive $Zip, string $path): void
    {
        $Zip->close();

        if(file_exists($path)) {
            unlink($path);
        }
    }

    // -----------------------------------------------------------------------
    // Item 1: UTF-8 BOM must not break book detection
    // -----------------------------------------------------------------------

    public function testBomDoesNotBreakBookDetection(): void
    {
        $content = "\xEF\xBB\xBF\\id GEN - Genesis\n\\c 1\n\\v 1 In the beginning.\n";
        [$Zip, $entry, $path] = $this->makeZip('01GEN.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(1, $imp->recorded);
        $this->assertSame(1, $imp->recorded[0]['book']);
        $this->assertSame(1, $imp->recorded[0]['chapter']);
        $this->assertSame(1, $imp->recorded[0]['verse']);
        $this->assertSame('In the beginning.', $imp->recorded[0]['text']);
    }

    // -----------------------------------------------------------------------
    // Item 2: multi-line verses must not merge words at line breaks
    // -----------------------------------------------------------------------

    public function testMultiLineVerseKeepsWordSpacing(): void
    {
        $content = "\\id GEN - Genesis\n\\c 1\n\\v 1 In the\nbeginning.\n";
        [$Zip, $entry, $path] = $this->makeZip('01GEN.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(1, $imp->recorded);
        $this->assertSame('In the beginning.', $imp->recorded[0]['text']);
    }

    // -----------------------------------------------------------------------
    // Item 3: files whose names don't start with a digit must still import
    // -----------------------------------------------------------------------

    public function testNonDigitFilenameStillImports(): void
    {
        $content = "\\id MAT - Matthew\n\\c 1\n\\v 1 The book of the generation.\n";
        [$Zip, $entry, $path] = $this->makeZip('MAT.SFM', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(1, $imp->recorded);
        $this->assertSame(40, $imp->recorded[0]['book']);
        $this->assertSame('The book of the generation.', $imp->recorded[0]['text']);
    }

    public function testNonBookFileIsSkipped(): void
    {
        $content = "\\id FRT - Front Matter\n\\p Some introduction text.\n";
        [$Zip, $entry, $path] = $this->makeZip('00FRT.sfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(0, $imp->recorded);
    }

    /**
     * Skipping a non-book file emits a console notice, which must not reach through to a
     * facade that has no live application behind it. Anything booting Laravel earlier in the
     * process leaves the 'App' class alias loadable, so a guard based on class_exists() reads
     * as satisfied here even though the facade root is gone. Pinned deterministically by
     * installing a container that is not an Application.
     */
    public function testNonBookFileIsSkippedWithoutALiveFacadeRoot(): void
    {
        $cached = \Illuminate\Support\Facades\Facade::getFacadeApplication();

        // Reproduce what an earlier feature test leaves behind: the 'App' class alias
        // resolvable, but no Application behind the facades.
        \Illuminate\Foundation\AliasLoader::getInstance(['App' => \Illuminate\Support\Facades\App::class])->register();
        $this->assertTrue(class_exists('App'), 'Alias must be loadable for this test to be meaningful');

        try {
            \Illuminate\Support\Facades\Facade::setFacadeApplication(new \Illuminate\Container\Container());

            $content = "\\id FRT - Front Matter\n\\p Some introduction text.\n";
            [$Zip, $entry, $path] = $this->makeZip('00FRT.sfm', $content);

            $imp = $this->makeImporter();
            $imp->callZipImportHelper($Zip, $entry);
            $this->cleanup($Zip, $path);

            $this->assertCount(0, $imp->recorded);
        } finally {
            \Illuminate\Support\Facades\Facade::setFacadeApplication($cached);
        }
    }

    // -----------------------------------------------------------------------
    // Item 5: a bare "\v N" marker with the text on following lines must import
    // -----------------------------------------------------------------------

    public function testVerseNumberAloneWithTextOnNextLine(): void
    {
        $content = "\\id GEN - Genesis\n\\c 1\n\\v 1\nIn the beginning God\ncreated the heaven.\n";
        [$Zip, $entry, $path] = $this->makeZip('01GEN.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(1, $imp->recorded);
        $this->assertSame(1, $imp->recorded[0]['verse']);
        $this->assertSame('In the beginning God created the heaven.', $imp->recorded[0]['text']);
    }

    // -----------------------------------------------------------------------
    // Item 6: acrostic (\qa) heading text must not bleed into the previous verse
    // -----------------------------------------------------------------------

    public function testAcrosticHeadingDoesNotBleedIntoPreviousVerse(): void
    {
        $content = "\\id PSA - Psalms\n\\c 119\n\\v 1 Blessed are the undefiled.\n\\qa ALEPH\n\\v 2 Blessed are they that keep.\n";
        [$Zip, $entry, $path] = $this->makeZip('19PSA.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(2, $imp->recorded);
        $this->assertSame('Blessed are the undefiled.', $imp->recorded[0]['text']);
        $this->assertSame('Blessed are they that keep.', $imp->recorded[1]['text']);
    }

    // -----------------------------------------------------------------------
    // Item 7: a leading blank line before \id must not skip the whole book
    // -----------------------------------------------------------------------

    public function testLeadingBlankLineStillImports(): void
    {
        $content = "\n\\id GEN - Genesis\n\\c 1\n\\v 1 In the beginning.\n";
        [$Zip, $entry, $path] = $this->makeZip('01GEN.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(1, $imp->recorded);
        $this->assertSame(1, $imp->recorded[0]['book']);
        $this->assertSame('In the beginning.', $imp->recorded[0]['text']);
    }

    // -----------------------------------------------------------------------
    // Multiple books in a single file: every verse of every book must import,
    // including the last verse before the next \id, and \ide must be ignored
    // -----------------------------------------------------------------------

    public function testMultiBookFileImportsAllVersesOfAllBooks(): void
    {
        $content = "\\id GEN - Genesis\n\\ide UTF-8\n\\toc2 Genesis\n\\c 1\n"
            . "\\v 1 In the beginning.\n\\v 2 And the earth was without form.\n"
            . "\\id EXO - Exodus\n\\ide UTF-8\n\\toc2 Exodus\n\\c 1\n"
            . "\\v 1 Now these are the names.\n";
        [$Zip, $entry, $path] = $this->makeZip('bible.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(3, $imp->recorded);
        $this->assertSame([1, 1, 2], array_column($imp->recorded, 'book'));
        $this->assertSame('And the earth was without form.', $imp->recorded[1]['text']);
        $this->assertSame('Now these are the names.', $imp->recorded[2]['text']);
    }

    // -----------------------------------------------------------------------
    // A non-canonical book mid-file must be skipped entirely — its verses must
    // not be imported under the previous book, and later books must still import
    // -----------------------------------------------------------------------

    public function testNonCanonicalBookMidFileDoesNotBleedIntoPreviousBook(): void
    {
        $content = "\\id GEN - Genesis\n\\c 1\n\\v 1 In the beginning.\n"
            . "\\id TOB - Tobit\n\\c 1\n\\v 1 Apocryphal text here.\n"
            . "\\id EXO - Exodus\n\\c 1\n\\v 1 Now these are the names.\n";
        [$Zip, $entry, $path] = $this->makeZip('bible.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(2, $imp->recorded);
        $this->assertSame([1, 2], array_column($imp->recorded, 'book'));
        $this->assertNotContains('Apocryphal text here.', array_column($imp->recorded, 'text'));
    }

    // -----------------------------------------------------------------------
    // A file LEADING with a non-canonical book (e.g. front matter) must still
    // import the canonical books that follow it
    // -----------------------------------------------------------------------

    public function testFrontMatterFirstFileStillImportsCanonicalBooks(): void
    {
        $content = "\\id FRT - Front Matter\n\\p Some introduction text.\n"
            . "\\id GEN - Genesis\n\\c 1\n\\v 1 In the beginning.\n";
        [$Zip, $entry, $path] = $this->makeZip('bible.usfm', $content);

        $imp = $this->makeImporter();
        $result = $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertTrue($result);
        $this->assertCount(1, $imp->recorded);
        $this->assertSame(1, $imp->recorded[0]['book']);
        $this->assertSame('In the beginning.', $imp->recorded[0]['text']);
    }

    // -----------------------------------------------------------------------
    // Chapter metadata markers (\cl, \cp, \ca, \cd) must never set the chapter
    // -----------------------------------------------------------------------

    public function testChapterMetadataMarkersDoNotSetChapter(): void
    {
        $content = "\\id GEN - Genesis\n\\c 1\n\\cl Chapter One\n\\cp 99\n\\v 1 First verse.\n"
            . "\\c 2\n\\cd A chapter about 40 days.\n\\v 1 Second chapter verse.\n";
        [$Zip, $entry, $path] = $this->makeZip('01GEN.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(2, $imp->recorded);
        $this->assertSame([1, 2], array_column($imp->recorded, 'chapter'));
    }

    // -----------------------------------------------------------------------
    // Chapter markers with no whitespace before the number (\c1) must still set
    // the chapter, without being confused for \ca/\cl/\cp/\cd metadata
    // -----------------------------------------------------------------------

    public function testChapterMarkerWithoutSpaceStillSetsChapter(): void
    {
        $content = "\\id GEN - Genesis\n\\c1\n\\v 1 First verse.\n\\c2\n\\v 1 Second chapter verse.\n";
        [$Zip, $entry, $path] = $this->makeZip('01GEN.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(2, $imp->recorded);
        $this->assertSame([1, 2], array_column($imp->recorded, 'chapter'));
        $this->assertSame('Second chapter verse.', $imp->recorded[1]['text']);
    }

    // -----------------------------------------------------------------------
    // \toc names must be trimmed (tolerate extra whitespace after the marker)
    // -----------------------------------------------------------------------

    public function testTocNamesAreTrimmed(): void
    {
        $content = "\\id GEN - Genesis\n\\toc1  The First Book of Moses \n\\toc2 Genesis\n\\toc3\tGen\n"
            . "\\c 1\n\\v 1 In the beginning.\n";
        [$Zip, $entry, $path] = $this->makeZip('01GEN.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertSame('The First Book of Moses', $imp->getBookMetas()[1]['name_long']);
        $this->assertSame('Genesis', $imp->getBookMetas()[1]['name']);
        $this->assertSame('Gen', $imp->getBookMetas()[1]['shortname']);
    }

    // -----------------------------------------------------------------------
    // \rem editorial remarks must not end a verse or bleed into its text
    // -----------------------------------------------------------------------

    public function testRemarkLinesDoNotBreakOrPolluteVerses(): void
    {
        $content = "\\id GEN - Genesis\n\\rem File-level editor note\n\\c 1\n"
            . "\\v 1 In the\n\\rem mid-verse editor note\nbeginning.\n\\v 2 And the earth.\n";
        [$Zip, $entry, $path] = $this->makeZip('01GEN.usfm', $content);

        $imp = $this->makeImporter();
        $imp->callZipImportHelper($Zip, $entry);
        $this->cleanup($Zip, $path);

        $this->assertCount(2, $imp->recorded);
        $this->assertSame('In the beginning.', $imp->recorded[0]['text']);
        $this->assertSame('And the earth.', $imp->recorded[1]['text']);
    }

    // -----------------------------------------------------------------------
    // checkUploadedFile: a corrupt zip must be reported as unopenable, not as
    // "contains no .usfm files"
    // -----------------------------------------------------------------------

    public function testCheckUploadedFileRejectsCorruptZip(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        file_put_contents($path, 'this is not a zip archive');
        $File = new \Illuminate\Http\UploadedFile($path, 'corrupt.usfm.zip', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertFalse($result);
        $this->assertStringContainsString('unable to open ZIP', implode(' ', $imp->getErrors()));
    }

    // -----------------------------------------------------------------------
    // checkUploadedFile: copr.htm must be found even as the FIRST zip entry
    // (locateName() returns index 0, which is falsy)
    // -----------------------------------------------------------------------

    public function testCheckUploadedFileFindsCoprAtIndexZero(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        $Zip  = new ZipArchive();
        $Zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $Zip->addFromString('copr.htm', '<p>Public Domain</p>'); // index 0
        $Zip->addFromString('01GEN.usfm', "\\id GEN\n\\c 1\n\\v 1 In the beginning.\n");
        $Zip->close();
        $File = new \Illuminate\Http\UploadedFile($path, 'bible.usfm.zip', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertTrue($result);
        $this->assertSame('<p>Public Domain</p>', $imp->getBibleAttributes()['description']);
    }

    // -----------------------------------------------------------------------
    // Plain (non-zipped) .usfm file: a whole-Bible plaintext file must be
    // accepted by checkUploadedFile and parse via _importContents
    // -----------------------------------------------------------------------

    public function testCheckUploadedFileAcceptsPlainUsfmFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        file_put_contents($path, "\xEF\xBB\xBF\\id GEN - Genesis\n\\c 1\n\\v 1 In the beginning.\n");
        $File = new \Illuminate\Http\UploadedFile($path, 'whole_bible.usfm', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertTrue($result, implode(' ', $imp->getErrors()));
        $this->assertNull($imp->getBibleAttributes()['description']);
    }

    public function testCheckUploadedFileAcceptsPlainSfmFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        file_put_contents($path, "\\id MAT - Matthew\n\\c 1\n\\v 1 The book of the generation.\n");
        $File = new \Illuminate\Http\UploadedFile($path, 'MAT.SFM', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertTrue($result, implode(' ', $imp->getErrors()));
    }

    // -----------------------------------------------------------------------
    // checkUploadedFile: a .zip whose name does not contain "sfm" (e.g. a
    // Paratext "project.zip") must be accepted, not rejected on the filename
    // -----------------------------------------------------------------------

    public function testCheckUploadedFileAcceptsZipWithoutSfmInName(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        $Zip  = new ZipArchive();
        $Zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $Zip->addFromString('01GEN.usfm', "\\id GEN\n\\c 1\n\\v 1 In the beginning.\n");
        $Zip->close();
        $File = new \Illuminate\Http\UploadedFile($path, 'project.zip', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertTrue($result, implode(' ', $imp->getErrors()));
    }

    // -----------------------------------------------------------------------
    // checkUploadedFile: a file with an unsupported extension must be rejected,
    // even if its name happens to contain the substring "sfm"
    // -----------------------------------------------------------------------

    public function testCheckUploadedFileRejectsUnsupportedExtension(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        file_put_contents($path, "\\id GEN - Genesis\n\\c 1\n\\v 1 In the beginning.\n");
        $File = new \Illuminate\Http\UploadedFile($path, 'sfm_notes.txt', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertFalse($result);
        $this->assertStringContainsString('does not appear to be a usfm file', strtolower(implode(' ', $imp->getErrors())));
    }

    public function testCheckUploadedFileRejectsPlainFileWithoutIdMarkers(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        file_put_contents($path, "This is just some plain text.\nNo USFM markers here.\n");
        $File = new \Illuminate\Http\UploadedFile($path, 'not_a_bible.usfm', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertFalse($result);
        $this->assertStringContainsString('no \id markers', implode(' ', $imp->getErrors()));
    }

    public function testPlainMultiBookContentImportsAllVersesOfAllBooks(): void
    {
        $content = "\xEF\xBB\xBF\\id GEN - Genesis\n\\ide UTF-8\n\\toc2 Genesis\n\\c 1\n"
            . "\\v 1 In the beginning.\n\\v 2 And the earth was without form.\n"
            . "\\id EXO - Exodus\n\\ide UTF-8\n\\toc2 Exodus\n\\c 1\n"
            . "\\v 1 Now these are the names.\n";

        $imp = $this->makeImporter();
        $result = $imp->callImportContents($content, 'whole_bible.usfm');

        $this->assertTrue($result);
        $this->assertCount(3, $imp->recorded);
        $this->assertSame([1, 1, 2], array_column($imp->recorded, 'book'));
        $this->assertSame('And the earth was without form.', $imp->recorded[1]['text']);
        $this->assertSame('Now these are the names.', $imp->recorded[2]['text']);
    }

    // -----------------------------------------------------------------------
    // Item 4: word-alignment / milestone markers must be stripped cleanly
    // -----------------------------------------------------------------------

    #[DataProvider('alignmentDataProvider')]
    public function testAlignmentMarkersRemoved(string $input, string $expected): void
    {
        $imp = $this->makeImporter();
        $result = $imp->callFormatText($input);

        $this->assertSame($expected, $result);
        $this->assertStringNotContainsString('\\zaln', $result);
        $this->assertStringNotContainsString('\\*', $result);
    }

    public static function alignmentDataProvider(): array
    {
        return [
            'single aligned word with strongs' => [
                '\zaln-s |x-strong="G1722"\*\w Ἐν|x-strong="G1722"\w*\zaln-e\*',
                'Ἐν{G1722}',
            ],
            'no-space milestone start' => [
                '\zaln-s|x-strong="G0846"\*\w him|x-strong="G0846"\w*\zaln-e\*',
                'him{G0846}',
            ],
            'quotation milestones stripped' => [
                '\qt-s\*Holy\qt-e\*',
                'Holy',
            ],
            'standalone milestone stripped' => [
                'text \ts\* more',
                'text more',
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Character markers opening mid-word must not leave a space inside the word.
    // Per the USFM spec, the space after a non-closing marker delimits the marker
    // and belongs to it, not to the text.
    // -----------------------------------------------------------------------

    #[DataProvider('characterMarkerSpacingDataProvider')]
    public function testCharacterMarkerSpacing(string $input, string $expected): void
    {
        $imp = $this->makeImporter();

        $this->assertSame($expected, $imp->callFormatText($input));
    }

    public static function characterMarkerSpacingDataProvider(): array
    {
        return [
            'transliterated word opening mid-word' => [
                '\add wanda\add* ushikima, waungonyi, uchila, wa\tl linyu\tl* yamwaza yakuhosa,',
                '[wanda] ushikima, waungonyi, uchila, walinyu yamwaza yakuhosa,',
            ],
            'nested marker opening mid-word' => [
                'wa\+tl linyu\+tl* yamwaza',
                'walinyu yamwaza',
            ],
            'marker between whole words keeps the surrounding space' => [
                'the \nd LORD\nd* said',
                'the LORD said',
            ],
            'closing marker followed by a suffix' => [
                'the \nd LORD\nd*\'s house',
                'the LORD\'s house',
            ],
            'line marker at the start of the text leaves no leading space' => [
                '\q1 Blessed is the man',
                'Blessed is the man',
            ],
            'numbered marker mid-word' => [
                'wa\qs linyu\qs*',
                'walinyu',
            ],
            'footnote attached to a word' => [
                'in the beginning\f + \ft a note\f* God created',
                'in the beginning God created',
            ],
            'trailing marker leaves no trailing space' => [
                'First verse. \m',
                'First verse.',
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // The same spacing rule must hold end-to-end through _importContents
    // -----------------------------------------------------------------------

    public function testMidWordCharacterMarkerImportsWithoutSpace(): void
    {
        $content = "\\id EXO - Exodus\n\\c 25\n"
            . "\\m\n"
            . "\\v 4 \\add wanda\\add* ushikima, waungonyi, uchila, wa\\tl linyu\\tl* yamwaza yakuhosa,\n";

        $imp = $this->makeImporter();
        $imp->callImportContents($content, '02EXO.usfm');

        $this->assertCount(1, $imp->recorded);
        $this->assertStringContainsString('walinyu', $imp->recorded[0]['text']);
        $this->assertStringNotContainsString('wa linyu', $imp->recorded[0]['text']);
    }

    // -----------------------------------------------------------------------
    // Nested character markers (\+add, \+wj) must produce the same markup as
    // their un-nested forms, not be stripped as unknown markup.
    // -----------------------------------------------------------------------

    #[DataProvider('nestedMarkerDataProvider')]
    public function testNestedMarkersKeepTheirMarkup(string $input, string $expected): void
    {
        $imp = $this->makeImporter();

        $this->assertSame($expected, $imp->callFormatText($input));
    }

    public static function nestedMarkerDataProvider(): array
    {
        return [
            'nested add inside wj' => [
                '\\wj text \\+add supplied\\+add* more\\wj*',
                '‹text [supplied] more›',
            ],
            'nested add alone matches un-nested add' => [
                'the \\+add supplied\\+add* word',
                'the [supplied] word',
            ],
            'nested wj inside a quotation' => [
                'he said \\+wj follow me\\+wj* to them',
                'he said ‹follow me› to them',
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Only a trailing parenthetical cross reference is removed; an inline
    // parenthetical must not truncate the rest of the verse.
    // -----------------------------------------------------------------------

    #[DataProvider('parentheticalReferenceDataProvider')]
    public function testParentheticalCrossReferenceHandling(string $input, string $expected): void
    {
        $imp = $this->makeImporter();

        $this->assertSame($expected, $imp->callFormatText($input));
    }

    public static function parentheticalReferenceDataProvider(): array
    {
        return [
            'trailing reference removed' => [
                'In the beginning God created (See Gen 1:1)',
                'In the beginning God created',
            ],
            'inline reference keeps the rest of the verse' => [
                'Some text (see 1:1) more text',
                'Some text (see 1:1) more text',
            ],
            'inline reference before a trailing reference' => [
                'A (see 2:2) and B (See 3:3)',
                'A (see 2:2) and B',
            ],
            'trailing parenthetical without a reference is kept' => [
                'Some text (an aside)',
                'Some text (an aside)',
            ],
            'reference outside parentheses is kept' => [
                'As it says in Gen 1:1, God created',
                'As it says in Gen 1:1, God created',
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // A verse can run across paragraphs
    // -----------------------------------------------------------------------

    /**
     * @param array<int, string> $expected text by verse number
     */
    #[DataProvider('paragraphProvider')]
    public function testParagraphMarkers(string $usfm, array $expected): void
    {
        $imp = $this->makeImporter();

        $this->assertTrue($imp->callImportContents("\\id GEN\n\\c 1\n" . $usfm, 'GEN.usfm'));
        $this->assertSame($expected, array_column($imp->recorded, 'text', 'verse'));
    }

    public static function paragraphProvider(): array
    {
        return [
            'within a verse'         => ["\\v 3 He said,\n\\p\nGo home.\n\\v 4 Next", [3 => 'He said, Go home.', 4 => 'Next']],
            'text on marker line'    => ["\\v 3 He said,\n\\p Go home.\n\\v 4 Next", [3 => 'He said, Go home.', 4 => 'Next']],
            'indented paragraphs'    => ["\\v 3 One\n\\pi1 two\n\\pmo three\n\\v 4 Next", [3 => 'One two three', 4 => 'Next']],
            'last verse in the file' => ["\\v 3 He said,\n\\p\nGo home.", [3 => 'He said, Go home.']],
            'blank line in a verse'  => ["\\v 3 He said,\n\n\\p\n\nGo home.\n\n\\v 4 Next\n", [3 => 'He said, Go home.', 4 => 'Next']],
            'before a verse'         => ["\\v 3 One\n\\p\n\\v 4 Two", [3 => 'One', 4 => '¶ Two']],
            'verse on marker line'   => ["\\v 3 One\n\\p \\v 4 Two", [3 => 'One', 4 => '¶ Two']],
            'before a chapter'       => ["\\v 3 One\n\\p\n\\c 2\n\\v 4 Two", [3 => 'One', 4 => '¶ Two']],
            'before a heading'       => ["\\v 3 One\n\\p\n\\s Heading\n\\v 4 Two", [3 => 'One', 4 => '¶ Two']],
            'marker before a verse'  => ["\\v 3 One\n\\p\n\\b\n\\q1\n\\v 4 Two", [3 => 'One', 4 => '¶ Two']],
            'heading in a verse'     => ["\\v 3 He said,\n\\s1 A Heading\n\\p Go home.\n\\v 4 Next", [3 => 'He said, Go home.', 4 => 'Next']],
            'heading, then poetry'   => ["\\v 3 He said,\n\\ms Major\n\\mr (Psalms 1-41)\n\\s Heading\n\\r (Mark 1:1)\n\\q1\nGo home.\n\\v 4 Next", [3 => 'He said, Go home.', 4 => 'Next']],
            'wrapped heading'        => ["\\v 3 He said,\n\\s A Long\nHeading\n\n\\m Go home.\n\\v 4 Next", [3 => 'He said, Go home.', 4 => 'Next']],
            'between verses'         => ["\\v 3 One\n\\s A\nHeading\n\\b\n\\p\n\\v 4 Two", [3 => 'One', 4 => '¶ Two']],
            'empty chunk heading'    => ["\\v 3 One\n\\s5\n\\v 4 Two", [3 => 'One', 4 => 'Two']],
            'acrostic heading'       => ["\\v 3 One\n\\qa Beth\n\\q1\n\\v 4 Two\n\\qa Gimel", [3 => 'One', 4 => 'Two']],
            'speaker label'          => ["\\v 3 One\n\\p \\k Bride \\k*\n\\q1\n\\v 4 Two", [3 => 'One', 4 => '¶ Two']],
            'label in a verse'       => ["\\v 3 One\n\\p \\k Bride\\k*\n\\q1 more\n\\v 4 Two", [3 => 'One more', 4 => 'Two']],
            'character marker'       => ["\\v 3 The\n\\sc Lord\\sc* spoke\n\\v 4 Next", [3 => 'The Lord spoke', 4 => 'Next']],
            'after a remark'         => ["\\v 3 One\n\\rem note\n\\v 4 Two", [3 => 'One', 4 => 'Two']],
            'continuation before a verse' => ["\\v 3 One\n\\q1\n\\m\n\\v 4 Two", [3 => 'One', 4 => 'Two']],
        ];
    }

    /**
     * \m continues the paragraph before it: its marker is removed by the parser itself, not left
     * in the verse for text formatting to clean up
     */
    public function testContinuationParagraphMarkerIsNotKeptInTheVerse(): void
    {
        $imp = $this->makeImporter();

        $this->assertTrue($imp->callImportContents("\\id GEN\n\\c 1\n\\v 3 He said,\n\\s A Long\nHeading\n\n\\m Go home.\n\\v 4 Next", 'GEN.usfm'));
        $this->assertSame([3 => 'He said, Go home.', 4 => 'Next'], array_column($imp->recorded, 'raw', 'verse'));
    }

    // -----------------------------------------------------------------------
    // BSS-304: notes, figures and ruby glosses must not leak into the verse
    // -----------------------------------------------------------------------

    #[DataProvider('removedContentDataProvider')]
    public function testNotesFiguresAndGlossesAreRemoved(string $input, string $expected): void
    {
        $imp = $this->makeImporter();

        $this->assertSame($expected, $imp->callFormatText($input));
    }

    public static function removedContentDataProvider(): array
    {
        return [
            'footnote'                   => ['b\f + \ft note\f* c', 'b c'],
            'extended footnote'          => ['b\ef - \ft note\ef* c', 'b c'],
            'endnote'                    => ['b\fe + \ft endnote\fe* c', 'b c'],
            'endnote closed as footnote' => ['\wj kur \fe + \fr 2:5 \ft note\f*esi\wj*', '‹kur esi›'],
            'text between notes is kept' => ['a\fe + \ft one\fe* b\f + \ft two\f* c\fe + \ft three\f* d', 'a b c d'],
            'USFM 3 figure'              => ['c \fig cap|src="a.jpg" size="col"\fig* d', 'c d'],
            'USFM 2 figure'              => ['c \fig cap|a.tif|col||| text|26:29\fig* d', 'c d'],
            'figure without a caption'   => ['\fig |a.tif|col|||text|8:1\fig*Haze vene', 'Haze vene'],
            'ruby with named gloss'      => ['a \rb BB|gloss="g"\rb* c', 'a BB c'],
            'ruby with default gloss'    => ['a \rb BB|g:g\rb* c', 'a BB c'],
            'ruby without a gloss'       => ['a \rb BB\rb* c', 'a BB c'],
            'ruby within a Strong\'s word' => ['a \w \+rb BB|gloss="g"\+rb*|strong="H430"\w* c', 'a BB{H430} c'],
            'non-breaking spaces left at the end' => ["a \u{00A0}\\f + \\ft n\\f*\u{00A0}\u{00A0} \\fig c|src=\"x.jpg\"\\fig*\u{00A0}", 'a'],
            'non-breaking spaces left at the start' => ["\u{00A0}\\fig c|src=\"x.jpg\"\\fig* \u{00A0}a", 'a'],
            'non-breaking space within is kept' => ["Il dit\u{00A0}: viens", "Il dit\u{00A0}: viens"],
            'invalid UTF-8 is kept'       => ["caf\xE9 \\f + \\ft n\\f*", "caf\xE9"],
        ];
    }

    // -----------------------------------------------------------------------
    // BSS-304: a verse marker doesn't have to be at the start of a line
    // -----------------------------------------------------------------------

    /**
     * @param array<int, string> $expected text by chapter * 1000 + verse
     */
    #[DataProvider('inlineVerseDataProvider')]
    public function testInlineVerseMarkers(string $usfm, array $expected): void
    {
        $imp = $this->makeImporter();

        $this->assertTrue($imp->callImportContents("\\id PSA\n\\c 1\n" . $usfm, 'PSA.usfm'));

        $actual = [];

        foreach($imp->recorded as $verse) {
            $actual[$verse['chapter'] * 1000 + $verse['verse']] = $verse['text'];
        }

        $this->assertSame($expected, $actual);
        $this->assertCount(count($expected), $imp->recorded);
    }

    public static function inlineVerseDataProvider(): array
    {
        return [
            'after a poetry marker'    => ["\\v 3 One\n\\q1 \\v 4 Two", [1003 => 'One', 1004 => 'Two']],
            'two verses on a line'     => ['\v 5 x \v 6 y', [1005 => 'x', 1006 => 'y']],
            'after a chapter marker'   => ["\\v 3 One\n\\c 2 \\v 1 Two", [1003 => 'One', 2001 => 'Two']],
            'within a psalm title'     => ["\\d \\v 1 A Psalm of David.\n\\q1\n\\v 2 Two", [1001 => 'A Psalm of David.', 1002 => 'Two']],
            'paragraph mark is kept'   => ["\\v 3 One\n\\p \\v 4 Two \\v 5 Three", [1003 => 'One', 1004 => '¶ Two', 1005 => 'Three']],
            'indented line'            => ["\\v 3 One\n  \\v 4 Two", [1003 => 'One', 1004 => 'Two']],
            'remark mentioning a verse' => ["\\v 3 One\n\\rem compare \\v 9 here\nmore\n\\v 4 Two", [1003 => 'One more', 1004 => 'Two']],
            'published verse number'   => ['\v 3 \vp 3b\vp* One', [1003 => '3b One']],
            'verse bridge'             => ["\\q1 \\v 2-3 One\n\\v 4 Two", [1002 => 'One', 1004 => 'Two']],
        ];
    }

    // -----------------------------------------------------------------------
    // BSS-304: UTF-16 files (Paratext / Windows "Unicode") import as UTF-8
    // -----------------------------------------------------------------------

    private const UTF16_SAMPLE = "\\id GEN Ásonekele\n\\c 1\n\\v 1 Haputukilo Kalunga.\n\\v 2 Ãvu ñ.\n";

    #[DataProvider('utf16DataProvider')]
    public function testUtf16ContentImports(string $content): void
    {
        $imp = $this->makeImporter();

        $this->assertTrue($imp->callImportContents($content, 'GEN.usfm'));
        $this->assertSame([1 => 'Haputukilo Kalunga.', 2 => 'Ãvu ñ.'], array_column($imp->recorded, 'text', 'verse'));
    }

    #[DataProvider('utf16DataProvider')]
    public function testCheckUploadedFileAcceptsUtf16PlainFile(string $content): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        file_put_contents($path, $content);
        $File = new \Illuminate\Http\UploadedFile($path, 'LUVALE.SFM', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertTrue($result, implode(' ', $imp->getErrors()));
    }

    public static function utf16DataProvider(): array
    {
        $le = mb_convert_encoding(self::UTF16_SAMPLE, 'UTF-16LE', 'UTF-8');
        $be = mb_convert_encoding(self::UTF16_SAMPLE, 'UTF-16BE', 'UTF-8');

        return [
            'little endian with BOM'    => ["\xFF\xFE" . $le],
            'big endian with BOM'       => ["\xFE\xFF" . $be],
            'little endian without BOM' => [$le],
            'big endian without BOM'    => [$be],
            'leading blank line'        => [mb_convert_encoding("\r\n" . self::UTF16_SAMPLE, 'UTF-16LE', 'UTF-8')],
        ];
    }

    #[DataProvider('toUtf8DataProvider')]
    public function testToUtf8(string $input, string $expected): void
    {
        $this->assertSame($expected, Usfm::toUtf8($input));
    }

    public static function toUtf8DataProvider(): array
    {
        return [
            'UTF-8 is unchanged'          => ["\\id GEN Á\n", "\\id GEN Á\n"],
            'UTF-8 BOM is removed'        => ["\xEF\xBB\xBF\\id GEN\n", "\\id GEN\n"],
            'UTF-16 BOM is removed'       => ["\xFF\xFE" . mb_convert_encoding("\\id GEN\n", 'UTF-16LE', 'UTF-8'), "\\id GEN\n"],
            'non-USFM text is unchanged'  => ["a\x00b\x00", "a\x00b\x00"],
            'empty'                       => ['', ''],
        ];
    }

    public function testCheckUploadedFileStillRejectsUtf16FileWithoutIdMarkers(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'usfm_test_');
        file_put_contents($path, "\xFF\xFE" . mb_convert_encoding("\\c 1\n\\v 1 Text.\n", 'UTF-16LE', 'UTF-8'));
        $File = new \Illuminate\Http\UploadedFile($path, 'BIBLE.SFM', null, null, true);

        $imp = $this->makeImporter();
        $result = $imp->checkUploadedFile($File);
        unlink($path);

        $this->assertFalse($result);
    }

    public function testUtf16ZipEntryWithUpperCaseExtensionImports(): void
    {
        [$Zip, $entry, $path] = $this->makeZip('GEN.SFM', "\xFF\xFE" . mb_convert_encoding(self::UTF16_SAMPLE, 'UTF-16LE', 'UTF-8'));
        $imp = $this->makeImporter();

        try {
            $this->assertTrue($imp->callZipImportHelper($Zip, $entry));
            $this->assertCount(2, $imp->recorded);
        } finally {
            $this->cleanup($Zip, $path);
        }
    }
}
