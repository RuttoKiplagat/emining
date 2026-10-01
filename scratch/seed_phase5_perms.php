<?php
use App\Models\Permission;
use App\Models\Role;

$perms = [
    'attendance.view_all',
    'attendance.take',
    'attendance.override_lock',
];

foreach ($perms as $p) {
    Permission::firstOrCreate([
        'slug' => $p,
        'name' => $p,
        'group' => 'attendance'
    ]);
}

$admin = Role::where('slug', 'admin')->first();
if ($admin) {
    $admin->permissions()->syncWithoutDetaching(Permission::whereIn('slug', $perms)->pluck('id'));
}

$teacher = Role::where('slug', 'teacher')->first();
if ($teacher) {
    $teacher->permissions()->syncWithoutDetaching(Permission::whereIn('slug', ['attendance.take'])->pluck('id'));
}
echo "Permissions seeded.
";