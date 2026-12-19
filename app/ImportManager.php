<?php

namespace App;

use Illuminate\Http\Request;
use \App\Models\Bible;
use App\Helpers;
use App\Importers\ImporterAbstract;
use Illuminate\Support\Facades\Schema;

class ImportManager 
{
    use Traits\Error;

    public $test_mode = FALSE;

    public $import_class = null;
    public $type = null;
    public $parsed_attributes = [];
    public $sanitized_filename = NULL;

    // Registry / map of importers that are accessible via HTTP request
    protected static $type_map = [
        'analyzer' => [
            'name'  => 'Bible Analyzer',
            'desc'  => 'Imports a Bible in the Bible Analyzer .bib format.',
            'url'   => 'http://www.bibleanalyzer.com/download.htm',
            'ext'   => ['bib'],
            'kind'  => 'Analyzer',
            'class' => \App\Importers\Analyzer::class,
        ],        
        'biblesupersearch' => [
            'name'  => 'Bible SuperSearch',
            'desc'  => 'Imports a Bible in the Bible SuperSearch .zip format.',
            'url'   => 'https://www.biblesupersearch.com/downloads',
            'ext'   => ['zip'],
            'kind'  => 'BibleSuperSearch',
            'class' => \App\Importers\BibleSuperSearch::class,
        ],
        'csv' => [
            'name'  => 'CSV',
            'desc'  => 'Imports a Bible from a .csv file.',
            'url'   => NULL,
            'ext'   => ['csv'],
            'kind'  => 'Spreadsheet',
            'class' => \App\Importers\Csv::class,
        ],          
        'excel' => [
            'name'  => 'Excel',
            'desc'  => 'Imports a Bible from an Excel spreadsheet.',
            'url'   => NULL,
            'ext'   => ['xls', 'xlsx'],
            'kind'  => 'Spreadsheet',
            'class' => \App\Importers\Spreadsheet::class,
        ],             
        'mysword' => [
            'name'  => 'MySword',
            'desc'  => 'Imports a Bible from an MySword / MyBible module.',
            'url'   => 'https://mysword.info/download-mysword/bibles',
            'ext'   => ['mybible', 'mybible.zip', 'mybible.gz'],
            'kind'  => 'MySword',
            'class' => \App\Importers\MySword::class,
        ],         
        'ods' => [
            'name'  => 'OpenDocument Spreadsheet',
            'desc'  => 'Imports a Bible from an Open Office / LibreOffice spreadsheet.',
            'url'   => NULL,
            'ext'   => ['ods'],
            'kind'  => 'Spreadsheet',
            'class' => \App\Importers\Spreadsheet::class,
        ],        
        'unbound' => [
            'name'  => 'Unbound Bible',
            'desc'  => 'Imports a Bible in the (zipped) Unbound Bible Format',
            'url'   => 'https://www.biblesupersearch.com/unbound-downloads/',
            'ext'   => ['zip'],
            'kind'  => 'Unbound',
            'class' => \App\Importers\Unbound::class,
        ],           
        'usfm' => [
            'name'  => 'USFM',
            'desc'  => [
                'Imports a Bible in the <a href=\'https://paratext.org/usfm/\' target=\'_NEW\'>Unified Standard Format Markers (USFM)</a> ',
                'Bible Format. <br /><br />',
                'Accepts either a .zip file containing one or more .usfm / .sfm files, ',
                'or a single plaintext .usfm / .sfm file containing the entire Bible.<br /><br />',
            ],
            'desc_old'  => [
                'Imports a Bible in the <a href=\'https://paratext.org/usfm/\' target=\'_NEW\'>Unified Standard Format Markers (USFM)</a> ', 
                'Bible Format. <br /><br />Bibles in this format can be downloaded from ebible.com,',
                ' however, please make sure to select the USFM format option.<br /><br />',
                'Note: we only support the following markup features, everything else will be ignored:<ol>',
                '<li>Italiced (added in translation) words</li>',
                '<li>Words of Christ in Red</li>',
                '<li>Strong\'s numbers</li>',
                '</ol><br />',
            ],
            'url'   => 'https://ebible.org/download.php',
            'ext'   => ['zip', 'usfm', 'sfm'],
            'kind'  => 'Usfm',
            'class' => \App\Importers\Usfm::class,
        ],           
        // 'usx' => [
        //     'name'  => 'USX',
        //     'desc'  => 'Imports a Bible in the (zipped XML) USX Bible Format',
        //     //'url'   => 'https://app.thedigitalbiblelibrary.org/',
        //     'ext'   => ['zip'],
        //     'kind'  => 'Usx',
        //     'class' => \App\Importers\Usx::class,
        // ],          
    ];

