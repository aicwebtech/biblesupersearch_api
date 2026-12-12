<?php

namespace App;

use App\User;
use App\Models\Bible;
use App\Models\Feature;
use App\Models\Language;
use App\Models\Volume;
use App\Models\VolumeTypes\Strongs;
use App\Models\VolumeContent\StrongsContent;
use App\Passage;
use App\Search;
use App\CacheManager;
use App\Helpers;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use App\Interfaces\ErrorInterface;

class Engine implements ErrorInterface
{

    use Traits\Error {
        resetErrors as traitResetErrors;
    }
    
    use Traits\Input;
    use Traits\Singleton;

    protected static $api_version = 2;

    /**
     * The highlight tags this version of the API accepts.
     *
     * HTML element names and Markdown markers both: a v2 response carries HTML, so '<b>' and
     * '**' are each a reasonable thing for a caller to ask to be highlighted with. v3 answers
     * in Markdown and narrows this to the markers alone - see EngineV3.
     *
     * The tag reaches verse text after _processBibleText() has stripped every other tag out
     * of it, and nothing escapes it on the way to the response, so an unwhitelisted name is
     * the one thing a caller could inject with. _sanitizeInput() drops anything not named
     * here and the request falls back to the configured default - raising a level 3 error so
     * the caller can tell the substitution happened - and Helpers::buildHighlightTags() checks
     * again when it resolves the pair.
     */
    public const HIGHLIGHT_TAG_WHITELIST = [
        ...Helpers::HIGHLIGHT_TAG_WHITELIST,
        ...Helpers::HIGHLIGHT_PLAIN_TEXT_MARKERS,
    ];

    /**
     * The markup modes the 'markup' parameter accepts - see _processMarkup().
     *
     * 'none' is first because it is the default a rejected value falls back to.
     */
    public const MARKUP_MODE_WHITELIST = ['none', 'safe', 'raw'];

    /**
     * Strong's definition sources the strongs action's 'version' and the query action's
     * 'strongs_version' parameters accept:
     * 'legacy' is the strongs_definitions table, 'modern' the Strong's dictionary volumes.
     */
    public const STRONGS_VERSIONS = ['legacy', 'modern'];

    /**
     * Strong's version when none is given.  v2 answers in the legacy format, so its response
     * shape is unchanged - but from a Strong's dictionary when one is usable, falling back to
     * the legacy table (see _resolveStrongsSource()).  EngineV3 overrides this.
     */
    public const STRONGS_VERSION_DEFAULT = 'legacy';

    /**
     * Default 'bible_order_by', for the Bible and volume lists.
     *
     * Rank alone: this was documented as 'lang_native_name|rank', but no ordering was ever named
     * lang_native_name, so the language part never applied - the lists have always been ordered
     * by rank.  That name is now accepted as an alias of lang_name (BIBLE_ORDER_BY_ALIASES) for
     * clients that send it, and the default says what it does, rather than starting to sort
     * every site's lists by language.
     */
    public const BIBLE_ORDER_BY_DEFAULT = 'rank';

    /**
     * Other names bible_order_by accepts for an ordering
     *
     * @var array<string, string>
     */
    public const BIBLE_ORDER_BY_ALIASES = [
        'lang_native_name' => 'lang_name',
    ];

    /**
     * Whitelist rejections _sanitizeInput() found, waiting on _raiseInputNotices().
     *
     * Deferred rather than raised where they are found: every action bails out on hasErrors()
     * before it runs, and a rejected value that falls back to its default is a substitution
     * the caller should be told about, not a request to refuse. actionQuery() also resets its
     * errors partway through, on the results_list_cache_id path, which would swallow one
     * raised before that point.
     *
     * @var array<string, array{trans: string, props: array}>
     */
    protected $input_notices = [];

    protected $Bibles = array(); // Array of Bible objects
    protected $Bible_Primary = NULL; // Primary Bible version
    protected $languages = array();
    protected $primary_language = NULL;
    protected $default_language = NULL;
    protected $default_data_format = 'passage';
    protected $default_page_all = FALSE;
    protected $metadata = NULL;
    protected $multi_bibles = FALSE;
    protected $chapter_verse_counts = NULL;
    public $debug = FALSE;
    public $allow_disabled_bibles = FALSE;

    public function __construct() 
    {
        // Set the default Bible
        $default_bible = config('bss.defaults.bible');
        // Level 1: a misconfigured default must not leave a fatal error on a fresh Engine
        // before any action has run.
        if($this->addBible($default_bible, 1)) {
            $this->setPrimaryBible($default_bible);
        }

        $this->metadata = new \stdClass();
    }

    public function setBibles($modules) 
    {
        $this->Bibles = [];
        $this->languages = [];
        $this->primary_language = NULL;
        $this->multi_bibles = FALSE;

        $default_language = $this->default_language ?: config('bss.defaults.language_short');

        $modules = $this->_parseInputArray($modules);
        $first   = NULL;

        // Reset, so a reused Engine (it is a singleton) never keeps the previous request's
        // primary Bible when none of this request's could be added
        $this->Bible_Primary = NULL;

        foreach($modules as $module) {
            if(empty($module)) {
                continue;
            }

            $first = $first ?? $module;
            $this->addBible($module);
        }

        // The primary Bible is the first one requested (query's strongs_use_bible reads it),
        // not the first that could be added: when that one is unusable there is none
        if($first !== NULL && is_scalar($first) && isset($this->Bibles[$first])) {
            $this->setPrimaryBible($first);
        }

        if(!$this->primary_language) {
            $this->primary_language = $default_language;
            array_unshift($this->languages, $this->primary_language);
        }
    }

    protected function _parseInputArray($input) 
    {
        if(is_string($input)) {
            $decoded = json_decode($input);
            $input = (json_last_error() == JSON_ERROR_NONE) ? $decoded : $input;
        }

        $input = (is_array($input)) ? $input : array($input);
        return $input;
    }

    public function setPrimaryBible($module) 
    {
        if(!$module) {
            return FALSE;
        }

        if(!isset($this->Bibles[$module]) && !$this->addBible($module)) {
            return FALSE;
        }

        $this->Bible_Primary = $this->Bibles[$module];
        return TRUE;
    }

    public function setDefaultLanguage($lang)
    {
        if(empty($lang)) {
            $this->default_language = NULL;
            return TRUE;
        }
    
        if($this->languageHasBookSupport($lang)) {
            $this->default_language = $lang;
            return TRUE;
        }

        return FALSE;
    }

    /**
     * Returns the list of languages in use by the current set of Bibles, 
     * plus the default language if it is not already included.
     * @return array
     */
    public function getLanguagesWithDefault()
    {
        $langs = $this->languages;

        if($this->default_language && !in_array($this->default_language, $langs)) {
            $langs[] = $this->default_language;
        }

        return $langs;
    }

    /**
     * Adds a Bible to this request's set.
     *
     * An unavailable Bible is fatal by default, the same as an unavailable Strong's dictionary.
     *
     * @param mixed $module Bible module
     * @param int $error_level Level of the error raised when the Bible is not available
     * @return bool
     */
    public function addBible(mixed $module, int $error_level = 4): bool
    {
        $Bible = Bible::findByModule($module);

        if($this->_isBibleUsable($Bible)) {
            $this->Bibles[$module] = $Bible;

            if(!in_array($Bible->lang_short, $this->languages)) {
                $this->languages[] = $Bible->lang_short;
                
                if($Bible->lang_short == 'zh') {
                    $this->languages[] = 'zh_TW';
                    $this->languages[] = 'zh_CN';
                }
            }

            if(!$this->primary_language && $this->languageHasBookSupport($Bible->lang_short)) {
                $this->primary_language = $Bible->lang_short;
            }
        }
        else {
            $this->addError( trans('errors.bible_no_exist', ['module' => $module]), $error_level );
            return FALSE;
        }

        return TRUE;
    }

    /**
     * Whether a Bible may be read by this request: enabled, and so installed.  The one rule for
     * every action that takes a Bible.  allow_disabled_bibles (admin tools) lets a disabled
     * Bible through, but never an uninstalled one: it has no verses table to read.
     */
    protected function _isBibleUsable(?Bible $Bible): bool
    {
        return $Bible && $Bible->installed && ($Bible->enabled || $this->allow_disabled_bibles);
    }

    public function getBibles() 
    {
        return $this->Bibles;
    }

    public function hasMultipleBibleLanguages()
    {
        $lang = null;

        foreach($this->Bibles as $Bible) {
            if($lang != $Bible->lang_short) {
                if(!$lang) {
                    $lang = $Bible->lang_short;
                } else {
                    return true;
                }
            }
        }

        return false;
    }

    public function getMetadata($include_errors = FALSE) 
    {
        if(!$include_errors) {
            return $this->metadata;
        }

        $metadata = $this->metadata;
        $metadata->errors = $this->getErrors();
        $metadata->error_level = $this->getErrorLevel();
        return $metadata;
    }

    protected function setMetadata($data) 
    {
        $this->metadata = (object) $data;
    }

    public function resetErrors() 
    {
        $this->traitResetErrors();
        $this->metadata = new \stdClass;
    }

