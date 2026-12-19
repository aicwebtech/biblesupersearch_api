<?php

namespace App\Importers;
use App\Models\Bible;
use \DB; 
use ZipArchive;
use Illuminate\Http\UploadedFile;

/*
 * 'USFM' importer
 *
 *
 */

//[brackets] are for Italicized words
//
//<brackets> are for the Words of Christ in Red
//
//«brackets»  are for the Titles in the Book  of Psalms.

class Usfm extends ImporterAbstract 
{
    protected $required = ['module', 'lang', 'lang_short']; // Array of required fields

    protected $italics_st   = '\add ';
    protected $italics_en   = '\add*';
    protected $redletter_st = '\wj ';
    protected $redletter_en = '\wj*';
    protected $strongs_st   = NULL; // Needs special parsing
    protected $strongs_en   = NULL; // Needs special parsing
    protected $paragraph    = NULL;
    protected $path_short   = 'usfm';

    protected $book_map = [
        'GEN' => 1,
        'EXO' => 2,
        'LEV' => 3,
        'NUM' => 4,
        'DEU' => 5,
        'JOS' => 6,
        'JDG' => 7,
        'RUT' => 8,
        '1SA' => 9,
        '2SA' => 10,
        '1KI' => 11,
        '2KI' => 12,
        '1CH' => 13,
        '2CH' => 14,
        'EZR' => 15,
        'NEH' => 16,
        'EST' => 17,
        'JOB' => 18,
        'PSA' => 19,
        'PRO' => 20,
        'ECC' => 21,
        'SNG' => 22,
        'ISA' => 23,
        'JER' => 24,
        'LAM' => 25,
        'EZK' => 26,
        'DAN' => 27,
        'HOS' => 28,
        'JOL' => 29,
        'AMO' => 30,
        'OBA' => 31,
        'JON' => 32,
        'MIC' => 33,
        'NAM' => 34,
        'HAB' => 35,
        'ZEP' => 36,
        'HAG' => 37,
        'ZEC' => 38,
        'MAL' => 39,
        'MAT' => 40,
        'MRK' => 41,
        'LUK' => 42,
        'JHN' => 43,
        'ACT' => 44,
        'ROM' => 45,
        '1CO' => 46,
        '2CO' => 47,
        'GAL' => 48,
        'EPH' => 49,
        'PHP' => 50,
        'COL' => 51,
        '1TH' => 52,
        '2TH' => 53,
        '1TI' => 54,
        '2TI' => 55,
        'TIT' => 56,
        'PHM' => 57,
        'HEB' => 58,
        'JAS' => 59,
        '1PE' => 60,
        '2PE' => 61,
        '1JN' => 62,
        '2JN' => 63,
        '3JN' => 64,
        'JUD' => 65,
        'REV' => 66,
    ];

    protected function _importHelper(Bible &$Bible): bool
    {
        ini_set("memory_limit", "500M");

        $dir    = $this->getImportFileDir();
        $file   = $this->file;   // File name, minus extension
        $module = $this->module; // Module and db name

        if($this->debug) {
            $file = 'ne_ulb_npiulb_usfm.zip';
            $this->bible_attributes['name'] = $this->module;
            $this->bible_attributes['lang_short'] = 'ne';
            $this->bible_attributes['lang'] = 'gu';
            $Bible = $this->_getBible($this->module);
        }

        $attr   = $this->bible_attributes;

        $filepath = $dir . $file;

        if(!$this->overwrite && $this->_existing && $this->insert_into_bible_table) {
            return $this->addError('Module already exists: \'' . $module . '\' Use --overwrite to overwrite it.', 4);
        }

        if(\App::runningInConsole()) {
            echo('Installing: ' . $module . PHP_EOL);
        }

        if($this->_existing) {
            $Bible->uninstall();
        }

        if(str_ends_with(strtolower($file), '.zip')) {
            $Zip = new ZipArchive;

            if($Zip->open($filepath) !== TRUE) {
                return $this->addError('Unable to open ' . $filepath, 4);
            }

            // Not importing any metadata at this time!
            if($this->insert_into_bible_table) {
                $desc  = $Zip->getFromName('copr.htm') ?: null;

                $attr['description'] = $desc ?: null;
                $Bible->fill($attr);
                $Bible->save();
            }

            $Bible->install(TRUE);

            for($i = 0; $i < $Zip->numFiles; $i++) {
                $filename = $Zip->getNameIndex($i);
                $this->_zipImportHelper($Zip, $filename);
            }

            $Zip->close();
        }
        else {
            // Plain .usfm / .sfm file, potentially containing the entire Bible
            $contents = is_file($filepath) ? file_get_contents($filepath) : false;

            if($contents === false) {
                return $this->addError('Unable to open ' . $filepath, 4);
            }

            if($this->insert_into_bible_table) {
                $Bible->fill($attr);
                $Bible->save();
            }

            $Bible->install(TRUE);

            if(!$this->_importContents($contents, $file)) {
                $Bible->uninstall();

                return $this->addError('Does not appear to be a valid USFM file; no canonical books found.', 4);
            }
        }

        $this->_insertVerses();

        return true;
    }

