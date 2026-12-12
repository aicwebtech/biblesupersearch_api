<?php

namespace App\Models\Verses;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use App\Models\Bible;
use App\Models\Books\BookAbstract as Book;
use App\Passage;
use App\Search;
use DB;

/**
 * Class VerseStandard
 *
 * Base model class for all Bibles stored on local DB using standard format
 */

class VerseStandard extends VerseAbstract 
{
    protected static $special_table = 'bible';

    /**
     * Largest proximity window a search may request, in verses.
     *
     * The proximity join is already constrained to a single book (and to a single chapter for
     * '~l' and for Psalms), so no legitimate search needs a wider window than this. Without a
     * ceiling, a request such as proximity_limit=100000000 widens the BETWEEN range on every
     * arm of an N-way self join, which is an unauthenticated way to burn CPU and memory.
     *
     * Takes its value from PROXIMITY_LIMIT_MAX so the backstop applied here and the ceiling
     * Engine advertises for the bss.proximity_limit_max setting cannot drift apart.
     */
    protected static $proximity_limit_max = self::PROXIMITY_LIMIT_MAX;

    /**
     * Processes and executes the Bible search query
     *
     * @param array $Passages Array of App/Passage instances, represents the passages requested, if any
     * @param App/Search $Search App/Search instance, representing the search keywords, if any
     * @param array $parameters Search parameters - user input
     * @return array $Verses array of Verses instances (found verses)
     */
    public function getSearch($Passages = NULL, $Search = NULL, $parameters = array()) 
    {
        $Verse = new static;
        $table = $this->getTable();
        $passage_query = $search_query = NULL;
        $is_special_search = ($Search && $Search->is_special);
        $Query = DB::table($table . ' AS tb');

        $reccommend_raw_query = FALSE;

        $Query->select('id','book','chapter','verse','text','italics');
        $Query->orderBy('book', 'ASC')->orderBy('chapter', 'ASC')->orderBy('verse', 'ASC');

        if($Passages) {
            $passage_query = static::_buildPassageQuery($Passages, NULL, $parameters);

            if($passage_query) {
                $Query->whereRaw('(' . $passage_query . ')');
            }
        }

        if($Search) {
            $reccommend_raw_query = $Search->isBooleanSearch();

            if($is_special_search) {
                $table = static::$special_table . '_1';
                $passage_query_special = static::_buildPassageQuery($Passages, $table, $parameters);
                $search_query = static::_buildSpecialSearchQuery($Search, $parameters, $passage_query_special);

                if(!$search_query) {
                    return FALSE; // No results
                }

                $Query->whereRaw('(' . $search_query . ')');
            }
            else {
                list($search_query, $binddata) = static::_buildSearchQuery($Search, $parameters);

                if(!$search_query) {
                    return FALSE;
                }

                if(!config('app.query_use_named_placeholders')) {
                    $binddata = array_values($binddata);
                }

                $Query->whereRaw('(' . $search_query . ')', $binddata);
            }
        }

        $binddata = !isset($binddata) ? [] : $binddata;

        try {
            if($Search && !$parameters['multi_bibles'] && !$parameters['page_all'] && !$parameters['results_list']) {
                $page_limit = min( (int) $parameters['page_limit'], (int) config('bss.global_maximum_results'));
                    
                if($reccommend_raw_query) {
                    $page = (!array_key_exists('page', $parameters) || !$parameters['page']) ? 1 : $parameters['page'];

                    // Manually query the count - we need this for the paginator
                    $sql_parts = explode('from', $Query->toSql());
                    $sql_count = 'SELECT COUNT(*) AS count FROM' . $sql_parts[1];
                    $count = (int) DB::select($sql_count, $binddata)[0]->count;
                    
                    $Query->limit($page_limit);
                    $Query->offset(($page - 1) * $page_limit);

                    $results = DB::select($Query->toSql(), $binddata);

                    // Manually drop the results into the paginator:
                    $verses = new \Illuminate\Pagination\LengthAwarePaginator($results, $count, $page_limit, $page);
                }
                else {
                    $verses = $Query->paginate($page_limit);
                }
            }
            else {
                $met = 120;
                $lim = config('bss.global_maximum_results');

                if($Search && $parameters['multi_bibles']) {
                    $met = 600;
                    $lim = config('bss.parallel_search_maximum_results');
                }

                ini_set('max_execution_time', $met);
                $lim && $Query->limit($lim);

                if($reccommend_raw_query) {
                    $verses = collect( DB::select($Query->toSql(), $binddata) );
                }
                else {
                    $verses = $Query->get();
                }
            }
        }
        catch(\Exception $e) {
            $msg = $Query->toSql();
            $msg .= print_r($binddata, true);

            $msg .= $e->getMessage();

            throw new \Exception($msg);
        }

        // $Query->dump();

        if(config('app.debug_query')) {
            // $Query->dump();
            // $Query->dd();

            $_SESSION['debug']['query']      = $Query->toSql();
            $_SESSION['debug']['_raw_search_query']      = $search_query;
            $_SESSION['debug']['query_data'] = $Query->getBindings();
            $_SESSION['debug']['query_data_raw'] = (isset($binddata)) ? $binddata : NULL;
        }

        return (empty($verses)) ? FALSE : $verses;
    }

