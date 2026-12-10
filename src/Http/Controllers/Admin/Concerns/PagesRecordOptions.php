<?php

namespace Webkul\MasterDataManagement\Http\Controllers\Admin\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

trait PagesRecordOptions
{
    protected const int PER_PAGE = 20;

    /**
     * One page of record candidates, fetched with one record more to tell whether another page follows.
     *
     * @param  Closure(int, Closure): Collection  $candidates  Takes the limit and the constraint that skips to the page.
     * @return array{records: Collection, page: int, lastPage: int}
     */
    protected function pageOfRecords(int $page, Closure $candidates): array
    {
        $page = max(1, $page);

        $records = $candidates(self::PER_PAGE + 1, fn (Builder $query) => $query->offset(($page - 1) * self::PER_PAGE));

        return [
            'records'  => $records->take(self::PER_PAGE),
            'page'     => $page,
            'lastPage' => $records->count() > self::PER_PAGE ? $page + 1 : $page,
        ];
    }
}
