<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Http\Request;
//use Illuminate\Http\Response;
use App\Http\Responses\Response;
use App\Http\Controllers\Controller;
use App\Models\Bible;
use App\Models\Language;
use App\Models\VolumeAttr;
use App\Models\VolumeTypes\Strongs;
use App\Helpers;
use Validator;
use Illuminate\Support\Facades\DB;

class BibleController extends Controller
{
    public function __construct() 
    {
        parent::__construct();
        $this->middleware('install');
        $this->middleware('auth:100');
        $this->middleware('migrate')->only('index');
        $this->middleware('dev_tools')->only('export', 'meta');
    }

    /**
     * Display a listing of the resource.
     * In this case, a page with a grid
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        Bible::updateNeedsUpdate();
        Bible::populateBibleTable();
        
        $bootstrap = $this->getAdminBootstrap();
        $bootstrap->strongs_dictionaries = Strongs::availableDictionaries();
        $bootstrap = $this->encodeBootstrap($bootstrap);

        return view('admin.bibles', ['bootstrap' => $bootstrap]);
    }

    public function grid(Request $request)
    {
        $data = $request->toArray();
        $rows = $postfilters = [];
        $rows_per_page = (int) $data['rows'];
        $page          = (int) $data['page'];

        $sortable_fields = [
            'name', 
            'shortname', 
            'module', 
            'year', 
            'lang', 
            'copy', 
            'enabled', 
            'installed', 
            'official', 
            'research',
            'rank',
            'audio_enable',
        ];

        if (!in_array($data['sidx'], $sortable_fields)) {
            $data['sidx'] = 'rank';
        }

        if (!in_array(strtoupper($data['sord']), ['ASC', 'DESC'])) {
            $data['sord'] = 'ASC';
        }

        if($data['sidx'] == 'lang') {
            $data['sidx'] = 'languages.name';
        }        
        else if($data['sidx'] == 'copy') {
            $data['sidx'] = 'copyrights.name';
        }
        else {
            $data['sidx'] = 'bibles.' . $data['sidx'];
        }

        $Query = Bible::select('bibles.*', 'languages.name AS lang', 'copyrights.name AS copy')
            ->leftJoin('languages', 'bibles.lang_short', 'languages.code')
            ->leftJoin('copyrights', 'bibles.copyright_id', 'copyrights.id')
            ->orderBy($data['sidx'], $data['sord']);

        if(array_key_exists('_search', $data) && $data['_search'] == 'true') {
            Helpers::buildGridSearchQuery($data, $Query, [
                'lang' => 'bibles.lang_short', 
                'copy' => 'bibles.copyright_id', 
                'name' => 'bibles.name',
                'rank' => 'bibles.rank',
                'has_module_file' => 'POSTFILTER',
            ]);
            
            $postfilters = $data['_post_filters'];
        } else {
            $searchable = [
                'name' => [
                    // 'field' => 'bibles.name',
                    'type'  => 'str_inside',
                ],
                'shortname' => [
                    'field' => 'bibles.shortname',
                    'type'  => 'str_start',
                ],
                'module' => [
                    'field' => 'bibles.module',
                    'type'  => 'str_inside',
                ],                        
                'year' => [
                    'field' => 'bibles.year',
                    'type'  => 'str_inside',
                ],                  
                'lang' => [
                    'field' => 'bibles.lang_short',
                    'type'  => 'str_exact',
                ],                    
                'copyright_id' => [
                    'field' => 'bibles.copyright_id',
                    'type'  => 'int',
                ],                   
                'enabled' => [
                    'field' => 'bibles.enabled',
                    'type'  => 'int',
                ],                
                'installed' => [
                    'field' => 'bibles.installed',
                    'type'  => 'int',
                ],                   
                'official' => [
                    'field' => 'bibles.official',
                    'type'  => 'int',
                ],                         
                'research' => [
                    'field' => 'bibles.research',
                    'type'  => 'int',
                ],
                'audio_enable' => [
                    'field' => 'bibles.audio_enable',
                    'type'  => 'bool',
                ],
                'has_module_file' => [
                    'field' => 'bibles.official',
                    'type'  => 'postfilter',
                ],            
            ];

            $postfilters = [];

            foreach($searchable as $key => $f) {            
                if(isset($data[$key]) && ($data[$key] || $data[$key] == 0)) {
                    $field = $f['field'] ?? 'bibles.' . $key;

                    switch($f['type']) {
                        case 'postfilter':
                            $postfilters[$key] = $data[$key];
                            break;           
                        case 'str_inside':
                            $Query->where($field, 'LIKE', '%' . $data[$key] . '%');
                            break;                        
                        case 'int':
                            $Query->where($field, (int)$data[$key]);
                            break;
                        case 'bool':
                            // Yes matches any non-zero flag, No only zero
                            $Query->where($field, (int) $data[$key] ? '!=' : '=', 0);
                            break;
                        case 'str_exact':
                            $Query->where($field, $data[$key]);
                            break;
                        case 'str_start':
                        default:
                            $Query->where($field, 'LIKE', $data[$key] . '%');
                    }
                }
            }
        }

        $has_post_filter = empty($postfilters) ? FALSE : TRUE;
        $has_file_filter = NULL;

        if(array_key_exists('has_module_file', $postfilters) && $postfilters['has_module_file'] != '_no_rest_') {
            $has_file_filter = (int) $postfilters['has_module_file'];
        }

        $Bibles = ($has_post_filter) ? $Query->get() : $Query->paginate($rows_per_page);

        foreach($Bibles as $Bible) {
            $row = $Bible->getAttributes();
            unset($row['description']);
            $row['has_module_file'] = $Bible->hasModuleFile() ? 1 : 0;
            $row['needs_update']    = $Bible->needsUpdate()   ? 1 : 0;

            if($has_file_filter === 1 && $row['has_module_file'] == 0 || $has_file_filter === 0 && $row['has_module_file'] == 1) {
                continue;
            }

            $rows[] = $row;
        }

        if($has_post_filter) {
            $page   = ($page < 1) ? 1 : $page;
            $offset = $rows_per_page * ($page - 1);
            $count  = count($rows);
            $rows   = array_slice($rows, $offset, $rows_per_page);

            $resp = [
                'total'     => ceil($count / $rows_per_page),
                'page'      => $page,
                'rows'      => $rows,
                'records'   => $count,
                'post'      => TRUE,
            ];
        }
        else {
            $resp = [
                'total'     => $Bibles->lastPage(),
                'page'      => $Bibles->currentPage(),
                'rows'      => $rows,
                'records'   => $Bibles->total(),
                'post'      => FALSE,
            ];
        }

        return response($resp, 200);
    }

    public function languages(Request $request) 
    {
        $Languages = Bible::select('languages.code', 'languages.name')
            ->leftJoin('languages', 'bibles.lang_short', 'languages.code')
            ->groupBy('languages.id')->orderBy('languages.name')->get();

        return response(['languages' => $Languages], 200);
    }    

    public function copyrights(Request $request) 
    {
        $Languages = Bible::select('copyrights.id', 'copyrights.name')
            ->leftJoin('copyrights', 'bibles.copyright_id', 'copyrights.id')
            ->groupBy('copyrights.id')->orderBy('copyrights.name')->get();

        return response(['copyrights' => $Languages], 200);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create() 
    {
        return response('Not Implemented', 501);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request) 
    {
        return $this->_save($request, NULL);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id) 
    {
        $Bible = Bible::findOrFail($id);

        $Language = Language::findByCode($Bible->lang_short);

        $resp = new \stdClass();
        $resp->success = TRUE;
        $resp->Bible   = $Bible->attributesToArray();
        $resp->Bible['audio_structure'] = $Bible->audio_structure ?: 'chapters';
        $resp->Bible['has_module_file'] = $Bible->hasModuleFile() ? 1 : 0;
        $resp->Bible['tts_api_voices'] = \App\TextToSpeech\TtsAbstract::getAllApiVoicesByLanguage($Language->code, $Language->tts_api);
        $resp->Bible['strongs_dictionary'] = $this->getStrongsDictionary($Bible);

        return new Response($resp, 200);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id) 
    {
        return response('Not Implemented', 501);
        
        $Bible = Bible::findByModule($id);

        if(!$Bible) {
            $Bible = Bible::findOrFail($id);
        }

        return $this->editHelper($Bible->id);
    }

    public function editHash() 
    {
        return $this->editHelper(0);
    }

    protected function editHelper($bibleId = null) 
    {
        Bible::populateBibleTable();
        $ImportManagerClass = Helpers::find('\App\ImportManager');

        $bootstrap = new \stdClass;
        $bootstrap->devToolsEnabled  = (bool) config('bss.dev_tools');
        $bootstrap->premToolsEnabled = config('app.premium');
        $bootstrap->maxUploadSize    = Helpers::maxUploadSize('both');
        $bootstrap->languages  = \App\Models\Language::orderBy('name', 'asc')->get();
        $bootstrap->importers  = $ImportManagerClass::getImportersList();
        $bootstrap->copyrights = [];

        $bootstrap->bibleId = $bibleId;
        
        foreach(\App\Models\Copyright::all() as $Copyright) {
            $data = $Copyright->getAttributes();
            $data['copyright_statement_processed'] = $Copyright->getProcessedCopyrightStatement();
            $bootstrap->copyrights[] = $data;
        }

        $bootstrap = $this->encodeBootstrap($bootstrap);

        return view('admin.bible_editor', ['bootstrap' => $bootstrap]);
    }

    /**
     * Update the specified resource in storage.
     * Use PUT verb
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id) 
    {
        return $this->_save($request, $id);
    }

    /**
     * Remove the specified resource from storage.
     * Use DELETE verb
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id) 
    {
        $Bible = Bible::findOrFail($id);

        $resp = new \stdClass();
        $resp->success = TRUE;
        
        if($Bible->module == config('bss.defaults.bible')) {
            $resp->success = FALSE;
            $resp->errors = ['Cannot delete the default Bible'];
            return new Response($resp, 401);
        }

        if($Bible->official) {
            $resp->success = FALSE;
            $resp->errors = ['Cannot delete an official Bible'];
            return new Response($resp, 401);
        }        

        // One lock throughout: an install starting between the uninstall and the delete would
        // orphan the verses table it builds
        $deleted = $Bible->runWithInstallLock(function() use ($Bible): bool {
            if(!$Bible->uninstall()) {
                return FALSE;
            }

            $Bible->deleteRenderedFiles();
            $Bible->deleteModuleFile(FALSE);
            $Bible->delete();

            return TRUE;
        });

        if(!$deleted) {
            if($deleted === NULL) {
                $Bible->addInstallLockError();
            }

            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
            return new Response($resp, 200);
        }

        // if($Bible->hasErrors()) {
        //     $resp->success = FALSE;
        //     $resp->errors  = $Bible->getErrors();
        // }

        return new Response($resp, 200);
    }

    protected function _save(Request $request, $id = NULL) 
    {
        $resp = new \stdClass();

        $BibleClass = Helpers::find('\App\Models\Bible');

        $isNew = (bool) $id ? FALSE : TRUE;

        if($id) {
            $Bible = Bible::findOrFail($id);
        }
        else {
            $Bible = new Bible();
        }

        
        $rules = $BibleClass::getUpdateRules($id);
        $data  = $request->only(array_keys($rules));

        // $request->validate($rules); // This breaks, even though docs say it will return 422 with JSON data for an AJAX request

        // The default Strong's dictionary is a volumes_attr row, not a bibles column, so it is
        // validated alongside but kept out of fill().  Left alone when the request omits it.
        $has_strongs = $request->has('strongs_dictionary');
        $strongs     = $request->input('strongs_dictionary');
        $old_module  = $isNew ? NULL : (string) $Bible->module;
        $stored      = $isNew ? NULL : $this->getStrongsDictionary($Bible);

        $v = Validator::make(
            $data + ['strongs_dictionary' => $strongs],
            $rules + ['strongs_dictionary' => Strongs::selectionRules($stored)]
        );

        if($v->fails()) {
            $resp->success = FALSE;
            $resp->errors = $v->errors();
            return new Response($resp, 422);
        }

        $save = function() use ($Bible, $data, $old_module, $has_strongs, $strongs, $stored): bool {
            $this->_saveBible($Bible, $data, $old_module, $has_strongs, $strongs, $stored);
            return TRUE;
        };

        // As setModuleAttribute() will store it, so the lock taken is the one for the saved name
        $new_module = strtolower((string) ($data['module'] ?? ''));

        // An existing Bible is saved under its install lock - and a rename under the new name's
        // too - so that a request that loaded it before another renamed or deleted it is refused
        // rather than writing its settings under the old name.  A rename is also checked again
        // there: validation's check is only a snapshot.
        $saved = ($old_module === NULL) ? $save()
            : $Bible->runWithRenameLock($new_module, function() use ($Bible, $new_module, $save): bool {
                if($Bible->installed && $new_module !== strtolower((string) $Bible->module)) {
                    $Bible->addError('The module cannot be changed while the Bible is installed.', 4);
                    return FALSE;
                }

                return $save();
            });

        if(!$saved) {
            $saved === NULL && $Bible->addInstallLockError();
            $resp->success = FALSE;
            $resp->errors  = ['module' => $Bible->getErrors()];
            return new Response($resp, 422);
        }

        $resp->success = TRUE;
        $resp->Bible   = $Bible->attributesToArray();
        $resp->Bible['strongs_dictionary'] = $this->getStrongsDictionary($Bible);

        return new Response($resp, 200);
    }

    /**
     * Fill and save a validated Bible, with its Strong's dictionary setting.
     *
     * @param array<string, mixed> $data the validated request data
     */
    protected function _saveBible(Bible $Bible, array $data, ?string $old_module, bool $has_strongs, mixed $strongs, ?string $stored): void
    {
        // One transaction: a Bible renamed without its dictionary setting would lose it
        DB::transaction(function() use ($Bible, $data, $old_module, $has_strongs, $strongs, $stored) {
            $Bible->fill($data);
            $Bible->save();

            if($old_module !== NULL) {
                VolumeAttr::renameModule(VolumeAttr::TYPE_BIBLE, $old_module, (string) $Bible->module);
            }

            if($has_strongs) {
                ($strongs === NULL || $strongs === '')
                    ? VolumeAttr::unsetAttr(VolumeAttr::TYPE_BIBLE, (string) $Bible->module, Strongs::BIBLE_ATTR)
                    : VolumeAttr::setAttr(VolumeAttr::TYPE_BIBLE, (string) $Bible->module, Strongs::BIBLE_ATTR, $strongs);

                Strongs::touchModules($stored, ($strongs === '') ? NULL : $strongs);
            }
        });
    }

