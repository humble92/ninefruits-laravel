<?php

namespace App\Domain\Admission\Actions;

use App\Models\Admission\AdmissionCycle;
use Illuminate\Validation\ValidationException;

class ResolveAdmissionType
{
    public static function handle(AdmissionCycle $cycle, ?int $typeId, bool $required = false): ?int
    {
        $configured = $cycle->admissionTypes()->get();
        if ($configured->isEmpty()) {
            if ($typeId !== null && ! $cycle->admissionTypeCatalog()->whereKey($typeId)->exists()) {
                throw ValidationException::withMessages(['admission_type_id' => __('admission_types.invalid')]);
            }

            return $typeId;
        }

        $active = $configured->where('is_active', true);
        if ($configured->count() === 1 && $active->isNotEmpty()) {
            return $active->firstOrFail()->id;
        }

        if (($typeId === null && $required) || ($typeId !== null && $active->find($typeId) === null)) {
            throw ValidationException::withMessages(['admission_type_id' => __('admission_types.invalid')]);
        }

        return $typeId;
    }
}
