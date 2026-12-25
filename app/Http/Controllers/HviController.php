<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessFile2;
use App\Jobs\ProcessFile3;
use App\Models\AktAmount;
use App\Models\Area;
use App\Models\ClampData;
use App\Models\CropsName;
use App\Models\Dalolatnoma;
use Carbon\Carbon;
use App\Models\GinBalles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\HviFiles;
use App\Models\Region;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\DefaultModels\MyTableReader;
use App\Jobs\ProcessHviFile;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use XBase\TableReader;

class HviController extends Controller
{
    //search
    public function list(Request $request)
    {
        $user = Auth::user();
        $city = $request->input('city');
        $crop = $request->input('crop');
        $from = $request->input('from');
        $till = $request->input('till');

        $apps= Region::with('organization')
            ->with('hvi_file.user');

        if ($user->branch_id == User::BRANCH_STATE ) {
            $user_city = $user->state_id;
            $apps = $apps->where('id', '=', $user_city);
        }

        $states = $apps->get();

        return view('hvi.list', compact('states','from','till','city','crop'));
    }
    //index
    public function add($id)
    {
        return view('hvi.add', compact('id'));
    }

    public function store(Request $request)
    {
        $state_id = $request->input('id');
        $user = Auth::user();

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $hvi = HviFiles::where('state_id', $state_id)->first();

            $table = new MyTableReader($file);
            $count = $table->getTotalCount();

            $gin_balles = $this->getGinBalles($state_id);

            $currentTime = now();

            if (!$hvi || $hvi->updated_at->diffInMinutes($currentTime) > 5 || $user->role == 'admin') {
                $filePath = $this->storeFile($file, $state_id);
                $this->processGinBalles($gin_balles, $filePath, $count, $state_id);
                $this->saveOrUpdateHvi($hvi, $filePath, $user->id, $count,$state_id);
            } else {
                $this->updateHvi($hvi, $user->id);
            }
        }
        return redirect('hvi/list')->with('message', 'Successfully Submitted');
    }

    //store HVI data of a single dalolatnoma
    public function storeForDalolatnoma(Dalolatnoma $dalolatnoma, Request $request)
    {
        if (!$request->hasFile('file')) {
            return redirect()->back()->with('message', 'Fayl yuklanmadi');
        }

        $prepared = optional(optional($dalolatnoma->test_program)->application)->prepared;
        $state_id = optional($prepared)->state_id;

        if (!$state_id) {
            return redirect()->back()->with('message', 'Zavodning viloyati aniqlanmadi');
        }

        $gin_balles = GinBalles::with('dalolatnoma.test_program.application.prepared')
            ->where('dalolatnoma_id', $dalolatnoma->id)
            ->get();

        if ($gin_balles->isEmpty()) {
            return redirect()->back()->with('message', 'Ushbu dalolatnoma uchun shtrix kodlar kiritilmagan');
        }

        $filePath = $this->storeFile($request->file('file'), $state_id);
        $this->processGinBalles($gin_balles, $filePath,$dalolatnoma->toy_count,$state_id);

        return redirect()->route('sertificate_protocol.clamp_data', $dalolatnoma)
            ->with('message', 'Successfully Submitted');
    }

    //delete HVI data of a single dalolatnoma (admin only)
    public function destroyForDalolatnoma(Dalolatnoma $dalolatnoma)
    {
        abort_unless(Auth::user()->isAdmin(), 403);

        $count = DB::table('clamp_data')
            ->where('dalolatnoma_id', $dalolatnoma->id)
            ->delete();

        return redirect()->route('sertificate_protocol.clamp_data', $dalolatnoma)
            ->with('message', $count . ' ta HVI ma\'lumoti o\'chirildi');
    }

    public function view($id)
    {
        $tests = ClampData::whereHas('dalolatnoma', function ($query) use ($id) {
            $query->whereHas('test_program', function ($query) use ($id) {
                $query->whereHas('application', function ($query) use ($id) {
                    $query->whereHas('organization', function ($query) use ($id) {
                        $query->whereHas('city', function ($query) use ($id) {
                            $query->where('state_id', '=', $id);
                        });
                    });
                });
            });
        })->paginate(100);

        return view('hvi.show', [
            'results' => $tests,
            'id' => $id
        ]);
    }

    //download the last uploaded HVI file of a region (admin only)
    public function download($id)
    {
        // abort_unless(Auth::user()->isAdmin(), 403);

        $hvi = HviFiles::where('state_id', $id)->first();

        if (!$hvi || !$hvi->path || !Storage::exists($hvi->path)) {
            return redirect('hvi/list')->with('message', 'Fayl topilmadi');
        }

        return Storage::download($hvi->path);
    }

    //add LClass data
    public function addLclass($id)
    {
        return view('hvi.add2', compact('id'));
    }

    //store LClass data
    public function storeLclass (Request $request)
    {
        $state_id = $request->input('id');
        $user = Auth::user();

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $hvi = HviFiles::where('state_id', $state_id)->first();


            $gin_balles = $this->getGinBalles($state_id);

            $filePath = $this->storeFile($file, $state_id);
            if(getApplicationType() == CropsName::CROP_TYPE_4){
                $this->processGinBallesForLClassLint($gin_balles, $filePath, $state_id);

            }else{
                $this->processGinBallesForLClass($gin_balles, $filePath, $state_id);

            }
            $this->updateHvi($hvi, $user->id);

        }
        return redirect('hvi/list')->with('message', 'Successfully Submitted');
    }


    private function getGinBalles($state_id)
    {
        return GinBalles::with('dalolatnoma.test_program.application.prepared')
            ->whereHas('dalolatnoma.test_program.application.prepared', function ($query) use ($state_id) {
                $query->where('state_id', '=', $state_id);
            })
            ->whereHas('dalolatnoma.clamp_data', function ($query) {
                $query->havingRaw('COUNT(*) != dalolatnoma.toy_count');
            })
            ->get();
    }

    private function storeFile($file, $state_id)
    {
        //unique name, so a new upload does not replace the file of a job that is still waiting
        $name = now()->format('Ymd_His') . '_' . Str::random(6) . '_' . $file->getClientOriginalName();

        return $file->storeAs('uploads/' . $state_id, $name);
    }

    private function processGinBalles($gin_balles, $filePath, $count, $state_id)
    {
        $state = Region::find($state_id);
        $ranges = [];

        foreach ($gin_balles as $balles) {
            $gin_id = 1000 * $state->clamp_id + $balles->dalolatnoma->test_program->application->prepared->kod;
            $ranges[] = [$balles->dalolatnoma_id, $gin_id, $balles->from_number, $balles->to_number];
        }

        //one job per file: the file is read once for all dalolatnomas
        if ($ranges) {
            ProcessHviFile::dispatch($filePath, $ranges);
        }
    }
    private function processGinBallesForLClass($gin_balles, $filePath, $state_id)
    {
        foreach ($gin_balles as $balles) {
            if($balles->dalolatnoma->clamp_data()->count() != 0){
                $state = Region::find($state_id);
                $gin_id = 1000 * $state->clamp_id + $balles->dalolatnoma->test_program->application->prepared->kod;

                // Load the spreadsheet file
//                $file = storage_path('app/' . $filePath);
//                $spreadsheet = IOFactory::load($file);
//                $worksheet = $spreadsheet->getActiveSheet();
//
//                // Parse Excel data into an array
//                $excelData = $this->parseWorksheet($worksheet);
//
//                // Retrieve existing clamped data
//                $clampedData = $this->getClampedData($balles,$gin_id);
//
//                // Process the data and prepare for insertion or updates
//                [$dataToInsert, $dataToUpdate] = $this->processExcelData($excelData, $clampedData,$gin_id,$balles);
//
//                // Perform bulk insertion for new records
//                if (!empty($dataToInsert)) {
//                    ClampData::insert($dataToInsert);
//                }
//
//                // Update existing records
//                foreach ($dataToUpdate as $update) {
//                    $this->updateClampedData($update,$balles);
//                }

                ProcessFile2::dispatch([
                    'path' => $filePath,
                    'balles' => $balles,
                    'gin_id' => $gin_id,
                ]);
            }
        }
    }
    private function processGinBallesForLClassLint($gin_balles, $filePath, $state_id)
    {
        foreach ($gin_balles as $balles) {
                $state = Region::find($state_id);
                $gin_id = 1000 * $state->clamp_id + $balles->dalolatnoma->test_program->application->prepared->kod;

//                $file = storage_path('app/' . $filePath);
//                $spreadsheet = IOFactory::load($file);
//                $worksheet = $spreadsheet->getActiveSheet();
//
//                // Parse Excel data into an array
//                $excelData = $this->parseWorksheet($worksheet);
//
//                // Retrieve existing clamped data
//                $clampedData = $this->getClampedData($balles,$gin_id);
//
//                // Process the data and prepare for insertion or updates
//                [$dataToInsert, $dataToUpdate] = $this->processExcelData($excelData, $clampedData,$gin_id,$balles);
//
//                dd($dataToInsert);
//                // Perform bulk insertion for new records
//                if (!empty($dataToInsert)) {
//                    ClampData::insert($dataToInsert);
//                }
//
//                // Update existing records
//                foreach ($dataToUpdate as $update) {
//                    $this->updateClampedData($update,$balles);
//                }
//                dd('sdf');
                ProcessFile3::dispatch([
                    'path' => $filePath,
                    'balles' => $balles,
                    'gin_id' => $gin_id,
                ]);
        }
    }


    private function saveOrUpdateHvi($hvi, $filePath, $userId, $count,$state_id)
    {
        if (!$hvi) {
            HviFiles::create([
                'state_id' => $state_id,
                'path' => $filePath,
                'user_id' => $userId,
                'date' => now(),
                'count' => $count,
            ]);
        } else {
            $hvi->path = $filePath;
            $hvi->user_id = $userId;
            $hvi->date = now();
            $hvi->count = $count;
            $hvi->save();
        }
    }

    private function updateHvi($hvi, $userId)
    {
        $hvi->user_id = $userId;
        $hvi->date = now();
        $hvi->save();
    }


    //sdafaf

    /**
     * Parse the worksheet to extract data.
     */
    private function parseWorksheet($worksheet)
    {
        $data = [];
        foreach ($worksheet->getRowIterator() as $row) {
            $rowData = [];
            foreach ($row->getCellIterator() as $cell) {
                $rowData[] = $cell->getValue();
            }
            $data[] = $rowData;
        }
        return $data;
    }

    /**
     * Retrieve clamped data from the database.
     */
    private function getClampedData($balles,$gin_id)
    {
        return ClampData::whereIn('gin_bale', range($balles->from_number, $balles->to_number))
            ->where('gin_id', $gin_id)
            ->where('dalolatnoma_id', $balles->dalolatnoma_id)
            ->pluck('gin_bale')
            ->toArray();
    }

    /**
     * Process Excel data to prepare for insertion and updates.
     */
    private function processExcelData(array $excelData, array $clampedData, $gin_id, $balles)
    {
        $dataToInsert = [];
        $dataToUpdate = [];

        foreach ($excelData as $data) {
            $ginId = $data[0] ?? null;
            $ginBale = $data[1] ?? null;

            // Skip rows with invalid gin_id or gin_bale
            if (!$ginId || !$ginBale) {
                continue;
            }

            if ($ginId == $gin_id && $ginBale >= $balles->from_number && $ginBale <= $balles->to_number) {
                if (!in_array($ginBale, $clampedData)) {
                    $dataToInsert[] = $this->prepareInsertData($data,$balles);
                } else {
                    $dataToUpdate[] = $this->prepareUpdateData($data);
                }
            }
        }

        return [$dataToInsert, $dataToUpdate];
    }

    /**
     * Prepare data for insertion.
     */
    private function prepareInsertData(array $data,$balles)
    {
        return [
            'dalolatnoma_id' => $balles->dalolatnoma_id,
            'gin_id' => $data[0],
            'gin_bale' => $data[1],
            'lot_number' => $data[2],
            'weight' => null,
            'selection' => $data[12],
            'date_class' => $data[4],
            'time_class' => $data[5],
            'classer_id' => $data[10],
            'sort' => $data[6],
            'class' => $data[7],
        ];
    }

    /**
     * Prepare data for updating existing records.
     */
    private function prepareUpdateData(array $data)
    {
        return [
            'gin_id' => $data[0],
            'gin_bale' => $data[1],
            'sort' => $data[6],
            'class' => $data[7],
            'classer_id' => $data[10],
        ];
    }

    /**
     * Update existing clamped data in the database.
     */
    private function updateClampedData(array $data,$balles)
    {
        $clamp = ClampData::where('gin_bale', $data['gin_bale'])
            ->where('gin_id', $data['gin_id'])
            ->where('dalolatnoma_id', $balles->dalolatnoma_id)
            ->first();

        if ($clamp) {
            $clamp->update([
                'sort' => $data['sort'],
                'class' => $data['class'],
                'classer_id' => $data['classer_id'],
            ]);
        }
    }

}