    /**
     * Gets (existing) audio data for verses in the passages
     * 
     * @param array $Passages Array of App/Passage instances, represents the passages requested
     * @param array $parameters Search parameters - user input
     * @param boolean|null $whole_chapter Whether to get whole chapters only
     * @return array $Verses array of Verses instances (found verses)
     */
    public function getAudio($Passages, $parameters = [], $whole_chapter = null) 
    {
        if(!$Passages) {
            return FALSE;
        }
        
        $table = $this->getTable();
        $Bible = $this->getBible();

        $whole_chapter_bible = false;
        $whole_chapter_manual = $whole_chapter !== null;
        $whole_chapter = $whole_chapter === null ? $Passages[0]->is_chapter_only : $whole_chapter;

        if($Bible->audio_structure != 'both') {
            $whole_chapter = ($Bible->audio_structure == 'chapters') ? true : false;
            $whole_chapter_bible = true;
        }

        $Query = DB::table($table . ' AS tb');
        $Query->select('tb.id','tb.book','tb.chapter','tb.verse','tb.text','a.file_name', 'a.id AS audio_id');
        $Query->orderBy('book', 'ASC')->orderBy('chapter', 'ASC')->orderBy('verse', 'ASC');

        if($whole_chapter) {
            $Query->join('bible_verses_audio AS a', function($join) {
                $join->on('tb.book', '=', 'a.book')
                    ->on('tb.chapter', '=', 'a.chapter')
                    ->whereNull('a.verse')
                    ->on('a.module', '=', DB::raw("'" . $this->getModule() . "'"));
            });
            $Query->groupBy('tb.book','tb.chapter'); 
        } else {
            $Query->leftJoin('bible_verses_audio AS a', function($join) {
                $join->on('tb.book', '=', 'a.book')
                    ->on('tb.chapter', '=', 'a.chapter')
                    ->on('tb.verse', '=', 'a.verse')
                    ->on('a.module', '=', DB::raw("'" . $this->getModule() . "'"));
            });
        }

        $passage_query = static::_buildPassageQuery($Passages, DB::getTablePrefix() . 'tb', $parameters);

        if($passage_query) {
            $Query->whereRaw('(' . $passage_query . ')');
        } else {
            return FALSE;
        }

        // print($Query->toSql()); die();

        $verses = $Query->get();

        if (!$whole_chapter) {
            $has_audio = true;

            foreach($verses as $verse) {
                if($verse->file_name === null) {
                    $has_audio = false;
                    break;
                }
            }
            
            if(!$has_audio && !$whole_chapter_manual && !$whole_chapter_bible && !$Bible->tts_enable) {
                $by_chapter = self::getAudio($Passages, $parameters, true);
                // If we find audio by chapter, return that, otherwise return the verses (with or without audio)
                return $by_chapter ?: $verses;
            }
        }

        if ($whole_chapter) {
            $has_audio = (bool) $verses->first(function($item) {
                return $item->file_name !== null;
            });

            if(!$has_audio && !$whole_chapter_manual && !$whole_chapter_bible) {
                return self::getAudio($Passages, $parameters, false);
            }
        }

        return (empty($verses)) ? FALSE : $verses;
    }