    /**
     * 'Query' API Action
     * Primary Bible Look Up And Search
     * Implements the bulk of the
     *
     * @param array $input request data
     * @return array $results search / look up results.
     */
    public function actionQuery($input) 
    {

        // To do - add labels
        $parsing = [
            'reference' => [
                'type' => 'string',
            ],
            'search' => [
                'type' => 'string',
            ],
            'request' => [
                'type' => 'string',
            ],
            'bible' => [
                'type' => 'array_string',
            ],
            'disamb_book' => [
                'type' => 'string',
                'default' => null,
            ],
            'whole_words' => [
                'type' => 'bool',
                'default' => false,
            ],
            'whole_words_debug' => [  // temp, for attempting to debug slowness here!
                'type' => 'bool',
                'default' => false,
            ],
            'exact_case' => [
                'type' => 'bool',
                'default' => false,
            ],
            'results_list' => [
                'type' => 'bool',
                'default' => false,
            ],
            'results_list_cache_id' => [
                'type' => 'string',
                'default' => null,
            ],
            'data_format' => [
                'type' => 'string',
                //'default' => 'passage', // breaking!
            ],
            'highlight' => [
                'type' => 'bool',
                'default' => false,
            ],
            'page' => [
                'type' => 'int',
                'default' => 1,
            ],
            'page_all' => [
                'type' => 'bool',
                'default' => $this->default_page_all,
            ],
            'page_limit' => [
                'type' => 'int_pos',
                'default' => config('bss.pagination.limit'),
            ],
            'highlight_tag' => [
                'type' => 'string',
                //'default' => null,
                // Whitelisted, because the tag is emitted into verse text after it has been
                // stripped of markup and is never escaped. static:: and not self:: - v3
                // narrows this to the Markdown markers, see EngineV3.
                'whitelist' => static::HIGHLIGHT_TAG_WHITELIST,
                // Reported rather than dropped in silence: the tag the caller asked to be
                // highlighted with is visible in the results they get back, so a rejected
                // value that answered 200 with a different tag was indistinguishable from
                // one that had been honoured.
                'whitelist_error' => 'errors.unsupported_highlight_tag',
            ],
            'search_type' => [
                'type' => 'string',
            ],
            'proximity_limit' => [
                'type' => 'int_bounded',
                'max'  => config('bss.proximity_limit_max', \App\Models\Verses\VerseStandard::PROXIMITY_LIMIT_MAX),
            ],
            'keyword_limit' => [
                'type' => 'int',
            ],
            'callback' => [
                'type' => 'string',
            ],
            'search_all' => [
                'type' => 'string',
            ],
            'search_any' => [
                'type' => 'string',
            ],
            'search_one' => [
                'type' => 'string',
            ],
            'search_none' => [
                'type' => 'string',
            ],
            'search_phrase' => [
                'type' => 'string',
            ],
            'context' => [
                'type' => 'bool',
                'default' => false,
            ],
            'group_passage_search_results' => [
                'type' => 'bool',
                'default' => false,
            ],
            'context_range' => [
                'type' => 'int',
                'default' => config('bss.context.range'),
            ],
            'language' => [
                'type' => 'string',
                'default' => null,
            ],
            'markup' => [
                'type' => 'string',
                'default' => 'none',
                // Whitelisted so an unrecognised value falls back to 'none' rather than to
                // whichever branch of _processMarkup() happens to catch it - the three modes
                // differ in what reaches the response, and a typo must not be the permissive
                // one.
                'whitelist' => static::MARKUP_MODE_WHITELIST,
            ],
            'parallel_search_error_suppress' => [
                'type' => 'bool',
                'default' => false,
            ],
            'cross_references' => [
                'type' => 'bool',
                'default' => false,
            ],
            'strongs_version' => [
                'type' => 'string',
                'default' => null,
            ],
            'strongs_dictionary' => [
                'type' => 'string',
                'default' => null,
            ],
            // Resolve the dictionary from the primary Bible's default, then its language's,
            // before the interface language's (see Strongs::resolveDefault())
            'strongs_use_bible' => [
                'type' => 'bool',
                'default' => false,
            ],
        ];

        $this->resetErrors();
        $results = $bible_no_results = array();
        
        $CacheManager = new CacheManager();
        $Cache = $CacheManager->createCache($input, $parsing); // bottleneck (confirmed on live API)
        
        $this->metadata = new \stdClass;
        $this->metadata->hash = $Cache->hash;
        $paging = $test = []; 
        
        $input = $this->_sanitizeInput($input, $parsing); // bottleneck?
        
        if($input['results_list_cache_id']) {
            if($input['results_list_cache_id'] == $this->metadata->hash) {
                $input['results_list'] = true;
            } else {
                $input['results_list'] = false;
                $ListCache = $CacheManager->getCacheByHash($input['results_list_cache_id']);
                $form_data = $ListCache ? json_decode($ListCache->form_data, true) : null;
                $list      = [];

                // The list is an extra: if its query is unknown (made up, or since cleaned up)
                // or fails, the results asked for are still returned, with an empty list
                if(is_array($form_data)) {
                    $form_data['results_list'] = true;

                    // Or a chain of cached queries, each naming the one before it, would all
                    // run for a single request
                    unset($form_data['results_list_cache_id']);

                    $this->actionQuery($form_data);
                    $list = $this->metadata->list ?? [];
                }

                // Reset some stuff (because of recursive actionQuery call)
                $this->resetErrors();
                $this->metadata = new \stdClass;
                $this->metadata->hash = $Cache->hash;
                $this->metadata->list = $list;
            }
        }

        $this->setDefaultLanguage($input['language']);
        // Always reset the Bible set. A reused Engine (it is a singleton) would otherwise
        // carry the previous query's Bibles into a request that named none, silently
        // running against them - and, since $multi_bibles is derived from the resulting
        // set below, silently taking the parallel search path too.
        $this->setBibles(!empty($input['bible']) ? $input['bible'] : config('bss.defaults.bible'));
        $multi_bible_languages = $this->hasMultipleBibleLanguages();
        $languages = $this->getLanguagesWithDefault();

        $input['bible'] = array_keys($this->Bibles);
        $input['page_limit'] = min( (int) $input['page_limit'], (int) config('bss.global_maximum_results'));
        $parallel = $input['multi_bibles'] = (count($input['bible']) > 1);
        $input['data_format'] = (!empty($input['data_format'])) ? $input['data_format'] : $this->default_data_format;

        // Secondary search elements are detected automatically by Search class
        $references = empty($input['reference']) ? NULL : $input['reference'];
        $keywords   = empty($input['search'])    ? NULL : $input['search'];
        $request    = empty($input['request'])   ? NULL : $input['request'];

        if($references && $keywords && $request) {
            $this->addError(trans('errors.triple_request'), 4);
            return FALSE;
        }

        $this->checkSemiEmpty($references, 'reference');
        $this->checkSemiEmpty($keywords, 'search');
        $this->checkSemiEmpty($request, 'request');

        if($this->hasErrors()) {
            return false;
        }

        // Past the bail-out, so a rejected highlight_tag is reported without costing the
        // caller the results they asked for.
        $this->_raiseInputNotices();

        list($keywords, $references, $this->metadata->disambiguation, $disamb_book) = Passage::mapRequest($input, $languages, $this->Bibles);
        $input['search']    = $keywords ?: NULL;
        $input['reference'] = $references ?: NULL;
        unset($input['request']); 

        $Search     = Search::parseSearch($keywords, $input);
        $is_search  = ($Search) ? TRUE : FALSE;
        $paginate   = ($is_search && !$input['page_all'] && (!$input['multi_bibles'] || $this->_canPaginate($input['data_format'])));
        
        if(!$is_search && empty($references)) {
            $this->addError(trans('errors.no_query'), 4);
            return FALSE;
        }

        // Passage parsing and validation
        $Passages = Passage::parseReferences($references . ' ', $languages, $is_search, $this->Bibles, $input);

        if(is_array($Passages)) {
            foreach($Passages as $key => $Passage) {
                if($Passage->hasErrors()) {
                    $this->addErrors($Passage->getErrors(), $Passage->getErrorLevel());
                    unset($Passages[$key]);
                }
            }

            if(empty($Passages)) {
                $this->setErrorLevel(4);
                return FALSE; // If all of the passages are invalid, return
            }
        }

        if(!empty($references) && empty($Passages)) {
            $this->addError(trans('errors.passage_not_found', ['passage' => $references]), 4);
            return FALSE;
        }

        $this->metadata->strongs = [];

        // Search validation
        if($Search) {
            if(empty($input['search_type'])) {
                $input['search_type'] = 'and';
            }

            $search_type = Arr::first(config('bss.search_types'), function($st) use ($input) {
                return $st['value'] == $input['search_type'] || 
                    isset($st['alias']) && is_array($st['alias']) && in_array($input['search_type'], $st['alias']);
            });

            if(!$search_type) {
                $this->addError(trans('errors.invalid_search.type_does_not_exist', ['type' => $input['search_type']]));
            }

            $multi_bible_languages_allow = config('bss.parallel_search_different_languages');

            if($multi_bible_languages) {
                if($multi_bible_languages_allow == 'never') {
                    $this->addError(trans('errors.invalid_search.multi_bible_languages'), 4);
                } else if ($multi_bible_languages_allow == 'search_type' && !$search_type['multi_lang']) {
                    $this->addError(trans('errors.invalid_search.multi_bible_languages_type'), 4);
                }
            }

            $search_valid = $Search->validate();

            if($search_valid) {
                $Search->sanitize();
                
                $strongs = array_unique($this->_normalizeStrongsNumbers(Search::parseStrongs($keywords)));
                sort($strongs);

                if(!empty($strongs)) {
                    // No dictionary at all (level 3) still answers, just without definitions.  An
                    // explicit strongs_dictionary that cannot be used is fatal, as an unavailable
                    // Bible is.
                    $source = $this->_resolveStrongsSource(
                        $input['strongs_version'],
                        $input['strongs_dictionary'],
                        $input['language'],
                        3,
                        $input['strongs_use_bible'] ? $this->Bible_Primary : NULL
                    );

                    if($source) {
                        $this->metadata->strongs = $this->_lookupStrongs($strongs, $source, FALSE);
                    }
                }
            }

            if(!$search_valid) {
                $this->addErrors($Search->getErrors(), $Search->getErrorLevel());
            }

            if($this->error_level == 4) {
                return FALSE;
            }
        }

        if(!$Search || $Search && $search_valid) {
            $has_search_results = FALSE;

            foreach($this->Bibles as $Bible) {
                try {
                    $BibleResults = $Bible->getSearch($Passages, $Search, $input); // Laravel Collection
                }
                catch (\Exception $e) {
                    
                    if(config('app.debug')) {
                        $this->addTransError('errors.500', [], 4, 500);
                        $m = $e->getMessage();
                        $m = "<div style='width:800px;font-family:Monospace;white-space:pre-wrap;text- align:left'>" . $m . "</div>";
                        
                        $this->addError('DATABASE ERROR:');
                        $this->addError($m);
                    }

                    break;   
                }

                if(!empty($BibleResults) && !$BibleResults->isEmpty()) {
                    $results[$Bible->module] = $BibleResults->all();
                    $has_search_results = TRUE;
                    
                    $parallel_limit = config('bss.parallel_search_maximum_results');

                    if($paginate && !$input['multi_bibles'] && !$input['results_list']) {
                        $paging = $this->_getCleanPagingData($BibleResults);
                    }

                    if($parallel && $BibleResults->count() == $parallel_limit) {
                        $this->addError( trans('errors.result_limit_reached', ['maximum' => $parallel_limit]), 3);
                    }
                    else if($BibleResults->count() == config('bss.global_maximum_results')) {
                        $this->addError( trans('errors.result_limit_reached', ['maximum' => config('bss.global_maximum_results')]), 3);
                    }
                }
                else {
                    if($Search) {
                        $results[$Bible->module] = [];
                        $tr = ($parallel) ? 'errors.parallel_bible_no_results' : 'errors.bible_no_results';
                    } else {
                        $tr = 'errors.bible_no_results';
                    }

                    $tr = $input['parallel_search_error_suppress'] ? null : $tr;
                    
                    if($tr) {
                        $bible_no_results[] = trans($tr, ['module' => $Bible->name]);
                    }
                }

                unset($BibleResults);
            }

            if(!$has_search_results) {
                if($Search) {
                    if($Search->hasErrors()) {
                        $this->addErrors($Search->getErrors(), $Search->getErrorLevel());
                    }
                    else {
                        // No results error message
                        // If the request found a 'disambiguation' book, send that instead of error messge
                        if($disamb_book) {
                            unset($input['request'], $input['search'], $input['reference']);

                            foreach($this->metadata->disambiguation as $disambig) {
                                if($disambig['type'] == 'book') {
                                    $input['reference'] = $disambig['data']['reference'];
                                    return $this->actionQuery($input);
                                    break;
                                }
                            }
                        }

                        $this->addError( trans('errors.no_results'), 4);
                    }
                }
                else {
                    $this->setErrorLevel(4);
                }
            }
            elseif(!empty($bible_no_results)) {
                $this->addErrors($bible_no_results, 3);
            }
        }

        if(is_array($Passages) && (!$Search || $input['group_passage_search_results'])) {
            foreach($Passages as $Passage) {
                if($this->debug) {
                    print_r($Passage->chapter_verse_parsed);
                }

                if(!$Passage->claimVerses($results, TRUE)) {
                    $this->addError( trans('errors.passage_not_found', ['passage' => $Passage->raw_book . ' ' . $Passage->raw_chapter_verse]), 3);
                }
            }
        }

        if($input['cross_references']) {
            $this->metadata->cross_references = $this->_getCrossReferences($results);
        }

        if($input['results_list']) {
            $this->metadata->list = $Search ? $this->_formatResultsList($results, $input['page_limit'], $input['page']) : [];
        } 

        // For paginated parallel (multi-Bible) searches, reduce the aligned result set to
        // just the requested page of verses *before* the passage formatting runs. Otherwise
        // the formatter builds (and claims) a passage for every matched verse across every
        // Bible only to discard all but one page below - the dominant cost of parallel search.
        $parallel_paginate = ($input['multi_bibles'] && $paginate && $Search &&
            !$input['results_list'] && !$input['group_passage_search_results']);
        $parallel_total = null;

        if($parallel_paginate) {
            list($results, $parallel_total) = $this->_sliceMultiBibleResultsToPage(
                $results, (int) $input['page_limit'], (int) $input['page']
            );
        }

        // Same treatment for un-paginated (page_all) parallel searches that return a flat
        // passage list: cap the aligned set to the global maximum *before* formatting, instead
        // of building a passage for every matched verse across every Bible and slicing the
        // overflow off afterwards. Restricted to the flat formats on purpose - the module-keyed
        // formats ('minimal'/'raw'/'simple') are keyed by Bible, so the post-format slice below
        // only ever trimmed Bibles, never verses, and they must keep every row the SQL limit
        // (parallel_search_maximum_results) let through.
        $parallel_cap = ($input['multi_bibles'] && !$paginate && $Search &&
            !$input['results_list'] && !$input['group_passage_search_results'] &&
            in_array($this->_getDataFormatType($input), ['passage', 'lite']));

        if($parallel_cap) {
            list($results, ) = $this->_sliceMultiBibleResultsToPage(
                $results, (int) config('bss.global_maximum_results'), 1
            );
        }

        $results = $this->_formatDataStructure($results, $input, $Passages, $Search);

        if($parallel_paginate) {
            // $results is already limited to the current page; build the paginator with the
            // pre-computed total so the paging metadata still reflects the full result count.
            $Paginator = new Paginator($results, $parallel_total, $input['page_limit'], $input['page']);
            $paging = $this->_getCleanPagingData($Paginator);
        }
        elseif(($input['multi_bibles'] || $input['results_list']) && $paginate) {
            if($input['multi_bibles']) {
                $results = array_slice($results, 0, config('bss.parallel_search_maximum_results'));
            }

            $Paginator = $this->_buildPaginator($results, $input['page_limit'], $input['page']);
            $results = $Paginator->all();
            $paging = $this->_getCleanPagingData($Paginator);
        }
        elseif(!$parallel_cap && ($input['multi_bibles'] || $input['results_list']) && !$paginate) {
            // $parallel_cap already capped this set before formatting.
            $results = array_slice($results, 0, config('bss.global_maximum_results'));
        }

        $this->metadata->paging = $paging;

        return $results;
    }

