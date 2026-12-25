<?php

namespace App\Jobs;

use App\Services\Hvi\HviImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Imports one uploaded HVI file for all of its dalolatnomas at once.
 */
class ProcessHviFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;
    public $backoff = 60;
    public $timeout = 85; // must stay below retry_after (90) in config/queue.php

    protected $path;
    protected $ranges;

    /**
     * @param string $path file path relative to storage/app
     * @param array $ranges list of [dalolatnoma_id, gin_id, from, to]
     */
    public function __construct(string $path, array $ranges)
    {
        $this->path = $path;
        $this->ranges = $ranges;
    }

    public function handle(HviImporter $importer)
    {
        $importer->import($this->path, $this->ranges);
    }
}