    /**
     * Gets (existing) audio data for all verses based on request parameters
     * 
     * @param array $parameters Search parameters - user input
     * @return array $Verses array of Verses instances (found verses)
     */
    public function getAudioAll($parameters = []) 
    {
        $table = $this->getTable();
        $Bible = $this->getBible();
        
        $book_table = 'books_' . strtolower($Bible->lang_short);

        if(!Schema::hasTable($book_table)) {
            $book_table = 'books_' . strtolower(config('app.locale'));
        }

        $structure = $Bible->audio_structure ?? 'chapters';

        $prefix = DB::getTablePrefix();

        $rows_per_page = isset($parameters['rows_per_page']) ? (int) $parameters['rows_per_page'] : null;
        $page = isset($parameters['page']) ? (int) $parameters['page'] : 1;
        $paginate = ($rows_per_page && $page);

        $sortable = [
            'type'      => 'type',
            'book_name' => 'book_name',
            'book'      => 'book',
            'chapter'   => 'chapter',
            'verse'     => 'verse',
            'has_audio' => 'has_audio',
        ];

        $sidx = isset($parameters['sidx']) && isset($sortable[$parameters['sidx']]) ? $sortable[$parameters['sidx']] : null;
        $sord = isset($parameters['sord']) && in_array(strtoupper($parameters['sord']), ['ASC','DESC']) ? strtoupper($parameters['sord']) : 'ASC';

        $QueryVerses  = DB::table($table . ' AS tb');
        $QueryVerses->select(
            'b.name AS book_name', 
            'tb.book','tb.chapter','tb.verse','a.id', 
            DB::raw("'verse' AS type"),
            DB::raw('CASE WHEN ' . $prefix . 'a.file_name IS NULL THEN 0 ELSE 1 END AS has_audio')
        );
        $QueryVerses->join($book_table . ' AS b', 'tb.book', '=', 'b.id');
        
        $QueryVerses->leftJoin('bible_verses_audio AS a', function($join) {
            $join->on('tb.book', '=', 'a.book')
                ->on('tb.chapter', '=', 'a.chapter')
                ->on('tb.verse', '=', 'a.verse')
                ->on('a.module', '=', DB::raw("'" . $this->getModule() . "'"));
        });

        $QueryChapters = DB::table($table . ' AS tb');
        $QueryChapters->select(
            'b.name AS book_name', 
            'tb.book','tb.chapter',
            DB::raw('NULL AS verse'), 
            'a.id', 
            DB::raw("'chapter' AS type"),
            DB::raw('CASE WHEN ' . $prefix . 'a.file_name IS NULL THEN 0 ELSE 1 END AS has_audio')
        );

        $QueryChapters->join($book_table . ' AS b', 'tb.book', '=', 'b.id');

        $QueryChapters->leftJoin('bible_verses_audio AS a', function($join) {
            $join->on('tb.book', '=', 'a.book')
                ->on('tb.chapter', '=', 'a.chapter')
                ->whereNull('a.verse')
                ->on('a.module', '=', DB::raw("'" . $this->getModule() . "'"));
        });

        $QueryChapters->groupBy('tb.book','tb.chapter');

        $searchable = [
            'book_name' => [
                'field' => 'b.name',
                'type'  => 'str_inside',
            ],
            'chapter' => [
                'field' => 'tb.chapter',
                'type'  => 'int',
            ],          
            'verse' => [
                'field' => 'tb.verse',
                'type'  => 'int',
            ],        
            'has_audio' => [
                'field' => 'a.file_name',
                'type'  => 'bool_null',
            ],
        ];

        foreach($searchable as $key => $f) {            
            if(isset($parameters[$key]) && ($parameters[$key] || $parameters[$key] == 0)) {
                $field = $f['field'];

                switch($f['type']) {         
                    case 'str_inside':
                        $QueryChapters->where($field, 'LIKE', '%' . $parameters[$key] . '%');
                        $QueryVerses->where($field, 'LIKE', '%' . $parameters[$key] . '%');
                        break;                        
                    case 'int':
                        // A chapter row has no verse: it matches no verse number, rather than
                        // matching whenever its chapter has that verse
                        ($key == 'verse') ? $QueryChapters->whereRaw('1 = 0') : $QueryChapters->where($field, (int)$parameters[$key]);
                        $QueryVerses->where($field, (int)$parameters[$key]);
                        break;           
                    case 'bool_null':
                        if($parameters[$key] == 1) {
                            $QueryChapters->whereNotNull($field);
                            $QueryVerses->whereNotNull($field);
                        } else {
                            $QueryChapters->whereNull($field);
                            $QueryVerses->whereNull($field);
                        }
                        break;

                    case 'str_start':
                    default:
                        $QueryChapters->where($field, 'LIKE', $parameters[$key] . '%');
                        $QueryVerses->where($field, 'LIKE', $parameters[$key] . '%');
                }
            }
        }

        if($structure == 'chapters') {
            $Query = $QueryChapters;
        } elseif($structure == 'both') {
            $Query = $QueryChapters->unionAll($QueryVerses);
        } else {
            $Query = $QueryVerses;
        }

        // Sorted as a subquery, by its result columns: ordered directly, SQLite finds 'book',
        // 'chapter' and 'verse' ambiguous between the verse and audio tables
        $Query = DB::query()->fromSub($Query, 'audio');

        // type 1: verse rows, 0: chapter rows, whose verse is NULL.  Filtered on the result
        // rather than with HAVING, which SQLite refuses without a GROUP BY.
        if(isset($parameters['type']) && ($parameters['type'] || $parameters['type'] == 0)) {
            ($parameters['type'] == 1) ? $Query->whereNotNull('verse') : $Query->whereNull('verse');
        }

        if($sidx) {
            $Query->orderBy($sidx, $sord);
        } else {
            $Query->orderBy('book', 'ASC')->orderBy('chapter', 'ASC')->orderBy('verse', 'ASC');
        }

        // print($Query->toSql()); die();

        $verses = $paginate ? $Query->paginate($rows_per_page, ['*'], 'page', $page) : $Query->get();

        return (empty($verses)) ? FALSE : $verses;
    }

    protected static function _buildPassageQuery($Passages, $table = '', $parameters = []) 
    {
        if(empty($Passages)) {
            return FALSE;
        }

        $query = array();
        $table_fmt = ($table) ? '`' . $table . '`.' : '';

        foreach($Passages as $Passage) {
            if(count($Passage->chapter_verse_normal)) {
                foreach($Passage->chapter_verse_normal as $parsed) {
                    $q = $table_fmt . '`book` = ' . (int) $Passage->Book->id;

                    // Single verses
                    if($parsed['type'] == 'single') {
                        $q .= ' AND ' . $table_fmt . '`chapter` = ' . (int) $parsed['c'];
                        $q .= ($parsed['v']) ? ' AND ' . $table_fmt . '`verse` = ' . (int) $parsed['v'] : '';
                    }
                    elseif($parsed['type'] == 'range') {
                        if(!$parsed['cst'] && !$parsed['cen']) {
                            continue;
                        }

                        $cvst = (int) $parsed['cst'] * 1000 + (int) $parsed['vst'];
                        $cven = (int) $parsed['cen'] * 1000 + (int) $parsed['ven'];
                        $q .= ' AND ' . $table_fmt . '`chapter_verse` BETWEEN ' . $cvst . ' AND ' . $cven;
                        
                        // Proposed modification that would eliminate the need for the `chapter_verse` db column
                        //$q .= ' AND ' . $table_fmt . '`chapter` * 1000 + `verse` BETWEEN ' . $cvst . ' AND ' . $cven;
                    }

                    $query[] = $q;
                }
            }
            else {
                if($Passage->is_book_range) {
                    $query[] = $table_fmt . '`book` BETWEEN ' . (int) $Passage->Book->id . ' AND ' . (int) $Passage->Book_En->id;
                }
                else {
                    $query[] = $table_fmt . '`book` = ' . (int) $Passage->Book->id;
                }
            }
        }

        return '(' . implode(') OR (', $query) . ')';
    }