    /**
     * Build a single cross-reference list for every verse in the result set.
     *
     * @param array $results
     * @return array
     */
    protected function _getCrossReferences(array $results): array
    {
        $sourceVerses = [];

        foreach($results as $bibleResults) {
            if(!is_iterable($bibleResults)) {
                continue;
            }

            foreach($bibleResults as $verse) {
                if(!is_object($verse) || !isset($verse->book, $verse->chapter, $verse->verse)) {
                    continue;
                }

                $sourceKey = $verse->book . ':' . $verse->chapter . ':' . $verse->verse;
                $sourceVerses[$sourceKey] = [
                    'book' => (int) $verse->book,
                    'chapter' => (int) $verse->chapter,
                    'verse' => (int) $verse->verse,
                ];
            }
        }

        if(empty($sourceVerses)) {
            return [];
        }

        return \App\Models\CrossReference::groupedForSourceVerses(array_values($sourceVerses));
    }

    public function actionAudio($input)
    {
        $validated = $this->audioValidateHelper($input);

        // audioValidateHelper() returns FALSE via addError() on any failure, so
        // the result must be checked before it is destructured -- unpacking a
        // bool raises "Cannot use bool as array" on PHP 8.5.
        if(!is_array($validated) || $this->hasErrors()) {
            return FALSE;
        }

        list($input, $Bible) = $validated;

        $response  = new \stdClass();
        $response->audio = [];
        $response->has_audio = false;
        $response->success = true;
        $response->compat_mode = !\App\TextToSpeech\Ffmpeg::canUse();

        $Manager = new \App\AudioManager();

        $audio = $Manager->downloadAudioByInput($input, $Bible);

        if($Manager->hasErrors()) {
            $this->mergeErrors($Manager);
            $response->success = false;
            return $response;
        }

        //$response->audio = $audio->toArray();

        return $response;
    }

    public function actionAudioCheck($input)
    {
        $validated = $this->audioValidateHelper($input);

        // audioValidateHelper() returns FALSE via addError() on any failure, so
        // the result must be checked before it is destructured -- unpacking a
        // bool raises "Cannot use bool as array" on PHP 8.5.
        if(!is_array($validated) || $this->hasErrors()) {
            return FALSE;
        }

        list($input, $Bible) = $validated;

        $response  = new \stdClass();
        $response->audio = [];
        $response->has_audio = false;
        $response->success = true;
        $response->compat_mode = !\App\TextToSpeech\Ffmpeg::canUse();

        $Manager = new \App\AudioManager();

        $audio = $Manager->checkAudioByInput($input, $Bible);

        if($Manager->hasErrors()) {
            $this->mergeErrors($Manager);
            $response->success = false;
            return false;
        }

        $response->audio = $audio->toArray();
        $response->has_audio = $Manager->has_all_audio;

        return $response;
    }

    protected function audioValidateHelper($input)
    {
        $parsing = [
            'bible' => [
                'type' => 'string',
                'default' => null,
            ],
            'book' => [
                'type' => 'string',
                'default' => null,
            ],
            'chapter_verse' => [
                'type' => 'string',
                'default' => null,
            ],
        ];

        $input = $this->_sanitizeInput($input, $parsing);

        if(empty($input['bible']) || empty($input['book']) || empty($input['chapter_verse'])) {
            return $this->addError(trans('errors.audio.requirements'));
        }

        $Bible = Bible::findByModule($input['bible']);

        // The same gate as addBible(): a missing, uninstalled or disabled Bible is not usable
        if(!$this->_isBibleUsable($Bible)) {
            return $this->addError(trans('errors.bible_no_exist', ['module' => $input['bible']]));
        }

        return [$input, $Bible];
    }

    /**
     * API action query for getting a list of Bibles available to the user
     * @param array $input
     */
    public function actionBibles($input) 
    {
        $Bibles = Bible::select('bibles.name','shortname','module','year','owner', 'description',
            'languages.name AS lang','lang_short','copyright','italics','strongs','red_letter',
            'paragraph','rank','research','bibles.restrict','copyright_id','copyright_statement',
            'audio_enable', 'tts_enable', 'audio_structure', 'bibles.tts_api',
            'languages.rtl', 'languages.native_name AS lang_native',
            'bibles.book_list', 'bibles.installed', 'bibles.id'); // all 3 needed for the book list to work

        $Bibles->leftJoin('languages', 'bibles.lang_short', 'languages.code');
        $bibles = []; // Array of associative arrays

        $float = $this->_applyListOrder($Bibles, $input, [
            'rank'              => 'rank',
            'name'              => 'bibles.name',
            'shortname'         => 'shortname',
            'lang_short'        => 'lang_short',
            'lang_name'         => 'lang_native',
            'lang_name_english' => 'lang',
        ]);

        // 'language' is eager loaded for the TTS gates below, which fall back to the language's
        // provider when the Bible does not name one of its own.
        $Bibles = $Bibles -> where('enabled', 1) -> with(['copyrightInfo', 'language']) -> get() -> all();

        if(empty($Bibles)) {
            $this->addError(trans('errors.no_bible_enabled'));
            return FALSE;
        }

        foreach($Bibles as $Bible) {
            $attr = $Bible->getAttributes();
            $bibles[$Bible->module] = $attr;
            $bibles[$Bible->module]['audio_enable'] = \App\AudioManager::audioEnabled($Bible);
            $bibles[$Bible->module]['tts_enable'] = \App\AudioManager::ttsEnabled($Bible);
            $bibles[$Bible->module]['tts_ai'] = \App\AudioManager::isTtsAI($Bible);
            $bibles[$Bible->module]['audio_structure'] = $Bible->audio_structure ?: 'chapter';
            $bibles[$Bible->module]['downloadable'] = $Bible->isDownloadable();
            $bibles[$Bible->module]['copyright_statement'] = $this->_processHtml($Bible->getCopyrightStatement());
            $bibles[$Bible->module]['book_list'] = $Bible->getBookList();
            $bibles[$Bible->module]['description'] = $this->_sanitizeEditorHtml($attr['description']);

            // Remove attributes that aren't needed in the API response
            unset($bibles[$Bible->module]['id']);
            unset($bibles[$Bible->module]['installed']);
            unset($bibles[$Bible->module]['tts_api']); // selected only to resolve tts_ai above
        }

        return $float ? static::_floatLanguage($bibles, $input['language_float'] ?? NULL) : $bibles;
    }

    /**
     * Orders a Bible or volume list query by the list ordering inputs, the same way for both:
     *
     *  bible_order_by - pipe-separated list of rank, name, shortname, lang_short, lang_name
     *      (native language name, or its alias lang_native_name) and lang_name_english.  Unknown
     *      values are ignored.
     *  order_by_lang_name - legacy flag, overriding bible_order_by: English language name, then
     *      name.
     *
     * A list sorted by rank, name or shortname is not one a language block can be lifted out of
     * without contradicting the sort asked for, so those orderings discard language_float.  The
     * default ordering is rank, so it does too.
     *
     * @param \Illuminate\Database\Eloquent\Builder $Query
     * @param array<string, mixed> $input
     * @param array<string, string> $columns Column to order by for each bible_order_by value
     * @return bool Whether language_float still applies
     */
    protected function _applyListOrder(\Illuminate\Database\Eloquent\Builder $Query, array $input, array $columns): bool
    {
        if(!empty($input['order_by_lang_name'])) {
            $Query->orderBy($columns['lang_name_english'], 'ASC')->orderBy($columns['name'], 'ASC');
            return TRUE;
        }

        $order_by = $input['bible_order_by'] ?? self::BIBLE_ORDER_BY_DEFAULT;
        $float    = TRUE;

        foreach(explode('|', is_string($order_by) ? $order_by : '') as $ob) {
            $ob = self::BIBLE_ORDER_BY_ALIASES[$ob] ?? $ob;

            if(!isset($columns[$ob])) {
                continue;
            }

            $Query->orderBy($columns[$ob], 'ASC');

            if(in_array($ob, ['rank', 'name', 'shortname'], TRUE)) {
                $float = FALSE;
            }
        }

        return $float;
    }

    /**
     * Moves the items of a language to the front of a list, keeping the order otherwise
     *
     * @param array<string, array<string, mixed>> $items Keyed list, each item with a lang_short
     * @param mixed $language Language code; anything other than a non-empty string floats nothing
     * @return array<string, array<string, mixed>>
     */
    protected static function _floatLanguage(array $items, mixed $language): array
    {
        if(!is_string($language) || $language === '') {
            return $items;
        }

        return array_filter($items, fn(array $item) => $item['lang_short'] === $language) + $items;
    }

