<?php

/*
 * Allows import of Bibles in the 'Bible SuperSearch' format from 3rd party sources
 */

namespace App\Importers;
use App\Models\Bible;
use ZipArchive;
use \DB; //Todo - something is wrong with namespaces here, shouldn't this be automatically avaliable??
use Illuminate\Http\UploadedFile;

class BibleSuperSearch extends ImporterAbstract 
{
    // protected $required = ['module', 'lang', 'lang_short']; // Array of required fields

    protected $italics_st   = '[';
    protected $italics_en   = ']';
    protected $redletter_st = NULL;
    protected $redletter_en = NULL;
    protected $strongs_st   = NULL;
    protected $strongs_en   = NULL;
    protected $paragraph    = '¶ ';
    protected $path_short   = 'unofficial';

    /**
     * Bible SuperSearch modules are not transient uploads, so they stay in the module
     * directory rather than moving into an uploads subdirectory.
     *
     * Unlike every other importer, this one never reads $this->file: import() installs
     * the archive through Bible::createFromModuleFile() and Bible::install(), and
     * Bible::openModuleFileByModule() looks for it at bibles/unofficial/{module}.zip
     * and nowhere else. VerseStandard::install() opens it again on every reinstall, so
     * the file has to remain there for as long as the Bible does -- which also puts it
     * out of reach of bibles:prune-imports, as an installed module archive must be.
     *
     * @var string
     */
    protected $upload_dir_short = '';

    protected $file_extensions = ['.zip'];
    protected $source = ""; // Where did you get this Bible?

    // Completely replaces parent 
    public function import() 
    {
        // No memory_limit of its own: ImportManager raises it for every importer, and a lower
        // one set here cut that back, starving the verse load of a large Bible

        $Bible = Bible::createFromModuleFile($this->module);

        if(!$Bible) {
            $Bible = $this->_getBible($this->module);
        }

        $imported = $Bible->runWithInstallLock(function() use ($Bible): bool {
            if($this->insert_into_bible_table) {
                // Do nothing special here - Bible SuperSearch files are always imported into the bible table
            }

            // An installed Bible keeps its verses until the new ones are in: reinstall() builds
            // them under another name and swaps them in, so a bad archive leaves it as it was,
            // rather than uninstalled with nothing to put back
            if($this->_existing && $Bible->installed) {
                if(!$Bible->verses()->reinstall()) {
                    $Bible->addError('Could not load the new module file, so the current verses were left in place', 4);
                    return FALSE;
                }

                // As install() would
                $Bible->installed_at = date('Y-m-d H:i:s');
                $Bible->module_updated_at = NULL;
                $Bible->needs_update = 0;
                $Bible->save();
            }
            elseif(!$Bible->install()) {
                return FALSE;
            }

            if($this->enable) {
                $Bible->enable();
            }

            return TRUE;
        });

        if($imported === NULL) {
            $Bible->addInstallLockError();
        }

        return $imported ?: $this->addErrors($Bible->getErrors(), 4);
    }

    protected function _importHelper(Bible &$Bible): bool 
    { 
        return TRUE; 
    } 

    public function checkUploadedFile(UploadedFile $File): bool  
    {
        $zipfile    = $File->getPathname();
        $file       = static::sanitizeFileName( $File->getClientOriginalName() );
        $Zip        = new ZipArchive();

        if($Zip->open($zipfile) === TRUE) {
            try {
                $json  = $Zip->getFromName('info.json');

                if(!$json) {
                    return $this->addError('Could not open file info.json inside of Zip file.<br />Is this a valid Bible SuperSearch file?');
                }

                $attr  = json_decode($json, TRUE);
                $this->bible_attributes = $attr;

                // Todo: figure out how to handle collision of module names in files of the Bible SuperSearch format
                // For now, bailing if the module already exists.
                $Bible = Bible::findByModule($attr['module']);

                if($Bible) {
                    return $this->addError('Cannot add Bible module \'' . $attr['module'] . '\', because it already exists.  <br />Please refresh your Bible list to find it.');
                }
                
                // An uploaded archive does not get to nominate its own storage
                // directory. Official modules are provisioned server-side into
                // bibles/modules; anything arriving over HTTP is unofficial.
                unset($this->bible_attributes['official']);
            }
            catch(\Exception $e) {
                return $this->addError('Could not read zip file: ' . $file);
            }
        }
        else {
            return $this->addError('Unable to open .zip file: ' . $file, 4);
        }

        return TRUE;
    }
}
