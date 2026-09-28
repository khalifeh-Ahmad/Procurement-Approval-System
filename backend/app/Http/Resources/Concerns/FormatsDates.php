<?php

namespace App\Http\Resources\Concerns;

use DateTimeInterface;
use Illuminate\Support\Carbon;

trait FormatsDates
{
    /** ISO-8601 UTC, e.g. 2026-09-28T08:00:00Z. */
    protected function iso(?DateTimeInterface $date): ?string
    {
        return $date === null ? null : Carbon::instance($date)->utc()->toIso8601ZuluString();
    }
}