    /**
     * API action for getting the enabled volumes (Strong's dictionaries, etc), grouped by type
     *
     * Every registered type has a group, keyed by type, even when it has no enabled volumes; each
     * group is indexed by module, as module names are only unique within a type.
     *
     * Input:
     *  bible_order_by, order_by_lang_name, language_float - the Bible list's ordering, applied
     *      the same way to the volumes within each group: see _applyListOrder().  Ties go by name.
     *
     * @param array<string, mixed> $input
     * @return array<string, array<string, array<string, mixed>>|\stdClass>
     */
    public function actionVolumes(array $input): array
    {
        $Volumes = Volume::select('volumes.type', 'volumes.name', 'shortname', 'module', 'year', 'owner', 'publisher',
            'description', 'url', 'languages.name AS lang', 'volumes.language AS lang_short',
            'languages.native_name AS lang_native', 'languages.rtl', 'copyright', 'copyright_id',
            'copyright_statement', 'rank', 'research', 'volumes.restrict', 'citation_limit', 'is_default')
            ->leftJoin('languages', 'volumes.language', 'languages.code')
            ->whereIn('volumes.type', array_keys(Volume::getTypes()))
            ->where('installed', 1)
            ->where('enabled', 1);

        $float = $this->_applyListOrder($Volumes, $input, [
            'rank'              => 'volumes.rank',
            'name'              => 'volumes.name',
            'shortname'         => 'shortname',
            'lang_short'        => 'volumes.language',
            'lang_name'         => 'lang_native',
            'lang_name_english' => 'lang',
        ]);

        $Volumes->orderBy('volumes.name', 'ASC'); // a stable order for ties

        $groups = array_fill_keys(array_keys(Volume::getTypes()), []);

        foreach($Volumes->with('copyrightInfo')->get() as $Volume) {
            $volume = $Volume->getAttributes();
            $volume['description']         = $this->_sanitizeEditorHtml($volume['description']);
            $volume['copyright_statement'] = $this->_processHtml($Volume->getCopyrightStatement());
            $volume['is_default']          = (bool) $volume['is_default'];
            $groups[$Volume->type][$Volume->module] = $volume;
        }

        foreach($groups as $type => $volumes) {
            if($float) {
                $volumes = static::_floatLanguage($volumes, $input['language_float'] ?? NULL);
            }

            // An empty group is still an object in the JSON, as a populated one is
            $groups[$type] = $volumes ?: new \stdClass;
        }

        return $groups;
    }

    /**
     * API action for rendering of a Bible
     * @param array $input
     */
    public function actionRender($input) 
    {    
        return $this->_renderDownloadHelper($input, 'render');
    }
    
    /**
     * API action for checking if rendering is needed of a Bible
     * @param array $input
     */
    public function actionRenderNeeded($input) 
    {    
        return $this->_renderDownloadHelper($input, 'render_needed');
    }

    /**
     * API action for downloading a rendering of a Bible
     * This action, when successful, returns a file, and not a standard JSON output
     * @param array $input
     */
    public function actionDownload($input) 
    {
        return $this->_renderDownloadHelper($input, 'download');
    }

    protected function _renderDownloadHelper($input, $action = 'render') 
    {
        $download = ($action == 'download');

        if(empty($input['bible'])) {
            $this->addError('Bible is required', 4);
        }

        if(empty($input['format'])) {
            $this->addError('Format is required', 4);
        }

        if($this->hasErrors()) {
            return FALSE;
        }

        RenderManager::cleanUpTempZipFiles();

        if($input['bible'] == 'ALL') {
            $modules = 'ALL';
        }
        else {
            $this->setBibles($input['bible']);
            $modules = array_keys($this->Bibles);
        }

        if($input['format'] == 'ALL') {
            $format = 'ALL';
        }
        else {
            $format = $this->_parseInputArray($input['format']);
        }

        if(array_key_exists('zip', $input)) {
            $zip = (bool) ($input['zip']);
        }
        else {
            $zip = FALSE;
        }

        $sanitized = [
            'format'    => $format,
            'modules'   => $modules,
            'zip'       => $zip,
            'email'     => array_key_exists('email', $input) ? $input['email'] : NULL,
            'contents'  => array_key_exists('contents', $input) ? $input['contents'] : NULL,
        ];

        $response = new \stdClass;
        $Manager = new RenderManager($modules, $format, $zip);

        if($Manager->hasErrors()) {
            $this->addErrors( $Manager->getErrors(), $Manager->getErrorLevel());
            $response->success = FALSE;
            $response->separate_process_supported = $Manager->separateProcessSupported();
            return $response;
        }

        if($action == 'render_needed') {
            $bibles_needing_render = $Manager->getBiblesNeedingRender(NULL, FALSE, FALSE, 0);
            $success = !($bibles_needing_render === FALSE || count($bibles_needing_render) > 0);
            $Manager->cleanUpTempFiles();
            $response->render_needed = !($success);
            $response->bibles_needing_render = [];

            if(is_array($bibles_needing_render)) {
                foreach($bibles_needing_render as $Bible) {
                    $response->bibles_needing_render[] = $Bible->module;
                }
            }

            if(!$success) {
                $this->addError('Render needed', 1);
            }
        }
        else {
            // The render limit is an anti-DoS control on how many Bibles may be
            // rendered synchronously in one request. `bypass_limit` used to be
            // read straight from $input with a bare truthy check, so any caller
            // could switch the control off -- and even the string "false" did.
            //
            // It is not a public capability. The request may ask, but only an
            // authenticated administrator is granted it, and only for a
            // genuinely true value.
            //
            // The download widget submits it unconditionally and its JavaScript
            // sets it back to 0 once that JavaScript runs, so the callers who
            // actually reach here asking for it are an administrator and a
            // visitor with JavaScript off. The latter is held to the limit like
            // any other caller and falls back to the queued-render path in
            // RenderManager::getBiblesNeedingRender().
            $bypass_limit = $this->_bypassRenderLimitRequested($input);

            $success = ($download)
                ? $Manager->download($bypass_limit)
                : $Manager->render(FALSE, TRUE, $bypass_limit);
        }

        if(!$success) {
            // if($Manager->needsProcess()) {
            //     $HasJobs = Models\Job::where('queue', 'default')->count();

            //     var_dump($HasJobs);

            //     \App\Jobs\ProcessRender::dispatch($sanitized);

            //     if(!$HasJobs) {
            //         // $this->_startQueueProcess();
            //     }
            // }

            $this->addErrors( $Manager->getErrors(), $Manager->getErrorLevel());
            $response->success = FALSE;
            $response->separate_process_supported = $Manager->separateProcessSupported();
            // return FALSE;
        }
        elseif(!$download) {
            $response->success = TRUE;
        }
        
        return $response;
    }

    /**
     * Whether this request may bypass the synchronous render limit.
     *
     * Authorisation is server side -- the request may ask, but only an
     * administrator is granted it. Parsed strictly so that "false", "0" and ""
     * mean no.
     *
     * @param  array  $input
     * @return bool
     */
    protected function _bypassRenderLimitRequested($input) 
    {
        if(!array_key_exists('bypass_limit', $input)) {
            return FALSE;
        }

        // Array and object input is denied here rather than raising: filter_var() returns
        // FALSE for both. Verified on 8.2-8.5 and pinned by
        // Tests\Feature\Engine\BypassLimitInputTest, which is where a change in that
        // behaviour would surface rather than on the render endpoint.
        if(!filter_var($input['bypass_limit'], FILTER_VALIDATE_BOOLEAN)) {
            return FALSE;
        }

        return Gate::allows('admin-access');
    }

    protected function _startQueueProcess($queue = 'default') 
    {
        $cmd = 'php ' . escapeshellarg($_SERVER['DOCUMENT_ROOT'] . '../artisan') . ' queue:work --stop-when-empty';

        // $cmd .= ' > /dev/null 2>&1';
        // $cmd .= ' > /dev/null & ';
        $cmd .= ' > /dev/null ';

        // Use Laravel queues???

        // See these options on php artisan queue:work
        //  --once
        //  --stop-when-empty

        exec($cmd);
        return TRUE;
    }

    public function actionDownloadlist($input) 
    {
        return RenderManager::getRendererList();
    }

    /**
     * API Action query for getting the list of books for the specified language.
     * @param array $input
     */
    public function actionBooks($input) 
    {
        $language = (!empty($input['language'])) ? $input['language'] : config('bss.defaults.language_short');

        if($language == 'ALL') {
            $list = \App\Models\Language::haveBookSupport();
            $books_by_lang = [];

            foreach($list as $lang) {
                $namespaced_class = \App\Models\Books\BookAbstract::getClassNameByLanguageStrict($lang);

                // A language keeps its 'book_list' attribute even if its books_<lang> table goes
                // away, so an advertised language is not necessarily a queryable one. Skipping is
                // the only safe response here: calling into FALSE is a fatal that takes down the
                // request for every other language too.
                if(!$namespaced_class) {
                    continue;
                }

                try {
                    $books_by_lang[$lang] = $namespaced_class::select('id', 'name', 'shortname')->orderBy('id', 'ASC') -> get() -> all();
                }
                catch(\Illuminate\Database\QueryException $e) {
                    // A class resolved once is cached for the rest of the process, table or no
                    // table, so the check above cannot catch a table dropped after it loaded.
                    // Confirm that is what went wrong - probing the schema only here, on the
                    // failure path, rather than for all ~50 languages on every request - and let
                    // anything else through. A lost connection or a genuine query fault must
                    // surface as an error, not as a short list the caller cannot tell from a
                    // complete one.
                    if(\Schema::hasTable((new $namespaced_class)->getTable())) {
                        throw $e;
                    }

                    try {
                        \Log::warning('actionBooks: skipping language ' . $lang . ' - ' . $e->getMessage());
                    }
                    catch(\Throwable $ignored) {
                        // An unwritable log target must not turn a skipped language back into
                        // the failed request this whole branch exists to prevent.
                    }

                    continue;
                }
            }

            return $books_by_lang;
        } else if(strpos($language, '_') !== false) {
            // Todo - add locale support.
            list($language, $locale) = explode('_', $language);
        }

        $namespaced_class = \App\Models\Books\BookAbstract::getClassNameByLanguage($language);

        // $namespaced_class = 'App\Models\Books\\' . ucfirst($language);

        // if(!class_exists($namespaced_class)) {
        //     $namespaced_class = 'App\Models\Books\\' . ucfirst( config('bss.defaults.language_short') );
        // }

        $Books = $namespaced_class::select('id', 'name', 'shortname')->orderBy('id', 'ASC') -> get() -> all();
        $cvc = $this->getChapterVerseCounts(false);

        $books = [];

        foreach($Books as $Book) {
            $attr = $Book->getAttributes();

            if($Book->id > 66) {
                continue; // Apoc books not currently supported; will cause breakage because we don't have chapter/verse counts for them
            }

            $attr['chapters']       = $cvc[$Book->id]['chapters'];
            $attr['chapter_verses'] = $cvc[$Book->id]['chapter_verses'];
            $books[] = $attr;
        }

        return $books;
    }

    public function getChapterVerseCounts($return_diffs = false) 
    {
        // We use the KJV as the baseline, however if it's not enabled, we use the default Bible
        $Bible = Bible::findByModule('kjv'); 

        if(!$Bible || !$Bible->enabled) {
            $Bible = Bible::findByModule(config('bss.defaults.bible'));
        }

        if(!isset($this->chapter_verse_counts)) {
            $this->chapter_verse_counts = $Bible->getChapterVerseCount();
        }

        if(!$return_diffs) {
            return $this->chapter_verse_counts;
        }

        $Bibles = Bible::where('enabled', 1)->get();
        $diffs = [];

        foreach($Bibles as $B) {
            if($B->module == $Bible->module) {
                continue;
            }

            $b_same = true;
            $b_cvc = [];
            $cvc_diff = $B->getChapterVerseCount();

            foreach($cvc_diff as $book_id => $book) {
                if($book['chapters'] != $this->chapter_verse_counts[$book_id]['chapters']) {
                    $b_same = false;
                    $b_cvc[$book_id]['chapters'] = $book['chapters'];
                }
                
                foreach($book['chapter_verses'] as $chapter => $verses) {
                    if(!isset($this->chapter_verse_counts[$book_id]['chapter_verses'][$chapter])) {
                        //$b_same = false;
                        //$b_cvc[$book_id]['chapter_verses'][$chapter] = $verses;
                        //echo('Missing chapter ' . $chapter . ' in ' . $book_id . 'in ' . $B->module);
                        continue;
                    }
                    
                    if($verses != $this->chapter_verse_counts[$book_id]['chapter_verses'][$chapter]) {
                        $b_same = false;
                        $b_cvc[$book_id]['chapter_verses'][$chapter] = $verses;
                    }
                }
            }

            if(!$b_same) {
                $diffs[$B->module] = $b_cvc;
            }
        }

        return $diffs;
    }

