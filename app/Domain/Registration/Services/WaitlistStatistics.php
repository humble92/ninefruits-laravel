<?php

namespace App\Domain\Registration\Services;

use App\Domain\Registration\Enums\WaitlistStatus;
use App\Models\Registration\WaitlistEntry;
use App\Support\Database\DatabaseSessionContext;
use Illuminate\Database\Eloquent\Builder;

class WaitlistStatistics
{
    public function __construct(private readonly DatabaseSessionContext $context) {}

    /**
     * Count the queue for sections already visible to the caller. Only aggregate counts
     * cross the student's row-level security scope.
     *
     * @param  list<int>  $sectionIds
     * @return array<int, int>
     */
    public function counts(array $sectionIds): array
    {
        if ($sectionIds === []) {
            return [];
        }

        return $this->context->asSystem('registration.waitlist_count', fn () => WaitlistEntry::query()
            ->whereIn('section_id', $sectionIds)->where('status', WaitlistStatus::Waiting)
            ->select('section_id')->selectRaw('count(*) as waiting_count')->groupBy('section_id')
            ->pluck('waiting_count', 'section_id')->map(fn ($count): int => (int) $count)->all());
    }

    /**
     * The caller supplies a visible entry. Match the promotion order, including ties.
     */
    public function position(WaitlistEntry $entry): int
    {
        return $this->context->asSystem('registration.waitlist_count', fn () => WaitlistEntry::query()
            ->where('section_id', $entry->section_id)->where('status', WaitlistStatus::Waiting)
            ->where(fn (Builder $query) => $query->where('requested_at', '<', $entry->requested_at)
                ->orWhere(fn (Builder $tie) => $tie->where('requested_at', '=', $entry->requested_at)->where('id', '<=', $entry->id)))
            ->count());
    }
}