    protected static function _buildSearchQuery($Search, $parameters) 
    {
        if(empty($Search)) {
            return '';
        }

        $Search->setUseNamedBindings(config('app.query_use_named_placeholders'));
        return $Search->generateQuery();
    }

    protected static function _buildSpecialSearchQuery($Search, $parameters, $lookup_query = NULL) 
    {
        $joins = $binddata = $selects = $results = array();
        $Verse = new static;
        $table = DB::getTablePrefix() . $Verse->getTable();
        $alias = static::$special_table;
        $prev_full_alias = $alias . '_1'; // Cache for the last table alias referenced
        $from = ' FROM ' . $table . ' AS ' . $prev_full_alias;
        $selects[] = $prev_full_alias . '.id AS id_1';

        list($Searches, $operators) = $Search->parseProximitySearch();

        $SubSearch1 = array_shift($Searches);
        list($where, $binddata) = $SubSearch1->generateQuery($binddata, $alias . '_1');
        $where = ($lookup_query) ? '(' . $lookup_query . ') AND (' . $where . ')' : $where;

        foreach($Searches as $key => $SubSearch) {
            $in = $key + 2;
            $full_alias = $alias . '_' . $in;
            $selects[] = $full_alias . '.id AS id_' . $in;
            list($on_clause, $binddata)  = $SubSearch->generateQuery($binddata, $full_alias);
            $joins[] = static::_buildSpecialSearchJoin($table, $full_alias, $operators[$key], $prev_full_alias, $parameters, $on_clause);
            $prev_full_alias = $full_alias;
        }

        // Need to use raw queries because of complex JOIN statements
        $sql = 'SELECT ' . implode(', ', $selects) . PHP_EOL . $from . PHP_EOL . implode(PHP_EOL, $joins) . PHP_EOL . 'WHERE ' . $where;

        if(config('app.debug')) {
            $_SESSION['debug']['prox_query']      = $sql;
            $_SESSION['debug']['prox_query_data'] = (isset($binddata)) ? $binddata : NULL;
        }

        $results_raw = DB::select($sql, $binddata);

        foreach($results_raw as $a1) {
            foreach($a1 as $val) {
                $results[] = (int) $val; // Flatten results into one-dimensional array
            }
        }

        $results = array_unique($results);
        return (empty($results)) ? FALSE : '`id` IN (' . implode(',', $results) . ')';
    }

    static function proximityQueryTest($query) 
    {
        $results_raw = DB::select($query);
        $results = [];

        foreach($results_raw as $a1) {
            foreach($a1 as $val) {
                $results[] = (int) $val; // Flatten results into one-dimensional array
            }
        }

        $results = array_unique($results);
        return count($results);
    }

    /**
     * Hard ceiling on proximity distance, and the default for the tunable
     * bss.proximity_limit_max.
     *
     * Deliberately a constant rather than a config lookup: _buildSpecialSearchJoin()
     * is exercised by unit tests as a plain static, where no application is booted
     * and config() would throw. It is the backstop, not the knob, and it is what
     * $proximity_limit_max (clamped against in that method) is initialised from.
     */
    const PROXIMITY_LIMIT_MAX = 100;

    protected static function _buildSpecialSearchJoin($table, $alias, $operator, $alias2, $parameters, $on_clause) 
    {
        $join  = 'INNER JOIN ' . $table . ' AS ' . $alias . ' ON ';
        $join .= $alias . '.book = ' . $alias2 . '.book';
        $operator = trim($operator);

        if($operator == '~b' ) {
            // Do nothing more - book join is always included
        }
        elseif($operator == '~c') {
            $join .= ' AND ' . $alias . '.chapter = ' . $alias2 . '.chapter';
        }
        else {
            $lppos = strpos($operator, '(');

            if($lppos !== FALSE) {
                $limit = (int) substr($operator, $lppos + 1);
            }
            else {
                $limit = (empty($parameters['proximity_limit'])) ? 5 : (int) $parameters['proximity_limit'];
            }

            // $limit is interpolated into the join below, not bound, so clamp it here as
            // well as at input validation: an unbounded range turns the self-join into an
            // arbitrarily expensive query.
            //
            // Floored at zero rather than one: PROX(0) is a legitimate search for two
            // keywords in the same verse, and only the ceiling guards against resource
            // exhaustion. A negative proximity_limit would invert the BETWEEN range.
            $limit = max(0, min($limit, static::$proximity_limit_max));

            $ps_chapter = ' AND (' . $alias . '.book != 19 OR '  . $alias . '.chapter = ' . $alias2 . '.chapter )'; // Always limit within chapter for Psalms
            $join .= (strpos($operator, '~l') === 0) ? ' AND ' . $alias . '.chapter = ' . $alias2 . '.chapter' : $ps_chapter; // Limit within chapter
            $join .= ' AND ' . $alias . '.id BETWEEN ' . $alias2 . '.id - ' . $limit . ' AND ' . $alias2 . '.id + ' . $limit;
        }

        $join .= ' AND ' . $on_clause;
        return $join;
    }