    public function languageHasBookSupport($lang) 
    {
        return Language::hasBookSupport($lang);
    }

    /**
     * STATICS returns data that the API needs to run
     */
    public function actionStatics($input) 
    {
        $domain = isset($input['domain']) ? $input['domain'] : null;

        RenderManager::cleanUpTempZipFiles();

        $response = new \stdClass;
        $this->staticsLists($response, $input);
        $response->books                    = $this->actionBooks($input);
        //$response->books_count_diffs        = $this->getChapterVerseCounts(true);
        $response->shortcuts                = $this->actionShortcuts($input);
        $response->features                 = $this->getFeatures();
        $this->staticsLegacyFeatureFlags($response);
        $response->search_types             = config('bss.search_types');
        $response->name                     = config('app.name');
        $response->hash                     = $this->_getNameHash();
        $response->version                  = config('app.version');
        $response->api_version              = 'v' . static::$api_version;
        $response->api_version_list         = config('app.api_version_list');
        $response->api_version_current      = config('app.api_version');
        $response->environment              = config('app.env');
        $response->research_desc            = $this->_sanitizeHtml( config('bss.research_description') );
        $response->parallel_lang_search     = config('bss.parallel_search_different_languages');
        return $this->staticsAppend($response, $input);
    }

    /**
     * The module lists of the statics response: 'bibles' and 'volumes'
     *
     * @param \stdClass $response statics response to add them to
     * @param array<string, mixed> $input
     */
    protected function staticsLists(\stdClass $response, array $input): void
    {
        $response->bibles  = $this->actionBibles($input);
        $response->volumes = $this->actionVolumes($input);
    }

    /**
     * The feature flags statics carried before 'features', kept for v2 clients.  Each one is
     * also in getFeatures().
     *
     * @param \stdClass $response statics response to add them to
     */
    protected function staticsLegacyFeatureFlags(\stdClass $response): void
    {
        $download = $response->features['download'];

        $response->audio_enabled    = config('audio.enable');
        $response->download_enabled = $download['enabled'];
        $response->download_limit   = $download['limit'];
        $response->download_formats = $download['formats'];
    }

    /**
     * Which optional features this API offers, as feature => ['enabled' => bool, ...settings]
     *
     * The statics 'features' block.
     *
     * @return array{
     *     audio: array{enabled: bool},
     *     download: array{enabled: bool, formats: array<int, mixed>, limit: mixed},
     *     cross_references: array{enabled: bool},
     *     strongs: array{enabled: bool, modern: array{enabled: bool}, legacy: array{enabled: bool}}
     * }
     */
    public function getFeatures(): array
    {
        $download = (bool) config('download.enable');
        $modern   = $this->_strongsDictionaryAvailable();

        // The legacy format can be answered from a modern dictionary as well as the legacy table
        $legacy   = $modern || $this->_legacyStrongsAvailable();

        return [
            'audio' => [
                'enabled' => (bool) config('audio.enable'),
            ],
            'download' => [
                'enabled' => $download,
                'formats' => $download ? array_values(RenderManager::getGroupedRendererList()) : [],
                'limit'   => $download ? config('download.bible_limit') : FALSE,
            ],
            'cross_references' => [
                'enabled' => Feature::isEnabled('cross_references'),
            ],
            'strongs' => [
                // What a request that names no version gets: either source answers it - v2's
                // legacy from a dictionary or the table, v3's modern from the table when no
                // dictionary is installed (_mayUseLegacyTable())
                'enabled' => $legacy,
                'modern'  => ['enabled' => $modern],
                'legacy'  => ['enabled' => $legacy],
            ],
        ];
    }

    /**
     * Appends additional data to the statics response.
     *
     * @param \stdClass $response response object to append to
     * @param array $input input parameters from the request
     * @return \stdClass
     */
    protected function staticsAppend(\stdClass $response, array $input): \stdClass
    {
        // Todo: looks like the user access data is NOT actually used in the UI ... 
        // Need to verify that, if that is the case, we can remove this from the statics 
        // response to allow it to be cached publicly.
        $response->access  = $this->actionAccess($input);
        return $response;
    }

    /**
     * The caller's own API access and quota state.
     *
     * The same object 'statics' carries as its 'access' key - that block is built by this
     * method, so the two cannot drift while both are published. Split out because it is the
     * one part of 'statics' that varies per caller: ApiAccessManager buckets by API key or,
     * keyless, by IP and Origin/Referer, none of which a shared cache can key on, so its
     * presence is what forces 'statics' to be privately cached.
     *
     * On bss.free_actions, so polling your remaining quota does not consume it - 'hits' is
     * therefore the count before this request.
     */
    public function actionAccess($input)
    {
        $Access = ApiAccessManager::lookUpByInput($input);

        $response = new \stdClass;
        $response->allowed       = $Access ? !$Access->isAccessRevoked() : FALSE;
        $response->limit         = $Access ? $Access->getAccessLimit() : 0;
        $response->limit_reached = $Access ? $Access->isLimitReached() : TRUE;
        $response->hits          = $Access ? $Access->getDailyHits() : 0;

        return $response;
    }

    /**
     * returns statistics about the indicated passage(s)
     */
    public function actionStatistics($input) 
    {
        $parsing = [
            'reference' => [
                'type' => 'string',
            ],
            'bible' => [
                'type' => 'array_string'
            ],
            'language' => [
                'type' => 'string',
                'default' => NULL,
            ],
        ];

        $this->resetErrors();
        $results = $bible_no_results = [];

        $input = $this->_sanitizeInput($input, $parsing);
        $this->setDefaultLanguage($input['language']);
        // Always reset the Bible set. A reused Engine (it is a singleton) would otherwise
        // carry the previous query's Bibles into a request that named none, silently
        // running against them - and, since $multi_bibles is derived from the resulting
        // set below, silently taking the parallel search path too.
        $this->setBibles(!empty($input['bible']) ? $input['bible'] : config('bss.defaults.bible'));

        $input['bible'] = array_keys($this->Bibles);
        $parallel = $input['multi_bibles'] = (count($input['bible']) > 1);

        $references = empty($input['reference']) ? NULL : $input['reference'];
        $is_search = false;

        if(empty($references)) {
            $this->addError(trans('errors.no_query'));
        }

        $this->checkSemiEmpty($references, 'reference');

        if($this->hasErrors()) {
            return false;
        }

        Passage::$allow_book_range_without_search = true;

        // Passage parsing and validation
        $Passages = Passage::parseReferences($references . ' ', $this->getLanguagesWithDefault(), $is_search, $this->Bibles, $input);
        
        Passage::$allow_book_range_without_search = false;

        if(is_array($Passages)) {
            foreach($Passages as $key => $Passage) {
                if($Passage->hasErrors()) {
                    $this->addErrors($Passage->getErrors(), $Passage->getErrorLevel());
                    unset($Passages[$key]);
                }
            }

            if(empty($Passages)) {
                $this->setErrorLevel(4);
                return FALSE; // If all of the passages are invalid, return
            }
        }

        if(!empty($references) && empty($Passages)) {
            $this->addError(trans('errors.passage_not_found', ['passage' => $references]), 4);
            return FALSE;
        }


        foreach($this->Bibles as $Bible) {
            try {
                $stats = $Bible->getStatistics($Passages[0]);
                $results[$Bible->module] = $stats;
            }
            catch (\Exception $e) {
                $this->addTransError('errors.500', [], 4, 500);
                throw $e;

                // if(config('app.debug')) {
                //     $m = $e->getMessage();
                //     $m = "<div style='width:800px;font-family:Monospace;white-space:pre-wrap;text- align:left'>" . $m . "</div>";
                    
                //     $this->addError('DATABASE ERROR:');
                //     $this->addError($m);
                // }

                break;   
            }
        }


        return $results;
    }

    private function _getNameHash() 
    {
        return hash('sha256', config('app.name_static'));
    }

    public function actionStaticsChanged($input) 
    {
        $response = new \stdClass;
        $response->success = TRUE;
        $response->dates = new \stdClass;

        $response->dates->bible     = strtotime(Bible::max('updated_at'));                  // Most recent Bible change
        $response->dates->volume    = max((int) strtotime((string) Volume::max('updated_at')), Volume::lastDeletedAt()); // Most recent volume change, deletions included
        $response->dates->shortcuts = strtotime(Models\Shortcuts\En::max('updated_at'));    // Most recent shortcut change
        $response->dates->configs   = (int) config('app.configs_updated_at');               // most recent config change, including most recent update

        $response->updated = max((array) $response->dates);
        // $response->updated_dt = date('Y-m-d H:i:s', $response->updated);

        return $response;
    }

    public function actionShortcuts($input) 
    {
        // Todo - multi language support
        $language = (!empty($input['language'])) ? $input['language'] : config('bss.defaults.language_short');
        $namespaced_class = 'App\Models\Shortcuts\\' . ucfirst($language);

        if(!class_exists($namespaced_class)) {
            $namespaced_class = 'App\Models\Shortcuts\\' . ucfirst( config('bss.defaults.language_short') );
        }

        $Shortcuts = $namespaced_class::select('id', 'name', 'short1', 'short2', 'reference', 'display')
            ->orderBy('id', 'ASC') 
            ->where('display', 1) // remove in v 5.5 RE BSS-57
            -> get() -> all();
        
        return $Shortcuts;
    }

    public function actionVersion($input) 
    {
        $response = new \stdClass;
        $response->name                 = config('app.name');
        $response->hash                 = $this->_getNameHash();
        $response->version              = config('app.version');
        $response->api_version          = 'v' . static::$api_version;
        $response->api_version_list     = config('app.api_version_list');
        $response->api_version_current  = config('app.api_version');
        $response->environment          = config('app.env');

        // pher - unpublished property 'php version' checks against current required PHP version
        if(array_key_exists('pher', $input) && $input['pher']) {
            $composer_txt = file_get_contents(base_path() . '/composer.json');
            $composer     = json_decode($composer_txt);

            $php_version = substr($composer->require->php, 2);
            $php_success = (version_compare($input['pher'], $php_version, '>=') == -1);

            $response->php_required_min = $php_success ? NULL : $php_version;
            $response->php_error = !$php_success;
        }

        return $response;
    }

    public function actionStrongs($input) 
    {
        if(!array_key_exists('strongs', $input) || empty($input['strongs'])) {
            return $this->addError( __('errors.strongs_input_required'), 4);
        }

        $strongs = strip_tags(trim($input['strongs']));
        $Bible   = NULL;

        // A Bible whose (or whose language's) default dictionary to use.  Validated even when
        // a dictionary is given, which takes precedence: a bad Bible is fatal, as in query.
        // A list of Bibles, as query takes, is accepted: the first one is used.
        // An empty one - '', [], or a JSON '[]' or 'null' - names no Bible and is ignored.
        $module = $this->_firstListedModule($input['bible'] ?? NULL);

        if($module !== NULL) {
            $Bible = $this->_findStrongsBible($module);

            if(!$Bible) {
                return FALSE;
            }
        }

        $source = $this->_resolveStrongsSource(
            $input['version'] ?? NULL,
            $input['dictionary'] ?? NULL,
            $input['language'] ?? NULL,
            4,
            $Bible
        );

        if(!$source) {
            return FALSE;
        }

        $numbers = preg_match_all('/[GHgh][0-9]+/', $strongs, $matches) ? $matches[0] : [];

        return $this->_lookupStrongs($this->_normalizeStrongsNumbers($numbers), $source, TRUE);
    }

