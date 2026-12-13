<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Validation\Rule;
use App\Models\Verses\VerseStandard As StandardVerses;
use App\Models\Language;
use App\Models\VolumeAttr;
use App\Passage;
use App\Search;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use ZipArchive;
use App\Traits\Error;
use App\Helpers;


class Bible extends Model 
{
    use \App\Traits\WritesFilesSafely;
    use \App\Traits\CopyrightStatement;

    use Error;

    static $_cache = [];
    static protected $module_invalid_reason = null;

    static public function getUpdateRules($bible_id = NULL) 
    {
        $bible_id = (int) $bible_id;

        // Items in this list also need to be added to $this->fillable below or mass assignment will fail

        $rules = array(
            'name'      => [
                'required',
                'max:255',
                Rule::unique('bibles')->ignore($bible_id),
            ],
            'shortname' => [
                'required',
                'max:255',
                Rule::unique('bibles')->ignore($bible_id),
            ],
            'year'      => 'nullable',
            'rank'      => 'sometimes|required|int',
            'module'        => [
                'required',
                Rule::unique('bibles')->ignore($bible_id),
                function($attribute, $value, $fail) {
                    $valid = static::validateModule($value);

                    if(!$valid) {
                        $fail('Module name is invalid: ' . static::$module_invalid_reason);
                    }
                },
                // The verses table is named after the module, so renaming would lose the verses
                function($attribute, $value, $fail) use ($bible_id) {
                    $Bible = $bible_id ? static::find($bible_id) : NULL;

                    if($Bible && $Bible->installed && is_string($value) && strtolower($value) !== strtolower((string) $Bible->module)) {
                        $fail('The module cannot be changed while the Bible is installed.');
                    }
                },
                'max:100'
            ],
            'lang_short'            => 'required|alpha|min:2|max:3',
            'owner'                 => 'nullable',
            'publisher'             => 'nullable',
            'restrict'              => 'nullable',
            'research'              => 'nullable|boolean',
            'audio_enable'          => 'nullable|boolean',
            'tts_enable'            => 'nullable|boolean',
            'tts_api'               => 'nullable|max:100',
            'tts_voice'             => 'nullable',
            'tts_speed'             => 'nullable|numeric|min:0.25|max:4.0',
            'audio_structure'       => 'nullable|in:verses,chapters,both',
            'description'           => 'nullable',
            'copyright_statement'   => 'nullable',
            'copyright_id'          => 'required|integer',
        );    

        return $rules;
    }

    protected $Verses; // Verses model instance
    protected $verses_class_name; // Name of verses class
    //protected $guarded = array('id'); // BAD idea!
    protected $fillable = array(
        'name',
        'shortname',
        'lang',
        'lang_short',
        'module',
        'year',
        'description',
        'copyright',
        'copyright_id',
        'copyright_statement',
        'url',
        'italics',
        'strongs',
        'red_letter',
        'rank',
        'official',
        'research',
        'restrict',
        'publisher',
        'hebrew_text_id',
        'greek_text_id',
        'translation_type_id',
        'owner',
        'copyright_id',
        'citation_limit',
        'restrict',
        'module_v2',
        'module_version',
        'importer',
        'audio_enable',
        'tts_enable',
        'tts_api',
        'tts_voice',
        'tts_speed',
        'audio_structure',
        'import_file',
    );

    protected $attributes = [
        'copyright_id'  => NULL,
        'rank'          => 1000,
    ];

    // List of fields to NOT export when creating modules
    protected $do_not_export = [
        'id', 
        'created_at', 
        'updated_at', 
        'enabled', 
        'installed', 
        'installed_at', 
        'needs_update', 
        'module_updated_at',
        'audio_enable',
        'audio_structure',
        'tts_enable',
        'tts_api',
        'tts_voice',
        'tts_speed',
        'book_list',
    ];

    // List of fileds to not use as metadata (in addition to those contained in $this->do_not_export)
    protected $do_not_meta = [
        'rank', 
        'module_v2', 
        'importer', 
        'import_file', 
        'copyright_id', 
        'hebrew_text_id', 
        'greek_text_id', 
        'translation_type_id'
    ];

    public $migrate_code = 0;  // 0 = no change, 1 = deleted unnessessary file, 2 = moved file, 3 = file does not exist

    /**
     * Create a new Bible Instance
     *
     * @param  array  $attributes
     * @return void
     */
    public function __construct(array $attributes = []) 
    {
        parent::__construct($attributes);
    }

    public function language() 
    {
        return $this->hasOne('App\Models\Language', 'code', 'lang_short');
    }

    /**
     * Mimic a DB relationship
     * 'One to TABLE' relationship
     * Each Bible record points to an entire DB table
     */
    public function verses($force = FALSE) 
    {
        if (!$this->module) {
            throw new \Exception('Module required on Bible model to access verses model');
        }

        if (!$this->Verses || $force) {
            $attributes = $this->getAttributes();
            $class_name = self::getVerseClassNameByModule($this->module);

            if(class_exists($class_name)) {
                $this->Verses = new $class_name();
                $this->Verses->setBible($this); // This circular reference may be a bad thing
            }
            else {
                $this->Verses = new Verses\VerseStandard();
                $this->Verses->setModule($this->module, TRUE);
                $this->Verses->setBible($this); // This circular reference may be a bad thing
            }
        }

        return $this->Verses;
    }

    /**
     * Processes and executes the Bible search query
     *
     * @param array $Passages Array of App/Passage instances, represents the passages requested, if any
     * @param App/Search $Search App/Search instance, reporesenting the search keywords, if any
     * @param array $parameters Search parameters - user input
     * @return array $Verses array of Verses instances (found verses)
     */
    public function getSearch($Passages = NULL, $Search = NULL, $parameters = []) 
    {
        return $this->verses()->getSearch($Passages, $Search, $parameters);
    }