    // Todo - prevent installation if already installed!
    public function install($structure_only = FALSE) 
    {
        $in_console = (strpos(php_sapi_name(), 'cli') !== FALSE);

        if (Schema::hasTable($this->table)) {
            // Bible::install() only gets here for a Bible that isn't installed, so this table
            // was left by an install or import that failed or was killed, and may hold only some
            // of the verses.  Rebuild it: from the module file, or empty for an importer to fill
            // (reusing it would add the imported verses to the stale ones).  Without a module
            // file there is nothing to rebuild a full install from, so verses already in the
            // table are kept, but not reported as installed.
            if(!$structure_only && !$this->Bible->hasModuleFile()) {
                if(!DB::table($this->table)->exists()) {
                    Schema::drop($this->table);
                }

                return FALSE;
            }

            Schema::drop($this->table);
        }

        // Without a module file there is nothing to load, so don't leave an empty table behind
        if(!$structure_only && !$this->Bible->hasModuleFile()) {
            return FALSE;
        }

        $tbl = $this->table;

        Schema::create($this->table, function (Blueprint $table) use ($tbl) {
            //$table->charset('utf8mb4');
            //$table->collate('utf8mb4_unicode_ci');

            $table->integer('id', TRUE);
            $table->tinyInteger('book')->unsigned();
            $table->tinyInteger('chapter')->unsigned();
            $table->tinyInteger('verse')->unsigned();
            $table->mediumInteger('chapter_verse')->unsigned();
            $table->text('text')->charset('utf8');
            $table->text('italics')->nullable(); // obsolete
            $table->text('strongs')->nullable(); // obsolete
            $table->index('book', $tbl . '_ixb');
            $table->index('chapter', $tbl . '_ixc');
            $table->index('verse', $tbl . '_ixv');
            $table->index(['book', 'chapter_verse'], $tbl . '_ixcv');
            $table->index(['book', 'chapter', 'verse'], $tbl . '_ixbcv'); // Composite index on b, c, v
            //$table->index('text'); // Needs length - not supported in Laravel?
        });

        // Note: creating these indexes after the bulk insert instead was measured and rejected.
        // It is faster on SQLite (~7.5s vs ~11s for a 31k-verse Bible) but markedly slower on
        // MySQL (~42s vs ~30s), and MySQL is the production target.
        if($structure_only) {
            return TRUE;
        }

        try {
            return $this->loadModuleFile();
        }
        catch(\Throwable $e) {
            // A part-filled table would read as installed on the next attempt (see above), so
            // a load that fails partway leaves no table at all
            report($e);
            Schema::dropIfExists($this->table);
            return FALSE;
        }
    }

    /**
     * Load the verses from the Bible's module file into the (new, empty) verses table.
     *
     * @return bool FALSE if the module file can't be opened or has no verses (the table is dropped)
     */
    protected function loadModuleFile(): bool
    {
        $Zip = $this->Bible->openModuleFile();

        if(!$Zip) {
            Schema::drop($this->table);
            return FALSE;
        }

        $info   = $Zip->getFromName('info.json');
        $verses = $Zip->getFromName('verses.txt');
        $Zip->close();

        if($verses === FALSE) {
            Schema::drop($this->table);
            return FALSE;
        }

        $info   = json_decode($info, TRUE);
        $del    = ($info['delimiter']) ? $info['delimiter'] : '|';
        $fields = ($info['fields']) ? $info['fields'] : ["book","chapter","verse","text","italics","strongs"];
        $verses = preg_split("/\\r\\n|\\r|\\n/", $verses);
        $table = $this->getTable();
        $insertable = array();
        $ins_count = 0;
        $loaded = FALSE;

        // Each verse binds one placeholder per mapped field plus chapter_verse, so the batch
        // has to fit the connection's bound-variable ceiling - 65535 on MySQL, but only 999 on
        // SQLite builds older than 3.32.
        $batch_size = \App\Helpers::getInsertChunkSize(count($fields) + 1, $this->getConnectionName());

        foreach($verses as $verse) {
            if(empty($verse) || $verse[0] == '#') {
                continue;
            }

            $verse = explode($del, $verse);
            $map = array();

            foreach($fields as $index => $field) {
                $map[$field] = $verse[$index];
            }

            $map['chapter_verse'] = (int) $map['chapter'] * 1000 + (int) $map['verse'];
            $insertable[] = $map;
            $ins_count ++;
            $loaded = TRUE;

            if($ins_count >= $batch_size) {
                DB::table($table)->insert($insertable);
                $insertable = [];
                $ins_count = 0;
            }
        }

        if(!$loaded) {
            Schema::drop($this->table);
            return FALSE;
        }

        DB::table($table)->insert($insertable); // Finish inserting data
        return TRUE;
    }

