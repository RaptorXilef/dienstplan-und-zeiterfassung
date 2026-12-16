<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

final class KioskSessionKeys
{
    public const string PUNCH_ONLY_FACILITY_ID = '_kiosk_punch_only_facility_id';
    public const string ORIGIN_KIOSK_FACILITY_ID = '_kiosk_origin_facility_id';
    public const string LAST_ACTIVITY_AT = '_kiosk_last_activity_at';
    public const int KIOSK_IDLE_TIMEOUT_SECONDS = 120;
}