    /**
     * Gets audio data for verses in the passages
     *
     * @param array $Passages Array of App/Passage instances, represents the passages requested, if any
     * @param array $parameters Search parameters - user input
     * @return array $Verses array of Verses instances (found verses)
     */
    public function getAudio($Passages = NULL, $parameters = []) 
    {
        return $this->verses()->getAudio($Passages, $parameters);
    }

    /**
     * Gets audio data for all verses, based on request parameters
     *
     * @param array $parameters Search parameters - user input
     * @return array $Verses array of Verses instances (found verses)
     */
    public function getAudioAll($parameters = []) 
    {
        return $this->verses()->getAudioAll($parameters);
    }

    /**
     * Processes and executes the Bible statistics query
     *
     * @param array $Passages Array of App/Passage instances, represents the passages requested, if any
     * @param array $parameters Search parameters - user input
     * @return array $Verses array of Verses instances (found verses)
     */
    public function getStatistics($Passages = NULL, $parameters = []) 
    {
        return $this->verses()->getStatistics($Passages, $parameters);
    }

    public function getVersesByBCV($bcv) 
    {
        return $this->verses()->getVersesByBCV($bcv);
    }

    /**
     * Name of the database lock that lets only one install or uninstall of this Bible run at once.
     *
     * Hashed because MySQL caps lock names at 64 characters; the database name is included
     * because the lock is server-wide.
     */
    public function getInstallLockName(): string
    {
        $Connection = DB::connection($this->verses()->getConnectionName());
        return 'bss_install_' . sha1($Connection->getDatabaseName() . ':' . $this->module);
    }

    /**
     * Install the Bible, loading its verses table from the module file.
     *
     * Only one install or uninstall of a Bible runs at a time.  A second install - a double
     * click, or an overlapping bulk Install - would otherwise drop the table the first one is
     * still filling, so the verses load twice or the first install fails.  The second one fails
     * instead and the first one carries on.
     *
     * @return bool whether the Bible is now installed
     */
    public function install($structure_only = FALSE, $enable = FALSE): bool
    {
        $installed = $this->runWithInstallLock(function() use ($structure_only, $enable): bool {
            if($this->installed) {
                $this->addError('Already installed', 1);
                return TRUE;
            }

            if(!$this->verses()->install($structure_only)) {
                $this->addError($structure_only || $this->hasModuleFile()
                    ? 'Could not install Bible table'
                    : 'Cannot install ' . $this->name . ': it has no module file', 4);

                return FALSE;
            }

            $this->installed = 1;
            $this->installed_at = date('Y-m-d H:i:s');
            $this->module_updated_at = NULL;
            $this->needs_update = 0;

            if($enable) {
                $this->enabled = 1;
            }

            $this->save();

            $Lang = Language::findByCode($this->lang_short);
            $Lang && $Lang->initLanguage();

            return TRUE;
        });

        return $installed ?? $this->addInstallLockError();
    }

    /**
     * Names of the install locks this process holds.
     *
     * @var array<string, bool>
     */
    protected static array $install_locks_held = [];