    /**
     * The first module of a 'bible' parameter.  A list - a JSON array or an array, as query's
     * 'bible' takes - is accepted, and its first entry is used: a client may send its current
     * Bible selection as it is, including an empty one.
     *
     * @param mixed $input Bible module, or a list of them
     * @return mixed The first entry that is not NULL or ''; NULL when there is none
     */
    protected function _firstListedModule(mixed $input): mixed
    {
        foreach($this->_parseInputArray($input) as $module) {
            if($module !== NULL && $module !== '') {
                return $module;
            }
        }

        return NULL;
    }

    /**
     * The Bible named by the strongs action's 'bible' parameter, if it is usable
     * (_isBibleUsable(), as addBible()).  Unlike addBible() it is not added to this request's
     * Bibles: it only chooses the dictionary.
     *
     * @param mixed $module Bible module, from _firstListedModule()
     * @return Bible|null NULL, with a fatal error, when the Bible is not usable
     */
    protected function _findStrongsBible(mixed $module): ?Bible
    {
        $Bible = is_string($module) ? Bible::findByModule($module) : NULL;

        if($this->_isBibleUsable($Bible)) {
            return $Bible;
        }

        $name = is_scalar($module) ? (string) $module : gettype($module);
        $this->addError(trans('errors.bible_no_exist', ['module' => $name]), 4);

        return NULL;
    }

    /**
     * The Strong's version this request asked for: the value given if it is one we support,
     * otherwise this API version's default, with a level 3 notice when a value was ignored.
     *
     * @param mixed $version The 'version' (strongs action) or 'strongs_version' (query) value
     * @return string 'legacy' or 'modern'
     */
    protected function _resolveStrongsVersion(mixed $version): string
    {
        if($version === NULL || $version === '') {
            return static::STRONGS_VERSION_DEFAULT;
        }

        if(is_string($version) && in_array(strtolower($version), static::STRONGS_VERSIONS, TRUE)) {
            return strtolower($version);
        }

        $this->addError(__('errors.strongs_version_invalid', [
            'value'   => is_scalar($version) ? (string) $version : gettype($version),
            'default' => static::STRONGS_VERSION_DEFAULT,
        ]), 3);

        return static::STRONGS_VERSION_DEFAULT;
    }

    /**
     * Where this request's Strong's definitions come from.  Shared by the strongs and query
     * actions.
     *
     * Legacy is a response format as well as a source.  Asked for legacy (v2's default):
     *  - With a usable modern dictionary, the definitions come from it, reshaped to the legacy
     *    format.  The dictionary is chosen as for modern: the one given (fatal if it cannot be
     *    used), otherwise the language default, otherwise the global default.  Numbers it does
     *    not hold are looked up in the legacy table, when that is enabled.
     *  - Otherwise they come from the legacy table, when that is enabled.
     *  - Otherwise there is no Strong's source: an error at $no_dictionary_level.
     *
     * Asked for modern (v3's default), the dictionary is chosen the same way.  With none usable,
     * it falls back to the legacy table, silently, when that is enabled - always on v2, and on v3
     * only when no dictionary is installed and enabled at all (see _mayUseLegacyTable());
     * otherwise it is an error at $no_dictionary_level.  v2 answers that fallback in the legacy
     * format, its default; v3 reshapes the legacy rows to the modern format, so its response
     * shape does not depend on what the site has installed (_legacyTableAnswersModern()).
     *
     * @param mixed $version Requested version
     * @param mixed $dictionary Requested dictionary module
     * @param mixed $language Language code of the user interface
     * @param int $no_dictionary_level Error level when there is no Strong's source at all
     * @param Bible|null $Bible Bible whose default dictionary is tried first, when none is given
     * @return array{version: string, Volume: ?Strongs, fallback: bool, level: int}|null NULL once
     *     an error has been raised.  fallback: look up numbers the Volume does not hold in the
     *     legacy table.  level: $no_dictionary_level, for _lookupStrongs().
     */
    protected function _resolveStrongsSource(mixed $version, mixed $dictionary, mixed $language, int $no_dictionary_level, ?Bible $Bible = NULL): ?array
    {
        $version = $this->_resolveStrongsVersion($version);
        $legacy  = $this->_legacyStrongsAvailable();
        $Volume  = $this->_resolveStrongsDictionary($dictionary, $language, $Bible);

        if($Volume === FALSE) {
            return NULL;
        }

        if($Volume) {
            return ['version' => $version, 'Volume' => $Volume, 'fallback' => ($version == 'legacy' && $legacy), 'level' => $no_dictionary_level];
        }

        if($this->_mayUseLegacyTable($version)) {
            $version = $this->_legacyTableAnswersModern($version) ? 'modern' : 'legacy';
            return ['version' => $version, 'Volume' => NULL, 'fallback' => FALSE, 'level' => $no_dictionary_level];
        }

        $this->addError(__('errors.strongs_no_dictionary'), $no_dictionary_level);
        return NULL;
    }

    /**
     * Whether the legacy table may answer when there is no dictionary: it is enabled, and the
     * request is for legacy, or is v2's request for modern, or is v3's own default on a site
     * with no dictionary installed and enabled - an upgraded site, whose Strong's definitions
     * are only in the legacy table until an admin installs one.  A v3 site that has a dictionary
     * but none usable for this request is answered with an error rather than in the legacy format.
     *
     * Put the other way: only the request _legacyTableAnswersModern() reshapes (v3's own
     * default) needs there to be no dictionary at all.
     */
    protected function _mayUseLegacyTable(string $version): bool
    {
        if(!$this->_legacyStrongsAvailable()) {
            return FALSE;
        }

        return !$this->_legacyTableAnswersModern($version) || !$this->_strongsDictionaryAvailable();
    }

    /**
     * Whether rows from the legacy table are answered in the modern format: when modern was asked
     * for and is this API version's default (v3).  v2's own request for modern falls back to its
     * default, legacy, in that format too.
     */
    protected function _legacyTableAnswersModern(string $version): bool
    {
        return $version == 'modern' && $version === static::STRONGS_VERSION_DEFAULT;
    }

    /**
     * Whether any Strong's dictionary is installed and enabled, whether or not this request can
     * use it.  Asked more than once in a request (resolving the source, again if the dictionary
     * goes away before the lookup, and by statics' features), so the answer is kept, as
     * _legacyStrongsAvailable()'s is.  Per engine, and the API builds one per request.
     */
    protected function _strongsDictionaryAvailable(): bool
    {
        return once(fn() => Strongs::hasAvailable());
    }

    /**
     * The Strong's dictionary for this request: the one given, otherwise the default chosen by
     * Strongs::resolveDefault() - the Bible's, its language's, the interface language's, then
     * the global default
     *
     * @param mixed $dictionary Requested dictionary module
     * @param mixed $language Language code of the user interface
     * @param Bible|null $Bible Bible whose default dictionary is tried first
     * @return Strongs|false|null FALSE (with a fatal error) when a given dictionary cannot be
     *     used, NULL when there is none to use
     */
    protected function _resolveStrongsDictionary(mixed $dictionary, mixed $language, ?Bible $Bible = NULL): Strongs|false|null
    {
        if($dictionary !== NULL && $dictionary !== '') {
            $Volume = is_string($dictionary) ? Strongs::findAvailable($dictionary) : NULL;

            if(!$Volume) {
                $name = is_scalar($dictionary) ? (string) $dictionary : gettype($dictionary);
                return $this->addError(__('errors.strongs_dictionary_unavailable', ['dictionary' => $name]), 4);
            }

            return $Volume;
        }

        // A regional interface language (zh_TW) takes its base language's dictionary
        $language = is_string($language) ? Language::baseLanguageCode($language) : NULL;
        $language = ($language !== NULL && Language::validateLanguage($language)) ? $language : NULL;

        return Strongs::resolveDefault($language, $Bible);
    }

    /**
     * Whether the legacy strongs_definitions table may be used: the strongs_legacy feature is
     * enabled.  The internal flag - statics' strongs.legacy.enabled also counts modern, which can
     * answer in the legacy format.
     */
    protected function _legacyStrongsAvailable(): bool
    {
        return once(fn() => Feature::isEnabled('strongs_legacy'));
    }

    /**
     * One requested Strong's number in the form both sources store - see
     * StrongsContent::normalizeNumber(), which imports use too
     *
     * @param string $raw A number as matched in the request, e.g. 'h01234'
     * @return string e.g. 'H1234'
     */
    protected function _normalizeStrongsNumber(string $raw): string
    {
        return StrongsContent::normalizeNumber($raw);
    }

    /**
     * _normalizeStrongsNumber() over a list, order and duplicates kept
     *
     * @param string[] $raw
     * @return string[]
     */
    protected function _normalizeStrongsNumbers(array $raw): array
    {
        return array_values(array_map(fn(string $number) => $this->_normalizeStrongsNumber($number), $raw));
    }

    /**
     * Looks up and formats the given Strong's numbers from a source _resolveStrongsSource()
     * returned.
     *
     * @param string[] $numbers Requested numbers, normalized (_normalizeStrongsNumbers()); a
     *     duplicate is answered once per occurrence
     * @param array{version: string, Volume: ?Strongs, fallback?: bool} $source
     * @param bool $report_missing Raise a non-fatal error for each number that is not found
     * @return array
     */
    protected function _lookupStrongs(array $numbers, array $source, bool $report_missing): array
    {
        $Volume   = $source['Volume'];
        $wanted   = array_values(array_unique($numbers));
        $response = [];

        if(!$numbers) {
            return $response;
        }

        $found = [];

        if($Volume) {
            $modern = ($source['version'] == 'modern');
            $rows   = $this->_fetchDictionaryStrongs($Volume, $wanted);

            // The dictionary went away after it was chosen
            if($rows === NULL) {
                if(!$this->_mayUseLegacyTable($source['version'])) {
                    $this->addError(__('errors.strongs_no_dictionary'), $source['level'] ?? 4);
                    return $response;
                }

                $Volume = NULL;
                $rows   = [];
            }

            foreach($rows as $clean => $Row) {
                $found[$clean] = $modern
                    ? $this->_formatStrongsModern($Row->getAttributes(), $Volume->module)
                    : $this->_formatStrongs($this->_legacyAttributesFromModern($Row->getAttributes()));
            }
        }

        // The legacy table: the source itself, or what the dictionary did not hold.  On v3 its
        // rows are reshaped to the modern format, with no dictionary
        if(!$Volume || !empty($source['fallback'])) {
            $missing   = array_values(array_diff($wanted, array_keys($found)));
            $as_modern = $this->_legacyTableAnswersModern($source['version']);

            if($missing) {
                foreach($this->_fetchStrongs(\App\Models\StrongsDefinition::query(), $missing) as $clean => $Row) {
                    $found[$clean] = $as_modern
                        ? $this->_formatStrongsModern(StrongsContent::mapLegacyRow($Row->getAttributes()), NULL)
                        : $this->_formatStrongs($Row->toArray());
                }
            }
        }

        foreach($numbers as $clean) {
            if(isset($found[$clean])) {
                $response[] = $found[$clean];
            }
            elseif($report_missing) {
                $this->addError( __('errors.strongs_not_found') . ': ' . $clean);
            }
        }

        return $response;
    }

    /**
     * The rows of the given numbers, in one query, keyed by number in upper case: MySQL matches
     * case insensitively
     *
     * @param \Illuminate\Database\Eloquent\Builder $Query
     * @param string[] $numbers Normalized numbers
     * @return \Illuminate\Support\Collection<string, \Illuminate\Database\Eloquent\Model>
     */
    protected function _fetchStrongs(\Illuminate\Database\Eloquent\Builder $Query, array $numbers): \Illuminate\Support\Collection
    {
        return $Query->whereIn('number', $numbers)->get()->keyBy(fn($Row) => strtoupper($Row->number));
    }

