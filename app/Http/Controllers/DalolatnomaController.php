<?php

namespace App\Http\Controllers;

use App\Filters\V1\ApplicationFilter;
use App\Models\AktAmount;
use App\Models\Application;
use App\Models\CropsName;
use App\Models\CropsSelection;
use App\Models\Dalolatnoma;
use App\Models\GinBalles;
use App\Models\Humidity;
use App\Models\Sertificate;
use App\Models\TestPrograms;
use App\Models\DefaultModels\tbl_activities;
use App\Rules\DifferentsShtrixKod;
use App\Rules\EqualToyCount;
use App\Services\SearchService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class DalolatnomaController extends Controller
{
    public function search(Request $request, ApplicationFilter $filter, SearchService $service)
    {
        try {
            $names = getCropsNames();
            $states = getRegions();
            $years = getCropYears();
            $all_status = getAppStatus();

            return $service->search(
                $request,
                $filter,
                Application::class,
                [
                    'crops',
                    'tests.dalolatnoma.test_program.application.sifat_sertificate',
                    'tests.dalolatnoma.result.certificate',
                    'organization',
                    'prepared',
                    'crops.name',
                    'organization.area.region'
                ],
                compact('names', 'states', 'years', 'all_status'),
                'dalolatnoma.search',
                [Application::STATUS_ACCEPTED, Application::STATUS_FINISHED],
                true
            );
        } catch (\Throwable $e) {
            // Log the error for debugging
            \Log::error($e);
            return $this->errorResponse('An unexpected error occurred', [], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    //add
    public function add($id)
    {
        $test = TestPrograms::findOrFail($id);
        $selection = CropsSelection::get();
        $tara = optional(optional($test->application)->prepared)->tara;

        switch ($test->application->app_type) {
            case CropsName::CROP_TYPE_2:
                return view('dalolatnoma.chigit.add', compact('test', 'selection', 'tara'));
            case CropsName::CROP_TYPE_5:
                return view('dalolatnoma.conclusion.add', compact('test', 'selection', 'tara'));
            default:
                return view('dalolatnoma.add', compact('test', 'selection', 'tara'));
        }
    }
    public function store(Request $request)
    {
        $kod_toy = $request->input('kod_toy');
        
        if(getApplicationType() != CropsName::CROP_TYPE_5){
            $request->validate([
                'kod_toy.*.1' => 'required|numeric',
                'kod_toy.*.2' => ['required', 'numeric', new DifferentsShtrixKod(), new EqualToyCount()],
                'toy_count' => ['required', 'numeric', new EqualToyCount()],
                // 'kod_toy.*.4' => ['required', 'numeric', new EqualToyCount()],
            ]);
        }
   
        $this->authorize('create', Application::class);

        $data = $request->only([
            'test_id',
            'number',
            'selection_code',
            'toy_count',
            'amount',
            'party_number',
            'nav',
            'sinf',
            'tara',
            'date'
        ]);

        $date = $this->formatDate($data['date']);

        DB::transaction(function () use ($data, $date, $kod_toy) {
            // Create Dalolatnoma
            $dal = Dalolatnoma::create([
                'test_program_id' => $data['test_id'],
                'number' => $data['number'],
                'date' => $date,
                'selection_code' => isset($data['selection_code']) ? $data['selection_code'] : 99,
                'toy_count' => $data['toy_count'],
                'amount' => $data['amount'],
                'party' => $data['party_number'] ?? '',
                'nav' => $data['nav'] ?? 1,
                'sinf' => $data['sinf'] ?? 1,
                'tara' => $data['tara'] ?? 1,
            ]);

            if (getApplicationType() == CropsName::CROP_TYPE_1) {
                // Create Humidity
                Humidity::create([
                    'dalolatnoma_id' => $dal->id,
                    'number' => $data['number'],
                    'date' => $date,
                    'selection_code' => $data['selection_code'],
                    'toy_count' => $data['toy_count'],
                    'toy_amount' => ceil($data['toy_count'] / 10),
                    'party_number' => $data['party_number'],
                    'nav' => $data['nav'],
                    'sinf' => $data['sinf'],
                ]);
            }

            if(getApplicationType() != CropsName::CROP_TYPE_5){
                // Process GinBalles and AktAmount
                $balls = $this->prepareGinBalles($dal->id, $kod_toy);
                $amounts = $this->prepareAktAmount($dal->id, $kod_toy);

                // Insert GinBalles and AktAmount in batches
                GinBalles::insert($balls);
                AktAmount::insert($amounts);
                
            }
            
                // Log user activity
                $this->logActivity($dal->id, Auth::user()->id);
        });

        if(getApplicationType() == CropsName::CROP_TYPE_5){
            return redirect('/product-conclusion/list')->with('message', 'Successfully Created');
        }
        return redirect('/akt_amount/search');
    }


    //update
    public function edit($id)
    {
        $result = Dalolatnoma::findOrFail($id);

        if (!$result->isEditableBy(Auth::user())) {
            return $this->certificateIssuedRedirect('/dalolatnoma/search');
        }

        $test = TestPrograms::find($result->test_program_id);
        $certificate =  Sertificate::where('final_result_id', '=', $result->id)->first();
        $gin_balles = GinBalles::where('dalolatnoma_id', $id)->get();
        $selection = CropsSelection::get();

        switch ($test->application->app_type) {
            case CropsName::CROP_TYPE_2:
                return view('dalolatnoma.chigit.edit', compact('test', 'result', 'certificate', 'gin_balles', 'selection'));
            case CropsName::CROP_TYPE_5:
                return view('dalolatnoma.conclusion.edit', compact('test', 'result', 'certificate', 'gin_balles', 'selection'));
            default:
                return view('dalolatnoma.edit', compact('test', 'result', 'certificate', 'gin_balles', 'selection'));
        }
    }

    public function update2($id, Request $request)
    {
        $dalolatnoma = Dalolatnoma::findOrFail($id);

        if (!$dalolatnoma->isEditableBy(Auth::user())) {
            return $this->certificateIssuedRedirect('/dalolatnoma/search');
        }

        $dalolatnoma->number = $request->input('number');

        if ($dalolatnoma->date != $request->input('date')) {
            $dalolatnoma->date = $this->formatDate($request->input('date'));
        }

        $dalolatnoma->selection_code = $request->input('selection_code') ?? 99;
        $dalolatnoma->toy_count = $request->input('toy_count');
        $dalolatnoma->amount = $request->input('amount');
        $dalolatnoma->party = $request->input('party_number') ?? '';
        // $dalolatnoma->amount2 = $request->input('amount2');
        $dalolatnoma->save();


        return redirect('/dalolatnoma/search')->with('message', 'Successfully Created');
    }
    // application update
    public function update($id, Request $request)
    {
        $dalolatnoma = Dalolatnoma::findOrFail($id);

        if (!$dalolatnoma->isEditableBy(Auth::user())) {
            return $this->certificateIssuedRedirect('/dalolatnoma/search');
        }

        $kod_toy = $request->input('kod_toy');

        $request->validate([
            'kod_toy.*.1' => 'required|numeric',
            'kod_toy.*.2' => ['required', 'numeric', new DifferentsShtrixKod(), new EqualToyCount()],
            'toy_count' => ['required', 'numeric', new EqualToyCount()],
            'kod_toy.*.4' => ['required', 'numeric', new EqualToyCount()],
        ]);

        $user = Auth::user();

        $codesChanged = DB::transaction(function () use ($dalolatnoma, $request, $kod_toy) {
            $this->updateDalolatnoma($dalolatnoma, $request);

            $oldBalles = $dalolatnoma->gin_balles()->orderBy('id')->get();
            $this->updateGinBalles($dalolatnoma->id, $kod_toy);
            $newBalles = $dalolatnoma->gin_balles()->orderBy('id')->get();

            $ranges = fn($balles) => $balles
                ->map(fn($b) => [(int) $b->from_number, (int) $b->to_number, (int) $b->from_toy, (int) $b->to_toy])
                ->all();

            if ($ranges($oldBalles) === $ranges($newBalles)) {
                return false;
            }

            $this->syncAktAmount($dalolatnoma, $oldBalles, $newBalles);

            return true;
        });

        // Log the user activity
        $this->logActivity($dalolatnoma->id, $user->id);

        // HVI results are matched to bales by shtrix kod, so the ones loaded for the old codes no longer apply
        if ($codesChanged && $dalolatnoma->clamp_data()->exists()) {
            return redirect('/dalolatnoma/search')
                ->with('message', "Saqlandi. Shtrix kodlar o'zgardi, HVI ma'lumotlarini tekshirib, qayta yuklang");
        }

        return redirect('/dalolatnoma/search')->with('message', 'Successfully Updated');
    }

    public function view($id)
    {
        $tests = Dalolatnoma::find($id);

        $date = Carbon::parse($tests->date);

        $uzbekMonthNames = [
            '01' => 'yanvar',
            '02' => 'fevral',
            '03' => 'mart',
            '04' => 'aprel',
            '05' => 'may',
            '06' => 'iyun',
            '07' => 'iyul',
            '08' => 'avgust',
            '09' => 'sentabr',
            '10' => 'oktabr',
            '11' => 'noyabr',
            '12' => 'dekabr'
        ];

        $my_date = $date->isoFormat("D") . ' - ' . $uzbekMonthNames[$date->isoFormat("MM")] . ' ' . $date->isoFormat("Y");

         switch ($tests->test_program->application->app_type) {
            case CropsName::CROP_TYPE_2:
                return view('dalolatnoma.chigit.show', ['result'=>$tests, 'date'=>$my_date]);
            case CropsName::CROP_TYPE_5:
                return view('dalolatnoma.conclusion.show', ['result'=>$tests, 'date'=>$my_date]);
            default:
                return view('dalolatnoma.show', ['result'=>$tests, 'date'=>$my_date]);
        }
    }
    public function myadd()
    {
        $amounts = [];

        for ($j = 70575; $j <= 70634; $j++) {
            $amounts[] = [
                'dalolatnoma_id' => 415,
                'shtrix_kod' => $j,
            ];
        }

        DB::transaction(function () use ($amounts) {
            AktAmount::insert($amounts);
        });
    }
    public function tara_edit($id)
    {
        $result = Dalolatnoma::findOrFail($id);

        if (!$result->isEditableBy(Auth::user())) {
            return $this->certificateIssuedRedirect('/akt_amount/search');
        }

        return view('dalolatnoma.tara_edit', compact('result'));
    }


    // application update

    public function tara_store($id, Request $request)
    {
        $result = Dalolatnoma::findOrFail($id);

        if (!$result->isEditableBy(Auth::user())) {
            return $this->certificateIssuedRedirect('/akt_amount/search');
        }

        $result->tara = $request->input('tara');
        $result->save();

        return redirect('/akt_amount/search')->with('message', 'Successfully Updated');
    }

    private function certificateIssuedRedirect(string $url)
    {
        return redirect($url)
            ->with('message', "Sertifikat tasdiqlangan, dalolatnomani faqat admin o'zgartira oladi");
    }

    private function formatDate(string $date): string
    {
        return join('-', array_reverse(explode('-', $date)));
    }

    private function prepareGinBalles(int $dalolatnomaId, array $kod_toy): array
    {
        $balls = [];
        foreach ($kod_toy as $toy) {
            if ($toy[0] && $toy[1] && $toy[2] && $toy[3]) {
                $balls[] = [
                    'dalolatnoma_id' => $dalolatnomaId,
                    'from_number' => $toy[0],
                    'to_number' => $toy[1],
                    'from_toy' => $toy[2],
                    'to_toy' => $toy[3],
                ];
            }
        }
        return $balls;
    }

    private function prepareAktAmount(int $dalolatnomaId, array $kod_toy): array
    {
        $amounts = [];
        foreach ($kod_toy as $toy) {
            for ($j = $toy[0]; $j <= $toy[1]; $j++) {
                $amounts[] = [
                    'dalolatnoma_id' => $dalolatnomaId,
                    'shtrix_kod' => $j,
                ];
            }
        }
        return $amounts;
    }

    /**
     * Rebuilds akt_amount for the new shtrix kod ranges, keeping the weights already entered.
     * Same number of bales: weights move by position in toy order (toys may be renumbered too).
     * Different number: weights follow the toy number; weights of removed toys are dropped.
     */
    private function syncAktAmount(Dalolatnoma $dalolatnoma, $oldBalles, $newBalles): void
    {
        $rowsByCode = $dalolatnoma->akt_amount()->orderBy('id')->get()->groupBy('shtrix_kod');

        $oldBales = $this->balesInToyOrder($oldBalles);
        $newBales = $this->balesInToyOrder($newBalles);
        $sameCount = count($oldBales) === count($newBales);

        $rows = [];
        foreach ($oldBales as $position => $bale) {
            $row = optional($rowsByCode->get($bale['shtrix_kod']))->shift();
            if ($row) {
                $rows[$sameCount ? $position : $bale['toy']][] = $row;
            }
        }

        $amounts = [];
        foreach ($newBales as $position => $bale) {
            $key = $sameCount ? $position : $bale['toy'];
            $row = empty($rows[$key]) ? null : array_shift($rows[$key]);

            $amounts[] = [
                'id' => optional($row)->id,
                'dalolatnoma_id' => $dalolatnoma->id,
                'shtrix_kod' => $bale['shtrix_kod'],
                'amount' => optional($row)->amount,
            ];
        }

        $dalolatnoma->akt_amount()->delete();
        // Rows that keep their id go first, so generated ids can't collide with them
        foreach (collect($amounts)->partition(fn($amount) => $amount['id'] !== null) as $group) {
            foreach ($group->chunk(1000) as $chunk) {
                AktAmount::insert($chunk->values()->all());
            }
        }
    }

    // Every bale of the ranges as [toy, shtrix_kod], sorted by toy number
    private function balesInToyOrder($balles): array
    {
        $bales = [];
        foreach ($balles as $ball) {
            for ($code = $ball->from_number; $code <= $ball->to_number; $code++) {
                $bales[] = [
                    'toy' => $ball->from_toy + ($code - $ball->from_number),
                    'shtrix_kod' => $code,
                ];
            }
        }
        // usort is stable, so equal toy numbers stay in range order
        usort($bales, fn($a, $b) => $a['toy'] <=> $b['toy']);

        return $bales;
    }

    private function updateDalolatnoma(Dalolatnoma $dalolatnoma, Request $request)
    {
        $dalolatnoma->number = $request->input('number');

        if ($dalolatnoma->date != $request->input('date')) {
            $dalolatnoma->date = $this->formatDate($request->input('date'));
        }

        $dalolatnoma->selection_code = $request->input('selection_code');
        $dalolatnoma->toy_count = $request->input('toy_count');
        $dalolatnoma->amount = $request->input('amount');
        $dalolatnoma->party = $request->input('party_number');
        $dalolatnoma->nav = $request->input('nav');
        $dalolatnoma->sinf = $request->input('sinf');
        $dalolatnoma->tara = $request->input('tara');
        $dalolatnoma->save();
    }

    private function updateGinBalles(int $dalolatnomaId, array $kod_toy)
    {
        foreach ($kod_toy as $item) {
            $conditions = ['id' => $item[0]];
            $data = [
                'dalolatnoma_id' => $dalolatnomaId,
                'from_number' => $item[1],
                'to_number' => $item[2],
                'from_toy' => $item[3],
                'to_toy' => $item[4],
            ];

            GinBalles::updateOrCreate($conditions, $data);
        }
    }


    private function logActivity(int $dalolatnomaId, int $userId): void
    {
        tbl_activities::create([
            'ip_adress' => $_SERVER['REMOTE_ADDR'],
            'user_id' => $userId,
            'action_id' => $dalolatnomaId,
            'action_type' => 'new_dalolatnoma',
            'action' => "Dalolatnoma qo'shildi",
            'time' => now(),
        ]);
    }
}