    /**
     * Run an operation while holding this Bible's install lock.
     *
     * install() and uninstall() take the lock themselves.  Use this around a larger operation
     * that must not be interleaved with another request's, such as an update (uninstall, then
     * install) or an import (install, then insert the verses).  Nested calls for the same Bible
     * run under the lock already held.
     *
     * The operation must save the installed flag itself: once the lock is released, the next
     * install or uninstall acts on what the database says.  For the same reason, the flags are
     * re-read from the database once the lock is held - this model may have been loaded before
     * another request changed them - and the operation is not run, returning FALSE, if another
     * request has since deleted or renamed the Bible.
     *
     * A MySQL named lock (GET_LOCK) rather than a cache lock: it needs no cache table or lock
     * store, every web host sharing the database sees it, and it has no expiry for a long
     * install to outlive - MySQL holds it until it is released or the connection closes, so
     * a killed install can't leave it behind either.  Other database drivers are not supported
     * for installation and run unlocked.
     *
     * @param callable(): bool $operation
     * @return bool|null the operation's result, or NULL if the lock is already held elsewhere
     */
    public function runWithInstallLock(callable $operation): ?bool
    {
        $Connection = DB::connection($this->verses()->getConnectionName());
        $name = $this->getInstallLockName();

        $locked = function() use ($operation): bool {
            // Otherwise a save would update no rows, and an install leave a verses table
            // belonging to no Bible - or to one re-created with the same module
            if($this->wasDeletedElsewhere()) {
                $this->addError($this->name . ' no longer exists', 4);
                return FALSE;
            }

            $this->refreshInstallFlags();

            // The lock is named after the module this model was loaded with: under a newer name,
            // the Bible is guarded by a different lock, and this model would act on the old table
            if($this->wasRenamedElsewhere()) {
                $this->addError($this->name . ' has been renamed since it was loaded; reload it and try again', 4);
                return FALSE;
            }

            return $operation();
        };

        if(isset(static::$install_locks_held[$name]) || !in_array($Connection->getDriverName(), ['mysql', 'mariadb'], TRUE)) {
            return $locked();
        }

        if((int) $Connection->selectOne('SELECT GET_LOCK(?, 0) AS got', [$name])->got !== 1) {
            return NULL;
        }

        static::$install_locks_held[$name] = TRUE;

        try {
            return $locked();
        }
        finally {
            unset(static::$install_locks_held[$name]);
            $Connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
    }

    /**
     * Run an operation while holding the install locks of both this Bible's module and another
     * module name: for renaming the Bible from one to the other.
     *
     * The verses table is named after the module, so an installed Bible must not be renamed.
     * Checking that before taking the locks is only a snapshot: an install could start between
     * the check and the save, and the rename would orphan its table.  Under the old name's lock
     * no install or uninstall can run, and the installed flag is re-read, so the operation can
     * check it again; under the new name's lock nothing else can import a Bible with that name.
     * When the names match, this is runWithInstallLock().
     *
     * @param callable(): bool $operation
     * @return bool|null the operation's result, or NULL if either lock is already held elsewhere
     */
    public function runWithRenameLock(string $other_module, callable $operation): ?bool
    {
        $Other = new static();
        $Other->module = $other_module; // Normalized as the module will be saved

        if((string) $Other->module === (string) $this->module) {
            return $this->runWithInstallLock($operation);
        }

        $result = NULL;

        $other_locked = $Other->runWithInstallLock(function() use ($operation, &$result): bool {
            $result = $this->runWithInstallLock($operation);
            return (bool) $result;
        });

        return ($other_locked === NULL) ? NULL : $result;
    }

    /**
     * Report that another request is installing or uninstalling this Bible.
     *
     * @return bool always FALSE
     */
    public function addInstallLockError(): bool
    {
        $this->addError($this->name . ' is already being installed or uninstalled', 4);
        return FALSE;
    }

    /**
     * Re-read the fields that install() and uninstall() change, keeping any unsaved changes.
     *
     * The originals are updated too, or save() would compare against the stale values and skip
     * a field it needs to write.
     */
    protected function refreshInstallFlags(): void
    {
        if(!$this->exists) {
            return;
        }

        $fields = ['installed', 'enabled', 'installed_at', 'module_updated_at', 'needs_update'];
        $row = DB::connection($this->getConnectionName())
            ->table($this->getTable())
            ->where($this->getKeyName(), $this->getKey())
            ->first($fields);

        foreach((array) $row as $field => $value) {
            if(!$this->isDirty($field)) {
                $this->attributes[$field] = $value;
                $this->syncOriginalAttribute($field);
            }
        }
    }

    /**
     * Whether another request has changed this Bible's module since this model was loaded.
     *
     * Compared exactly, not case-insensitively: the lock name is derived from it as written.
     */
    protected function wasRenamedElsewhere(): bool
    {
        if(!$this->exists) {
            return FALSE;
        }

        $module = static::whereKey($this->getKey())->value('module');

        return $module !== NULL && (string) $module !== (string) $this->getOriginal('module');
    }

    /**
     * Whether another request has deleted this Bible since this model was loaded.
     *
     * Only meaningful while holding the install lock.
     */
    protected function wasDeletedElsewhere(): bool
    {
        return $this->exists && !static::whereKey($this->getKey())->exists();
    }

    /**
     * Uninstall the Bible, dropping its verses table.
     *
     * Holds the install lock throughout, so an install can't build a new table between the
     * flags being cleared and the old table being dropped, only to have it dropped too.
     *
     * The flags are cleared and saved BEFORE the table is dropped.  Requests read the enabled
     * and installed flags to decide which verses tables to query, so dropping first leaves a
     * window where a concurrent request sees an enabled, installed Bible with no table and
     * fails with a 500.
     *
     * @return bool whether the Bible is now uninstalled
     */
    public function uninstall(): bool
    {
        $uninstalled = $this->runWithInstallLock(function(): bool {
            if(!$this->installed) {
                $this->addError('Already uninstalled', 1);
                return TRUE;
            }

            $original = $this->only(['installed', 'enabled', 'installed_at', 'module_updated_at']);
            $this->installed = 0;
            $this->enabled = 0;
            $this->installed_at = NULL;
            $this->module_updated_at = NULL;
            $this->save();

            try {
                $this->verses()->uninstall();
            }
            catch (\Throwable $e) {
                $this->forceFill($original)->save();
                throw $e;
            }

            return TRUE;
        });

        return $uninstalled ?? $this->addInstallLockError();
    }

    public function export($overwrite = FALSE, $path = null) 
    {
        $path = $path ?: $this->getModuleFilePath();

        if(!$overwrite && is_file($path)) {
            $this->addError('Cannot export, file already exists', 4);
            return FALSE;
        }

        if(is_file($path) && !is_writable($path)) {
            return $this->addError('Cannot write file: ' . $this->getModuleFilePathShort() . ' as user ' . exec('whoami'), 4);
        }

        // export() is the single source that stamps the current app version onto the module.
        // This value is written into the .zip's info.json and persists into the DB when the
        // module is later installed; it is never overwritten elsewhere. See needsUpdate().
        $this->module_version = config('app.version');
        $this->needs_update   = 0;

        $export_fields = static::getExportFields();
        $mode = ($overwrite) ? ZipArchive::OVERWRITE : ZipArchive::CREATE;
        $info = Arr::except($this->attributes, $this->do_not_export);
        $del  = static::getExportDelimiter();
        $info['delimiter'] = $del; // Store this in case we change it in the future
        $info['fields'] = $export_fields;
        $info = json_encode($info);
        $ini_memory_limit = ini_get('memory_limit');
        ini_set('memory_limit', 536870912);

        $data = $this->verses()->exportData();
        $eol  = PHP_EOL; //'\n';

        if(!$data) {
            return $this->addError('No Data');
        }

        // Add headers - # makes it a comment
        $data_str = '';
        $data_str .= "# Bible SuperSearch Module for '{$this->name}'  (Module:{$this->module})" . $eol;
        $data_str .= '#' . $eol;
        $data_str .= '# For use with Bible SuperSearch >= 4.0' . $eol;
        $data_str .= '#' . $eol;
        $data_str .= '# http://www.BibleSuperSearch.com' . $eol;
        $data_str .= '#' . $eol;
        $data_str .= '# Separator: ' . $del . $eol;
        $data_str .= '# Columns: ' . implode($del, $export_fields) . $eol;
        $data_str .= '#' . $eol;

        // Collect the rows and join once. Appending to $data_str in the loop reallocates a
        // string that grows to several MB over 31k iterations.
        $data_rows = [];

        foreach($data as $key => $row) {
            $rd = array();
            //$row['text'] = trim($row['text']);

            foreach($export_fields as $field) {
                $rd[] = empty($row[$field]) ? NULL : trim($row[$field]);
            }

            $data_rows[] = implode($del, $rd);
        }

        $data_str .= implode($eol, $data_rows) . $eol;
        unset($data_rows);

        $Zip = new ZipArchive();
        $res = $Zip->open($path, $mode);

        if($res === TRUE) {
            $Zip->addFromString('verses.txt', $data_str);
            $Zip->addFromString('info.json', $info);
            $Zip->close();
        }

        if($res !== TRUE) {
            $this->addError('Could not open ZIP file ' . $res);
        }

        $this->installed_at = date('Y-m-d H:i:s');
        $this->save();
        return ($res === TRUE);
    }

    protected function _getExportInfo() 
    {
        $info = Arr::except($this->attributes, $this->do_not_export);
        $info['delimiter'] = static::getExportDelimiter(); // Store this in case we change it in the future
        $info['fields']    = static::getExportFields();
        $info = json_encode($info);
        return $info;
    }

    public function getInfo() 
    {
        return Arr::except($this->attributes, $this->do_not_export);
    }

    public function getMeta() 
    {
        $exclude = array_merge($this->do_not_export, $this->do_not_meta);
        return Arr::except($this->attributes, $exclude);
    }

    public function isDownloadable() 
    {
        if($this->restrict || !$this->copyright_id) {
            return FALSE;
        }

        if(!$this->copyrightInfo || !$this->copyrightInfo->download) {
            return FALSE;
        }

        return TRUE;
    }

    public function getCopyrightSubject(): string
    {
        return 'Bible';
    }

    public function copyrightInfo() 
    {
        return $this->hasOne('App\Models\Copyright', 'id', 'copyright_id');
    }

    public function updateMetaInfo($create_if_needed = FALSE) 
    {
        $path = $this->getModuleFilePath();

        if(!$create_if_needed && !is_file($path)) {
            return $this->addError('Cannot update info, file does not exist', 4);
        }

        if($create_if_needed && !is_file($path)) {
            $this->export();
        }

        if(!is_writable($path)) {
            return $this->addError('Cannot write file: ' . $this->getModuleFilePathShort() . ' as user ' . exec('whoami'), 4);
        }

        $info = $this->_getExportInfo();
        $Zip  = new ZipArchive();
        $res  = $Zip->open($path);

        if($res === TRUE) {
            $info_old = $Zip->getFromName('info.json');

            if($info_old != $info) {
                $Zip->addFromString('info.json', $info);
            }
            else {
                $this->addError('no changed needed');
            }

            $Zip->close();
        }

        if ($res === TRUE) {
            $this->installed_at = date('Y-m-d H:i:s');
            $this->needs_update = 0;
            $this->save();
        }

        return ($res === TRUE);
    }

    public function revertMetaInfo()
    {
        $path = $this->getModuleFilePath();

        if(!is_file($path)) {
            return $this->addError('Cannot revert info, file does not exist', 4);
        }

        if(!is_readable($path)) {
            return $this->addError('Cannot read file: ' . $this->getModuleFilePathShort() . ' as user ' . exec('whoami'), 4);
        }

        $Zip  = new ZipArchive();
        $res  = $Zip->open($path);

        if($res === TRUE) {
            $json  = $Zip->getFromName('info.json');
            $attr  = json_decode($json, TRUE);

            // Reverting metadata must not revert provenance: an uploaded unofficial
            // archive declaring "official": true would otherwise be promoted here, and
            // migrateModuleFile() would then move it into bibles/modules.
            $attr = static::stripFileProvenanceAttributes($attr);

            $this->fill($attr);
            $this->save();
            $Zip->close();
        }

        return ($res === TRUE);
    }

    public function migrateModuleFile($dry_run = FALSE) 
    {
        // These paths are built from the stored module name and drive unlink()
        // and rename(). Refuse to act on a record whose module name would not
        // pass validation rather than trusting whatever is in the column.
        if(!static::validateModule($this->module)) {
            return FALSE;
        }

        $path_of = static::getModulePath();
        $path_un = static::getUnofficialModulePath();

        $path_correct = ($this->official) ? $path_of : $path_un;
        $path_wrong   = ($this->official) ? $path_un : $path_of;

        $file_path_correct = $path_correct . $this->getModuleFileName();
        $file_path_wrong   = $path_wrong   . $this->getModuleFileName();

        if(is_file($file_path_correct) && !is_file($file_path_wrong)) {
            $this->migrate_code = 0; // no changes
            return TRUE;
        }
        elseif(is_file($file_path_correct) && is_file($file_path_wrong)) {
            $this->migrate_code = 1;// deleted unneeded file

            if(!$dry_run) {
                return unlink($file_path_wrong);
            }

            return TRUE;
        }
        elseif(!is_file($file_path_correct) && is_file($file_path_wrong)) {
            $this->migrate_code = 2; // moved file

            if(!$dry_run) {
                return rename($file_path_wrong, $file_path_correct);
            }

            return TRUE;
        }
        elseif(!is_file($file_path_correct) && !is_file($file_path_wrong)) {
            $this->migrate_code = 3; // no module files
            return TRUE;
        }
    }

    public function deleteModuleFile($include_official = FALSE) 
    {
        if(!static::validateModule($this->module)) {
            return FALSE;
        }

        $path_of = static::getModulePath();
        $path_un = static::getUnofficialModulePath();

        $file_path_of = $path_of . $this->getModuleFileName();
        $file_path_un = $path_un . $this->getModuleFileName();

        if($include_official && is_file($file_path_of)) {
            unlink($file_path_of);
        }        

        if(is_file($file_path_un)) {
            unlink($file_path_un);
        }
    }

    /**
     * Settings kept for this Bible in volumes_attr (its default Strong's dictionary) go with
     * it, however it is deleted - the admin page, the uninstall command, an import - so a new
     * Bible later given the same module does not inherit them.  A query builder delete fires
     * no model event: such callers clean up for themselves (TestCleanup::removeBible()).
     */
    protected static function booted(): void
    {
        static::deleted(fn(Bible $Bible) => VolumeAttr::unsetAll(VolumeAttr::TYPE_BIBLE, (string) $Bible->module));
    }

    public function deleteRenderedFiles() 
    {
        $Renderings = \App\Models\Rendering::where('module', $this->module)->get();

        foreach($Renderings as $R) {
            $R->deleteRenderedFile();
            $R->delete();
        }
    }

    public function getModuleFilePath($short = FALSE) 
    {
        $path = ($this->official) ? static::getModulePath($short) : static::getUnofficialModulePath($short);
        return $path . $this->getModuleFileName();
    }

    public function getModuleFilePathShort() 
    {
        return $this->getModulePath(TRUE);
    }

    public function getModuleFileName() 
    {
        return $this->module . '.zip';
    }

    public function hasModuleFile() 
    {
        return is_file($this->getModuleFilePath());
    }

    public static function getExportFields()
    {
        // Warning: Add new items to the end, do not change the order or existing modules will break
        return array('book', 'chapter', 'verse', 'text', 'italics', 'strongs');
    }

    public static function getExportDelimiter() 
    {
        return '|';
    }

    public static function findByModule($module, $fail = FALSE) 
    {
        if ($fail) {
            return Bible::where('module', $module)->firstOrFail();
        }
        else {
            return Bible::where('module', $module)->first();
        }
    }

    public static function isEnabled($module) 
    {
        $Bible = static::findByModule($module);
        return ($Bible && $Bible->enabled);
    }

    public static function getModulePath($short = FALSE) 
    {
        return static::_getModulePathBase($short) . 'modules/';
    }

    public static function getModulePathShort() 
    {
        return static::_getModulePathBase(TRUE) . 'modules/';
    }

    public static function getUnofficialModulePath($short = FALSE) 
    {
        return static::_getModulePathBase($short) . 'unofficial/';
    }

    public static function getUnofficialModulePathShort() 
    {
        return static::_getModulePathBase(TRUE) . 'unofficial/';
    }

    protected static function _getModulePathBase($short = FALSE) 
    {
        return $short ? 'bibles/' : dirname(__FILE__) . '/../../bibles/';
    }

    public static function createFromModuleFile($module) 
    {
        if(!static::validateModule($module)) {
            return FALSE;
        }

        $Bible = static::findByModule($module);
        $Zip   = static::openModuleFileByModule($module);

        if($Bible) {
            return FALSE;
        }

        if($Zip === TRUE) {
            throw new \Exception('Could not open zip file for ' . $module);
        }

        if($Zip) {
            $json  = $Zip->getFromName('info.json');
            $attr  = json_decode($json, TRUE);

            if (!is_array($attr)) {
                $Zip->close();
                return FALSE;
            }

            if (empty($attr['module_version'])) {
                $attr['module_version'] = config('app.version');
            }

            // `official` is trusted from the filesystem, never from info.json:
            // only a server-side provisioning step can place a file in the
            // official module directory, whereas anyone able to upload can put
            // "official": true in an archive.
            $attr['module']   = $module;
            $attr['official'] = static::moduleFileIsOfficial($module) ? 1 : 0;

            $Bible = static::create($attr);
            $Zip->close();
            return $Bible;
        }

        return FALSE;
    }

    /**
     * Strip the attributes that must never be taken from an archive's info.json.
     *
     * `official` decides which directory the module file belongs in, and `module` is the
     * identity the file paths are built from. Anyone able to upload an archive can put
     * "official": true (or a different module name) inside it, so both are owned by the
     * server: `official` follows the directory the file is actually in, and `module` is
     * the name the caller looked the record up by.
     *
     * Applied by every path that fills a model from info.json -- createFromModuleFile()
     * sets them explicitly, updateFromModuleFile() and revertMetaInfo() drop them and keep
     * what the record already holds.
     *
     * @param  array  $attr
     * @return array
     */
    protected static function stripFileProvenanceAttributes($attr)
    {
        if(!is_array($attr)) {
            return [];
        }

        unset($attr['official'], $attr['module']);

        return $attr;
    }

    public static function updateFromModuleFile($module, $fields = [])
    {
        if(!$module) {
            return FALSE;
        }

        $Bible = static::findByModule($module);
        $Zip   = static::openModuleFileByModule($module);

        if(!$Bible) {
            return static::createFromModuleFile($module);
        }

        if($Zip) {
            $json  = $Zip->getFromName('info.json');
            $attr  = json_decode($json, TRUE);

            if(is_array($fields) && !empty($fields)) {
                $attr = Arr::only($attr, $fields);
            }

            $attr = static::stripFileProvenanceAttributes($attr);

            $Bible->fill($attr);
            $Bible->save();
            $Zip->close();
            return $Bible;
        }

        return FALSE;
    }

    public static function getListOfModuleFiles() 
    {
        $dirs = [];

        $dirs[] = static::getModulePath();
        $dirs[] = static::getUnofficialModulePath();
        $list = array();

        foreach($dirs as $dir) {
            if(is_dir($dir)) {
                $list_raw = scandir($dir);

                foreach($list_raw as $item) {
                    if($item == '.' || $item == '..' || $item == 'readme.txt') {
                        continue;
                    }

                    if(!preg_match('/\.(zip)$/i', $item)) {
                        continue;
                    }

                    $list[] = $item;
                }
            }
        }

        return $list;
    }

    /**
     * Scans the module directory
     * Adds Bible records for Bibles *not existing* in database
     * Does NOT overwrite existing module data
     * 
     * In the case of a module conflict between a new, official module and pre-existing unofficial module,
     * the new module will be ignored.  If the pre-existing module is ever deleted, the official module
     * will appear in it's place.
     */
    public static function populateBibleTable() 
    {
        $list = static::getListOfModuleFiles();

        foreach($list as $file) {
            $module = substr($file, 0, strlen($file) - 4);
            $Bible  = static::createFromModuleFile($module);
        }
    }

    public static function updateNeedsUpdate()
    {
        $Bibles = static::all();
        
        foreach($Bibles as $Bible) {
            $Bible->needsUpdate();
        }
    }

    /**
     * NOTE: This method not currently used.
     * IF it is ever used, will need to ensure that the same logic 
     * for module confilct is used as for self::populateBibleTable above
     * 
     */ 
    public static function updateBibleTable($fields = []) 
    {
        $list = static::getListOfModuleFiles();

        foreach($list as $file) {
            $module = substr($file, 0, strlen($file) - 4);
            $Bible  = static::updateFromModuleFile($module, $fields);
        }
    }

    /**
     * Is this module's archive stored in the official module directory?
     *
     * The official directory is only writable by server-side provisioning, so
     * its contents are trusted; the unofficial directory receives HTTP uploads.
     *
     * @param  string  $module
     * @return bool
     */
    public static function moduleFileIsOfficial($module) 
    {
        if(!static::validateModule($module)) {
            return FALSE;
        }

        return is_file(static::getModulePath() . $module . '.zip');
    }

    public static function openModuleFileByModule($module) 
    {
        $Bible = static::findByModule($module);

        if($Bible) {
            $Zip = $Bible->openModuleFile();
            return $Zip ?: TRUE;
        }

        $file_of  = static::getModulePath() . $module . '.zip';
        $file_un  = static::getUnofficialModulePath() . $module . '.zip';

        $Zip = new ZipArchive();

        if($Zip->open($file_of) === TRUE) {
            return $Zip;
        }

        if($Zip->open($file_un) === TRUE) {
            return $Zip;
        }

        return TRUE;
    }

    // Stub method to check if a module has files in both the official and unofficial directory
    public static function isModuleConflicted($module) 
    {
        $Bible = static::findByModule($module);

        $file_of  = static::getModulePath() . $module . '.zip';
        $file_un  = static::getUnofficialModulePath() . $module . '.zip';

        $Zip_Of = new ZipArchive();
        $Zip_Un = new ZipArchive();

        $has_official = $has_unofficial = $official_at_fault = FALSE;

        if($Zip_Of->open($file_of) === TRUE) {
           $has_official = TRUE;
        }

        if($Zip_Un->open($file_un) === TRUE) {
            $has_unofficial = TRUE;
        }

        if(!$has_official || !$has_unofficial) {
            return FALSE; // no conflict
        }

        if($Bible && !$Bible->official) {
            // In this case, the UNOFFICIAL module prevails
            // todo: flag Bible as conflicted
            $official_at_fault = TRUE;
        }

        if($Bible && $Bible->official) {
            // In this case, the official module prevails
            // todo: do something?
        }

        if(!$Bible) {
            // In this case, the official module prevails
            // todo: do something?
        }

        return TRUE;
    }

    public function openModuleFile() 
    {
        $Zip  = new ZipArchive();
        $path = $this->getModuleFilePath();

        if($Zip->open($path) === TRUE) {
            return $Zip;
        }

        return FALSE;
    }

    /**
     * Determine the class name for the Verses model for the given module
     * @param string $module
     * @return string $class_name;
     */
    public static function getVerseClassNameByModule($module) 
    {
        if(!static::validateModule($module)) {
            return FALSE;
        }

        $model_class = studly_case($module);
        $namespace = __NAMESPACE__ . '\Verses';

        if(\App\Helpers::isReservedPhpWord($model_class)) {
            return FALSE;
        }

        $class_name = $namespace . '\\' . $model_class;

        if (!class_exists($class_name)) {
            $table = StandardVerses::getTableByModule($module);
            $perm_file = (func_num_args() >= 2) ? func_get_arg(1) : FALSE;

            // Defense in depth: never materialize a class definition built from
            // anything that is not a strict identifier / table name, regardless of
            // upstream validation. This guarantees the generated source is safe
            // even if a future caller reaches this method without validateModule().
            if(!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $model_class) || !preg_match('/^[a-z][a-z0-9_]*$/', $table)) {
                return FALSE;
            }

            $code = '
                namespace ' . $namespace . ';
                class ' . $model_class . ' extends VerseStandard {
                    protected $hasClass = FALSE;
                    protected $table = \'' . $table . '\';
                }
            ';

            if($perm_file && is_writable(dirname(__FILE__) . '/Verses')) {
                // Create permanent class file and include it
                $filepath = dirname(__FILE__) . '/Verses/' . $model_class . '.php';

                // A truncated class file is a parse error on the include below, and this
                // one is permanent: it would fatal every later request until somebody
                // deleted it by hand. Fail the write instead, removing the partial file.
                static::putFileContentsOrFail($filepath, '<?php ' . $code, 'verse model class');

                include($filepath);
            }
            else if(is_writable(sys_get_temp_dir())) {
                // Create temp class file, include it, then delete it
                $tempfile = tempnam(sys_get_temp_dir(), $model_class . '.php');

                static::putFileContentsOrFail($tempfile, '<?php ' . $code, 'verse model class');

                include($tempfile);
                unlink($tempfile);
            }
            else {
                // Intentionally no dynamic-code execution fallback here. If no
                // writable location is available to materialize the class, fail loudly.
                throw new \RuntimeException(sprintf(
                    'Unable to generate verse model class "%s": no writable directory available (checked: %s, %s)',
                    $model_class,
                    dirname(__FILE__) . '/Verses',
                    sys_get_temp_dir()
                ));
            }
        }

        return $class_name;
    }

