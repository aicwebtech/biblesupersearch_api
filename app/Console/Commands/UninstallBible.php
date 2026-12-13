<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Bible;

class UninstallBible extends BibleAbstract
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'bible:uninstall {--module=} {--list} {--all} {--hard}';
    protected $append_signature = FALSE;

    /**
     * The console command description.
     */
    protected $description = 'Uninstalls a Bible Module';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    protected function _handleSingleBible(Bible $Bible) {
        // One lock throughout: an install starting between the uninstall and the delete would
        // orphan the verses table it builds
        $uninstalled = $Bible->runWithInstallLock(function() use ($Bible): bool {
            if(!$Bible->uninstall()) {
                return FALSE;
            }

            if($this->option('hard')) {
                $Bible->delete();
            }

            return TRUE;
        });

        if(!$uninstalled) {
            if($uninstalled === NULL) {
                $Bible->addInstallLockError();
            }

            $this->error(implode(PHP_EOL, $Bible->getErrors()));
            $this->bible_failed = TRUE;
        }
    }
}
