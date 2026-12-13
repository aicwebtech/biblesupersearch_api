<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Bible;

class EnableBible extends BibleAbstract
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'bible:enable';

    /**
     * The console command description.
     */
    protected $description = 'Enables an installed Bible Module';

    protected function _handleSingleBible(Bible $Bible) {
        // --all covers every Bible: the uninstalled ones are left alone, as they always were
        if($this->option('all') && !$Bible->installed) {
            return;
        }

        if(!$Bible->enable()) {
            $this->error($Bible->module . ': ' . implode('; ', $Bible->getErrors()));
            $this->bible_failed = TRUE;
        }
    }
}