    public static function validateModule($module) 
    {
        // Callers pass request input straight in, and module[]=kjv arrives as an array.
        // empty() does not reject a non-empty array, so preg_match() below used to raise
        // a TypeError and surface as a 500 instead of the intended invalid-module answer.
        if(!is_string($module)) {
            static::$module_invalid_reason = 'Module name is empty';
            return FALSE;
        }

        if(empty($module)) {
            static::$module_invalid_reason = 'Module name is empty';
            return FALSE;
        }

        if(preg_match('/[^a-z_0-9]/', $module)) {
            static::$module_invalid_reason = 'Module name contains invalid characters';
            return FALSE;
        }        

        if(!preg_match('/^[a-z]{2}/', $module)) {
            static::$module_invalid_reason = 'Module name must start with at least two letters';
            return FALSE;
        }

        // A module name is used to generate a PHP class, so it must not be a
        // reserved word: 'class For extends VerseStandard' is a fatal parse
        // error that would break every request for the affected Bible.
        if(\App\Helpers::isReservedPhpWord($module)) {
            static::$module_invalid_reason = 'Module name is a reserved word';
            return FALSE;
        }

        return TRUE;
    }

    /**
     * Determine the class name for the Verses model for the current Bible instance
     * @return string $class_name;
     */
    public function getVerseClassName() 
    {
        return self::getVerseClassNameByModule($this->module);
    }

