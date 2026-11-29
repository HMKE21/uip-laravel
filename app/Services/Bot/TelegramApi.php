<?php

namespace App\Services\Bot;

use App\Services\EscalationNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** عميل Telegram Bot API (api.telegram.org بس). التوكن من TELEGRAM_BOT_TOKEN أو من قناة Telegram المتظبّطة في قنوات التصعيد. */
class TelegramApi
{
    /** 'security' (بوت الأمان، الافتراضي) | 'chat' (بوت المحادثة العام) */
    private string $profile = 'security';

    /** عميل بوت المحادثة العام (توكن TELEGRAM_CHAT_BOT_TOKEN بس — من غير fallback لقنوات التصعيد). */
    public static function forChat(): self
    {
        $a = new self();
        $a->profile = 'chat';

        return $a;
    }

    public function profile(): string
    {
        return $this->profile;
    }

    public function token(): string
    {
        if ($this->profile === 'chat') {
            return trim((string) config('bot.chat_bot.token', ''));
        }
        $t = trim((string) config('bot.telegram.token', ''));
        if ($t !== '') {
            return $t;
        }
        try {
            $rows = DB::table('escalation_channels')->where('type', 'telegram')->where('is_active', true)->orderBy('id')->get(['config']);
            foreach ($rows as $row) {
                $c = EscalationNotifier::decryptConfig($row->config);
                if (!empty($c['bot_token'])) {
                    return (string) $c['bot_token'];
                }
            }
        } catch (\Throwable) {
        }

        return '';
    }

    public function configured(): bool
    {
        return (bool) preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/', $this->token());
    }

    /** @return array{ok:bool,result:mixed,description:?string} */
    public function call(string $method, array $params = [], int $timeout = 12): array
    {
        $token = $this->token();
        if (!$this->configured()) {
            return ['ok' => false, 'result' => null, 'description' => 'Telegram bot token is not configured.'];
        }
        try {
            $r = Http::timeout($timeout)->asJson()->post("https://api.telegram.org/bot{$token}/{$method}", $params);
            $j = $r->json();

            return ['ok' => (bool) ($j['ok'] ?? false), 'result' => $j['result'] ?? null, 'description' => $j['description'] ?? ($r->successful() ? null : 'HTTP ' . $r->status())];
        } catch (\Throwable $e) {
            Log::notice('telegram call failed', ['method' => $method, 'e' => mb_substr($e->getMessage(), 0, 200)]);

            return ['ok' => false, 'result' => null, 'description' => 'network error'];
        }
    }

    /** @param array<string,mixed>|null $keyboard inline_keyboard markup */
    public function send(int|string $chatId, string $html, ?array $keyboard = null): bool
    {
        $ok = true;
        foreach ($this->chunks($html) as $i => $part) {
            $p = ['chat_id' => $chatId, 'text' => $part, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
            if ($keyboard && $i === count($this->chunks($html)) - 1) {
                $p['reply_markup'] = $keyboard;
            }
            $r = $this->call('sendMessage', $p);
            if (!$r['ok']) {
                // HTML فاسد؟ ابعته نص عادي بدل ما الرسالة تضيع.
                $p['text'] = html_entity_decode(strip_tags($part), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                unset($p['parse_mode']);
                $r = $this->call('sendMessage', $p);
            }
            $ok = $ok && $r['ok'];
        }

        return $ok;
    }

    /** multipart (رفع ملف). @return array{ok:bool,result:mixed,description:?string} */
    private function upload(string $method, string $field, string $path, string $filename, array $params, int $timeout = 180): array
    {
        $token = $this->token();
        if (!$this->configured()) {
            return ['ok' => false, 'result' => null, 'description' => 'Telegram bot token is not configured.'];
        }
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return ['ok' => false, 'result' => null, 'description' => 'file not readable'];
        }
        try {
            $r = Http::timeout($timeout)->attach($field, $fh, $filename)->post("https://api.telegram.org/bot{$token}/{$method}", $params);
            $j = $r->json();

            return ['ok' => (bool) ($j['ok'] ?? false), 'result' => $j['result'] ?? null, 'description' => $j['description'] ?? ($r->successful() ? null : 'HTTP ' . $r->status())];
        } catch (\Throwable $e) {
            Log::notice('telegram upload failed', ['method' => $method, 'e' => mb_substr($e->getMessage(), 0, 200)]);

            return ['ok' => false, 'result' => null, 'description' => 'network error'];
        } finally {
            if (is_resource($fh)) {
                fclose($fh);
            }
        }
    }

    /**
     * يبعت ملف بأي نوع (صورة / فيديو / صوت / PDF / Excel / zip / أي حاجة). الصور بتتبعت كصورة وباقي الأنواع كمستند (الملف الأصلي بيوصل كامل).
     * لو Telegram رفض الصورة (أبعاد/حجم) بنرجع نبعتها كمستند. الكابشن HTML (لحد 1024 حرف)، ولو HTML فاسد بنبعته نص عادي.
     *
     * @return array{ok:bool,result:mixed,description:?string}
     */
    public function sendFile(int|string $chatId, string $path, string $filename, ?string $captionHtml = null, ?string $mime = null): array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $size = (int) @filesize($path);
        $mime = strtolower((string) $mime);
        $isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true);
        $plan = [];
        if ($isImage && $size > 0 && $size <= 10 * 1024 * 1024) {
            $plan[] = ['sendPhoto', 'photo'];
        } elseif (in_array($ext, ['mp4', 'mov', 'm4v'], true) && $size <= 50 * 1024 * 1024) {
            $plan[] = ['sendVideo', 'video'];
        } elseif (in_array($ext, ['mp3', 'm4a'], true) && $size <= 50 * 1024 * 1024) {
            $plan[] = ['sendAudio', 'audio'];
        }
        $plan[] = ['sendDocument', 'document'];