    /**
     * Replace the verses with those in the module file.
     *
     * The new table is built under another name, so the current verses stay in use while it
     * fills, and are left in place if the module file can't be loaded or has no verses.
     *
     * The staging name is unique per build: indexes keep their names when a table is renamed,
     * and SQLite needs index names unique across the whole database.
     *
     * @return bool FALSE if the new verses couldn't be loaded (the current ones are unchanged)
     */
    public function reinstall(): bool
    {
        $live    = $this->table;
        $suffix  = bin2hex(random_bytes(5));
        $staging = 'verses_stg_' . $suffix;
        $retired = 'verses_old_' . $suffix;

        $this->table = $staging;

        try {
            $loaded = $this->install();
        }
        finally {
            $this->table = $live;
        }

        if(!$loaded) {
            return FALSE;
        }

        $has_live = Schema::hasTable($live);

        try {
            $this->swapTables($has_live ? $live : NULL, $retired, $staging);
        }
        catch(\Throwable $e) {
            report($e);

            if($has_live && !Schema::hasTable($live) && Schema::hasTable($retired)) {
                Schema::rename($retired, $live);
            }

            Schema::dropIfExists($staging);
            return FALSE;
        }

        Schema::dropIfExists($retired);
        return TRUE;
    }

    /**
     * Put the staging table in place of the live one, with no moment in which neither exists.
     *
     * The Bible stays installed throughout, and searches don't take its install lock: renamed
     * one at a time, a search between the two renames would find no verses table.  MySQL
     * renames several tables in one atomic RENAME TABLE; elsewhere the renames run in a
     * transaction, which SQLite and PostgreSQL apply to schema changes too.
     *
     * @param string|null $live the live table, or NULL if there is none
     */
    protected function swapTables(?string $live, string $retired, string $staging): void
    {
        $table      = $this->table;
        $Connection = DB::connection();

        if(in_array($Connection->getDriverName(), ['mysql', 'mariadb'], TRUE)) {
            $Grammar = $Connection->getQueryGrammar();
            $renames = ($live === NULL) ? [] : [$Grammar->wrapTable($live) . ' TO ' . $Grammar->wrapTable($retired)];
            $renames[] = $Grammar->wrapTable($staging) . ' TO ' . $Grammar->wrapTable($table);

            $Connection->statement('RENAME TABLE ' . implode(', ', $renames));
            return;
        }

        $Connection->transaction(function() use ($live, $retired, $staging, $table) {
            $live === NULL || Schema::rename($live, $retired);
            Schema::rename($staging, $table);
        });
    }

    /**
     * Copy the verses to a new table, so that restoreFromBackup() can put them back.
     *
     * @return string|null the new table, or NULL if there is no verses table
     */
    public function backup(): ?string
    {
        if(!Schema::hasTable($this->table)) {
            return NULL;
        }

        $Connection = DB::connection();
        $Grammar    = $Connection->getQueryGrammar();
        $backup     = 'verses_bak_' . bin2hex(random_bytes(5));
        $to         = $Grammar->wrapTable($backup);
        $from       = $Grammar->wrapTable($this->table);

        try {
            // Not CREATE TABLE ... AS SELECT on MySQL: some replicated servers refuse it
            if(in_array($Connection->getDriverName(), ['mysql', 'mariadb'], TRUE)) {
                $Connection->statement('CREATE TABLE ' . $to . ' LIKE ' . $from);
                $Connection->statement('INSERT INTO ' . $to . ' SELECT * FROM ' . $from);
            }
            else {
                $Connection->statement('CREATE TABLE ' . $to . ' AS SELECT * FROM ' . $from);
            }
        }
        catch(\Throwable $e) {
            Schema::dropIfExists($backup);
            throw $e;
        }

        return $backup;
    }

    /**
     * Rebuild the verses table from a backup() table, then drop the backup.
     *
     * The backup is kept if anything fails, as it may be the only copy of the verses.  A missing
     * backup leaves the verses table as it is, rather than dropping it with nothing to refill it.
     *
     * Everything is inside the try: this runs from ImportManager's finally block, where an
     * exception would replace the import's own and skip putting the Bible's row back.
     *
     * @return bool whether the verses were restored
     */
    public function restoreFromBackup(string $backup): bool
    {
        try {
            if(!Schema::hasTable($backup)) {
                return FALSE;
            }

            // What is dropped here is only the failed import's verses: the Bible's own are in
            // the backup, which is kept if anything below fails, and the caller then marks the
            // Bible uninstalled (see ImportManager::_importOverExisting())
            Schema::dropIfExists($this->table);
            $this->install(TRUE);

            $Grammar = DB::connection()->getQueryGrammar();
            $columns = implode(', ', array_map([$Grammar, 'wrap'], Schema::getColumnListing($backup)));

            DB::statement(
                'INSERT INTO ' . $Grammar->wrapTable($this->table) . ' (' . $columns . ') SELECT ' . $columns . ' FROM ' . $Grammar->wrapTable($backup)
            );

            Schema::drop($backup);
        }
        catch(\Throwable $e) {
            report($e);
            return FALSE;
        }

        return TRUE;
    }

