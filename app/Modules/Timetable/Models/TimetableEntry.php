<?php

namespace App\Modules\Timetable\Models;

use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Models\Room;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One period in a section's week: which class, teacher and room.
 *
 * @property int $timetable_id
 * @property int $day_of_week 1 = Monday … 7 = Sunday
 * @property int $time_slot_id
 * @property int $offering_section_id
 * @property int|null $employee_id
 * @property int|null $room_id
 * @property string $component
 * @property bool $is_locked kept as is when the generator runs again
 * @property int|null $generation_id set when the generator placed it
 * @property int|null $lab_batch_id set when only one lab batch of the section has this class (all batches share the period)
 * @property-read Timetable $timetable
 * @property-read TimeSlot $slot
 * @property-read OfferingSection $class
 * @property-read Employee|null $employee
 * @property-read Room|null $room
 * @property-read LabBatch|null $labBatch
 */
#[Fillable(['timetable_id', 'day_of_week', 'time_slot_id', 'offering_section_id', 'employee_id', 'room_id', 'component', 'lab_batch_id', 'is_locked', 'generation_id'])]
class TimetableEntry extends TenantModel
{
    protected string $auditLog = 'timetable';

    protected function casts(): array
    {
        return ['day_of_week' => 'integer', 'is_locked' => 'boolean'];
    }

    /**
     * @return BelongsTo<Timetable, $this>
     */
    public function timetable(): BelongsTo
    {
        return $this->belongsTo(Timetable::class);
    }

    /**
     * @return BelongsTo<TimeSlot, $this>
     */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(TimeSlot::class, 'time_slot_id');
    }

    /**
     * @return BelongsTo<OfferingSection, $this>
     */
    public function class(): BelongsTo
    {
        return $this->belongsTo(OfferingSection::class, 'offering_section_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<Room, $this>
     */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * @return BelongsTo<LabBatch, $this>
     */
    public function labBatch(): BelongsTo
    {
        return $this->belongsTo(LabBatch::class);
    }
}
