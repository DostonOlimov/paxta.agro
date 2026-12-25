<?php

namespace App\Services\Hvi;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HviImporter
{
    private const CHUNK = 500;

    // DBF column => clamp_data column
    private const COLUMNS = [
        'gin_id' => 'gin_id',
        'gin_bale' => 'gin_bale',
        'lot_num' => 'lot_number',
        'weight' => 'weight',
        'selection' => 'selection',
        'date_recvd' => 'date_recvd',
        'time_recvd' => 'time_recvd',
        'date_hvid' => 'date_hvid',
        'time_hvid' => 'time_hvid',
        'date_class' => 'date_class',
        'time_class' => 'time_class',
        'classer_id' => 'classer_id',
        'qual_ctrl' => 'qual_ctrl',
        'cutout' => 'cutout',
        'reclass' => 'reclass',
        'times_hvid' => 'times_hvid',
        'attempts' => 'attempts',
        'status' => 'status',
        'correction' => 'correction',
        'croptype' => 'croptype',
        'firstgrade' => 'firstgrade',
        'grade' => 'grade',
        'sort' => 'sort',
        'class' => 'class',
        'staple' => 'staple',
        'mic' => 'mic',
        'leaf' => 'leaf',
        'ext_matter' => 'ext_matter',
        'remarks' => 'remarks',
        'strength' => 'strength',
        'color_gr' => 'color_gr',
        'color_rd' => 'color_rd',
        'color_b' => 'color_b',
        'trash' => 'trash',
        'uniform' => 'uniform',
        'fiblength' => 'fiblength',
        'elongation' => 'elongation',
        'sfi' => 'sfi',
        'temperatur' => 'temperatur',
        'humidity' => 'humidity',
        'hvi_num' => 'hvi_num',
    ];

    /**
     * Imports all given bale ranges in one pass over the DBF file.
     *
     * @param string $path file path relative to storage/app
     * @param array $ranges list of [dalolatnoma_id, gin_id, from, to]
     * @return int number of inserted rows
     */
    public function import(string $path, array $ranges): int
    {
        if (empty($ranges)) {
            return 0;
        }

        // Imports of one region must not run in parallel, otherwise both would insert the same bales
        return Cache::lock('hvi-import:' . dirname($path), 120)
            ->block(30, function () use ($path, $ranges) {
                return $this->run($path, $ranges);
            });
    }

    private function run(string $path, array $ranges): int
    {
        $byGin = [];
        foreach ($ranges as [$dalolatnomaId, $ginId, $from, $to]) {
            $byGin[(int) $ginId][] = [(int) $dalolatnomaId, (int) $from, (int) $to];
        }

        $existing = $this->existingBales($ranges);
        $reader = new HviTableReader(storage_path('app/' . $path));
        $rows = [];
        $inserted = 0;

        foreach ($reader->recordsForGins($byGin) as $record) {
            $ginId = (int) $record->gin_id;
            $bale = (int) $record->gin_bale;

            if (!$bale || !$record->mic) {
                continue;
            }

            $matched = [];
            foreach ($byGin[$ginId] as [$dalolatnomaId, $from, $to]) {
                if ($bale >= $from && $bale <= $to && !isset($existing[$dalolatnomaId][$ginId][$bale])) {
                    $matched[$dalolatnomaId] = true;
                }
            }

            foreach (array_keys($matched) as $dalolatnomaId) {
                $row = ['dalolatnoma_id' => $dalolatnomaId];
                foreach (self::COLUMNS as $source => $target) {
                    $row[$target] = $record->$source;
                }
                $rows[] = $row;
            }

            if (count($rows) >= self::CHUNK) {
                $inserted += $this->insert($rows);
                $rows = [];
            }
        }

        $reader->close();

        return $inserted + $this->insert($rows);
    }

    /**
     * @return array [dalolatnoma_id][gin_id][gin_bale] => true
     */
    private function existingBales(array $ranges): array
    {
        $existing = [];

        foreach (array_chunk(array_unique(array_column($ranges, 0)), 200) as $ids) {
            $rows = DB::table('clamp_data')
                ->whereIn('dalolatnoma_id', $ids)
                ->select('dalolatnoma_id', 'gin_id', 'gin_bale')
                ->get();

            foreach ($rows as $row) {
                $existing[$row->dalolatnoma_id][(int) $row->gin_id][(int) $row->gin_bale] = true;
            }
        }

        return $existing;
    }

    private function insert(array $rows): int
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table('clamp_data')->insert($chunk);
        }

        return count($rows);
    }
}