<?php

namespace App\Http\Controllers\Api;

use App\Services\Deen\DeenDomains;

/**
 * قسم الدين — رمضان والمواسم (الزكاة، الصيام، رمضان، الحج والعمرة) — بند 10. /api/v1/deen/seasons/*
 * الـ endpoints والمنطق في DeenGuideController (نفس الشكل لكل أدلة المحتوى).
 */
class DeenSeasonsController extends DeenGuideController
{
    protected function domain(): string
    {
        return DeenDomains::SEASONS;
    }
}