    public function uninstall() 
    {
        if (Schema::hasTable($this->table)) {
            Schema::drop($this->table);
        }

        return TRUE;
    }

    public function exportData() 
    {
        $data = array();

        $closure = function($rows) use (&$data) {
           foreach($rows as $row) {
               $data[] = $row;
           }
        };

        // chunkById pages with `where id > ?` rather than OFFSET, so the cost per page stays
        // flat instead of growing as the offset walks further into the table. Queried off $this
        // so the module table this instance was pointed at is explicit - `self::chunkById()`
        // reaches the same table only because PHP routes an undefined self:: call from object
        // context through __call rather than __callStatic.
        $this->newQuery()->chunkById(1000, $closure);
        return $data;
    }

    public function getRandomReference($random_mode) 
    {
        switch($random_mode) {
            case 'book':
                $verse = static::select('book','chapter')->where('chapter', '=', 1)->where('verse', '=', 1)->inRandomOrder()->first();
                return array('book_id' => $verse->book, 'chapter_verse' => $verse->chapter);
                break;            

            case 'chapter':
                $verse = static::select('book','chapter')->where('verse', '=', 1)->inRandomOrder()->first();
                return array('book_id' => $verse->book, 'chapter_verse' => $verse->chapter);
                break;

            case 'verse':
                $verse = static::select('book','chapter','verse')->inRandomOrder()->first();
                return array('book_id' => $verse->book, 'chapter_verse' => $verse->chapter . ':' . $verse->verse);
                break;

            default:
                return FALSE;
        }
    }

    /**
     * Fetches verses by BCV
     * $bcv = $book * 1000000 + $chapter * 1000 + $verse
     * @param array|int $bcv
     * @return array $Verses array of Verses instances (found verses)
     */
    public function getVersesByBCV($bcv) 
    {
        $bcv = (is_array($bcv)) ? $bcv : array($bcv);
        $Query = DB::table($this->getTable() . ' AS tb')->select('id','book','chapter','verse','text');
        $Query->orderBy('book', 'ASC')->orderBy('chapter', 'ASC')->orderBy('verse', 'ASC');

        foreach($bcv as $single) {
            $Query->orwhere(function($sub) use ($single) {
                $book = (int) ($single / 1000000);
                $chapter_verse = $single - $book * 1000000;
                $sub->where('book', $book);
                $sub->where('chapter_verse', $chapter_verse);
            });
        }

        return $Query->get()->all();
    }

    public function countVerses($book = null, $chapter = null, $verse = null)
    {
        $Query = DB::table($this->getTable() . ' AS tb');

        if($book) {
            $Query->where('book', $book);

        }

        if($chapter) {
            $Query->where('chapter', $chapter);
        }

        if($verse) {
            $range = explode('-', $verse);

            if(count($range) == 1) {
                $Query->where('verse', $verse);
            } else {
                $Query->whereBetween('verse', $range);
            }
        }

        return $Query->count();
    }

    public function getStatistics($Passage, $input = [])
    {
        $b = $c = $v = null;

        $has_verses = $has_chapters = false;
        $table_fmt = ''; // for aliases

        $queries = [
            'passage' => [],
            'chapter' => [],
            'book' => [],
        ];

        $references = [

        ];

        $book_st = $book_en = $chapter = $chapter_verse = null;
        $chapters = [];

        if($Passage) {
            if(count($Passage->chapter_verse_normal)) {
                $chapter_verse = $Passage->chapter_verse;

                foreach($Passage->chapter_verse_normal as $parsed) {
                    $v_q = $c_q = $b_q = $table_fmt . '`book` = ' . $Passage->Book->id;
                    $book_st = $Passage->Book->id;

                    // Single verses
                    if($parsed['type'] == 'single') {
                        $c_q .= ' AND ' . $table_fmt . '`chapter` = ' . $parsed['c'];
                        $v_q .= ' AND ' . $table_fmt . '`chapter` = ' . $parsed['c'];
                        //                                                              $c_r .= ''
                        $v_q .= ($parsed['v']) ? ' AND ' . $table_fmt . '`verse` = ' . $parsed['v'] : '';

                        $has_verses = $parsed['v'] ? true : $has_verses;
                        $has_chapters = true;
                        $chapters[] = $parsed['c'];
                    }
                    elseif($parsed['type'] == 'range') {
                        if(!$parsed['cst'] && !$parsed['cen']) {
                            continue;
                        }

                        $has_verses = ($parsed['vst'] != 0 || $parsed['ven'] != 999) ? true : $has_verses; 
                        $has_chapters = true;

                        $cvst = $parsed['cst'] * 1000 + (int) $parsed['vst'];
                        $cven = $parsed['cen'] * 1000 + (int) $parsed['ven'];
                        $v_q .= ' AND ' . $table_fmt . '`chapter_verse` BETWEEN ' . $cvst . ' AND ' . $cven;
                        $c_q .= ' AND ' . $table_fmt . '`chapter` BETWEEN ' . $parsed['cst'] . ' AND ' . $parsed['cen'];

                        if($parsed['cst'] == $parsed['cen']) {
                            $chapters[] = $parsed['cst'];
                        } else {
                            $chapters[] = $parsed['cst'] . ' - ' . $parsed['cen'];
                        }
                        
                        // Proposed modification that would eliminate the need for the `chapter_verse` db column
                        //$q .= ' AND ' . $table_fmt . '`chapter` * 1000 + `verse` BETWEEN ' . $cvst . ' AND ' . $cven;
                    }

                    $queries['passage'][] = $v_q;
                    $queries['chapter'][] = $c_q;
                    $queries['book'][] = $b_q;
                }
            }
            else {
                if($Passage->is_book_range) {
                    $queries['book'][] = $table_fmt . '`book` BETWEEN ' . $Passage->Book->id . ' AND ' . $Passage->Book_En->id;
                    $book_st = $Passage->Book->id;
                    $book_en = $Passage->Book_En->id;
                }
                else {
                    $queries['book'][] = $table_fmt . '`book` = ' . $Passage->Book->id;
                    $book_st = $Passage->Book->id;
                }
            }
        }

        if($has_verses) {
            $queries['passage'] = '(' . implode(' OR ', $queries['passage']) . ')';

            $references['passage'] = [
                'book' => $book_st,
                'chapter_verse' => $chapter_verse,
            ];
        } else {
            unset($queries['passage']);
        }        

        if($has_chapters) {
            $queries['chapter'] = '('. implode(' OR ', $queries['chapter']) . ')';

            $references['chapter'] = [
                'book' => $book_st,
                'chapter_verse' => implode(', ', $chapters),
            ];
        } else {
            unset($queries['chapter']);
        }

        $queries['book'] = '(' . implode(' OR ', $queries['book']) . ')';
        
        $references['book'] = [
            'book_st' => $book_st,
            'book_en' => $book_en,
        ];

        $full_bible = self::statsHelper();

        $stats = [];

        foreach($queries as $type => $query) {
            $stats[$type] = $this->statsHelper($type, $query, $references[$type], $full_bible);
        }

        unset($full_bible['_chapter_counts']);
        $stats['full'] = $full_bible;
        return $stats;
    }