    public function enable(Request $request, $id) 
    {
        $Bible = Bible::findOrFail($id);

        $resp = [
            'success' => $Bible->enable(),
        ];

        if(!$resp['success']) {
            $resp['errors'] = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }

    public function disable(Request $request, $id) 
    {
        $Bible = Bible::findOrFail($id);
        $resp = new \stdClass;
        $resp->success = TRUE;
        
        if($Bible->module == config('bss.defaults.bible')) {
            $resp->success = FALSE;
            $resp->errors  = ['Cannot disable default Bible'];
            return new Response($resp, 422);
        }
        elseif(!$Bible->disable()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }

    public function install(Request $request, $id) 
    {
        $Bible = Bible::findOrFail($id);
        $data  = $request->toArray();
        $enable = (array_key_exists('enable', $data) && $data['enable']);
        $Bible->install(FALSE, $enable);

        $resp = new \stdClass();
        $resp->success = TRUE;

        if($Bible->hasErrors()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }    

    public function updateModule(Request $request, $id) 
    {
        $Bible  = Bible::findOrFail($id);
        $resp = new \stdClass();
        $resp->success = TRUE;

        $needed = TRUE;

        // One lock throughout, so that nothing else installs or uninstalls the Bible partway
        $updated = $Bible->runWithInstallLock(function() use ($Bible, &$needed): bool {
            if(!$Bible->needsUpdate()) {
                $needed = FALSE;
                return FALSE;
            }

            // On failure, don't mark the module as updated
            if(!$Bible->verses()->reinstall()) {
                $Bible->addError('Could not load the new module file, so the current verses were left in place', 4);
                return FALSE;
            }

            // Nor here: the verses are new but the settings are not, so it still needs updating
            if(!$Bible->revertMetaInfo()) {
                $Bible->addError('The verses were updated, but not the Bible\'s other information.  Please try again.', 4);
                return FALSE;
            }

            $Bible->installed_at = date('Y-m-d H:i:s');
            $Bible->module_updated_at = date('Y-m-d H:i:s');
            $Bible->needs_update = 0;
            $Bible->save();

            return TRUE;
        });

        if(!$needed) {
            $resp->success = FALSE;
            $resp->errors  = ['No update needed.'];
            return new Response($resp, 422);
        }

        if($updated === NULL) {
            $Bible->addInstallLockError();
        }

        if($Bible->hasErrors()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }

    public function uninstall(Request $request, $id) 
    {
        $Bible = Bible::findOrFail($id);
        $resp  = new \stdClass();
        $resp->success = TRUE;
        
        if($Bible->module == config('bss.defaults.bible')) {
            $resp->success = FALSE;
            $resp->errors  = ['Cannot uninstall default Bible.'];
            return new Response($resp, 422);
        }

        $Bible->uninstall();

        if($Bible->hasErrors()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }

    public function test(Request $request, $id) 
    {
        $Bible = Bible::findOrFail($id);
        $Engine = new \App\Engine;
        $Engine->allow_disabled_bibles = TRUE;
        $resp = new \stdClass();
        $resp->success  = FALSE;

        if(!$Bible->installed) {
            $resp->errors = ['Not installed or enabled, so can\'t test!'];
            return new Response($resp, 200);
        }

        // if(!$Bible->enabled) {
        //     $resp->errors = ['Not enabled, so can\'t test!'];
        //     return new Response($resp, 200);
        // }

        $lb = '<br />';

        // Tests a Bible to make sure it has data
        // Only ONE test has to pass for it to be successful
        $tests = [
            ['label' => 'First Verse', 'ref' => 'Genesis 1:1'],
            ['label' => 'OT Chapter', 'ref' => 'Psalm 23'],
            ['label' => 'OT Book', 'ref' => 'Obadiah'],
            ['label' => 'Last verse of OT', 'ref' => 'Malachi 4:6'],
            ['label' => 'First verse of NT', 'ref' => 'Matthew 1:1'],
            ['label' => 'Red Letter Test (note: text won\'t actually be red here)', 'ref' => 'Matthew 5:3-5'],
            ['label' => 'NT Chapter', 'ref' => 'Philippians 3'],
            ['label' => 'NT Book', 'ref' => '2 John'],
            ['label' => 'Last Verse', 'ref' => 'Revelation 22:21'],
        ];

        // The test output is composed as HTML and rendered with v-html client-side
        // (see ActionDialog.vue.js). Structural markup below is developer-authored;
        // every interpolated value must be escaped here so it cannot inject markup.
        // Tracked for removal: the API should not return HTML at all.
        $resp->messages = ['<b>Testing ' . e($Bible->name) . '</b>'];

        $response = $Engine->actionStatistics(['bible' => $Bible->module, 'reference' => 'John 3:16']);

        $resp->messages[] = 'Number of books: '     . e($response[ $Bible->module ]['full']['num_books']);
        $resp->messages[] = 'Number of chapters: '  . e($response[ $Bible->module ]['full']['num_chapters']);
        $resp->messages[] = 'Number of verses: '    . e($response[ $Bible->module ]['full']['num_verses']);
        $resp->messages[] = $lb;

        $response = $Engine->actionStatistics(['bible' => $Bible->module, 'reference' => '01B-39B']);

        $resp->messages[] = 'Number of OT books: '     . e($response[ $Bible->module ]['book']['num_books']);
        $resp->messages[] = 'Number of OT chapters: '  . e($response[ $Bible->module ]['book']['num_chapters']);
        $resp->messages[] = 'Number of OT verses: '    . e($response[ $Bible->module ]['book']['num_verses']);
        $resp->messages[] = $lb;        

        $response = $Engine->actionStatistics(['bible' => $Bible->module, 'reference' => '40B-66B']);

        $resp->messages[] = 'Number of NT books: '     . e($response[ $Bible->module ]['book']['num_books']);
        $resp->messages[] = 'Number of NT chapters: '  . e($response[ $Bible->module ]['book']['num_chapters']);
        $resp->messages[] = 'Number of NT verses: '    . e($response[ $Bible->module ]['book']['num_verses']);
        $resp->messages[] = $lb;

        foreach($tests as $test) {
            $Engine->resetErrors();
            $results = $Engine->actionQuery(['reference' => $test['ref'], 'bible' => $Bible->module, 'data_format' => 'minimal']);

            if(!$Engine->hasErrors()) {
                $resp->success = TRUE;
                $resp->messages[] = e($test['ref']) . ' (' . e($test['label']) . ')';

                foreach($results[$Bible->module] as $verse) {
                    $resp->messages[] = e($verse->verse) . ')) ' . e($verse->text);
                }
            }

            $resp->messages[] = $lb;
        }

        if(!$resp->success) {
            $resp->success = FALSE;
            $resp->errors  = $Engine->getErrors();
            $resp->message[] = 'No data found';
        }

        $resp->messages[] = '&nbsp;';
        $resp->messages[] = '&nbsp;';

        return new Response($resp, 200);
    }

    public function export(Request $request, $id) 
    {
        $Bible = Bible::findOrFail($id);

        if($Bible->official) {
            // This will automatically create a class fine for official Bibles if it doesn't exist
            Bible::getVerseClassNameByModule($Bible->module, TRUE);
        }

        $data  = $request->toArray();
        $over  = (array_key_exists('overwrite', $data) && $data['overwrite']);
        $Bible->export($over);

        $resp = new \stdClass();
        $resp->success = TRUE;

        if($Bible->hasErrors()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }

    public function meta(Request $request, $id) 
    {
        $Bible  = Bible::findOrFail($id);
        $data   = $request->toArray();
        $create = (array_key_exists('create_new', $data) && $data['create_new']);
        $Bible->updateMetaInfo($create);

        $resp = new \stdClass();
        $resp->success = TRUE;

        if($Bible->hasErrors()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }    

    public function revert(Request $request, $id) 
    {
        $Bible  = Bible::findOrFail($id);
        $data   = $request->toArray();
        $Bible->revertMetaInfo();

        $resp = new \stdClass();
        $resp->success = TRUE;

        if($Bible->hasErrors()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }

    public function research(Request $request, $id) 
    {
        $Bible  = Bible::findOrFail($id);
        $Bible->research = 1;
        $Bible->save();

        $resp = new \stdClass();
        $resp->success = TRUE;

        if($Bible->hasErrors()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }   

    public function unresearch(Request $request, $id) 
    {
        $Bible  = Bible::findOrFail($id);
        $Bible->research = 0;
        $Bible->save();

        $resp = new \stdClass();
        $resp->success = TRUE;

        if($Bible->hasErrors()) {
            $resp->success = FALSE;
            $resp->errors  = $Bible->getErrors();
        }

        return new Response($resp, 200);
    }

    public function uniqueCheck(Request $request) 
    {
        $data  = $request->toArray();

        $valid_fields = ['name', 'shortname', 'module'];
        $resp = new \stdClass();
        $resp->success = TRUE;
        $resp->errors = [];

        if(!array_key_exists('field_name', $data) || !in_array($data['field_name'], $valid_fields)) {
            $resp->success = FALSE;
            $resp->errors[] = 'Invalid or missing \'field_name\' attribute';
        } 
        else {

            $Query = Bible::where($data['field_name'], $data['value'])->where('id', '!=', (int) $data['id']);

            $Bible = $Query->first();

            if($Bible) {
                $resp->success = FALSE;
                $resp->errors[] = 'Duplicate found';
            }
        }

        return new Response($resp, $resp->success ? 200 : 401);
    }

    public function importCheck(Request $request) 
    {
        $resp = new \stdClass();
        $resp->success = TRUE;
        $resp->errors  = [];

        $Manager = Helpers::make('\App\ImportManager');
        $data    = $request->all();

        if($Manager->checkImportFile($data)) {
            $resp->bible = $Manager->parsed_attributes ?: [];
            $resp->file  = $Manager->sanitized_filename;
        }
        else {
            $resp->success = FALSE;
            $resp->errors = $Manager->getErrors();
        }

        return new Response($resp, $Manager->getHttpStatus());
    }

    public function import(Request $request) 
    {
        $resp = new \stdClass();
        $resp->success = TRUE;

        $ManagerClass   = Helpers::find('\App\ImportManager');
        $Manager        = new $ManagerClass();
        $bible_id       = $request->input('id', null);
        $Bible          = null;

        if($bible_id) {
            $Bible = Bible::findOrFail($bible_id);

            if($Bible->official) {
                $resp->success = FALSE;
                $resp->errors = ['Cannot overwrite official Bibles'];
                return new Response($resp, 422);
            }
        }

        $rules = $ManagerClass::getImportRules($bible_id);
        $data  = $request->only(array_keys($rules));

        $v = Validator::make($data, $rules);

        if($v->fails()) {
            $resp->success = FALSE;
            $resp->errors = $v->errors();
            return new Response($resp, 422);
        }

        if($Manager->importFile($data, $Bible)) {
            $resp->bible = $Manager->parsed_attributes ?: [];
        } else {
            $resp->success = FALSE;
            $resp->errors = $Manager->getErrors();
        }

        return new Response($resp, $Manager->getHttpStatus());
    }

    /**
     * The Bible's default Strong's dictionary (a module), if one is set
     */
    protected function getStrongsDictionary(Bible $Bible): ?string
    {
        return VolumeAttr::getAttr(VolumeAttr::TYPE_BIBLE, (string) $Bible->module, Strongs::BIBLE_ATTR);
    }
}