    /**
     * Enabled mutator
     * @param string $value
     */
    public function setEnabledAttribute($value) 
    {
        $this->attributes['enabled'] = ($this->installed) ? $value : 0;
    }

    /**
     * Enable the Bible, if it is installed.
     *
     * Under the install lock, with the installed flag re-read: a model loaded before another
     * request uninstalled the Bible would otherwise save it enabled with no verses table.
     *
     * @return bool whether the Bible is now enabled
     */
    public function enable(): bool
    {
        $enabled = $this->runWithInstallLock(function(): bool {
            if(!$this->installed) {
                $this->addError('Cannot enable, Bible is not installed.', 4);
                return FALSE;
            }

            $this->enabled = 1;
            $this->save();

            return TRUE;
        });

        return $enabled ?? $this->addInstallLockError();
    }

    /**
     * Disable the Bible, under the install lock as for enable().
     *
     * @return bool whether the Bible is now disabled
     */
    public function disable(): bool
    {
        $disabled = $this->runWithInstallLock(function(): bool {
            $this->enabled = 0;
            $this->save();

            return TRUE;
        });

        return $disabled ?? $this->addInstallLockError();
    }

    /**
     * Description accessor / mutator - imported module HTML, sanitized on the way in and out.
     *
     * sanitizeEditorHtml(), because this column is administrator-editable as well as
     * imported: narrowing it to what the API emits would strip an image or a rule out of the
     * stored description on the next save. Engine::actionBibles() purifies again on the way
     * out, so the API still answers within SANITIZE_HTML_ALLOWED.
     *
     * A NULL stays NULL: the column is nullable and the API reports an absent description as
     * null, not as an empty string.
     */
    protected function description(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => Helpers::sanitizeEditorHtml($value),
            set: fn (?string $value) => Helpers::sanitizeEditorHtml($value),
        );
    }

    /**
     * Copyright statement accessor / mutator.
     *
     * On the editor allowlist for the same reason as description().
     *
     * The '?? ' is what keeps that so now that Helpers::sanitizeEditorHtml() answers NULL.
     *
     * Unlike description(), an absent value is normalised to '' rather than kept as NULL -
     * the column has one representation of "unset", which is what the setCopyrightStatement-
     * Attribute() mutator this replaced was for. Nothing downstream can tell the two apart
     * anyway: getCopyrightStatement() treats both as absent and falls through to the
     * copyright record, so the API never reports this column directly.
     */
    protected function copyrightStatement(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => Helpers::sanitizeEditorHtml($value) ?? '',
            set: fn (?string $value) => Helpers::sanitizeEditorHtml($value) ?? '',
        );
    }

    /**
     * Module mutator
     * @param string $value
     */
    public function setModuleAttribute($value) 
    {
        // $matched = preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/', $value, $matches);
        $value = strtolower($value);
        $this->attributes['module'] = $value;
        // self::where('1','1')->get();
    }

    public function needsUpdate()
    {
        if (!$this->installed || !$this->hasModuleFile()) {
            return FALSE;
        }

        // Cheap gate: filemtime is near-free, opening every module zip on each admin list load
        // is not.  A git pull bumps the mtime of the files it changes, so skip the zip only when
        // the module file is strictly older than the last install/update.
        $install_ts = $this->installed_at ? strtotime($this->installed_at) : FALSE;
        $file_ts    = filemtime($this->getModuleFilePath());

        if ($install_ts && $file_ts && $file_ts < $install_ts) {
            return (bool) $this->needs_update;
        }

        // Module file has changed on disk since install.  Compare the installed module_version
        // (DB) against the version now on disk (the zip's info.json).  An update is available
        // when the on-disk version is newer.
        $Zip = $this->openModuleFile();

        if (!$Zip) {
            return (bool) $this->needs_update;
        }

        $json = $Zip->getFromName('info.json');
        $Zip->close();
        $meta = json_decode($json, TRUE);

        // A readable zip with a missing or corrupt info.json tells us nothing about the on-disk
        // version, so keep the persisted flag rather than clobbering a real needs_update.
        if (!is_array($meta)) {
            return (bool) $this->needs_update;
        }

        $module_version = is_array($meta) ? ($meta['module_version'] ?? '0') : NULL;

        if($module_version == '0' && $this->needs_update == 1) {
            return true;  // We assume it needs an update if the ZIP module version is 0 and the DB says it needs an update
        }

        $needs = ($module_version && version_compare($this->module_version ?? '0', $module_version) < 0);

        if ((int) $this->needs_update !== (int) $needs) {
            $this->needs_update = $needs ? 1 : 0;
            $this->save();
        }

        return $needs;
    }

    public function getRandomReference($random_mode) 
    {
        return $this->verses()->getRandomReference($random_mode);
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array
     */
    public function attributes() 
    {
        return [
            'copyright_id' => 'copyright',
        ];
    }

    /**
     * Gets the count of chapters in each book, and verses in each chapter
     * 
     * @return array
     */
    public function getChapterVerseCount($verbose = FALSE)
    {
        return $this->verses()->getChapterVerseCount($verbose);
    }

    /**
     * Returns the compressed book list for this Bible.
     * Generates and persists to DB on first call; returns cached value thereafter.
     */
    public function getBookList(): string
    {
        if ($this->book_list !== null) {
            return $this->book_list;
        }

        if(!$this->installed || !$this->id) {
            return ''; // Not saved or installed, so no verses, so empty book list
        }

        // This model may have been loaded just before a concurrent uninstall dropped the table.
        // Answer empty, and do not cache it, rather than fail the whole request.
        if(!\Illuminate\Support\Facades\Schema::hasTable($this->verses()->getTable())) {
            return '';
        }

        $books = $this->verses()->getDistinctBooks();
        $bookList = static::encodeBookList($books);

        static::where('id', $this->id)->update(['book_list' => $bookList]);
        
        $this->book_list = $bookList;

        return $bookList;
    }

    /**
     * Converts a sorted integer array of book IDs (1-66) to a compact string.
     * Shorthands: 'ot' = books 1-39, 'nt' = books 40-66, 'entire' = all 66 books.
     */
    public static function encodeBookList(array $books): string
    {
        $otBooks = array_values(array_filter($books, fn($b) => $b <= 39));
        $ntBooks = array_values(array_filter($books, fn($b) => $b >= 40));

        $hasFullOT = $otBooks === range(1, 39);
        $hasFullNT = $ntBooks === range(40, 66);

        if ($hasFullOT && $hasFullNT) {
            return 'entire';
        }

        $parts = [];

        if ($hasFullOT) {
            $parts[] = 'ot';
        } else {
            array_push($parts, ...$otBooks);
        }

        if ($hasFullNT) {
            $parts[] = 'nt';
        } else {
            array_push($parts, ...$ntBooks);
        }

        return implode(',', $parts);
    }

    /**
     * Converts a compact book list string back into a sorted, unique integer array of book IDs.
     * Inverse of encodeBookList(). Shorthands: 'ot' => 1-39, 'nt' => 40-66, 'entire' => 1-66.
     *
     * @return array<int>
     */
    public static function decodeBookList(string $bookList): array
    {
        if ($bookList === '') {
            return [];
        }

        $books = [];

        foreach (explode(',', $bookList) as $token) {
            $token = trim($token);

            switch ($token) {
                case 'entire':
                    array_push($books, ...range(1, 66));
                    break 2;
                case 'ot':
                    array_push($books, ...range(1, 39));
                    break;
                case 'nt':
                    array_push($books, ...range(40, 66));
                    break;
                case '':
                    break;
                default:
                    $book = (int) $token;
                    
                    if( $book >= 1 && $book <= 66) {
                        $books[] = $book;
                    }                
            }
        }

        $books = array_values(array_unique($books));
        sort($books);

        return $books;
    }

    /**
     * Merges multiple book list strings into a single sorted, unique integer array of book IDs.
     * Per BSS-266: a merge containing 'entire', or both 'ot' and 'nt', yields all 66 books.
     *
     * @param array<string> $bookLists
     * @return array<int>
     */
    public static function mergeBookLists(array $bookLists): array
    {
        $set = [];

        foreach ($bookLists as $bookList) {
            foreach (static::decodeBookList((string) $bookList) as $book) {
                $set[$book] = true;
            }
        }

        $books = array_keys($set);
        sort($books);

        return $books;
    }
}
