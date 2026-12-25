<?php

namespace App\Jobs;

use App\Services\Hvi\HviImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Kept only for jobs that are already in the queue, new uploads use ProcessHviFile.
 */
class ProcessFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $path;
    protected $balles;
    protected $gin_id;

    public function __construct($array)
    {
        $this->path = $array['path'];
        $this->balles = $array['balles'];
        $this->gin_id = $array['gin_id'];
    }

    public function handle(HviImporter $importer)
    {
        $importer->import($this->path, [
            [$this->balles->dalolatnoma_id, $this->gin_id, $this->balles->from_number, $this->balles->to_number],
        ]);
    }
}