    /**
     * _fetchStrongs() from a dictionary's content table, or NULL when that table is gone: the
     * dictionary was chosen while installed, and an admin uninstalled or updated it before
     * this lookup ran.  Any other query failure is thrown.
     *
     * @param string[] $numbers Normalized numbers
     * @return \Illuminate\Support\Collection<string, \Illuminate\Database\Eloquent\Model>|null
     */
    protected function _fetchDictionaryStrongs(Strongs $Volume, array $numbers): ?\Illuminate\Support\Collection
    {
        $Content = $Volume->content();

        try {
            return $this->_fetchStrongs($Content->newQuery(), $numbers);
        }
        catch(\Illuminate\Database\QueryException $e) {
            if(\Illuminate\Support\Facades\Schema::hasTable($Content->getTable())) {
                throw $e;
            }

            return NULL;
        }
    }

    /**
     * One dictionary volume row in the legacy format, as StrongsDefinition::toArray() would give
     * it: _formatStrongs() relies on the model's accessors having purified the entry and the
     * root word, so that is done here - and to the other text fields, which the legacy table
     * never needed
     *
     * @param array<string, mixed> $attr One content table row
     * @return array<string, mixed>
     */
    protected function _legacyAttributesFromModern(array $attr): array
    {
        $legacy = StrongsContent::mapToLegacyRow($attr);
        // The count is matched by its raw markup, so it has to come off before sanitizing
        $legacy['tvm'] = StrongsContent::stripTvmCount($legacy['tvm']);

        // Every text field: the legacy table's data was trusted, a dictionary's (an imported
        // module or spreadsheet) is not.
        foreach(['root_word', 'transliteration', 'pronunciation', 'entry', 'tvm'] as $field) {
            $legacy[$field] = Helpers::sanitizeHtml($legacy[$field]);
        }

        // After sanitizing, which strips '{}' and so can expose a leading line break
        $legacy['entry'] = StrongsContent::cleanDefinition($legacy['entry']);
        $legacy['tvm']   = StrongsContent::cleanDefinition($legacy['tvm']);

        return $legacy;
    }

    /**
     * Shapes one Strong's definition from a dictionary volume for the response, or a legacy
     * table row mapped to the same shape (StrongsContent::mapLegacyRow()).
     *
     * Unlike _formatStrongs(), nothing has purified these values yet: content tables have no
     * model accessors, and a mapped legacy row is read raw.  Every text field goes through
     * _sanitizeHtml() here, which also gives v3 its Markdown.  The definitions are also cleaned
     * (StrongsContent::cleanDefinition()), for dictionaries installed before install did that -
     * after sanitizing, which can leave a line break at the start ('{}<br />...').
     *
     * @param array $attr One content table row
     * @param string|null $module The dictionary it came from; NULL for the legacy table
     * @return array
     */
    protected function _formatStrongsModern(array $attr, ?string $module): array
    {
        foreach(['definition', 'short_definition'] as $field) {
            $definition   = Helpers::sanitizeHtml($attr[$field] ?? NULL);
            $attr[$field] = $this->_processHtml(StrongsContent::cleanDefinition($definition));
        }

        foreach(['root_word', 'transliteration', 'pronunciation'] as $field) {
            $attr[$field] = $this->_sanitizeHtml($attr[$field] ?? NULL);
        }

        $attr['id']         = isset($attr['id']) ? (int) $attr['id'] : NULL;
        $attr['is_special'] = (int) ($attr['is_special'] ?? 0);
        $attr['dictionary'] = $module;

        unset($attr['created_at']);
        unset($attr['updated_at']);
        return $attr;
    }

    /**
     * Shapes one Strong's definition for the response.
     *
     * $attr must come from StrongsDefinition::toArray(), which is what both call sites pass.
     * That is not a detail: toArray() runs the model's Attribute accessors, so 'entry' and
     * 'root_word' have already been through Helpers::sanitizeHtml() by the time they arrive
     * and only the version's own _processHtml() is left to apply. Hand this a raw array -
     * a hand-built row, a query that bypasses the model - and those two fields reach the
     * response unpurified, because nothing here purifies them a second time.
     *
     * 'tvm' is the exception and is sanitized here. It has no accessor: the
     * '<b>Count:</b> n ...<br>' prefix has to come off the raw column first
     * (StrongsContent::stripTvmCount(), the same step the importers apply).
     *
     * @param array $attr One definition, as StrongsDefinition::toArray() returns it
     * @return array
     */
    protected function _formatStrongs($attr) 
    {
        $attr['tvm'] = StrongsContent::stripTvmCount($attr['tvm']);
        $attr['tvm'] = $this->_sanitizeHtml($attr['tvm']);
        $attr['entry'] = $this->_processHtml($attr['entry']);
        $attr['root_word'] = $this->_processHtml($attr['root_word']);
        
        unset($attr['created_at']);
        unset($attr['updated_at']);
        return $attr;
    }

    public function actionReadcache($input) 
    {
        if(!array_key_exists('hash', $input)) {
            $this->addError('hash is required', 4);
            return;
        }

        $Cache = \App\Models\Cache::where('hash', $input['hash'])->first();

        if(!$Cache) {
            $this->addError('Cache not found', 4);
        }
        else {
            $cache = $Cache->toArray();
            $cache['form_data'] = json_decode($cache['form_data'], TRUE);
            return $cache;
        }
    }

    public function actionRequirements($input)
    {
        return InstallManager::getChecklist();
    }

    /**
     * Resolves the requested data format (or its alias) to the formatter it maps to.
     *
     * @param array $input
     * @return string One of 'minimal', 'passage', 'lite', 'simple'
     */
    protected function _getDataFormatType($input): string
    {
        $format_type = (!empty($input['data_format'])) ? $input['data_format'] : $this->default_data_format;

        // Defines avaliable data formats and their aliases
        $format_map = array(
            'raw'       => 'minimal',
            'minimal'   => 'minimal',
            'passage'   => 'passage',
            'lite'      => 'lite',
            'simple'    => 'simple',
        );

        return (array_key_exists($format_type, $format_map)) ? $format_map[$format_type] : 'passage';
    }

    protected function _formatDataStructure($results, $input, $Passages, $Search) 
    {
        $parallel_unmatched_verses = TRUE;
        $format_type  = $this->_getDataFormatType($input);
        $format_class = '\App\Formatters\\' . ucfirst($format_type);

        // This doesn't work right!
        if($input['multi_bibles']) {
            if($parallel_unmatched_verses) {
                $results = $this->_parallelUnmatchedVerses($results, $Search);
            }

//            $limit = config('bss.pagination.limit');
//            $slice_len = ($input['page_all']) ? config('bss.global_maximum_results') : $limit;
//            $slice_off = ($input['page_all']) ? 0 : ($input['page'] - 1) * $limit;
//
//            foreach($results as &$res) {
//                $res = array_slice($res, $slice_off, $slice_len);
//            }
        }

        $results = $this->_processMarkup($results, $input['markup']);

        if($this->isTruthy('highlight', $input)) {
            $results = $this->_highlightResults($results, $Search, $Passages, $input);
        }

        $Formatter = new $format_class($results, $Passages, $Search, $this->getLanguagesWithDefault(), $input);
        return $Formatter->format();
    }

    protected function _formatResultsList($results, $limit, $page)
    {
        $formatted = [];

        foreach($results as $b => $vs) {
            foreach($vs as $v) {
                $idx  = str_pad($v->book, 2, '0', STR_PAD_LEFT);
                $idx .= '_' . str_pad($v->chapter, 3, '0', STR_PAD_LEFT);
                $idx .= '_' . str_pad($v->verse, 3, '0', STR_PAD_LEFT);

                if(isset($formatted[$idx])) {
                    continue;
                }

                $f = new \stdClass;
                $f->book = $v->book;
                $f->chapter = $v->chapter;
                $f->verse = $v->verse;
                $f->showing = false;

                $formatted[$idx] = $f;
            }
        }

        ksort($formatted);
        $formatted = array_values($formatted);

        $st_idx = $page * $limit - $limit; // ($page - 1) * $limit
        $en_idx = $st_idx + $limit - 1;

        for($i = $st_idx; $i <= $en_idx; $i ++) {
            if(isset($formatted[$i])) {
                $formatted[$i]->showing = true;
            }
        }

        return $formatted;
    }

    protected function _highlightResults($results, $Search, $Passages, $input) 
    {
        $highlight_tag = array_key_exists('highlight_tag', $input) ? $input['highlight_tag'] : config('bss.defaults.highlight_tag');;

        if($Search) {
            $results = $Search->highlightResults($results, $highlight_tag);
        }

        if($Passages && count($Passages) == 1 && $input['context']) {
            $results = $Passages[0]->highlightContext($results, $highlight_tag);
        }

        return $results;
    }

    /**
     * Applies the requested markup mode to the verse text.
     *
     * Three modes, in decreasing order of what survives:
     * - 'raw' returns the text exactly as stored. A module imported with --rawtext keeps its
     *   source markup, so this is the only mode that can hand it back; nothing is stripped,
     *   which is the whole point of asking for it. v3 answers in Markdown and so cannot - see
     *   EngineV3::_processMarkup().
     * - 'safe' keeps the Bible SuperSearch markers - {} Strong's, [] added words, <> red
     *   letter - and strips HTML out from around them.
     * - 'none' removes the markers as well, and is the default, and is what anything not on
     *   MARKUP_MODE_WHITELIST resolves to.
     *
     * @param array $results
     * @param string $mode One of MARKUP_MODE_WHITELIST
     * @return array
     */
    protected function _processMarkup($results, $mode)
    {
        // Lowercased because _applyWhitelist() compares with strcasecmp() and hands back the
        // caller's own spelling, so 'RAW' reaches here having been accepted as a mode. Unlike
        // highlight_tag, where the casing is the caller's and is kept, a mode has no casing
        // of its own - matching it case-sensitively made 'RAW' fall through to 'safe'.
        $mode = strtolower((string) $mode);

        // Anything not on the whitelist becomes 'none' rather than falling through to the
        // 'safe' branch at the bottom - NULL, '' and a typo included. static:: and not self::
        // so a version that narrows the whitelist narrows this too.
        if(!in_array($mode, static::MARKUP_MODE_WHITELIST, TRUE)) {
            $mode = 'none';
        }

        if($mode == 'raw') {
            return $results;
        }
        
        $find = ['‹','›', '[', ']', '} {'];
        $pattern = '/\{[^\}]+}/';

        foreach($results as $bible => &$bible_results) {
            foreach($bible_results as &$verse) {
                if($mode == 'none') {
                    $verse->text = str_replace($find, '', $verse->text);
                    $verse->text = preg_replace($pattern, '', $verse->text);
                }

                $verse->text = $this->_processBibleText($verse->text);
            }
            unset($verse);
        }
        unset($bible_results);

        return $results;
    }

    /**
     * Hook for processing Bible text for the API output.
     * 
     * Bible text is not HTML, so we do not use the HTML sanitizer.
     * 
     * Special characters embedded in Bible text:
     * [] - italics
     * {} - Strong's numbers (superscript - not supported in markdown)
     * ‹› - Red letter text (not supported in markdown)
     *
     *
     * @param string $text
     * @return string
     */
    protected function _processBibleText(string $text): string
    {
        return strip_tags($text);
    }
                
    /**
     * Sanitizes HTML for safe output in the API. This is a hook for subclasses to override.
     *
     * An absent column stays absent: 14,248 of the Strong's definitions have no 'tvm' and six
     * of the installed Bibles have no description, and the legacy '/api/{action}' route is
     * kept for backward compatibility, so a client testing '=== null' must keep working.
     *
     * @param string|null $html
     * @return string|null
     */
    protected function _sanitizeHtml(?string $html): ?string
    {
        if($html === NULL) {
            return NULL;
        }

        return $this->_processHtml(Helpers::sanitizeHtml($html));
    }

