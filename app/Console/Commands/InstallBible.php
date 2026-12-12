<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Bible;

class InstallBible extends BibleAbstract
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'bible:install {--module=} {--all} {--enable} {--list} {--testing}';
    protected $append_signature = false;
    protected $force_enable = false;

    /**
     * The console command description.
     */
    protected $description = 'Install a Bible Module';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle() 
    {
        if($this->option('list')) {
            return $this->_listBibles();
        }
        
        if($this->option('all')) {
            Bible::populateBibleTable();
            $Bibles = Bible::all();
            $this->_handleMultipleBibles($Bibles);
            return $this->bible_failed ? self::FAILURE : self::SUCCESS;
        }        

        // Installs and enables ALL Bibles needed for PHPUnit testing
        if($this->option('testing')) {
            Bible::populateBibleTable();
            $this->force_enable = true;
            $list = config('bible.testing');
            $Bibles = Bible::whereIn('module', $list)->get();
            $this->_handleMultipleBibles($Bibles);
            return $this->bible_failed ? self::FAILURE : self::SUCCESS;
        }
        
        $module = $this->option('module');
        $Bible  = Bible::createFromModuleFile($module);
        
        if(!$Bible) {
            $Bible = $this->_getBible();
        }
        
        $this->_handleSingleBible($Bible);
        return $this->bible_failed ? self::FAILURE : self::SUCCESS;
    }
    
    protected function _handleSingleBible(Bible $Bible) {
        $enable = $this->force_enable || $this->option('enable');

        // One lock throughout, so that nothing else uninstalls the Bible before it is enabled
        $installed = $Bible->runWithInstallLock(function() use ($Bible, $enable): bool {
            if(!$Bible->install(FALSE, $enable)) {
                return FALSE;
            }

            // Already installed, so install() left it as it was
            if($enable && !$Bible->enabled) {
                $Bible->enable();
            }

            return TRUE;
        });

        if($installed === NULL) {
            $Bible->addInstallLockError();
        }

        if(!$installed) {
            $this->error($Bible->module . ': ' . implode('; ', $Bible->getErrors()));
            $this->bible_failed = TRUE;
        }
    }
}