    protected function _zipImportHelper(&$Zip, $filename)
    {
        $spl = explode('.', $filename);
        $ext = strtolower(array_pop($spl));

        if($ext != 'usfm' && $ext != 'sfm') {
            return false;
        }

        $bib = $Zip->getFromName($filename);

        if($bib === false) {
            return false;
        }

        return $this->_importContents($bib, $filename);
    }

    /**
     *   Parses raw USFM content (one or more books, delimited by \id markers) and queues its verses.
     *   @param string $bib - the raw USFM file contents
     *   @param string $filename - the source file name, used for console messages only
     *   @return bool $success
     */
    protected function _importContents(string $bib, string $filename): bool
    {
        $chapter = $verse = NULL;

        $next_line_para = FALSE;

        $bib = static::toUtf8($bib);

        $bib = $this->_splitInlineVerses(preg_split("/\\r\\n|\\r|\\n/", $bib));

        // Books are delimited by \id markers; content before the first valid one is ignored.
        $book = null;
        $id_found = $book_found = false;
        $in_heading = false;

        $text = null;

        $book_meta = [
            'name_long' => null,
            'name'      => null,
            'shortname' => null,
        ];

        foreach($bib as $line) {
            $line = trim($line);

            // New book ("\id " with trailing space, so \ide et al don't match)
            if(preg_match('/^\\\\id\s/', $line)) {
                $id_found = true;

                // Flush the previous book's final verse before resetting state
                if($verse !== null) {
                    $this->_addVerse($book, $chapter, $verse, $text, true);
                }

                if($book) {
                    $this->book_metas[$book] = $book_meta; // Save the previous book's metadata
                }

                $book_meta = [
                    'name_long' => null,
                    'name'      => null,
                    'shortname' => null,
                ];

                // null = non-canonical book (apocrypha / front matter / glossary); its content is skipped
                $book = $this->getBookFromBookLine($line);

                if($book) {
                    $book_found = true;
                }

                $chapter = $verse = null;
                $text = null;
                $next_line_para = false;
                $in_heading = false;

                continue;
            }

            // Paragraph marker family (\p, \pi#, \pc, \pm(c|o|r), \po, \pr, \pb, \ph#)
            // - but not unrelated \p-prefixed markers like \periph or \pn
            // A verse can run across paragraphs, so this does not end the current one.  If a
            // verse comes next, it starts a new paragraph.
            if(preg_match('/^\\\\p(?:i[0-9]?|c|m[cor]?|o|r|b|h[0-9]?)?(?:\s+(.*))?$/', $line, $pm)) {
                $next_line_para = TRUE;
                $in_heading = false;
                $line = trim($pm[1] ?? '');

                if($line === '') {
                    continue;
                }
            }

            // \m continues the paragraph before it (after a heading or poetry) rather than starting
            // one: its marker goes, its text joins the verse, and no new paragraph is marked
            if(preg_match('/^\\\\m(?:\s+(.*))?$/', $line, $mm)) {
                $in_heading = false;
                $line = trim($mm[1] ?? '');

                if($line === '') {
                    continue;
                }
            }

            // Headings (section, title, reference, psalm title, acrostic ...): not imported, but
            // one can fall in the middle of a verse, so the current verse stays open. Exact
            // markers, so that character markers (\sc, \qac, \dc ...) aren't taken for headings.
            if(preg_match('/^\\\\(s[0-9]?|sr|sp|sd[0-9]?|mt[0-9]?|mte[0-9]?|ms[0-9]?|mr|r|d|qa|iex)(\s|$)/', $line)) {
                $in_heading = true;
                continue;
            }

            // A keyword on a line of its own is a label, such as who is speaking: \p \k Bride\k*
            if(preg_match('/^\\\\k\s[^\\\\]*\\\\k\*$/', $line)) {
                $in_heading = true;
                continue;
            }

            if($in_heading) {
                // A heading runs until the next marker
                if($line === '' || $line[0] !== '\\') {
                    continue;
                }

                $in_heading = false;
            }

            // The current verse ends at a chapter or verse marker. A remark does not end it
            // (its line is skipped below, and the verse text may continue after it).
            if($verse !== null && preg_match('/^\\\\(c|v)/', $line)) {
                $this->_addVerse($book, $chapter, $verse, $text, true);
                $text = null;
                $verse = null;
            }

            // Chapter number: \c only. \ca, \cl, \cp, \cd are chapter *metadata*
            // whose digits must never be mistaken for the chapter number.
            if(preg_match('/^\\\\c(\s|[0-9]|$)/', $line)) {
                if(preg_match('/^\\\\c\s*([0-9]+)/', $line, $matches)) {
                    $chapter = (int) $matches[1];
                }

                continue;
            }

            if(preg_match('/^\\\\c[alpd](\s|$)/', $line)) {
                continue; // \ca, \cl, \cp, \cd - chapter metadata we do not use
            }


            if(strpos($line, '\toc1') === 0) {
                $book_meta['name_long'] = trim(substr($line, 5));
                continue;
            }

            if(strpos($line, '\toc2') === 0) {
                $book_meta['name'] = trim(substr($line, 5));
                continue;
            }

            if(strpos($line, '\toc3') === 0) {
                $book_meta['shortname'] = trim(substr($line, 5));
                continue;
            }

            if(preg_match('/^\\\\rem(\s|$)/', $line)) {
                continue; // editorial remark - never published, must not bleed into verse text
            }

            // continue; // debugging - bypass actual Bible import
            
            if(preg_match('/^\\\\v\s/', $line)) {
                // "\v 1 text" => verse 1 / "text"; text is empty when the verse starts on the next line
                if(preg_match('/^\\\\v\s+(\S+)\s*(.*)/', $line, $vm)) {
                    $verse = (int) $vm[1];
                    $text  = $vm[2];

                    if($next_line_para) {
                        $text = '¶ ' . $text;
                        $next_line_para = FALSE;
                    }
                }
            } else if($verse !== null && $line !== '') {
                // Continuation line of the current verse (verse text spanning multiple lines).
                // Any paragraph break was within this verse - unless this is only a marker (\b, \q1 ...)
                if(!preg_match('/^\\\\[a-z]+[0-9]*\*?$/', $line)) {
                    $next_line_para = FALSE;
                }

                $text = ($text === null || $text === '') ? $line : $text . ' ' . $line;
            }
        }

        // Flush the last verse in the file
        if($verse !== null) {
            $this->_addVerse($book, $chapter, $verse, $text, true);
        }

        if($book) {
            $this->book_metas[$book] = $book_meta;
        }

        if(!$id_found) {
            $this->_echoIfConsole('Skipping ' . $filename . ': no valid \\id line found.');

            return false; // No valid \id line - not an importable book file
        }

        if(!$book_found) {
            $this->_echoIfConsole('Skipping ' . $filename . ': no valid book line found.');

            return false; // No canonical books - not an importable Bible book file
        }

        return true;
    }

