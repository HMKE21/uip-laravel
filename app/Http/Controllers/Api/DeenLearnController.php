<?php

namespace App\Http\Controllers\Api;

use App\Services\Deen\DeenDomains;

/**
 * قسم الدين — التعلم (دروس التجويد) — بند 11. /api/v1/deen/learn/*
 * الـ endpoints والمنطق في DeenGuideController (نفس الشكل لكل أدلة المحتوى).
 */
class DeenLearnController extends DeenGuideController
{
    protected function domain(): string
    {
        return DeenDomains::LEARN;
    }
}
