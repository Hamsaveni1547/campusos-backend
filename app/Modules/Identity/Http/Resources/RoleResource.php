<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'name' => $this->name,
            'display_name' => $this->label(),
            'description' => $this->description,
            'is_system' => $this->is_system || $this->customised_from_id !== null,
            // A college's own version of a built-in role: what it added and removed against the built-in defaults.
            'is_customised' => $this->customised_from_id !== null,
            'changes' => $this->when($this->customised_from_id !== null && $this->relationLoaded('permissions'), fn () => (function (): array {
                $mine = $this->permissions->pluck('name')->all();
                $default = $this->customisedFrom?->permissions->pluck('name')->all() ?? [];

                return ['added' => array_values(array_diff($mine, $default)), 'removed' => array_values(array_diff($default, $mine))];
            })()),
            'is_active' => $this->is_active,
            'is_department_scoped' => $this->is_department_scoped,
            'permissions' => $this->whenLoaded('permissions', fn () => $this->permissions->pluck('name')->sort()->values()),
            'active_assignments_count' => $this->whenCounted('assignments'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
