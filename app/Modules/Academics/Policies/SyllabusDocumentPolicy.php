<?php

namespace App\Modules\Academics\Policies;

use App\Models\User;
use App\Modules\Academics\Authorization\AcademicsPermissions;
use App\Modules\Academics\Models\SyllabusDocument;
use App\Modules\Students\Models\Student;
use App\Shared\Authorization\DepartmentScope;

/**
 * Who may see a department's official syllabus (and its PDF): staff of that department with catalogue access, and
 * students of that programme.
 */
class SyllabusDocumentPolicy
{
    public function view(User $user, SyllabusDocument $document): bool
    {
        if ($user->can(AcademicsPermissions::View) && DepartmentScope::allows($user, AcademicsPermissions::View, $document->department_id)) {
            return true;
        }

        return Student::query()->where('user_id', $user->id)->where('programme_id', $document->programme_id)->exists();
    }
}
