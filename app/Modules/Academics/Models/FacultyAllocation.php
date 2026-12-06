<?php

namespace App\Modules\Academics\Models;

use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\HR\Models\Employee;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who teaches a class, for which component and how many hours a week.
 *
 * @property int $offering_section_id
 * @property int $employee_id
 * @property int|null $lab_batch_id the lab batch this lab teacher takes (null = the whole section)
 * @property TeachingComponent $component
 * @property int $weekly_hours
 * @property string|null $override_reason why the teacher's workload limit was exceeded
 * @property int|null $overridden_by
 * @property-read OfferingSection $offeringSection
 * @property-read Employee $employee
 * @property-read LabBatch|null $labBatch
 */
#[Fillable(['offering_section_id', 'employee_id', 'lab_batch_id', 'component', 'weekly_hours', 'override_reason', 'overridden_by'])]
class FacultyAllocation extends TenantModel
{
    protected string $auditLog = 'academics';

    protected function casts(): array
    {
        return ['component' => TeachingComponent::class, 'weekly_hours' => 'integer'];
    }

    /**
     * @return BelongsTo<OfferingSection, $this>
     */
    public function offeringSection(): BelongsTo
    {
        return $this->belongsTo(OfferingSection::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<LabBatch, $this>
     */
    public function labBatch(): BelongsTo
    {
        return $this->belongsTo(LabBatch::class);
    }
}