        $caption = $captionHtml !== null && $captionHtml !== '' ? mb_substr($captionHtml, 0, 1000) : null;
        $r = ['ok' => false, 'result' => null, 'description' => 'not sent'];
        foreach ($plan as [$method, $field]) {
            $params = ['chat_id' => $chatId];
            if ($caption !== null) {
                $params['caption'] = $caption;
                $params['parse_mode'] = 'HTML';
            }
            if ($method === 'sendDocument') {
                $params['disable_content_type_detection'] = 'true';
            }
            $r = $this->upload($method, $field, $path, $filename, $params);
            if (!$r['ok'] && $caption !== null && stripos((string) $r['description'], 'parse') !== false) {
                // كابشن HTML فاسد: ابعته نص عادي.
                $params['caption'] = html_entity_decode(strip_tags($caption), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                unset($params['parse_mode']);
                $r = $this->upload($method, $field, $path, $filename, $params);
            }
            if ($r['ok']) {
                return $r;
            }
            if (stripos((string) $r['description'], 'blocked') !== false || stripos((string) $r['description'], 'chat not found') !== false) {
                return $r; // مفيش فايدة نجرّب نوع تاني
            }
        }

        return $r;
    }

    public function typing(int|string $chatId): void
    {
        $this->call('sendChatAction', ['chat_id' => $chatId, 'action' => 'typing'], 5);
    }

    public function answerCallback(string $id, string $text = ''): void
    {
        $this->call('answerCallbackQuery', array_filter(['callback_query_id' => $id, 'text' => $text ?: null]), 5);
    }

    /** @return list<string> */
    private function chunks(string $html, int $max = 3800): array
    {
        if (mb_strlen($html) <= $max) {
            return [$html];
        }
        $out = [];
        $cur = '';
        foreach (preg_split('/\n/u', $html) as $line) {
            if (mb_strlen($cur) + mb_strlen($line) + 1 > $max) {
                $out[] = $cur;
                $cur = '';
            }
            $cur .= ($cur === '' ? '' : "\n") . mb_substr($line, 0, $max);
        }
        if ($cur !== '') {
            $out[] = $cur;
        }

        return $out;
    }

    /** نص "ماركداون خفيف" (**bold** و "- " نقط) -> HTML مسموح في Telegram، مع escape كامل. */
    public static function toHtml(string $text): string
    {
        $t = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = preg_replace('/\*\*(.+?)\*\*/su', '<b>$1</b>', $t) ?? $t;
        $t = preg_replace('/(?<![\w*])\*(?!\s)([^*\n]+?)(?<!\s)\*(?![\w*])/u', '<i>$1</i>', $t) ?? $t;
        $t = preg_replace('/`([^`\n]+)`/u', '<code>$1</code>', $t) ?? $t;
        $t = preg_replace('/^\s*[-*]\s+/mu', '• ', $t) ?? $t;
        $t = preg_replace('/^#{1,6}\s*(.+)$/mu', '<b>$1</b>', $t) ?? $t;

        return trim($t);
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
