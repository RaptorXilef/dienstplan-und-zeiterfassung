<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class Permission
{
    public const string FACILITY_CREATE = 'FACILITY_CREATE';
    public const string FACILITY_MANAGE_SETTINGS = 'FACILITY_MANAGE_SETTINGS';
    public const string FACILITY_SWITCH_STORAGE_MODE = 'FACILITY_SWITCH_STORAGE_MODE';
    public const string USER_MANAGE = 'USER_MANAGE';
    public const string STAFF_MANAGE = 'STAFF_MANAGE';
    public const string STAFF_VIEW_PLANNING_DATA = 'STAFF_VIEW_PLANNING_DATA';
    public const string SCHEDULE_EDIT = 'SCHEDULE_EDIT';
    public const string SCHEDULE_VIEW_SENSITIVE = 'SCHEDULE_VIEW_SENSITIVE';
    public const string SCHEDULE_VIEW_PUBLIC = 'SCHEDULE_VIEW_PUBLIC';
    public const string EMPLOYEE_VIEW_OWN_RECORDS = 'EMPLOYEE_VIEW_OWN_RECORDS';

    /**
     * @return list<string>
     */
    public static function facilityScopedPermissions(): array
    {
        return [
            self::FACILITY_MANAGE_SETTINGS,
            self::FACILITY_SWITCH_STORAGE_MODE,
            self::USER_MANAGE,
            self::STAFF_MANAGE,
            self::STAFF_VIEW_PLANNING_DATA,
            self::SCHEDULE_EDIT,
            self::SCHEDULE_VIEW_SENSITIVE,
            self::SCHEDULE_VIEW_PUBLIC,
            self::EMPLOYEE_VIEW_OWN_RECORDS,
        ];
    }
}
