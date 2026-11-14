<?php

namespace App\Modules\Learning\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The career track a student is preparing for (see CareerTracks).
 *
 * @property int $id
 * @property int $institution_id
 * @property int $student_id
 * @property string $track
 */
#[Fillable(['institution_id', 'student_id', 'track'])]
class LearningGoal extends Model {}
