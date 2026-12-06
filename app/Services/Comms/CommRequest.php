<?php

namespace App\Services\Comms;

/**
 * طلب إرسال واحد للبوابة (مستلم واحد). بيوصف المحتوى لكل قناة؛ البوابة بتختار القناة وبتنفّذ.
 *
 * mode: auto (حسب سياسة الغرض) | email | sms | both | email_then_sms | sms_then_email
 * secret: لو true (OTP) نص الرسالة مبيتخزنش في السجل والإرسال بيبقى فوري (مش في الطابور).
 * emailSender: اختياري — دالة بترجّع bool تبعت الإيميل بقالب مخصوص (مثلًا MailService::sendPasswordResetOtp)؛ لو مفيش بنبعت إيميل إشعار عام.
 */
final class CommRequest
{
    /** البند 7 (Developer API): صاحب الطلب/التطبيق/مرجع العميل، و uuid الصف اللي اتسجّل (بيتملا من الـ Gateway). */
    public ?int $devUserId = null;
    public ?int $devAppId = null;
    public ?string $clientRef = null;
    public ?string $rowUuid = null;

    public function __construct(
        public string $purpose = 'general',
        public string $mode = 'auto',
        public ?int $userId = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $name = null,
        public string $locale = 'ar',
        public ?int $universityId = null,
        public ?string $smsText = null,
        public ?string $emailTitle = null,
        public ?string $emailBody = null,
        public ?string $emailLink = null,
        public ?\Closure $emailSender = null,
        public bool $secret = false,
        public bool $queue = false,
        /** البند 4: مفتاح القالب المستخدم (للسجل فقط). */
        public ?string $templateKey = null,
        /** البند 5: عنوان IP اللي طلب الإرسال (بيتحدد تلقائيًا من الطلب HTTP للـ OTP لو فاضي). بيتخزّن hash بس. */
        public ?string $ip = null,
    ) {
    }
}
