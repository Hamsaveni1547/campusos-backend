<?php

namespace App\Modules\Academics\Models;

use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Programme;
use App\Shared\Files\StoredFile;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An official syllabus PDF of one semester of a programme's scheme, parsed into subjects for the HOD to review.
 *
 * @property int $department_id
 * @property int $programme_id
 * @property string $regulation scheme, e.g. "2022 Scheme"
 * @property int $semester
 * @property int $file_id
 * @property string $status parsing | review | saved | failed
 * @property array<string, mixed>|null $parsed subjects as read (and as edited in review)
 * @property string|null $error
 * @property int|null $curriculum_id curriculum version the subjects were saved into
 * @property Carbon|null $saved_at
 * @property-read Department $department
 * @property-read Programme $programme
 * @property-read StoredFile $file
 * @property-read Curriculum|null $curriculum
 */
#[Fillable(['department_id', 'programme_id', 'regulation', 'semester', 'file_id'])]
class SyllabusDocument extends TenantModel
{
    protected string $auditLog = 'academics';

    protected function casts(): array
    {
        return ['parsed' => 'array', 'saved_at' => 'datetime', 'semester' => 'integer'];
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<Programme, $this>
     */
    public function programme(): BelongsTo
    {
        return $this->belongsTo(Programme::class);
    }

    /**
     * @return BelongsTo<StoredFile, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    /**
     * @return BelongsTo<Curriculum, $this>
     */
    public function curriculum(): BelongsTo
    {
        return $this->belongsTo(Curriculum::class);
    }
}