    /**
     * Sanitizes WYSIWYG HTML for safe output in the API. This is a hook for subclasses to override.
     * 
     * @param string|null $html
     * @return string|null
     */
    protected function _sanitizeEditorHtml(?string $html): ?string
    {
        if($html === NULL) {
            return NULL;
        }

        return $this->_processHtml(Helpers::sanitizeEditorHtmlStrict($html));
    }
    
    /** 
     * Assumes the HTML has already been sanitized (iE by accessor on model) and 
     * performs any additional processing needed for the API output. This is a hook for subclasses to override.
     *
     * NULL is accepted and answered with NULL - see _sanitizeHtml(). It reaches here from the
     * nullable columns.
     *
     * @param string|null $html
     * @return string|null
    */
    protected function _processHtml(?string $html): ?string
    {
        return $html;
    }

    protected function _parallelUnmatchedVerses($results, $Search) 
    {
        $bibles = $agg = array();
        $has_missing = FALSE;

        if(!$Search) {
            return $results;
        }

        foreach($results as $bible => $verses) {
            $bibles[] = $bible;

            foreach($verses as $key => $verse) {
                $bcv = $verse->book * 1000000 + $verse->chapter * 1000 + $verse->verse;

                if(!isset($agg[$bcv])) {
                    $agg[$bcv] = array();
                }

                $agg[$bcv][$bible] = $verse;
            }
        }

        $missing = $results_new = array_fill_keys($bibles, array());

        foreach($agg as $bcv => $verses) {
            foreach($bibles as $bible) {
                if(!array_key_exists($bible, $verses) || !is_object($verses[$bible])) {
                    $missing[$bible][] = $bcv;
                    $has_missing = TRUE;
                }
            }
        }

        if(!$has_missing) {
            return $results;
        }

        if($has_missing) {
            foreach($missing as $bible => $bcvs) {
                if(empty($bcvs)) {
                    continue;
                }

                $Bible = $this->Bibles[$bible];
                $found = $Bible->getVersesByBCV($bcvs);

                if(!is_array($found)) {
                    continue;
                }

                foreach($found as $verse) {
                    $bcv = $verse->book * 1000000 + $verse->chapter * 1000 + $verse->verse;
                    $verse->_unmatched = true; // Note: these 'unmatched' verses are never highlighted
                    $agg[$bcv][$bible] = $verse;
                }
            }
        }

        ksort($agg, SORT_NUMERIC);

        foreach($agg as $bcv => $verses) {
            foreach($verses as $bible => $verse) {
                $results_new[$bible][] = $verse;
            }
        }

        return $results_new;
    }

    protected function _getCleanPagingData(\Illuminate\Pagination\LengthAwarePaginator $Paginator) 
    {
        $paging = $Paginator->toArray();
        unset($paging['data']);
        unset($paging['next_page_url']);
        unset($paging['prev_page_url']);
        return $paging;
    }

    protected function _canPaginate($data_format) 
    {
        $data_format = strtolower($data_format);
        $allowed     = ['passage', 'lite'];
        return in_array($data_format, $allowed);
    }

    protected function _buildPaginator($data, $per_page, $current_page)
    {
        $total = count($data);
        $offset = $per_page * ($current_page - 1);
        $data = array_slice($data, $offset, $per_page);
        $Paginator = new Paginator($data, $total, $per_page, $current_page);
        return $Paginator;
    }

    /**
     * Reduces a multi-Bible (parallel) search result set to only the verses on the requested
     * page, before the (relatively expensive) passage formatting runs. Pages are indexed by
     * the union of matched book/chapter/verse positions across all Bibles, matching the order
     * and count the post-format paginator would otherwise produce.
     *
     * @param array $results  Map of module => array of verse rows
     * @param int $page_limit
     * @param int $page
     * @return array{0: array, 1: int} [results limited to the page, total verse count (capped)]
     */
    protected function _sliceMultiBibleResultsToPage($results, $page_limit, $page)
    {
        $bcvs = [];

        foreach($results as $verses) {
            foreach($verses as $verse) {
                $bcv = $verse->book * 1000000 + $verse->chapter * 1000 + $verse->verse;
                $bcvs[$bcv] = true;
            }
        }

        ksort($bcvs, SORT_NUMERIC);
        $bcvs = array_keys($bcvs);

        // Mirror the parallel result ceiling applied when paginating post-format.
        $max = (int) config('bss.parallel_search_maximum_results');

        if($max && count($bcvs) > $max) {
            $bcvs = array_slice($bcvs, 0, $max);
        }

        $total  = count($bcvs);
        $offset = $page_limit * max(0, $page - 1);
        $window = array_fill_keys(array_slice($bcvs, $offset, $page_limit), true);

        $sliced = [];

        foreach($results as $bible => $verses) {
            $sliced[$bible] = [];

            foreach($verses as $verse) {
                $bcv = $verse->book * 1000000 + $verse->chapter * 1000 + $verse->verse;

                if(isset($window[$bcv])) {
                    $sliced[$bible][] = $verse;
                }
            }
        }

        return [$sliced, $total];
    }

    protected function _sanitizeInput($input, $parsing) 
    {
        $clean = array();
        $this->input_notices = [];

        foreach($parsing as $index => $s) {
            $value = NULL;

            if(array_key_exists($index, $input) && !empty($input[$index])) {
                switch($s['type']) {
                    case 'bool':
                        $value = (bool) $input[$index];
                        $value = (is_string($input[$index]) && ($input[$index] == 'false' || $input[$index] == 'off' || $input[$index] == 'no')) ? FALSE : $value;
                        break;
                    case 'array_string':
                    case 'string_array':
                        // This needs to be parsed here - just passing through now
                        $value = $input[$index];
                        break;
                    case 'int':
                        $value = (int) $input[$index];
                        break;                    
                    case 'int_pos':
                        $value = (int) $input[$index];
                        $value = $value < 0 ? NULL : $value;
                        break;
                    case 'int_bounded':
                        // Clamped rather than rejected so an oversized request
                        // still returns results, just not an unbounded query.
                        $value = (int) $input[$index];
                        $max = array_key_exists('max', $s) ? (int) $s['max'] : PHP_INT_MAX;
                        $value = ($value < 0) ? 0 : min($value, $max);
                        break;
                    case 'string':
                        $value = (string) $input[$index];
                        $value = self::sanitizeString($value);
                        break;
                    default:
                        if(is_string($value)) {
                            $value = self::sanitizeString($input[$index]);
                        }
                        else {
                            $value = $input[$index];
                        }
                }

                if($value !== NULL && array_key_exists('whitelist', $s)) {
                    $whitelisted = self::_applyWhitelist($value, $s['whitelist']);

                    if($whitelisted === NULL && array_key_exists('whitelist_error', $s)) {
                        $this->input_notices[$index] = [
                            'trans' => $s['whitelist_error'],
                            'props' => ['value' => $value],
                        ];
                    }

                    $value = $whitelisted;
                }
            }

            if(!$value && array_key_exists('default', $s)) {
                $clean[$index] = $s['default'];
            }
            elseif($value) {
                $clean[$index] = $value;
            }
        }

        return $clean;
    }

    /**
     * Raises the whitelist rejections _sanitizeInput() set aside, as non-fatal errors.
     *
     * Call it once the action is past its own hasErrors() bail-out: a substitution is not a
     * reason to refuse the request, and raising it any earlier would abandon the query the
     * caller did make.
     */
    protected function _raiseInputNotices(): void
    {
        foreach($this->input_notices as $notice) {
            $this->addTransError($notice['trans'], $notice['props'], 3);
        }

        $this->input_notices = [];
    }

    /**
     * Answers $value when the whitelist names it, and NULL when it does not.
     *
     * NULL rather than the whitelist's own spelling, so a rejected value is simply absent and
     * the field falls back to its default exactly as it would have if the caller had not sent
     * it at all. Whether the caller is told about that is the spec's business, not this
     * method's: a field carrying 'whitelist_error' has _sanitizeInput() raise it as a
     * non-fatal error, one without it falls back in silence.
     *
     * The comparison is case-insensitive and the caller's own casing is kept: 'EM' is the 'em'
     * element and has always been answered as '<EM>'. The Markdown markers have no case.
     *
     * @param mixed $value
     * @param array $whitelist
     * @return mixed|null
     */
    protected static function _applyWhitelist($value, array $whitelist)
    {
        if(!is_string($value)) {
            return in_array($value, $whitelist, TRUE) ? $value : NULL;
        }

        foreach($whitelist as $allowed) {
            if(is_string($allowed) && strcasecmp($value, $allowed) === 0) {
                return $value;
            }
        }

        return NULL;
    }

    public static function sanitizeString($str)
    {
        $str = trim($str);
        $str = strip_tags($str);
        $str = str_replace('\n', ' ', $str);
        $str = preg_replace('/\s+/', ' ', $str);
        return $str;
    }

    public function setDefaultDataType($type) 
    {
        $this->default_data_format = $type;
    }

    public function setDefaultPageAll($value) 
    {
        $this->default_page_all = (bool) $value;
    }

    // Detect and error for cases when there is an input, but it's effectively empty
    protected function checkSemiEmpty($value, $as = 'request') 
    {
        if(empty($value) || !is_string($value)) {
            // If it's actually empty, no error. Re: we have separate checks for this
            return true; 
        }
        
        $value_org = $value;
        $value = trim($value);
        $value = str_replace('_', ' ', $value);

        if(empty($value)) {
            // If it's actually empty, no error. Re: we have separate checks for this
            return true; 
        }

        if($as == 'search' || $as == 'request') {
            if(preg_match("/\p{L}/", $value)) {
                return true;
            }            
        }

        if($as == 'reference' || $as == 'request') {
            if(preg_match("/[\p{L}\d]/", $value)) {
                return true;
            }            
        }

        if($as == 'reference') {
            $tstr = 'errors.passage_not_found';
            $prop = ['passage' => $value_org];
        } else {
            $tstr = 'errors.invalid_search.general';
            $prop = ['search' => $value_org, 'loc' => 'EN 1'];
        }

        return $this->addTransError($tstr, $prop, 4);
    }

    public static function getHardcodedVersion() 
    {
        $app_configs = include(base_path('config/app.php'));
        return $app_configs['version'];
    }
    
    /**
     * Get's the version number of the production version of this API
     * Used for checking for updates
     * @return type
     */
    public static function getUpstreamVersion($verbose = FALSE) 
    {
        if(!config('app.phone_home')) {
            return FALSE;
        }

        $json = NULL;
        $url  = 'https://api.biblesupersearch.com/api/version';

        if($verbose) {
            $ver = explode('.', PHP_VERSION);
            $php_version = (int) $ver[0] . '.' . (int) $ver[1] . '.' . (int) $ver[2];
            $url .= '?pher='. $php_version;
        }

        if(ini_get('allow_url_fopen') == 1) {
            $json = file_get_contents($url);
        }

        // Attempt 2: Fall back to cURL
        if(!$json === FALSE && function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_HEADER, 0);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_URL, $url);
            // curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
            $json = curl_exec($ch);
            curl_close($ch);
        }

        if(!$json) {
            return NULL;
        }

        $results = json_decode($json);

        if($verbose) {
            $results->results->local_php_version = $php_version;
        }

        return $verbose ? $results->results : $results->results->version;
    }

    public static function triggerInvalidConfigError() 
    {
        
    }

    public static function isBibleEnabled($module) 
    {
        $Bible = Bible::findByModule($module);
        return($Bible && $Bible->installed && $Bible->enabled);
    }
}

