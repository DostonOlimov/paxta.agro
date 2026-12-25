<?php

namespace App\Services\Hvi;

use XBase\Record\RecordFactory;
use XBase\TableReader;

class HviTableReader extends TableReader
{
    /**
     * Yields only the records of the given gins. gin_id is read from the raw bytes first,
     * because parsing every column of every record is what makes a full scan slow.
     *
     * @param array $ginIds gin_id => anything
     */
    public function recordsForGins(array $ginIds): \Generator
    {
        $header = $this->getHeader();
        $length = $header->recordByteLength;
        $column = $this->table->getColumn('gin_id');
        $isText = in_array($column->type, ['N', 'F', 'C'], true);

        $this->getStream()->seek($header->length);

        for ($i = 0; $i < $header->recordCount; $i++) {
            $raw = $this->getStream()->read($length);

            if ($raw === false || $raw === null || strlen($raw) < $length) {
                break;
            }

            if ($isText && !isset($ginIds[(int) trim(substr($raw, $column->bytePosition, $column->length))])) {
                continue;
            }

            $record = RecordFactory::create($this->table, $this->encoder, $i, $raw);

            if (!$record->isDeleted() && isset($ginIds[(int) $record->gin_id])) {
                yield $record;
            }
        }
    }
}