    protected static $import_rules = [
        '_importer' => 'required',
        '_file'     => 'required',
        '_settings' => 'nullable',
        '_force_use_module' => 'nullable',
    ];

    public function __construct() 
    {
        // do something?
    }

    public static function getImportersList() 
    {
        $importers = [];

        foreach(static::$type_map as $type => $info) {
            if(is_array($info['desc'])) {
                $info['desc'] = implode(PHP_EOL , $info['desc']);
            }

            $info['type'] = $type;
            unset($info['class']);
            $importers[]  = $info;
        }

        return $importers;
    }

    /**
     * Whether a file name ends in one of the given extensions, ignoring case (BIBLE.SFM is a .sfm file).
     *
     * @param  array<int, string>  $extensions  without the leading dot; may have several parts, eg 'mybible.zip'
     */
    public static function fileNameHasExtension(string $file_name, array $extensions): bool
    {
        $file_name = strtolower($file_name);

        foreach($extensions as $extension) {
            if(str_ends_with($file_name, '.' . strtolower($extension))) {
                return true;
            }
        }

        return false;
    }

    public static function getImportRules($bible_id = null) 
    {
        $BibleClass = Helpers::find('\App\Models\Bible');

        $rules = $BibleClass::getUpdateRules($bible_id);

        foreach(static::$import_rules as $key => $rule) {
            $rules[$key] = $rule;
        }

        return $rules;
    }

    public function setType($type) 
    {
        $type = trim($type);

        if(!$type) {
            $this->type = NULL;
            $this->import_class = NULL;
            return TRUE;
        }

        if(!array_key_exists($type, static::$type_map)) {
            return $this->addError('Import type does not exist: ' . $type);
        }
        
        $class_name = static::$type_map[$type]['class'] ?: NULL;

        if(!$class_name || !class_exists($class_name)) {
            return $this->addError('Import type class does not exist: ' . $type);
        }

        $this->import_class = $class_name;
        $this->type = $type;
        return TRUE;
    }

    public function checkImportFile($data) 
    {
        ini_set('memory_limit', '256M');

        if(!isset($data['importer']) || !$this->setType($data['importer'])) {
            return $this->addError('Importer is missing or invalid');
        }

        $Importer = new $this->import_class();
        $Importer->test_mode = (bool) $this->test_mode;
        $type_info = static::$type_map[$this->type];
        
        if(!$Importer->setSettings($data)) {
            $this->addErrors($Importer->getErrors(), $Importer->getErrorLevel());
        }

        if(isset($data['file']) && $data['file']->isValid()) {
            $file_name = trim($data['file']->getClientOriginalName());

            if(is_array($type_info['ext']) && !empty($type_info['ext'])) {
                if(!static::fileNameHasExtension($file_name, $type_info['ext'])) {
                    if(count($type_info['ext']) > 1) {
                        $msg = 'Extension must be one of the following: .' . implode(', .', $type_info['ext']);
                    }
                    else {
                        $msg = 'This importer requires an extension of .' . $type_info['ext'][0];
                    }

                    return $this->addError($msg, 4);
                }
            }

            if(!$Importer->acceptUploadedFile($data['file'])) {
                $this->addErrors($Importer->getErrors(), $Importer->getErrorLevel());
            }
        }
        else {
            $this->addError('File missing or invalid.  Please note, the maximum upload filesize is ' . Helpers::maxUploadSize());
        }

        $this->sanitized_filename = $Importer->file;
        $this->parsed_attributes  = $Importer->getBibleAttributes();

        foreach($this->parsed_attributes as $key => &$value) {
            if(is_string($value)) {
                $value = iconv("UTF-8","UTF-8//IGNORE", $value);
            }
        }
        unset($value);

        if(isset($data['bible_id'])) {
            $Bible = Bible::find($data['bible_id']);
            $this->parsed_attributes = array_replace($this->parsed_attributes, $Bible->attributesToArray());
        }

        return $this->hasErrors() ? FALSE : TRUE;
    }

