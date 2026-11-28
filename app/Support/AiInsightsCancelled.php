<?php

namespace App\Support;

/** اتضغط "إيقاف التوليد" — مش فشل: مفيش صف failed ولا تقرير بيتسجل. */
final class AiInsightsCancelled extends \RuntimeException
{
}
