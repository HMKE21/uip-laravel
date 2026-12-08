<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * الصورة الشخصية مش مطابقة للشرط (4×6 طولية / الحد الأدنى للمقاس / مش قابلة للقراءة).
 * خطأ مدخلات من المستخدم مش عطل في السيرفر: بيتمدّد من RuntimeException (كل الـ catch القديمة شغّالة زي ما هي)،
 * ومش بيتسجّل ERROR في laravel.log، ولو وصل لآخر الطريق من غير ما حد يمسكه بيتردّ 422 بنفس شكل الـ API (شوف bootstrap/app.php).
 */
class InvalidIdPhotoException extends RuntimeException
{
}
