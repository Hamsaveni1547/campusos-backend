<?php

namespace App\Modules\Academics\Models;

use App\Modules\Students\Models\Student;
use App\Shared\Concerns\BelongsToInstitution;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's lab batch in a term (one batch per student per term).
 *
 * @property int $lab_batch_id
 * @property int $term_id
 * @property int $student_id
 * @property-read LabBatch $labBatch
 * @property-read Student $student
 */
#[Fillable(['lab_batch_id', 'term_id', 'student_id'])]
class LabBatchStudent extends Model
{
    use BelongsToInstitution;

    /**
     * @return BelongsTo<LabBatch, $this>
     */
    public function labBatch(): BelongsTo
    {
        return $this->belongsTo(LabBatch::class);
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
