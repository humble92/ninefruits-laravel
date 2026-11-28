<?php

namespace App\Domain\Admission\Actions;

use App\Domain\Admission\Enums\ApplicationStatus;
use App\Domain\Security\Enums\Permission;
use App\Domain\Security\Services\AuditLogger;
use App\Models\Admission\Application;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SetApplicationAdmissionType
{
    public function __construct(private readonly AuditLogger $audit) {}

    public static function canChange(Application $application): bool
    {
        return $application->student_record_id === null && in_array($application->status, [
            ApplicationStatus::Submitted, ApplicationStatus::UnderReview, ApplicationStatus::Admitted, ApplicationStatus::Confirmed,
        ], true);
    }

    public function handle(Application $application, int $typeId, string $reason, User $actor): void
    {
        if (! $application->isInScopeOf($actor, Permission::ApplicationsReview)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($application, $typeId, $reason, $actor) {
            $current = Application::query()->lockForUpdate()->findOrFail($application->id);

            if (! $current->isInScopeOf($actor, Permission::ApplicationsReview) || ! self::canChange($current)) {
                throw new AuthorizationException;
            }

            if (trim($reason) === '') {
                throw ValidationException::withMessages(['reason' => __('validation.required', ['attribute' => __('common.reason')])]);
            }

            $cycle = $current->cycle;
            $choices = $cycle->admissionTypes()->exists() ? $cycle->admissionTypes() : $cycle->admissionTypeCatalog();
            if (! $choices->where('lookup_values.is_active', true)->where('lookup_values.id', $typeId)->exists()) {
                throw ValidationException::withMessages(['admission_type_id' => __('admission_types.invalid')]);
            }

            $previous = $current->admission_type_id;
            $current->forceFill(['admission_type_id' => $typeId])->save();
            $this->audit->record('application.admission_type_changed', $current, $reason, [
                'previous_admission_type_id' => $previous,
                'admission_type_id' => $typeId,
            ], $actor);
        });
    }
}