    protected function statsHelper($type = 'full', $query = null, $reference = null, $full_bible = [])
    {
        $sub = [
            'type'          => $type,
            'reference'     => $reference,
            'num_verses'    => null,
            'num_chapters'  => null,
            'num_books'     => null,
        ];

        $table = $this->getTable();
        $Query = DB::table($table . ' AS tb');

        $Query->select('id','book','chapter','verse','text','italics');
        $Query->orderBy('book', 'ASC')->orderBy('chapter', 'ASC')->orderBy('verse', 'ASC');

        if($query) {
            $Query->whereRaw('(' . $query . ')');
        }

        $Verses = $Query->get();
        $first = $Verses->first();

        $ChapterCounts = $Verses->countBy(function($verse) {
            return $verse->book . '_' . $verse->chapter;
        });       

        $sub['num_verses'] = $Verses->count();
        $sub['num_chapters'] = $ChapterCounts->count();

        $sub['num_books'] = $Verses->countBy(function($verse) {
            return $verse->book;
        })->count();

        switch($type) {
            case 'book':
                $sub['book_position'] = $sub['num_books'] == 1 ? $first->book : null;
                break;
            case 'chapter':  
                $FullChapterCounts = isset($full_bible['_chapter_counts']) ? $full_bible['_chapter_counts'] : null;
                
                if($sub['num_chapters'] == 1 && $FullChapterCounts) {
                    $cca_keys = array_keys($FullChapterCounts->toArray());
                    $chap_pos = array_search($first->book . '_' . $first->chapter, $cca_keys) + 1;
                    $sub['chapter_position'] = $chap_pos;
                } else {
                    $sub['chapter_position'] = null;
                }

                break;
            case 'passage':
                if($sub['num_verses'] == 1) {
                    // $ccidx = array_keys($ChapterCounts->all());
                    // $idx = array_search($first->book . '_' . $first->chapter, $ccidx);

                } else {

                }

                $sub['verse_position']  =  $sub['num_verses'] == 1 ? $first->id : null;
                break;
            case 'full':
                $sub['_chapter_counts'] = $ChapterCounts;
        }

        return $sub;
    }

    public function getChapterVerseCount($verbose = false) 
    {
        $counts = [];

        // We use MAX instead of COUNT because of missing verses in Critical Text 'Bibles' that will throw off the numbers
        $chapters = static::select('book', DB::raw('MAX(chapter) AS chapters'))->groupBy('book')->get();
        $verses   = static::select('book', 'chapter', DB::raw('MAX(verse) AS verses'))->groupBy('book', 'chapter')->get();

        foreach($chapters as $c) {
            $counts[$c->book] = [
                'chapters_max'   => $c->chapters,
                'chapters'       => $c->chapters,
                'chapter_verses' => [],
            ];
        }

        foreach($verses as $v) {
            if($verbose) {
                $counts[$v->book]['chapter_verses'][$v->chapter] = [
                    'verses'     => $v->verses,
                    'verses_max' => $v->verses,
                ];
            }
            else {
                $counts[$v->book]['chapter_verses'][$v->chapter] = $v->verses;
            }
        }

        return $counts;
    }

    public function getDistinctBooks(): array
    {
        return $this->newQuery()
            ->distinct()
            ->orderBy('book')
            ->pluck('book')
            ->map(fn($b) => (int) $b)
            ->toArray();
    }
}