    /**
      * Imports a Bible for a given file and importer 
      * 
      */
    public function importFile($data, ?Bible $Bible = null) 
    {
        ini_set('memory_limit', '256M');

        $importer = $data['_importer'];
        $file     = $data['_file'];
        $use_mod  = (array_key_exists('_force_use_module', $data) && $data['_force_use_module']);
        $settings = json_decode($data['_settings'], TRUE);

        unset($data['_importer']);
        unset($data['_file']);
        unset($data['_settings']);

        if(!$this->setType($importer)) {
            return FALSE;
        }

        if(!$use_mod && !$this->_checkModule($data['module'])) {
            return FALSE;
        }

        if(!$Bible) {            
            $BibleClass = \App\Helpers::find('\App\Models\Bible');
            $Bible      = new $BibleClass();
        }
        
        $Importer   = new $this->import_class();

        // `_file` is echoed back by the client and is not trusted. Validate it
        // before creating the Bible row so a rejected import leaves nothing behind.
        $safe_file = $Importer->safeImportFileName($file);

        if($safe_file === NULL) {
            return $this->addError('Import file is missing or invalid.  Please upload the file again.');
        }

        $Existing = $Bible->exists ? $Bible->replicate() : NULL; // Before $data changes it
        $Bible->fill($data);

        $Importer->module       = $Bible->module;
        $Importer->file         = $safe_file;
        $Importer->overwrite    = FALSE;
        $Importer->insert_into_bible_table = FALSE; // The Bible is saved here instead

        // The lock also covers putting things back, so a failed import can't delete or change a
        // Bible that another request has started installing.  A rename holds the old name's lock
        // too, keeping out an install under it - see Bible::runWithRenameLock().
        $locked_module = $Existing ? (string) $Existing->module : (string) $Bible->module;

        $imported = $Bible->runWithRenameLock($locked_module, function() use ($Importer, $settings, $Bible, $Existing): bool {
            // Nothing has been changed yet if these are rejected
            if(!$Importer->setSettings($settings)) {
                return FALSE;
            }

            return $Existing
                ? $this->_importOverExisting($Importer, $Bible, $Existing)
                : $this->_importNew($Importer, $Bible);
        });

        // Another request is working on this Bible, so leave it alone
        if($imported === NULL) {
            $Bible->addInstallLockError();
            return $this->addErrors($Bible->getErrors(), 4);
        }

        if(!$imported) {
            return $this->addErrors($Importer->getErrors(), $Importer->getErrorLevel());
        }

        $this->parsed_attributes = $Bible->getAttributes();
        return TRUE;
    }

    /**
     * Import a new Bible, deleting it again if the import fails
     */
    protected function _importNew(ImporterAbstract $Importer, Bible $Bible): bool
    {
        $Bible->save();

        if($Importer->import()) {
            return TRUE;
        }

        // With whatever verses it got: no Bible is left to own them
        $Bible->verses()->uninstall();
        $Bible->delete();
        return FALSE;
    }

    /**
     * Import over an existing Bible, putting it back as it was - settings and verses - if the
     * import fails.  Importers drop the old verses before they read the new file.
     *
     * @param Bible $Bible The Bible, with its new settings not yet saved
     * @param Bible $Existing Copy of the Bible with its current module, for access to its verses
     */
    protected function _importOverExisting(ImporterAbstract $Importer, Bible $Bible, Bible $Existing): bool
    {
        $original = (array) Bible::whereKey($Bible->getKey())->toBase()->first();

        if(!$original) {
            return $Importer->addError($Existing->name . ' no longer exists', 4);
        }

        // Validation checked this too, but before the locks were held: it may since have been installed
        if($original['installed'] && strtolower((string) $Bible->module) !== strtolower((string) $original['module'])) {
            return $Importer->addError('The module cannot be changed while the Bible is installed.', 4);
        }

        $backup   = $original['installed'] ? $Existing->verses()->backup() : NULL;
        $imported = FALSE;

        try {
            $Bible->save();
            $imported = (bool) $Importer->import();
        }
        finally {
            // Also when the import throws
            if(!$imported) {
                // The new verses, if any, go before the flags say whether there are any
                Bible::whereKey($Bible->getKey())->toBase()->update(['installed' => 0, 'enabled' => 0]);

                // Also when the Bible was marked installed but had lost its table: there are no
                // verses to put back, so it must not be marked installed again
                if($backup === NULL) {
                    $Bible->verses()->uninstall();
                    $original['installed'] = 0;
                    $original['enabled']   = 0;
                }
                elseif(!$Existing->verses()->restoreFromBackup($backup)) {
                    $original['installed'] = 0;
                    $original['enabled']   = 0;
                    $Importer->addError('The previous verses could not be put back.  They are kept in table ' . $backup . '.', 4);
                }

                unset($original['id']);
                Bible::whereKey($Bible->getKey())->toBase()->update($original);
            }
            elseif($backup !== NULL) {
                Schema::dropIfExists($backup);
            }
        }

        return $imported;
    }

    protected function _checkModule($module) 
    {
        $res = config('modules_reserved.' . $module);

        if(empty($res)) {
            return TRUE;
        }

        $this->addError('Module \'' . $module . '\' is reserved for \'' . $res['name'] . '\'');
        $this->errors['module_reserved'] = 'Module Reserved';
        $this->errors['module_info']     = $res;

        return FALSE;
    }
}

