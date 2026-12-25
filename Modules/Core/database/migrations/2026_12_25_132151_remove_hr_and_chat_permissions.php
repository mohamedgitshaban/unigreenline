<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * HR and Chat are switched off (see `core.retired_permission_groups`): this
 * deletes their 118 permissions from an existing database, so nobody holds
 * them and no role can be given them. It removes the links first (every role
 * that held one, and any user who was given one directly) and the permission
 * rows last, all or nothing.
 *
 * The routes of both modules still check these permissions. Without the rows,
 * the check fails for everyone but the Administrator, who passes every check
 * through Gate::before, so HR and Chat stay closed to everybody else.
 *
 * The roles themselves (HR Manager and Employee included) and the users
 * assigned to them are left alone; the two roles simply end up with no
 * permissions. The list is spelled out here, not read from the routes, so that
 * it stays what was deleted whatever the routes become.
 */
return new class extends Migration
{
    /**
     * Resource => the actions that were permissions (`{resource}.{action}`).
     *
     * @var array<string, array<int, string>>
     */
    private const PERMISSIONS = [
        // HR: people, time and leave.
        'employees' => ['create', 'delete', 'export', 'update', 'view'],
        'departments' => ['create', 'delete', 'update', 'view'],
        'work-schedules' => ['create', 'delete', 'update', 'view'],
        'holidays' => ['create', 'delete', 'update', 'view'],
        'attendances' => ['check-in', 'check-out', 'create', 'delete', 'export', 'update', 'view'],
        'time-permissions' => ['approve', 'create', 'delete', 'reject', 'update', 'view'],
        'leave-requests' => ['approve', 'create', 'delete', 'reject', 'update', 'view'],
        'hr-dashboard' => ['view'],
        // HR: payroll.
        'payroll-runs' => ['approve', 'create', 'delete', 'export', 'pay', 'recalculate', 'view'],
        'payslips' => ['export', 'view'],
        // HR: recruitment.
        'applicants' => ['add-note', 'archive', 'create', 'delete', 'export', 'hire', 'history', 'move', 'offer', 'refuse', 'restore', 'resume', 'update', 'upload-resume', 'view'],
        'interviews' => ['create', 'delete', 'record-result', 'update', 'view'],
        'job-positions' => ['create', 'delete', 'export', 'update', 'view'],
        'recruitment-stages' => ['create', 'delete', 'update', 'view'],
        'refuse-reasons' => ['create', 'delete', 'update', 'view'],
        'recruitment-pipeline' => ['view'],
        'recruitment-analysis' => ['view'],
        // HR: fleet.
        'vehicles' => ['assign-driver', 'cost-summary', 'create', 'delete', 'export', 'update', 'view'],
        'vehicle-contracts' => ['close', 'create', 'delete', 'export', 'update', 'view'],
        'vehicle-fuel-logs' => ['create', 'delete', 'export', 'update', 'view'],
        'vehicle-odometer-logs' => ['create', 'view'],
        'vehicle-services' => ['create', 'delete', 'export', 'mark-done', 'update', 'view'],
        'fleet-service-types' => ['create', 'delete', 'update', 'view'],
        'fleet-analysis' => ['view'],
        // Chat.
        'chat-users' => ['view'],
        'conversations' => ['create', 'read', 'view'],
        'messages' => ['create', 'view'],
    ];

    public function up(): void
    {
        $tables = config('permission.table_names');
        $pivotKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';

        DB::transaction(function () use ($tables, $pivotKey) {
            $ids = DB::table($tables['permissions'])->whereIn('name', $this->names())->pluck('id');

            DB::table($tables['role_has_permissions'])->whereIn($pivotKey, $ids)->delete();
            DB::table($tables['model_has_permissions'])->whereIn($pivotKey, $ids)->delete();
            DB::table($tables['permissions'])->whereIn('id', $ids)->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * One-way. The permissions are not recreated, and nothing records which roles
     * or users held them, so even recreating them could not give them back. To
     * bring HR or Chat back, remove the group from `core.retired_permission_groups`,
     * run RolePermissionSeeder (it recreates the permissions and hands them to the
     * seeded roles, resetting every role it seeds) and grant the rest by hand.
     */
    public function down(): void
    {
        //
    }

    /**
     * @return array<int, string>
     */
    private function names(): array
    {
        $names = [];

        foreach (self::PERMISSIONS as $resource => $actions) {
            foreach ($actions as $action) {
                $names[] = "{$resource}.{$action}";
            }
        }

        return $names;
    }
};