    /**
     * Returns USFM content as UTF-8 without a byte order mark.
     *
     * Paratext and Windows editors can save USFM as UTF-16, where every character takes two bytes:
     * a text editor shows the \id markers, but the raw bytes contain none. UTF-16 is recognized by
     * its byte order mark or, without one, by a backslash marker spelled out in two-byte characters.
     * Any other content is returned as it is, less a UTF-8 byte order mark.
     */
    public static function toUtf8(string $contents): string
    {
        $encoding = match(true) {
            str_starts_with($contents, "\xFF\xFE")                  => 'UTF-16LE',
            str_starts_with($contents, "\xFE\xFF")                  => 'UTF-16BE',
            preg_match('/^(?:[\s]\x00)*\\\\\x00[a-z]\x00/', $contents) === 1 => 'UTF-16LE',
            preg_match('/^(?:\x00[\s])*\x00\\\\\x00[a-z]/', $contents) === 1 => 'UTF-16BE',
            default                                                 => null,
        };

        if($encoding !== null) {
            $contents = mb_convert_encoding($contents, 'UTF-8', $encoding);
        }

        if(str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3); // UTF-8 BOM (common in Paratext exports), or a converted UTF-16 one
        }

        return $contents;
    }

    /**
     * Starts a new line at every verse marker, because the parser only looks for \v at the start
     * of one: "\q1 \v 4 text" and "\v 5 text \v 6 text" are both valid USFM.
     *
     * Remarks are left whole, so that one mentioning a verse marker doesn't create a verse.
     *
     * @param array<int, string> $lines
     * @return array<int, string>
     */
    protected function _splitInlineVerses(array $lines): array
    {
        $split = [];

        foreach($lines as $line) {
            if(preg_match('/^\s*\\\\rem(\s|$)/', $line)) {
                $split[] = $line;
                continue;
            }

            array_push($split, ...preg_split('/(?<=.)(?=\\\\v\s+[0-9])/', $line));
        }

        return $split;
    }

    protected function getBookFromBookLine(string $line) : ?int
    {
        if(preg_match('/^\\\\id\s+(\w{3})/', $line, $m)) {
            $book_str = strtoupper($m[1]);

            if(isset($this->book_map[$book_str])) {
                return $this->book_map[$book_str];
            }
        }

        return null;
    }

    public function checkUploadedFile(UploadedFile $File): bool
    {
        $zipfile    = $File->getPathname();
        $file       = static::sanitizeFileName( $File->getClientOriginalName() );
        $Zip        = new ZipArchive();

        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        if(!in_array($ext, ['zip', 'usfm', 'sfm'], true)) {
            return $this->addError('Does not appear to be a USFM file; filename does not end with ".zip", ".usfm" or ".sfm".');
        }

        // Plain (non-zipped) .usfm / .sfm file, potentially containing the entire Bible
        if($ext !== 'zip') {
            return $this->_checkUploadedPlainFile($File);
        }

        $allowed = [
            'copr.htm',
            'keys.asc',
            'signature.txt.asc',
        ];

        $book_count = 0;

        // ZipArchive::open() returns TRUE on success or an int error code on failure -
        // a loose == true comparison would treat error codes as success.
        if($Zip->open($zipfile) !== true) {
            return $this->addError('Does not appear to be a valid USFM file; unable to open ZIP file.');
        }

        for ($i = 0; $i < $Zip->numFiles; $i++) {
            $filename = $Zip->getNameIndex($i);
            $spl = explode('.', $filename);
            $ext = strtolower(array_pop($spl));

            if($ext == 'usfm' || $ext == 'sfm') {
                $book_count++;
            }
        }

        if($book_count == 0) {
            return $this->addError('Does not appear to be a valid USFM file; ZIP file does not contain any .usfm or .sfm files.');
        }

        // locateName() returns the entry index, which can be 0 (falsy) for the first entry
        if($Zip->locateName('copr.htm') !== false) {
            $desc  = $Zip->getFromName('copr.htm');
        } else {
            $desc = null;
        }

        $this->bible_attributes = [
            'description' => $desc,
        ];

        return true;
    }

    /**
     *   Validates an uploaded plaintext .usfm / .sfm file (not zipped).
     *   @param Illuminate\Http\UploadedFile $File - the uploaded file
     *   @return bool $success
     */
    protected function _checkUploadedPlainFile(UploadedFile $File): bool
    {
        $file_lc = strtolower( static::sanitizeFileName( $File->getClientOriginalName() ) );

        if(!str_ends_with($file_lc, '.usfm') && !str_ends_with($file_lc, '.sfm')) {
            return $this->addError('Does not appear to be a USFM file; expecting a .zip, .usfm or .sfm file.');
        }

        $contents = file_get_contents($File->getPathname());

        if($contents === false) {
            return $this->addError('Unable to read the uploaded file.');
        }

        $contents = static::toUtf8($contents);

        // Leading whitespace tolerated to match the parser, which trims each line
        if(!preg_match('/^\s*\\\\id\s/m', $contents)) {
            return $this->addError('Does not appear to be a valid USFM file; no \id markers found.');
        }

        $this->bible_attributes = [
            'description' => null,
        ];

        return true;
    }

    protected function _formatStrongs($text)
    {
        // Currently included:
        // \p{L}: any kind of letter from any language.
        // \p{M}: a character intended to be combined with another character (e.g. accents, umlauts, enclosing boxes, etc.).
        // \p{N}: any kind of numeric character in any script.

        // clean up to handle strongs within red-letter words
        $text = str_replace('\+w', '\w', $text); 
        $text = str_replace('\+w*', '\w*', $text);

        // custom strongs handling here
        $pattern = "/\\\w (.+?)\\\w\*/"; // works for non-red words

        $text = preg_replace_callback($pattern, function($matches) {
            // Note: strong is the only word attribute we use, we discard all others!
            $m = $matches[1] ?? '';
            $parts = explode('|', $m);

            $word = $parts[0] ?? '';
            $attr = $parts[1] ?? '';

            $strong_pos = strpos($attr, 'strong');

            if($strong_pos === false) {
                return $word;
            }

            $strong_num_st = $strong_pos + 8;
            $strong_num_en = strpos($attr, '"', $strong_num_st) - 1;
            $strong_num = substr($attr, $strong_num_st, $strong_num_en - $strong_num_st + 1);

            return $word . '{' . $strong_num . '}';
        }, $text);

        return $text;
    }

    protected function _preFormatText($text) 
    {
        $text = parent::_preFormatText($text);
        $text = preg_replace('/\s+/', ' ', $text);

        // Normalize nested character markers (\+add ...\+add*) to their un-nested form.
        // This must run before _formatItalics() / _formatRedLetter(), which match the
        // un-nested '\add ' / '\wj ' forms literally; done any later, nested markup is
        // stripped as unknown markup instead of being converted to [...] / <...>.
        $text = str_replace("\+", "\\", $text);

        // Ruby glosses (\rb BB|gloss="g"\rb*): drop the gloss, keep the base text. This must run
        // before _formatStrongs(), which takes whatever follows the first '|' within \w as its
        // attributes, and would lose the Strong's number of a word containing ruby.
        $text = preg_replace('/\|[^|\\\\]*\\\\rb\*/', '', $text);

        return $text;
    }

    protected function _postFormatText($text) 
    {
        // Remove footnotes (\f), endnotes (\fe) and extended footnotes (\ef). Any closing marker
        // of the family ends the note, as some published files close \fe with \f*.
        $text = preg_replace('/\\\\(?:f|fe|ef) .+?\\\\(?:f|fe|ef)\*/', '', $text);

        // Remove unsupported special content
        $remove_contents = [
            'fig',  // Figures, including the caption
            'ex',   // extended cross references
            'va',   // Alternate verse number
            'rq',   // Inline quotation reference(s).
            'x',    // Cross references
        ];
        // We KEEP vp - published verse number

        foreach($remove_contents as $c) {
            $pattern = "/\\\\$c (.+?)\\\\$c\*/";
            $text = preg_replace($pattern, '', $text);
        }

        // Remove USFM 3 milestone markers incl. word-alignment (\zaln-s|…\*, \zaln-e\*, \qt-s\*)
        $text = preg_replace('/\\\\[a-z0-9]+-[se][^\\\\]*\\\\\*/i', '', $text);

        // Remove any other formatting markup.
        // Per the USFM spec, a marker ending in '*' is a closing marker and is NOT followed
        // by a space; every other marker is separated from the text that follows it by a
        // single space that belongs to the marker, not to the text. That space must be
        // removed along with the marker, or markup opening mid-word (eg "wa\tl linyu\tl*")
        // leaves a space in the middle of the word.
        $text = preg_replace('/\\\\[a-z][a-z0-9-]*\*/i', '', $text);  // closing markers
        $text = preg_replace('/\\\\[a-z][a-z0-9-]* ?/i', '', $text);  // opening / standalone markers
        $text = str_replace('\*', '', $text); // stray milestone / marker closers

        // Remove a trailing parenthetical cross reference, eg "... (See Gen 1:1)".
        // Inherited from the pre-existing IRV importer, which truncated from the last '('
        // to the end of the verse whenever a chapter:verse reference appeared anywhere in
        // it -- that silently deleted the tail of any verse containing an inline
        // parenthetical. Only a parenthetical at the very end of the verse that actually
        // contains a chapter:verse reference is removed.
        $text = preg_replace('/\s*\([^()]*[0-9]+:[0-9]+[^()]*\)\s*$/', '', $text);
        
        // Check to see if we got everything
        // comment out or remove in production
        // if(strpos($text, '\\') !== false) {
        //     die('BAD FORMAT: ' . $text);
        // }

        // Stripped markers can leave whitespace at either end of the verse, including the
        // non-breaking spaces that surrounded a removed note or figure, which trim() keeps.
        // Non-breaking spaces within the verse are kept: some languages use them deliberately.
        $text = trim(parent::_postFormatText($text));
        $trimmed = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text);

        return $trimmed ?? $text; // null: not valid UTF-8, which the /u pattern can't read
    }

    protected function _removeUnusedTags($text)
    {
        $text = parent::_removeUnusedTags($text);
        return $text;
    }
}
