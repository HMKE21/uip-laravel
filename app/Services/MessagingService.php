<?php

namespace App\Services;

use App\Models\MessagePollVote;
use App\Repositories\ConversationRepository;
use App\Repositories\MessageRepository;
use App\Repositories\MessagingPermissionRepository;
use App\Repositories\SettingRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Repositories\FacultyRepository;
use App\Repositories\AcademicStaffRepository;
use App\Repositories\SupervisorRepository;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\UserRepository;
use App\Support\PlatformPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * منقولة (Core\Database -> DB facade / Eloquent) من app/Services/
 * MessagingService.php القديمة — النظام المركزي الوحيد اللي كل بورتال
 * (Student/University/...) بيستخدمه
 * لأي حاجة خاصة بالرسايل. الكنترولر الموحّد Http\Controllers\Api\
 * MessagingController (/api/v1/messaging/*) هو المستهلك الوحيد هنا (زي
 * Common\MessagingController القديمة بالظبط — كنترولر واحد، مش واحد لكل
 * بورتال).
 *
 * Real-time note: مفيش WebSocket process متاح على الاستضافة الحالية —
 * التحديث اللحظي (رسايل جديدة/typing/online) شغال بـ short-interval
 * polling على poll()/presenceFor()/typingIn()، مش socket push. نفس قرار
 * القديم بالظبط (config('messaging.presence')).
 *
 * فجوات متعمدة موثقة (مش استخدام فعلي من الفرونت الحالي، أو أجزاء من
 * بنود لاحقة):
 *   - GIFs/Stickers: بتحتاج GiphyService/StickerCatalogService القديمة —
 *     مش منقولين هنا، ومفيش استدعاء ليهم من Messages.jsx الحالي.
 *   - تشفير المرفقات وقت الحفظ (AttachmentEncryptionService) — بند 25.
 *   - Admin Messaging Oversight — بند 26 (Admin).
 */
class MessagingService
{
    public function __construct(
        private ConversationRepository $conversations,
        private MessageRepository $messages,
        private UserRepository $users,
        private NotificationService $notifications,
        private FileUploadService $uploads,
        private StudentRepository $students,
        private MessagingPermissionRepository $permissions,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private AcademicStaffRepository $academicStaff,
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $supervisorAssignments,
        private SettingRepository $settings,
        private RoleService $roles,
        private AudioDenoiseService $denoise,
        private GroupChatService $groups,
        private ChatSafetyService $safety,
        private ChatSettingsService $chatSettings,
    ) {
    }

    // -- Inbox / search --------------------------------------------------

    /** @return array<int,array<string,mixed>> صفوف الـ inbox، بشكل الفرونت المتوقع */
    public function inboxForUser($userId, bool $trashed = false): array
    {
        if (!$trashed) {
            // كل مستخدم عنده "الرسائل المحفوظة" جاهزة. الفحص/الإصلاح بيتم مرة كل دقيقة بس بدل كل poll (كان 3 استعلامات في كل مرة).
            if (\Illuminate\Support\Facades\Cache::add('inbox:saved-ok:' . (int) $userId, 1, 60)) {
                $this->conversations->savedConversationFor((int) $userId);
            }
        }
        $rows = $this->conversations->inboxForUser($userId, $trashed);
        $blockedSet = array_flip($this->safety->blockedIds((int) $userId));
        $savedAvatar = null;
        $savedAvatarLoaded = false;

        return array_map(function ($row) use ($blockedSet, $userId, &$savedAvatar, &$savedAvatarLoaded) {
            $others = $this->flagDeleted($this->applyAvatarPrivacy($row['other_participants'], (int) $userId));
            $isSaved = !empty($row['saved_for_user_id']);
            $displayName = $row['subject'] ?: ($row['is_group'] ? $row['group_name'] : null) ?: ($others[0]['full_name'] ?? ($isSaved ? 'Saved Messages' : '—'));
            $peer = !$row['is_group'] ? ($others[0] ?? null) : null;

            return [
                'is_saved'           => $isSaved,
                // "الرسائل المحفوظة": صورتي أنا (بتظهر بدل أيقونة العلامة لو عندي صورة)
                'saved_avatar'       => $isSaved ? $this->memoSavedAvatar($savedAvatar, $savedAvatarLoaded, (int) $userId) : null,
                // true = لسه بالاسم الافتراضي (الفرونت بيترجمه حسب اللغة)؛ false = المستخدم سمّاها بنفسه
                'saved_default_name' => $isSaved && !$row['subject'],
                'id'                 => (int) $row['id'],
                'subject'            => $displayName,
                'is_group'           => (bool) $row['is_group'],
                'participants'       => array_map(fn ($p) => $p['full_name'], $others),
                'participant_emails' => array_map(fn ($p) => $p['email'] ?? '', $others),
                'participant_orgs'   => array_map(fn ($p) => $p['org'] ?? '', $others),
                // الطرف التاني في المحادثة المباشرة (إيميل/صورة/نوع حساب) — الصورة null لو هو مخفيها.
                'peer_email'         => $peer['email'] ?? null,
                'peer_avatar'        => $peer['avatar_path'] ?? null,
                'peer_bio'           => $peer['bio'] ?? null,
                'peer_bio_style'     => $peer['bio_style'] ?? null,
                'peer_role'          => $peer['account_role'] ?? null,
                // الطرف التاني حذف حسابه: المحادثة بتتقفل (قراءة بس) والفرونت بيغيّر شكلها.
                'peer_deleted'       => (bool) ($peer['is_deleted'] ?? false),
                'peer_id'            => $peer ? (int) $peer['id'] : null,
                // حظرت الطرف ده؟ (الفرونت بيعرض "محظور" بدل المعاينة ويقفل الإرسال)
                'peer_blocked_by_me' => $peer ? isset($blockedSet[(int) $peer['id']]) : false,
                'group_avatar'       => $row['group_avatar'] ?? null,
                'preview_type'       => $row['last_message_type'] ?? 'text',
                'preview_meta'       => in_array(($row['last_message_type'] ?? ''), ['system', 'call'], true) && !empty($row['last_message_meta']) ? json_decode($row['last_message_meta'], true) : null,
                // الرسالة اللي ملهاش نص (صورة/صوت/ملف/استطلاع) كان preview بتاعها null فالفرونت يكتب
                // "لا توجد رسائل بعد" مع إن فيه رسايل. دلوقتي بنرجّع نوع المعاينة (preview_kind) والعدد
                // والفرونت هو اللي بيترجم الليبل حسب اللغة.
                'preview'            => $row['last_message_deleted'] ? null : (trim((string) ($row['last_message_body'] ?? '')) !== '' ? mb_substr($row['last_message_body'], 0, 120) : null),
                'preview_kind'       => $this->previewKind($row),
                'preview_count'      => (int) ($row['last_message_attach_count'] ?? 0),
                'preview_from_me'    => isset($row['last_message_sender_id']) ? ((string) $row['last_message_sender_id'] === (string) $userId) : false,
                'time'               => $row['last_message_at'] ?: $row['updated_at'],
                'is_unread'          => (bool) $row['is_unread'],
                'is_favorite'        => (bool) $row['is_favorite'],
                'is_pinned'          => (bool) $row['is_pinned'],
                'is_muted'           => (bool) $row['is_muted'],
                'is_archived'        => (bool) $row['is_archived'],
                'category'           => $row['category'],
                'my_role'            => $row['my_role'],
                // سلة المحذوفات: وقت الحذف + الأيام المتبقية قبل الحذف النهائي التلقائي (null في الـ inbox العادي).
                'deleted_at'         => $row['deleted_at'] ?? null,
                'days_left'          => !empty($row['deleted_at']) ? \App\Services\ConversationTrashService::daysLeft($row['deleted_at']) : null,
            ];
        }, $rows);
    }

    private function memoSavedAvatar(&$value, bool &$loaded, int $userId)
    {
        if (!$loaded) {
            $value = DB::table('users')->where('id', $userId)->value('avatar_path');
            $loaded = true;
        }

        return $value;
    }

    /**
     * نوع معاينة آخر رسالة لما مفيش نص: deleted | image | video | audio | document | archive | code | file | poll | gif | sticker | null.
     * null = رسالة نص عادية (أو مفيش رسايل أصلاً) — الفرونت يعرض body/الحالة الفاضية.
     */
    private function previewKind(array $row): ?string
    {
        if (!empty($row['last_message_deleted'])) {
            return 'deleted';
        }
        if (empty($row['last_message_at'])) {
            return null;
        }
        $hasText = trim((string) ($row['last_message_body'] ?? '')) !== '';
        $kind = $row['last_message_attach_kind'] ?? null;
        if ($kind) {
            return (string) $kind;
        }
        $type = (string) ($row['last_message_type'] ?? 'text');
        if ($type === 'system') {
            return null; // رسائل النظام ليها preview_meta خاص
        }
        if (in_array($type, ['poll', 'gif', 'sticker', 'image', 'video', 'audio', 'file', 'call'], true)) {
            return $type;
        }
        if ($type === 'location' || $type === 'live_location') {
            return $type;
        }
        return $hasText ? null : 'file';
    }

    /** بحث نصي على قايمة الـ inbox نفسها (subject/participant name/email/org). */
    public function searchInbox($userId, string $query): array
    {
        $conversations = $this->inboxForUser($userId);
        $needle = mb_strtolower(trim($query));
        if ($needle === '') {
            return $conversations;
        }

        return array_values(array_filter($conversations, function ($c) use ($needle) {
            if (str_contains(mb_strtolower($c['subject'] ?? ''), $needle)) {
                return true;
            }
            foreach ($c['participants'] as $name) {
                if (str_contains(mb_strtolower($name), $needle)) {
                    return true;
                }
            }
            foreach ($c['participant_emails'] as $email) {
                if ($email && str_contains(mb_strtolower($email), $needle)) {
                    return true;
                }
            }
            foreach ($c['participant_orgs'] as $org) {
                if ($org && str_contains(mb_strtolower($org), $needle)) {
                    return true;
                }
            }
            return false;
        }));
    }

    /** @return array<int,array<string,mixed>> نتائج دليل المستخدمين لبدء رسالة جديدة */
    public function searchRecipients(string $query, $excludeUserId): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }
        $rows = $this->users->searchDirectory($query, $excludeUserId);
        $viewer = (int) $excludeUserId;
        // اللي قفل "أظهر في البحث" مبيظهرش لغير جهات اتصاله.
        $rows = array_values(array_filter($rows, fn ($r) => $this->chatSettings->discoverable((int) $r['id']) || $this->chatSettings->isContact((int) $r['id'], $viewer)));
        // الصورة تتشال من أي شخص مخفيها — الفرونت يعرض الحروف الأولى بدلها.
        foreach ($rows as &$r) {
            if ($this->isAvatarHidden((int) $r['id'], $excludeUserId)) {
                $r['avatar_path'] = null;
            }
            // مين مسموح يبدأ معاه محادثة جديدة؟ الفرونت بيعرض "مش بيستقبل رسائل" بدل ما الإرسال يفشل.
            $r['can_message'] = $this->chatSettings->reach((int) $r['id'], $viewer, 'messages')['ok'];
            $r['can_add_to_group'] = $this->chatSettings->allows((int) $r['id'], $viewer, 'groups');
        }
        unset($r);
        return $rows;
    }

    // -- Thread ------------------------------------------------------------

    /** @return array{conversation:array,others:array,messages:array}|null null لو المحادثة مش موجودة أو اليوزر مش عضو فيها */
    public function threadForUser(int $conversationId, $userId, ?int $beforeId = null): ?array
    {
        if (!$this->conversations->isParticipant($conversationId, $userId)) {
            return null;
        }
        $conversation = $this->conversations->find($conversationId);
        if (!$conversation) {
            return null;
        }

        $this->conversations->markRead($conversationId, $userId);
        if ($beforeId === null) {
            $this->notifications->markConversationNotificationsRead($userId, $conversationId);
        }

        $others = $this->flagDeleted($this->applyAvatarPrivacy($this->conversations->otherParticipants($conversationId, $userId), (int) $userId));
        $messages = array_map(
            fn ($m) => $this->shapeMessage($m, $userId),
            $this->messages->forConversation($conversationId, $userId, $beforeId)
        );
        // ✓ / ✓✓ (sent / delivered / read) على رسايلي
        $myIds = array_values(array_map(fn ($m) => $m['id'], array_filter($messages, fn ($m) => $m['is_mine'])));
        $receiptMap = $this->receiptStatusMap($conversationId, $myIds);
        foreach ($messages as &$msgRow) {
            if ($msgRow['is_mine']) {
                $msgRow['receipt_status'] = $receiptMap[$msgRow['id']] ?? 'sent';
            }
        }
        unset($msgRow);

        $isSaved = !empty($conversation->saved_for_user_id);
        $conversationOut = [
            'id'       => (int) $conversation->id,
            'subject'  => $conversation->subject ?: ($conversation->is_group ? $conversation->group_name : null) ?: ($others[0]['full_name'] ?? ($isSaved ? 'Saved Messages' : '—')),
            'is_saved' => $isSaved,
            'saved_default_name' => $isSaved && !$conversation->subject,
            'is_group' => (bool) $conversation->is_group,
            'my_role'  => $this->conversations->memberRole($conversationId, $userId),
        ];
        if ($isSaved) {
            // بياناتي كما تظهر في محادثتي الخاصة (للتعديل المباشر + معاينة "كما يراني الآخرون")
            $conversationOut['me'] = $this->savedOwnerCard((int) $conversationId);
            $conversationOut['can_send'] = true;
            $conversationOut['peer_deleted'] = false;
            $conversationOut['peer_id'] = null;
            $conversationOut['blocked_by_me'] = false;
            $conversationOut['send_block'] = null;
        } elseif (!$conversation->is_group) {
            // محادثة مباشرة مع حساب محذوف: القراءة متاحة والإرسال لأ.
            $peerDeleted = (bool) ($others[0]['is_deleted'] ?? false);
            $peerId = isset($others[0]['id']) ? (int) $others[0]['id'] : null;
            $blockDir = $peerId ? $this->safety->blockDirection((int) $userId, $peerId) : null;
            $conversationOut['peer_deleted'] = $peerDeleted;
            $conversationOut['peer_id'] = $peerId;
            $conversationOut['blocked_by_me'] = $blockDir === 'me';
            // إعدادات الخصوصية عند الطرف التاني: "مين يقدر يراسلني / يتصل بيا" — الفرونت بيقفل الكتابة والمكالمات ويعرض إشعار.
            $rm = $peerId ? $this->chatSettings->reach($peerId, (int) $userId, 'messages') : ['ok' => true, 'reason' => null, 'schedule' => null];
            $rc = $peerId ? $this->chatSettings->reach($peerId, (int) $userId, 'calls') : ['ok' => true, 'reason' => null, 'schedule' => null];
            $acceptsMessages = $rm['ok'];
            $acceptsCalls = $rc['ok'];
            $conversationOut['peer_accepts_messages'] = $acceptsMessages;
            $conversationOut['peer_accepts_calls'] = $acceptsCalls;
            // why it is closed: 'privacy' (they turned it off) or 'schedule' (outside their hours; the hours are sent for the notice)
            $conversationOut['peer_messages_reason'] = $rm['reason'];
            $conversationOut['peer_calls_reason'] = $rc['reason'];
            $sch = $rm['schedule'] ?? $rc['schedule'];
            $conversationOut['peer_schedule'] = $sch ? ['start' => $sch['start'], 'end' => $sch['end'], 'days' => $sch['days'], 'tz' => $sch['tz']] : null;
            $conversationOut['can_send'] = !$peerDeleted && $blockDir === null && $acceptsMessages;
            // 'blocked_by_peer' بيتعرض للمحظور كرسالة عامة (مبنقولوش إن حد حظره صراحةً).
            $conversationOut['send_block'] = $peerDeleted ? 'peer_deleted' : ($blockDir === 'me' ? 'blocked_by_me' : ($blockDir === 'peer' ? 'blocked_by_peer' : (!$acceptsMessages ? 'peer_no_messages' : null)));
        }
        if ($conversation->is_group) {
            $conversationOut = array_merge($conversationOut, $this->groups->threadExtras($conversationId, $userId));
            // per-member group role / send restriction for the members list
            $flags = $this->groups->memberFlags($conversationId);
            foreach ($others as &$o) {
                $f = $flags[(int) $o['id']] ?? null;
                $o['group_role'] = $f['role'] ?? 'member';
                $o['send_restricted'] = $f['send_restricted'] ?? false;
                $o['joined_at'] = $f['joined_at'] ?? null;
            }
            unset($o);
        }

        return [
            'conversation' => $conversationOut,
            'others'   => $others,
            'messages' => $messages,
        ];
    }

    public function isParticipant(int $conversationId, $userId): bool
    {
        return $this->conversations->isParticipant($conversationId, $userId);
    }

    public function allParticipants(int $conversationId): array
    {
        return $this->conversations->allParticipants($conversationId);
    }

    // -- Sending -------------------------------------------------------------

    /** @param array{parent_message_id?:int,forwarded_from_id?:int,message_type?:string,metadata?:array,mentioned_user_ids?:array,attachments?:UploadedFile[]} $options */
    public function sendMessage(int $conversationId, $userId, string $body, array $options = []): array
    {
        $body = trim($body);
        $hasAttachments = !empty($options['attachments']);
        if ($body === '' && !$hasAttachments && ($options['message_type'] ?? 'text') === 'text') {
            throw new \RuntimeException('Message cannot be empty.');
        }
        if (!$this->conversations->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('Conversation not found.');
        }

        if ($this->directPeerDeleted($conversationId)) {
            throw new \RuntimeException('This account was deleted, so you can no longer send messages in this conversation.');
        }

        $this->assertNotBlocked($conversationId, (int) $userId);
        $this->assertPeerAcceptsMessages($conversationId, (int) $userId);

        $maxLen = (int) config('messaging.max_message_length', 0); // 0 = من غير حد
        if ($maxLen > 0 && mb_strlen($body) > $maxLen) {
            throw new \RuntimeException("Message is too long (max {$maxLen} characters).");
        }

        // Group rules: closed group / restricted member / allowed message types (no-op for 1:1 chats).
        $kinds = [];
        foreach (array_values((array) ($options['attachments'] ?? [])) as $file) {
            if ($file instanceof UploadedFile && !in_array(($options['message_type'] ?? 'text'), ['sticker', 'sticker_pack'], true)) {
                $kinds[] = $this->classifyKind(strtolower((string) $file->getClientOriginalExtension()), $file->getClientOriginalName(), $file->getClientMimeType());
            }
        }
        $this->groups->assertCanSend($conversationId, $userId, (string) ($options['message_type'] ?? 'text'), $body, $kinds);

        $this->assertNotRateLimited($userId);

        // رسالة "مرة واحدة / تايمر" ممنوع تتحوّل (forward) — وإلا الحماية تبقى بلا معنى.
        if (!empty($options['forwarded_from_id'])
            && DB::table('message_attachments')->where('message_id', (int) $options['forwarded_from_id'])->whereNotNull('view_mode')->exists()) {
            throw new \RuntimeException('View-once media cannot be forwarded.');
        }

        // عزل الضوضاء (اختياري لكل ملف): بنعالج الملفات المؤقتة قبل الـ transaction عشان ffmpeg ما يمسكش lock على الرسالة.
        // $options['denoise'] = مصفوفة flags بنفس ترتيب attachments. الفشل = الملف الأصلي بيتبعت (fail-open) والـ client بيتبلّغ.
        $noise = ['requested' => 0, 'applied' => 0, 'reason' => null];
        if ($hasAttachments) {
            foreach (array_values((array) $options['attachments']) as $i => $file) {
                if (empty($options['denoise'][$i]) || !($file instanceof UploadedFile)) {
                    continue;
                }
                $noise['requested']++;
                if ($this->denoise->denoiseUpload($file)) {
                    $noise['applied']++;
                } else {
                    $noise['reason'] = $this->denoise->lastReason();
                }
            }
        }

        // One transaction: a concurrent poll() must never see the message row
        // before its attachments exist (it would be delivered as an empty bubble
        // and never re-fetched, because the client's since_id moves past it).
        // المنشن (@اسم / @all): بنحسمه قبل الـ transaction عشان نستخدمه في الحفظ وفي الإشعارات.
        // @username اتكتب في النص بإيدي (من غير ما أختاره من القايمة) بيتحسب منشن برضه (لو الشخص عضو في المحادثة).
        $typedMentions = app(\App\Services\UsernameService::class)->idsInText((string) $body);
        $mentionedIds = $this->resolveMentions(
            $conversationId,
            array_merge((array) ($options['mentioned_user_ids'] ?? []), $typedMentions),
            !empty($options['mention_all']),
            (int) $userId
        );
        $mentionAll = !empty($options['mention_all']) && $this->isGroupConversation($conversationId);

        $message = DB::transaction(function () use ($conversationId, $userId, $body, $options, $hasAttachments, $mentionedIds) {
            // رسالة جديدة في محادثة محذوفة (في السلة) بترجّعها لقايمة الرسائل لكل الأعضاء.
            DB::table('conversation_participants')->where('conversation_id', $conversationId)->whereNotNull('deleted_at')->update(['deleted_at' => null]);
            $message = $this->messages->create(
                $conversationId,
                $userId,
                $body,
                null,
                $options['parent_message_id'] ?? null,
                $options['forwarded_from_id'] ?? null,
                $options['message_type'] ?? 'text',
                $options['metadata'] ?? null
            );

            if ($body !== '') {
                $this->messages->recordHashtags((int) $message->id, $body);
            }

            foreach ($mentionedIds as $mentionedId) {
                $this->messages->recordMention((int) $message->id, $mentionedId);
            }

            $maxAttachments = (int) config('messaging.max_attachments_per_message', 0); // 0 = من غير حد
            if ($hasAttachments) {
                if ($maxAttachments > 0 && count($options['attachments']) > $maxAttachments) {
                    throw new \RuntimeException("You can attach at most {$maxAttachments} files per message.");
                }
                foreach (array_values($options['attachments']) as $i => $file) {
                    $this->storeAttachment((int) $message->id, $userId, $conversationId, $file, $options['view_modes'][$i] ?? null, (int) ($options['view_seconds'][$i] ?? 0));
                }
            }

            return $message;
        });

        $this->conversations->touchUpdatedAt($conversationId);
        $this->conversations->markRead($conversationId, $userId);

        $sender = $this->users->findById($userId);
        foreach ($this->conversations->otherParticipants($conversationId, $userId) as $participant) {
            $isMentioned = in_array((int) $participant['id'], $mentionedIds, true);
            // المنشن المباشر (@اسمي) بيعدّي حتى لو المحادثة مكتومة؛ @all بيحترم الكتم.
            $breaksMute = $isMentioned && !$mentionAll;
            if (!$breaksMute && $this->isMuted($conversationId, $participant['id'])) {
                continue;
            }
            $np = $this->chatSettings->notifyPrefs((int) $participant['id']);
            if (!$np['notify']) {
                continue; // قفل إشعارات الرسائل من إعدادات الشات
            }
            $this->notifications->notify(
                $participant['id'],
                'new_message',
                $isMentioned
                    ? ($sender->full_name ?? 'a user') . ' mentioned you'
                    : 'New message from ' . ($sender->full_name ?? 'a user'),
                !$np['preview'] ? '(message)' : ($body !== '' ? mb_substr($body, 0, 140) : '(attachment)'),
                $this->messagesLinkFor($participant['id'], $conversationId)
            );
        }

        $shaped = $this->shapeMessage($this->messages->withRelations((int) $message->id), $userId);
        if ($noise['requested'] > 0) {
            $shaped['noise_reduction'] = $noise;
        }
        return $shaped;
    }

    /** يبدأ محادثة مباشرة (find-or-create) بالإيميل، من غير ما يبعت رسالة. */
    public function openOrStartDirectByEmail($userId, string $recipientEmail, bool $viaStoryReply = false): int
    {
        $recipient = $this->users->findByEmail(trim($recipientEmail));
        if (!$recipient) {
            throw new \RuntimeException('No user was found with that email.');
        }
        if ((string) $recipient->id === (string) $userId) {
            throw new \RuntimeException('You cannot start a conversation with yourself.');
        }

        $existing = $this->conversations->findDirectBetween($userId, $recipient->id);
        if ($existing) {
            return (int) $existing->id; // فتح محادثة قديمة مسموح حتى مع الحظر (القراءة/إلغاء الحظر)؛ الإرسال بيتمنع في sendMessage.
        }

        $this->assertNotBlockedPair((int) $userId, (int) $recipient->id);
        $this->assertGroupMessagingAllowed($userId, $recipient->id);
        if (!$viaStoryReply) { // الرد على استوري شافها صاحبها مسموحة حتى لو بيقفل المحادثات الجديدة
            $this->assertRecipientAcceptsMessages((int) $userId, (int) $recipient->id);
        }

        $conversation = $this->conversations->createWithParticipants(null, [$userId, $recipient->id]);
        return (int) $conversation->id;
    }

    /** POST /conversations/direct — يبدأ (أو يستخدم القائمة) محادثة مباشرة، وبيبعت أول رسالة لو body مش فاضي. */
    public function startConversation($userId, string $recipientEmail, string $body): int
    {
        $recipient = $this->users->findByEmail(trim($recipientEmail));
        if (!$recipient) {
            throw new \RuntimeException('No user was found with that email.');
        }
        if ((string) $recipient->id === (string) $userId) {
            throw new \RuntimeException('You cannot start a conversation with yourself.');
        }

        $existing = $this->conversations->findDirectBetween($userId, $recipient->id);
        $this->assertNotBlockedPair((int) $userId, (int) $recipient->id);
        if (!$existing) {
            $this->assertGroupMessagingAllowed($userId, $recipient->id);
            $this->assertRecipientAcceptsMessages((int) $userId, (int) $recipient->id);
        }
        $conversation = $existing ?? $this->conversations->createWithParticipants(null, [$userId, $recipient->id]);

        $body = trim($body);
        if ($body !== '') {
            $this->assertNotRateLimited($userId);
            $message = $this->messages->create((int) $conversation->id, $userId, $body);
            $this->messages->recordHashtags((int) $message->id, $body);
            $this->conversations->touchUpdatedAt((int) $conversation->id);
            $this->conversations->markRead((int) $conversation->id, $userId);

            $sender = $this->users->findById($userId);
            $this->notifications->notify(
                $recipient->id,
                'new_message',
                'New message from ' . ($sender->full_name ?? 'a user'),
                mb_substr($body, 0, 140),
                $this->messagesLinkFor($recipient->id, (int) $conversation->id)
            );
        }

        return (int) $conversation->id;
    }

    /** إعداد "مين يقدر يبدأ معايا محادثة" (الناس الجديدة) + تايمر التواصل — بيتطبّق قبل فتح محادثة جديدة. */
    private function assertRecipientAcceptsMessages(int $senderId, int $recipientId): void
    {
        $this->assertReach($recipientId, $senderId, 'messages');
    }

    /** يرمي خطأ مفهوم لو الطرف التاني قافل الخاصية دي (خصوصية) أو برّه ساعات التواصل (تايمر). */
    private function assertReach(int $ownerId, int $viewerId, string $what): void
    {
        $r = $this->chatSettings->reach($ownerId, $viewerId, $what);
        if ($r['ok']) {
            return;
        }
        if ($r['reason'] === 'schedule') {
            throw new \RuntimeException('This person is available ' . ChatSettingsService::scheduleLabel($r['schedule']) . '. Try again then.');
        }
        throw new \RuntimeException($what === 'calls' ? 'This person is not accepting calls from you.' : 'This person is not accepting messages from you.');
    }

    /**
     * Student Portal spec section 2: طالب بيقدر يراسل بس أعضاء نفس الجروب
     * بتاعه إلا لو فيه صلاحية إضافية اتوافق عليها، أو المؤسسة/الكلية/
     * المشرف بتوعه. مقيّدة على إنشاء محادثة *جديدة* بس. أي مرسل مش طالب
     * (staff/supervisor/university/admin/...)
     * مقيّدش خالص.
     * @throws \RuntimeException لو ممنوع
     */
    private function assertGroupMessagingAllowed($userId, $recipientId): void
    {
        // Admin → Platform Policy → "Restrict student messaging". Off (default) = anyone can message anyone.
        if (!PlatformPolicy::flag('messaging_restricted')) {
            return;
        }
        $senderStudent = $this->students->findByUserId($userId);
        if (!$senderStudent) {
            return;
        }

        $recipientStudent = $this->students->findByUserId($recipientId);
        if ($recipientStudent) {
            $this->assertStudentToStudentAllowed($userId, $recipientId, $senderStudent, $recipientStudent);
            return;
        }

        $this->assertStudentToInstitutionAllowed($recipientId, $senderStudent);
    }

    private function assertStudentToStudentAllowed($userId, $recipientId, $senderStudent, $recipientStudent): void
    {
        if ($senderStudent->group_id && (string) $senderStudent->group_id === (string) $recipientStudent->group_id) {
            return;
        }
        if ($this->permissions->hasApprovedGrant($userId, $recipientId)) {
            return;
        }
        throw new \RuntimeException(
            'You can only message members of your own project group. ' .
            'You can request permission to message this student from Messages > Permission Requests.'
        );
    }

    private function assertStudentToInstitutionAllowed($recipientId, $senderStudent): void
    {
        $university = $this->universities->findByUserId($recipientId);
        if ($university) {
            if ((string) $university->id === (string) $senderStudent->university_id) {
                return;
            }
            throw new \RuntimeException('You can only message your own university.');
        }

        $faculty = $this->faculties->findByUserId($recipientId);
        if ($faculty) {
            if ($senderStudent->faculty_id && (string) $faculty->id === (string) $senderStudent->faculty_id) {
                return;
            }
            throw new \RuntimeException('You can only message your own faculty.');
        }

        $staff = $this->academicStaff->findByUserId($recipientId);
        if ($staff) {
            if (
                ($staff->department_id && $senderStudent->department_id && (string) $staff->department_id === (string) $senderStudent->department_id)
                || ($staff->faculty_id && $senderStudent->faculty_id && (string) $staff->faculty_id === (string) $senderStudent->faculty_id)
                || ($staff->university_id && (string) $staff->university_id === (string) $senderStudent->university_id && !$staff->department_id && !$staff->faculty_id)
            ) {
                return;
            }
            throw new \RuntimeException('You can only message academic staff in your own department, faculty, or university.');
        }

        $supervisor = $this->supervisors->findByUserId($recipientId);
        if ($supervisor) {
            if ($this->supervisorAssignments->coversStudent($supervisor->id, $senderStudent->user_id)) {
                return;
            }
            throw new \RuntimeException('You can only message a supervisor assigned to you.');
        }

        // أي نوع حساب تاني (admin/security/data_analyst/...) من غير قيد.
    }

    /** رابط ثريد الرسايل مضبوط على بورتال المستلم نفسه (كل بورتال ليه /messages بتاعه). */
    private function messagesLinkFor($recipientId, int $conversationId): string
    {
        $role = $this->roles->primaryRoleFor((int) $recipientId);
        // البريفيكس لازم يطابق الراوتات في الفرونت (security / data-analysis ...)
        // مش اسم الدور (security_admin / data_analyst)، فنأخذه من home_route.
        $home = (string) config("roles.home_route.{$role}", '');
        $prefix = $home !== ''
            ? explode('/', trim($home, '/'))[0]
            : str_replace('_', '-', $role);
        return "/{$prefix}/messages/{$conversationId}";
    }


    /**
     * حالة التسليم/القراءة لمجموعة رسايل أنا مرسلها: sent | delivered | read.
     * read = كل المستلمين قروها (ومفعّلين read receipts)، delivered = كلهم استلموها.
     * استعلامين بس مهما كان عدد الرسايل.
     *
     * @param  array<int,int> $messageIds
     * @return array<int,string> message_id => status
     */
    private function receiptStatusMap(int $conversationId, array $messageIds): array
    {
        if (!$messageIds) {
            return [];
        }
        $senderId = DB::table('messages')->where('id', $messageIds[0])->value('sender_id');
        $recipients = DB::table('conversation_participants')
            ->where('conversation_id', $conversationId)->where('user_id', '!=', $senderId)->count();
        if ($recipients === 0) {
            return array_fill_keys($messageIds, 'sent');
        }
        $rows = DB::table('message_read_receipts')->whereIn('message_id', $messageIds)
            ->selectRaw('message_id, COUNT(delivered_at) AS delivered, COUNT(read_at) AS read_count')
            ->groupBy('message_id')->get()->keyBy('message_id');

        $out = [];
        foreach ($messageIds as $id) {
            $r = $rows[$id] ?? null;
            $out[$id] = !$r ? 'sent'
                : ((int) $r->read_count >= $recipients ? 'read' : ((int) $r->delivered >= $recipients ? 'delivered' : 'sent'));
        }
        return $out;
    }

    // -- Shaping -------------------------------------------------------------

    private function shapeMessage(array $m, $viewerId): array
    {
        $pollExtra = [];
        if (($m['message_type'] ?? 'text') === 'poll' && empty($m['is_deleted'])) {
            $pollExtra = $this->pollSummary((int) $m['id'], $viewerId);
        }
        return $pollExtra + [
            'id'                 => (int) $m['id'],
            'conversation_id'    => (int) $m['conversation_id'],
            'body'               => $m['is_deleted'] ? null : $m['body'],
            'message_type'       => $m['message_type'] ?? 'text',
            'metadata'           => !$m['is_deleted'] && isset($m['metadata']) && $m['metadata'] ? json_decode($m['metadata'], true) : null,
            'sender_id'          => $m['sender_id'],
            'sender_name'        => $m['sender_name'],
            'sender_avatar'      => $this->isAvatarHidden((int) $m['sender_id'], $viewerId) ? null : ($m['sender_avatar'] ?? null),
            'is_mine'            => (string) $m['sender_id'] === (string) $viewerId,
            'is_edited'          => (bool) ($m['is_edited'] ?? false),
            // انتهت مدة التثبيت؟ تتعامل كأنها مش مثبّتة (من غير cron).
            'is_pinned'          => (bool) ($m['is_pinned'] ?? false) && (empty($m['pinned_until']) || strtotime((string) $m['pinned_until']) > time()),
            'pinned_until'       => !empty($m['is_pinned']) && !empty($m['pinned_until']) ? $m['pinned_until'] : null,
            'pinned_at'          => !empty($m['is_pinned']) ? ($m['pinned_at'] ?? null) : null,
            'pinned_by_name'     => !empty($m['is_pinned']) ? ($m['pinned_by_name'] ?? null) : null,
            'is_starred'         => $this->isStarredFor((int) $m['id'], $viewerId),
            'is_deleted'         => (bool) ($m['is_deleted'] ?? false),
            'deleted_reason'     => !empty($m['is_deleted']) ? ($m['deleted_reason'] ?? null) : null,
            'created_at'         => $m['created_at'],
            'edited_at'          => $m['edited_at'] ?? null,
            'parent_message_id'  => $m['parent_message_id'] ?? null,
            'parent_body'        => $m['parent_body'] ?? null,
            'parent_sender_name' => $m['parent_sender_name'] ?? null,
            'forwarded_from_id'  => $m['forwarded_from_id'] ?? null,
            'attachments'        => !empty($m['is_deleted']) ? [] : array_map(fn ($a) => $this->shapeAttachment($a), $m['attachments'] ?? []),
            'reactions'          => $m['reactions'] ?? [],
            'mentions'           => $m['mentions'] ?? [],
        ];
    }

    private function shapeAttachment(array $a): array
    {
        // View-once / timer media: the real file URL is NEVER sent to the client. It can only be fetched once, through
        // GET /messaging/attachments/{id}/view-once (which deletes the file from the server right after sending it).
        if (!empty($a['view_mode'])) {
            return [
                'id'               => (int) $a['id'],
                'kind'             => $a['kind'],
                'url'              => null,
                'thumbnail_url'    => null,
                'original_name'    => $a['kind'] === 'video' ? 'view-once-video' : 'view-once-photo',
                'mime_type'        => null,
                'extension'        => null,
                'size_bytes'       => 0,
                'width'            => null,
                'height'           => null,
                'duration_seconds' => null,
                'waveform'         => null,
                'view_mode'        => $a['view_mode'],
                'view_seconds'     => $a['view_seconds'] !== null ? (int) $a['view_seconds'] : null,
                'consumed'         => !empty($a['viewed_at']),
            ];
        }
        return [
            'id'               => (int) $a['id'],
            'kind'             => $a['kind'],
            // ملفات الشات خاصة (خارج public/): الرابط ده route محمي بالتوكن والعضوية — مش /uploads/... العام.
            'url'              => '/api/v1/messaging/attachments/' . (int) $a['id'] . '/file',
            'thumbnail_url'    => !empty($a['thumbnail_path']) ? '/api/v1/messaging/attachments/' . (int) $a['id'] . '/thumbnail' : null,
            'original_name'    => $a['original_name'],
            'mime_type'        => $a['mime_type'],
            'extension'        => $a['extension'],
            'size_bytes'       => (int) $a['size_bytes'],
            'width'            => $a['width'] !== null ? (int) $a['width'] : null,
            'height'           => $a['height'] !== null ? (int) $a['height'] : null,
            'duration_seconds' => $a['duration_seconds'] !== null ? (int) $a['duration_seconds'] : null,
            'waveform'         => $a['waveform_json'] ?? null,
        ];
    }

    private function classifyKind(string $extension, ?string $originalName = null, ?string $mime = null): string
    {
        $extension = strtolower($extension);
        // Recorded voice notes are audio-only .webm files; by extension alone they would be classed as video.
        if (($originalName !== null && preg_match('/^voice-message-/i', $originalName)) || ($mime !== null && str_starts_with(strtolower($mime), 'audio/'))) {
            return 'audio';
        }
        $map = [
            'image'    => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tiff', 'svg'],
            'video'    => \App\Services\MediaProbeService::VIDEO_EXTENSIONS,
            'audio'    => ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'opus', 'weba'],
            'archive'  => ['zip', 'rar', '7z'],
            'code'     => ['php', 'js', 'ts', 'py', 'java', 'c', 'cpp', 'cs', 'go', 'rb', 'html', 'css', 'sql', 'sh', 'yml', 'yaml'],
            'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'json', 'xml', 'txt', 'md', 'log'],
        ];
        foreach ($map as $kind => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return $kind;
            }
        }
        return 'file';
    }

    /** بيخزّن ملف واحد مرفوع (UploadedFile) عبر FileUploadService (فئة 'messages')، وبيسجّله كصف message_attachments. */
    private function storeAttachment(int $messageId, $uploaderId, int $conversationId, UploadedFile $file, $viewMode = null, int $viewSeconds = 0): void
    {
        // ملف اترفع بالأجزاء له سقفه الخاص (messaging.chunked.max_bytes) بدل سقف السياسة العام.
        $absoluteMaxKb = $file instanceof \App\Support\ChunkedUploadedFile ? (int) floor((int) config('messaging.chunked.max_bytes') / 1024) : null;
        $stored = $this->uploads->store($file, 'messages', 'conv_' . $conversationId, null, null, $absoluteMaxKb);
        $kind = $this->classifyKind($stored['extension'], $file->getClientOriginalName(), $file->getClientMimeType());
        $absolutePath = FileUploadService::absolutePath($stored['stored_path']);

        // حاويات الفيديو (mp4 / mov / 3gp / webm / mkv …) ساعات بتشيل صوت بس (تسجيلات واتساب الصوتية مثلًا): نصنّفها "صوت"
        // عشان تتشغّل في مشغّل الصوت (بالسرعات 1x / 1.5x / 2x) بدل ما تظهر كفيديو أسود.
        if ($kind === 'video') {
            try {
                if (app(\App\Services\MediaProbeService::class)->isAudioOnly($absolutePath)) {
                    $kind = 'audio';
                }
            } catch (\Throwable $e) {
                \Log::warning('Audio-only probe failed for chat attachment', ['error' => $e->getMessage()]);
            }
        }

        [$width, $height] = $kind === 'image' ? $this->imageDimensions($absolutePath) : [null, null];

        // فيديو: صورة مصغّرة (فريم) + المدة — من غيرها الشات بيعرض أيقونة الـ WebView الرمادية بدل صورة الفيديو. ffmpeg اختياري (fail-open).
        $thumbnailPath = null;
        $duration = null;
        if ($kind === 'video') {
            try {
                $probe = app(\App\Services\MediaProbeService::class);
                // أي صيغة/ترميز → mp4 (H.264/AAC) عشان يشتغل عند كل المستلمين (fail-open)
                $conv = $probe->makeWebPlayable($stored['stored_path']);
                if ($conv) {
                    $stored = \App\Services\MediaProbeService::applyConversion($stored, $conv);
                    $absolutePath = FileUploadService::absolutePath($stored['stored_path']);
                }
                $thumbnailPath = $probe->videoThumbnail($absolutePath, dirname($stored['stored_path']));
                $duration = $probe->duration($absolutePath);
            } catch (\Throwable $e) {
                \Log::warning('Video thumbnail/duration failed for chat attachment', ['error' => $e->getMessage()]);
            }
        }

        // صوت (رسائل صوتية): إعادة تغليف بدون إعادة ترميز عشان الملف يبقى له مدة وفهرس seek — من غيرهم المستلم كان
        // بينزّل الملف كله ويعمل seek وهمي لكل رسالة صوتية، وده اللي بيخلي التشغيل تقيل ومتقطع.
        $storedSize = $stored['size_bytes'];
        if ($kind === 'audio') {
            try {
                $duration = app(\App\Services\MediaProbeService::class)->normalizeAudio($absolutePath);
                clearstatcache(true, $absolutePath);
                $storedSize = @filesize($absolutePath) ?: $storedSize;
                \App\Support\UploadMirror::push($stored['stored_path'], $absolutePath); // النسخة المعدّلة (remux) هي اللي تتحفظ
            } catch (\Throwable $e) {
                \Log::warning('Audio normalize failed for chat attachment', ['error' => $e->getMessage()]);
            }
        }

        // "مرة واحدة / تايمر" مسموحة للصور والفيديو بس.
        $viewMode = in_array($viewMode, ['once', 'timer'], true) && in_array($kind, ['image', 'video'], true) ? $viewMode : null;
        $viewSeconds = $viewMode === 'timer' ? max(1, min(60, $viewSeconds ?: 10)) : null;

        DB::table('message_attachments')->insert([
            'view_mode'        => $viewMode,
            'view_seconds'     => $viewSeconds,
            'message_id'       => $messageId,
            'uploader_id'      => $uploaderId,
            'kind'             => $kind,
            'stored_path'      => $stored['stored_path'],
            'thumbnail_path'   => $thumbnailPath,
            'original_name'    => $stored['original_name'],
            'mime_type'        => $stored['mime_type'],
            'extension'        => $stored['extension'],
            'size_bytes'       => $storedSize,
            'width'            => $width,
            'height'           => $height,
            'duration_seconds' => $duration,
            'created_at'       => now(),
        ]);
    }

    private function imageDimensions(string $absolutePath): array
    {
        if (!is_file($absolutePath)) {
            return [null, null];
        }
        $size = @getimagesize($absolutePath);
        return $size ? [$size[0], $size[1]] : [null, null];
    }

    /** Rate Limiting / Spam Protection — بيرمي لو اليوزر بعت رسايل كتير أوي في النافذة الزمنية المضبوطة. */
    private function assertNotRateLimited($userId): void
    {
        $cfg = config('messaging.rate_limit', ['max_messages' => 0, 'window_seconds' => 60]);
        if ((int) ($cfg['max_messages'] ?? 0) <= 0) {
            return; // 0 = الحماية من سرعة الإرسال مقفولة
        }
        $since = date('Y-m-d H:i:s', time() - (int) $cfg['window_seconds']);
        if ($this->messages->countSentSince($userId, $since) >= (int) $cfg['max_messages']) {
            throw new \RuntimeException('You are sending messages too fast. Please wait a moment and try again.');
        }
    }

    /**
     * @param array<int,int|string> $explicitMentionIds ids جاهزة من الـ tag-picker — بتتأكد إنهم فعلاً أعضاء في المحادثة بس
     * @param bool $mentionAll @all — كل أعضاء الجروب (مش المرسل)؛ بيتجاهل في المحادثات الفردية
     * @return int[]
     */
    private function resolveMentions(int $conversationId, array $explicitMentionIds, bool $mentionAll = false, int $senderId = 0): array
    {
        if (!$explicitMentionIds && !$mentionAll) {
            return [];
        }
        $participantIds = array_map('intval', array_column($this->allParticipants($conversationId), 'id'));
        $ids = array_map('intval', array_intersect(array_map('strval', $explicitMentionIds), array_map('strval', $participantIds)));
        if ($mentionAll && $this->isGroupConversation($conversationId)) {
            $ids = array_merge($ids, $participantIds);
        }
        // مفيش معنى إنك تعمل منشن لنفسك.
        return array_values(array_unique(array_filter($ids, fn ($id) => $id > 0 && $id !== $senderId)));
    }

    private function isGroupConversation(int $conversationId): bool
    {
        return (bool) DB::table('conversations')->where('id', $conversationId)->value('is_group');
    }

    private function isMuted(int $conversationId, $userId): bool
    {
        return $this->conversations->isMuted($conversationId, $userId);
    }

    // -- Message management (edit / delete / restore / undo / pin) ---------

    public function editMessage(int $messageId, $userId, string $newBody): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || (string) $message->sender_id !== (string) $userId) {
            throw new \RuntimeException('Message not found.');
        }
        $newBody = trim($newBody);
        if ($newBody === '') {
            throw new \RuntimeException('Message cannot be empty.');
        }
        $editWindow = (int) config('messaging.edit_window_minutes', 0);
        if ($editWindow > 0 && strtotime($message->created_at) < time() - $editWindow * 60) {
            throw new \RuntimeException('This message can no longer be edited.');
        }

        $this->messages->edit($messageId, $newBody);
        $this->messages->recordHashtags($messageId, $newBody);

        return $this->shapeMessage($this->messages->withRelations($messageId), $userId);
    }

    /** "Delete For Me" — إخفاء لليوزر ده بس. */
    public function deleteForMe(int $messageId, $userId): void
    {
        $message = $this->messages->find($messageId);
        if (!$message || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Message not found.');
        }
        $this->messages->hideForUser($messageId, $userId);
    }

    /** "Delete For Everyone (within configurable time window)". */
    public function deleteForEveryone(int $messageId, $userId): void
    {
        $message = $this->messages->find($messageId);
        if (!$message) {
            throw new \RuntimeException('Message not found.');
        }
        $isSender = (string) $message->sender_id === (string) $userId;
        $isConvoAdmin = in_array($this->conversations->memberRole((int) $message->conversation_id, $userId), ['owner', 'admin'], true);
        if (!$isSender && !$isConvoAdmin) {
            throw new \RuntimeException('You cannot delete this message.');
        }

        $window = (int) config('messaging.delete_for_everyone_window_minutes', 15);
        if ($isSender && !$isConvoAdmin && $window > 0 && strtotime($message->created_at) < time() - $window * 60) {
            throw new \RuntimeException('This message can no longer be deleted for everyone.');
        }

        $this->messages->deleteForEveryone($messageId, $userId);
    }

    /** "Restore Deleted Message" — صاحب الرسالة أو owner/admin بس. */
    public function restoreMessage(int $messageId, $userId): void
    {
        $message = $this->messages->find($messageId);
        if (!$message) {
            throw new \RuntimeException('Message not found.');
        }
        $isSender = (string) $message->sender_id === (string) $userId;
        $isConvoAdmin = in_array($this->conversations->memberRole((int) $message->conversation_id, $userId), ['owner', 'admin'], true);
        if (!$isSender && !$isConvoAdmin) {
            throw new \RuntimeException('You cannot restore this message.');
        }
        $this->messages->restore($messageId);
    }

    /** "Undo Send" — صاحب الرسالة بس، نافذة زمنية قصيرة، hard delete حقيقي (مش قابل للاسترجاع). */
    public function undoSend(int $messageId, $userId): void
    {
        $message = $this->messages->withRelations($messageId);
        if (!$message) {
            throw new \RuntimeException('Message not found.');
        }
        if ((string) $message['sender_id'] !== (string) $userId) {
            throw new \RuntimeException('You can only undo your own messages.');
        }
        if ((int) ($message['is_deleted'] ?? 0) === 1) {
            throw new \RuntimeException('This message was already deleted.');
        }

        $window = (int) config('messaging.undo_send_window_seconds', 10);
        if ($window > 0 && strtotime($message['created_at']) < time() - $window) {
            throw new \RuntimeException('This message can no longer be undone.');
        }

        // الملفات بتفضل على السيرفر (حذف ناعم) لشاشة الإشراف.
        $this->messages->unsend($messageId, $userId);
    }

    public function history(int $messageId, $userId): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Message not found.');
        }
        return array_map(fn ($v) => ['body' => $v->body, 'edited_at' => $v->edited_at], $this->messages->history($messageId));
    }

    /** مدد التثبيت المسموحة. 'forever' = من غير انتهاء. */
    public const PIN_DURATIONS = ['24h' => '+24 hours', '7d' => '+7 days', '30d' => '+30 days', 'forever' => null];

    /** @param string $duration واحد من PIN_DURATIONS (بيتجاهل لو $pinned=false). */
    public function setPinned(int $messageId, $userId, bool $pinned, string $duration = 'forever'): void
    {
        $message = $this->messages->find($messageId);
        if (!$message || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Message not found.');
        }
        if (!array_key_exists($duration, self::PIN_DURATIONS)) {
            throw new \InvalidArgumentException('Invalid pin duration.');
        }
        $until = $pinned && self::PIN_DURATIONS[$duration] ? now()->modify(self::PIN_DURATIONS[$duration]) : null;
        $this->messages->setPinned($messageId, $pinned, $until, $userId);
    }

    public function pinnedMessages(int $conversationId, $userId): array
    {
        if (!$this->conversations->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('Conversation not found.');
        }
        return array_map(fn ($m) => $this->shapeMessage($m, $userId), $this->messages->pinnedForConversation($conversationId));
    }

    // -- Reactions -----------------------------------------------------------

    public function toggleReaction(int $messageId, $userId, string $emoji): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Message not found.');
        }

        $existing = DB::table('message_reactions')
            ->where('message_id', $messageId)->where('user_id', $userId)->where('emoji', $emoji)
            ->first();

        if ($existing) {
            // نفس الإيموجي تاني = شيل الريأكشن
            DB::table('message_reactions')->where('id', $existing->id)->delete();
        } else {
            // ريأكشن واحد بس لكل مستخدم على الرسالة: الجديد بيمسح القديم ويحل مكانه
            DB::transaction(function () use ($messageId, $userId, $emoji) {
                DB::table('message_reactions')->where('message_id', $messageId)->where('user_id', $userId)->delete();
                DB::table('message_reactions')->insert([
                    'message_id' => $messageId, 'user_id' => $userId, 'emoji' => $emoji, 'created_at' => now(),
                ]);
            });
        }

        $shaped = $this->messages->withRelations($messageId);
        return $shaped['reactions'] ?? [];
    }

    // -- Search / mentions -----------------------------------------------

    public function searchMessages($userId, string $query, ?int $conversationId = null): array
    {
        if ($conversationId !== null && !$this->conversations->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('Conversation not found.');
        }
        return array_map(fn ($m) => $this->shapeMessage($m, $userId), $this->messages->search($userId, $query, $conversationId));
    }

    public function mentionsOfMe($userId): array
    {
        return array_map(fn ($m) => $this->shapeMessage($m, $userId), $this->messages->mentionsOf($userId));
    }

    // -- Group / team conversations ----------------------------------------

    public function createGroupConversation($creatorId, string $groupName, array $memberIds, ?string $description = null): array
    {
        $groupName = trim($groupName);
        if ($groupName === '') {
            throw new \RuntimeException('Group name is required.');
        }
        // اللي مقفل "مين يضيفني لمجموعات" من الشخص ده بيتتخطى (مش بنفشّل إنشاء المجموعة كلها).
        $memberIds = array_values(array_filter(array_map('intval', $memberIds), fn ($m) => $m > 0 && $this->chatSettings->allows($m, (int) $creatorId, 'groups')));
        $conversation = $this->conversations->createGroup(mb_substr($groupName, 0, 100), $creatorId, $memberIds);
        $this->groups->afterCreate((int) $conversation->id, $creatorId, $description);
        return $this->threadForUser((int) $conversation->id, $creatorId) ?? [];
    }

    /** أول فتح لـ "الرسائل المحفوظة" (من الـ API مباشرة): ترجّع id المحادثة. */
    public function savedConversationId($userId): int
    {
        return (int) $this->conversations->savedConversationFor((int) $userId)->id;
    }

    /** تسمية "الرسائل المحفوظة" (صاحبها بس). اسم فاضي = رجوع للاسم الافتراضي. */
    public function renameSaved(int $conversationId, $userId, ?string $name): ?string
    {
        $c = $this->conversations->find($conversationId);
        if (!$c || (string) $c->saved_for_user_id !== (string) $userId) {
            throw new \RuntimeException('Conversation not found.');
        }
        $name = trim((string) $name);
        if (mb_strlen($name) > 60) {
            throw new \RuntimeException('Name is too long (max 60 characters).');
        }
        $c->subject = $name === '' ? null : $name;
        $c->save();
        return $c->subject;
    }

    /** كارت صاحب "الرسائل المحفوظة" (هو المشارك الوحيد فيها): الاسم/الصورة/الدور/الجهة/الإيميل. */
    private function savedOwnerCard(int $conversationId): ?array
    {
        $me = $this->conversations->otherParticipants($conversationId, 0)[0] ?? null;
        if (!$me) {
            return null;
        }
        return [
            'id'           => (int) $me['id'],
            'full_name'    => $me['full_name'],
            'email'        => $me['email'] ?? '',
            'avatar_path'  => $me['avatar_path'] ?? null,
            'account_role' => $me['account_role'] ?? null,
            'org'          => $me['org'] ?? null,
        ];
    }

    private const AVATAR_EXT = ['jpg', 'jpeg', 'png', 'webp'];
    private const AVATAR_MAX_KB = 5120;

    /**
     * تغيير صورتي من داخل الشات (لكل الأدوار — نفس عمود users.avatar_path اللي كل بوابة بتستخدمه).
     * @return string|null المسار الجديد
     */
    public function setMyAvatar($userId, $file): ?string
    {
        $user = \App\Models\User::find((int) $userId);
        if (!$user) {
            throw new \RuntimeException('User not found.');
        }
        // الأصل بيتخزّن خاص (مفيش رابط مباشر) والمعروض في كل حتة نسخة مصغّرة — شوف ProfilePhotoService.
        $thumb = app(ProfilePhotoService::class)->storeFor((int) $user->id, $file);
        $old = $user->avatar_path;
        $user->fill(['avatar_path' => $thumb]);
        $user->save();
        if ($old && $old !== $thumb) {
            $this->uploads->delete($old);
        }
        return $thumb;
    }

    public function removeMyAvatar($userId): void
    {
        $user = \App\Models\User::find((int) $userId);
        if (!$user) {
            throw new \RuntimeException('User not found.');
        }
        $old = $user->avatar_path;
        $user->fill(['avatar_path' => null]);
        $user->save();
        if ($old) {
            $this->uploads->delete($old);
        }
        app(ProfilePhotoService::class)->deleteFor((int) $user->id);
    }

    public function addMember(int $conversationId, $actingUserId, $newUserId): void
    {
        if (DB::table('conversations')->where('id', $conversationId)->whereNotNull('saved_for_user_id')->exists()) {
            throw new \RuntimeException('You cannot add people to Saved Messages.');
        }
        if (!$this->chatSettings->allows((int) $newUserId, (int) $actingUserId, 'groups')) {
            throw new \RuntimeException('This person does not allow being added to groups by you.');
        }
        $this->groups->addMembers($conversationId, $actingUserId, [$newUserId]);
    }

    public function removeMember(int $conversationId, $actingUserId, $targetUserId): void
    {
        if ((string) $actingUserId === (string) $targetUserId) {
            $this->groups->leave($conversationId, $actingUserId);
            return;
        }
        $this->groups->removeMember($conversationId, $actingUserId, $targetUserId);
    }

    public function setMemberRole(int $conversationId, $actingUserId, $targetUserId, string $role): void
    {
        $this->groups->setRole($conversationId, $actingUserId, $targetUserId, $role);
    }

    public function renameGroup(int $conversationId, $actingUserId, string $groupName): void
    {
        $this->groups->update($conversationId, $actingUserId, ['name' => $groupName]);
    }

    // -- Per-member conversation state (favorite/pin/mute/archive/category) --

    public function toggleMemberFlag(int $conversationId, $userId, string $flag, bool $value): void
    {
        if (!$this->conversations->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('Conversation not found.');
        }
        $this->conversations->setMemberFlag($conversationId, $userId, $flag, $value);
    }

    public function setCategory(int $conversationId, $userId, ?string $category): void
    {
        if (!$this->conversations->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('Conversation not found.');
        }
        $this->conversations->setMemberCategory($conversationId, $userId, $category !== '' ? $category : null);
    }

    public function categoriesForUser($userId): array
    {
        return $this->conversations->categoriesForUser($userId);
    }

    // -- Read receipts / typing / presence (polling-based) -----------------

    public function readReceiptsEnabled($userId): bool
    {
        return $this->settings->get('messaging_read_receipts_enabled', 'user', $userId, '1') === '1';
    }

    // -- Chat privacy (متاح لكل الأدوار، مش للطالب بس) -------------------------

    /** @var array<int,bool> كاش per-request: user_id => صورته مخفية؟ */
    private array $avatarHiddenCache = [];

    /**
     * هل صورة $ownerId مخفية عن $viewerId؟ (صاحب الصورة بيشوف صورته دايمًا).
     * مخفية لو: "صورتي للعامة" مقفولة (كل البوابات)، أو إعداد "مين يشوف صورتي" في الشات مش مسموح للمشاهد ده.
     * من غير مشاهد معروف ($viewerId = null) بنتصرف كأنه شخص غريب.
     */
    public function isAvatarHidden(int $ownerId, $viewerId = null): bool
    {
        if ($viewerId !== null && (string) $ownerId === (string) $viewerId) {
            return false;
        }
        if (!array_key_exists($ownerId, $this->avatarHiddenCache)) {
            $this->avatarHiddenCache[$ownerId] = $this->settings->get('profile_photo_public', 'user', $ownerId, '1') === '0';
        }
        if ($this->avatarHiddenCache[$ownerId]) {
            return true;
        }
        return !$this->chatSettings->allows($ownerId, $viewerId !== null ? (int) $viewerId : null, 'avatar');
    }

    /** بيو المستخدم لو مسموح للمشاهد يشوفه (وإلا null). */
    public function bioFor(int $ownerId, $viewerId): ?string
    {
        if (!$this->chatSettings->allows($ownerId, $viewerId !== null ? (int) $viewerId : null, 'bio')) {
            return null;
        }
        $bio = $this->chatSettings->bio($ownerId);
        return $bio !== '' ? $bio : null;
    }

    /** بيطبّق خصوصية الصورة + البايو على المشاركين من منظور المشاهد $viewerId. */
    private function applyAvatarPrivacy(array $participants, $viewerId = null): array
    {
        foreach ($participants as &$p) {
            if (isset($p['id'])) {
                if ($this->isAvatarHidden((int) $p['id'], $viewerId)) {
                    $p['avatar_path'] = null;
                }
                $p['bio'] = $this->bioFor((int) $p['id'], $viewerId);
                $p['bio_style'] = $p['bio'] !== null ? $this->chatSettings->bioStyle((int) $p['id']) : null;
            }
        }
        unset($p);
        return $participants;
    }

    /**
     * يعلّم المشاركين اللي حساباتهم اتحذفت (is_deleted) ويخفي صورتهم وإيميلهم — الاسم بيفضل عشان المحادثة تفضل مفهومة.
     * @param array<int,array<string,mixed>> $participants
     * @return array<int,array<string,mixed>>
     */
    private function flagDeleted(array $participants): array
    {
        foreach ($participants as &$p) {
            $p['is_deleted'] = !empty($p['deleted_at']);
            unset($p['deleted_at']);
            if ($p['is_deleted']) {
                $p['avatar_path'] = null;
                $p['bio'] = null;
                $p['bio_style'] = null;
                $p['email'] = '';
            }
        }
        unset($p);

        return $participants;
    }

    /** @throws \RuntimeException لو المحادثة مباشرة وأي طرف حظر التاني. */
    private function assertNotBlocked(int $conversationId, int $userId): void
    {
        $peerId = $this->safety->directPeerId($conversationId, $userId);
        if ($peerId !== null) {
            $this->assertNotBlockedPair($userId, $peerId);
        }
    }

    /**
     * إعداد "مين يقدر يراسلني": بيتطبّق على كل رسالة في المحادثة المباشرة (مش بس لما تتفتح) — لو الطرف التاني مقفلها قدامك
     * ("لا أحد" / مش في القايمة) الإرسال بيترفض حتى في محادثة قديمة. المجموعات و"الرسائل المحفوظة" مش داخلين.
     */
    private function assertPeerAcceptsMessages(int $conversationId, int $userId): void
    {
        $peerId = $this->safety->directPeerId($conversationId, $userId);
        if ($peerId !== null && $peerId !== $userId) {
            $this->assertReach($peerId, $userId, 'messages');
        }
    }

    private function assertNotBlockedPair(int $userId, int $peerId): void
    {
        $dir = $this->safety->blockDirection($userId, $peerId);
        if ($dir === 'me') {
            throw new \RuntimeException('You blocked this user. Unblock them to send messages.');
        }
        if ($dir === 'peer') {
            throw new \RuntimeException('You cannot send messages to this user.');
        }
    }

    /** محادثة مباشرة (مش جروب) والطرف التاني فيها حسابه محذوف؟ */
    private function directPeerDeleted(int $conversationId): bool
    {
        if (DB::table('conversations')->where('id', $conversationId)->value('is_group')) {
            return false;
        }

        return DB::table('conversation_participants as cp')
            ->join('users as u', 'u.id', '=', 'cp.user_id')
            ->where('cp.conversation_id', $conversationId)
            ->whereNotNull('u.deleted_at')
            ->exists();
    }

    /**
     * صاحب الحساب اتحذف (أو اترجّع): سطر نظام في كل محادثاته + إشعار لكل طرف في محادثة مباشرة.
     * الحالة الفعلية (peer_deleted) بتتحسب لحظيًا من users.deleted_at، فده إضافة للتنبيه مش مصدر الحقيقة.
     */
    public function announceAccountEvent(int $userId, string $event): void
    {
        $name = (string) (DB::table('users')->where('id', $userId)->value('full_name') ?? '');
        $convs = DB::table('conversation_participants as cp')
            ->join('conversations as c', 'c.id', '=', 'cp.conversation_id')
            ->where('cp.user_id', $userId)
            ->get(['c.id', 'c.is_group']);

        foreach ($convs as $c) {
            $cid = (int) $c->id;
            $meta = ['event' => $event, 'actor_id' => $userId, 'actor_name' => $name];
            $this->messages->create($cid, $userId, $event === 'account_deleted' ? "{$name} deleted their account" : "{$name}'s account was restored", null, null, null, 'system', $meta);
            $this->conversations->touchUpdatedAt($cid);

            if ($c->is_group) {
                continue;
            }
            $peerId = DB::table('conversation_participants')->where('conversation_id', $cid)->where('user_id', '!=', $userId)->value('user_id');
            if (!$peerId) {
                continue;
            }
            $ar = (DB::table('users')->where('id', $peerId)->value('preferred_language') ?? 'ar') === 'ar';
            $deleted = $event === 'account_deleted';
            try {
                $this->notifications->notify(
                    (int) $peerId,
                    'message_account_status',
                    $deleted ? ($ar ? "{$name} حذف حسابه" : "{$name} deleted their account") : ($ar ? "{$name} استرجع حسابه" : "{$name} restored their account"),
                    $deleted ? ($ar ? 'لم يعد بإمكانك مراسلته. تقدر تقرأ المحادثة القديمة فقط.' : 'You can no longer message them. You can still read the old conversation.')
                             : ($ar ? 'تقدر تكمل المحادثة معه من جديد.' : 'You can continue the conversation again.'),
                    $this->messagesLinkFor($peerId, $cid)
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** @return array{read_receipts_enabled:bool,show_avatar:bool} */
    public function chatPrivacyFor($userId): array
    {
        $s = $this->chatSettings->get((int) $userId);
        return [
            'read_receipts_enabled' => $s['read_receipts_enabled'],
            'show_avatar'           => $s['privacy']['avatar']['audience'] !== 'nobody',
        ];
    }

    /**
     * واجهة قديمة (مفتاحين بس) — بتكتب في نفس مخزن إعدادات الشات الجديد.
     * @param array{read_receipts_enabled?:mixed,show_avatar?:mixed} $input أي مفتاح مش مبعوت بيفضل زي ما هو
     * @return array{read_receipts_enabled:bool,show_avatar:bool}
     */
    public function updateChatPrivacy($userId, array $input): array
    {
        $patch = [];
        if (array_key_exists('read_receipts_enabled', $input)) {
            $patch['read_receipts_enabled'] = $input['read_receipts_enabled'];
        }
        if (array_key_exists('show_avatar', $input)) {
            $show = filter_var($input['show_avatar'], FILTER_VALIDATE_BOOLEAN);
            $cur = $this->chatSettings->get((int) $userId)['privacy']['avatar'];
            $patch['privacy'] = ['avatar' => ['audience' => $show ? ($cur['audience'] === 'nobody' ? 'everyone' : $cur['audience']) : 'nobody']];
            unset($this->avatarHiddenCache[(int) $userId]);
        }
        if ($patch) {
            $this->chatSettings->update((int) $userId, $patch);
        }
        return $this->chatPrivacyFor($userId);
    }

    public function markConversationRead(int $conversationId, $userId): void
    {
        if (!$this->conversations->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('Conversation not found.');
        }
        $this->markMessagesRead($conversationId, $userId);
    }

    /** بتحدد كل الرسايل اللي لسه معلّمة unread من مرسلين تانيين في المحادثة كـ delivered+read لليوزر ده. */
    private function markMessagesRead(int $conversationId, $userId): void
    {
        $now = now();
        $readAt = $this->readReceiptsEnabled($userId) ? $now : null;

        $messageIds = DB::table('messages')->where('conversation_id', $conversationId)->where('sender_id', '!=', $userId)->pluck('id');
        foreach ($messageIds as $mid) {
            $existing = DB::table('message_read_receipts')->where('message_id', $mid)->where('user_id', $userId)->first();
            DB::table('message_read_receipts')->updateOrInsert(
                ['message_id' => $mid, 'user_id' => $userId],
                ['delivered_at' => $existing->delivered_at ?? $now, 'read_at' => $readAt]
            );
        }

        $this->conversations->markRead($conversationId, $userId);
        $this->notifications->markConversationNotificationsRead($userId, $conversationId);
    }

    /** حالة القراءة/التسليم لكل مستلم لرسالة واحدة (Sent/Delivered/Read). */
    public function readReceipts(int $messageId, $userId): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Message not found.');
        }
        return DB::table('message_read_receipts as rr')
            ->join('users as u', 'u.id', '=', 'rr.user_id')
            ->where('rr.message_id', $messageId)
            ->whereNotNull('rr.read_at')
            ->select('rr.user_id', 'u.full_name', 'rr.delivered_at', 'rr.read_at')
            ->get()
            ->all();
    }

    // -- Star / Favourites / Message info (قائمة الرسالة) ---------------------

    /** @var array<int,array<int,true>> كاش per-request: user_id => [message_id => true] */
    private array $starCache = [];

    private function isStarredFor(int $messageId, $viewerId): bool
    {
        if ($viewerId === null || $viewerId === '') {
            return false;
        }
        $uid = (int) $viewerId;
        if (!isset($this->starCache[$uid])) {
            try {
                $this->starCache[$uid] = array_fill_keys(
                    DB::table('message_stars')->where('user_id', $uid)->pluck('message_id')->map(fn ($v) => (int) $v)->all(),
                    true
                );
            } catch (\Throwable $e) {
                $this->starCache[$uid] = []; // الجدول لسه متعملوش migrate
            }
        }
        return isset($this->starCache[$uid][$messageId]);
    }

    /** نجمة شخصية: لازم تكون عضو في المحادثة، والرسالة مش محذوفة. */
    public function setStarred(int $messageId, $userId, bool $starred): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Message not found.');
        }
        if ($starred) {
            if (!empty($message->is_deleted)) {
                throw new \RuntimeException('This message was deleted.');
            }
            DB::table('message_stars')->insertOrIgnore([
                'user_id' => (int) $userId, 'message_id' => $messageId, 'created_at' => now(),
            ]);
        } else {
            DB::table('message_stars')->where('user_id', (int) $userId)->where('message_id', $messageId)->delete();
        }
        unset($this->starCache[(int) $userId]);
        return ['message_id' => $messageId, 'is_starred' => $starred];
    }

    /** الرسائل المميّزة بنجمة (للمستخدم الحالي) — في محادثة واحدة، أو في كل محادثاته لو $conversationId = null. */
    public function starredMessages(?int $conversationId, $userId): array
    {
        if ($conversationId !== null && !$this->conversations->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('Conversation not found.');
        }
        $q = DB::table('message_stars as s')
            ->join('messages as m', 'm.id', '=', 's.message_id')
            ->join('conversation_participants as cp', function ($j) use ($userId) {
                $j->on('cp.conversation_id', '=', 'm.conversation_id')->where('cp.user_id', '=', (int) $userId);
            })
            ->where('s.user_id', (int) $userId)
            ->where('m.is_deleted', 0)
            ->whereNotExists(function ($h) use ($userId) {
                $h->select(DB::raw(1))->from('message_hidden_for_user as h')
                    ->whereColumn('h.message_id', 'm.id')->where('h.user_id', (int) $userId);
            });
        if ($conversationId !== null) {
            $q->where('m.conversation_id', $conversationId);
        }
        $ids = $q->orderByDesc('s.created_at')->limit(200)->pluck('m.id')->all();
        $out = [];
        foreach ($ids as $id) {
            $row = $this->messages->withRelations((int) $id);
            if ($row) {
                $out[] = $this->shapeMessage($row, $userId);
            }
        }
        return $out;
    }

    /**
     * "معلومات الرسالة": مين استلم ومين قرا وإمتى. للمرسل بس (زي واتساب).
     * خصوصية: لو أنا قافل إشعارات القراءة مبشوفش وقت القراءة عند حد؛ ولو المستلم قافلها مفيش read_at أصلاً.
     */
    public function messageInfo(int $messageId, $userId): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Message not found.');
        }
        if ((string) $message->sender_id !== (string) $userId) {
            throw new \RuntimeException('Message info is only available for your own messages.');
        }
        $iSeeReads = $this->readReceiptsEnabled($userId);

        $rows = DB::table('conversation_participants as cp')
            ->join('users as u', 'u.id', '=', 'cp.user_id')
            ->leftJoin('message_read_receipts as rr', function ($j) use ($messageId) {
                $j->on('rr.user_id', '=', 'cp.user_id')->where('rr.message_id', '=', $messageId);
            })
            ->where('cp.conversation_id', (int) $message->conversation_id)
            ->where('cp.user_id', '!=', (int) $userId)
            ->select('u.id', 'u.full_name', 'u.avatar_path', 'rr.delivered_at', 'rr.read_at')
            ->orderBy('u.full_name')
            ->get();

        $recipients = [];
        foreach ($rows as $r) {
            $read = $iSeeReads ? $r->read_at : null;
            $recipients[] = [
                'user_id'      => (int) $r->id,
                'full_name'    => $r->full_name,
                'avatar_path'  => $this->isAvatarHidden((int) $r->id, (int) $userId) ? null : $r->avatar_path,
                'delivered_at' => $r->delivered_at ?? ($r->read_at ?: null),
                'read_at'      => $read,
                'status'       => $read ? 'read' : (($r->delivered_at || $r->read_at) ? 'delivered' : 'sent'),
            ];
        }
        $conv = $this->conversations->find((int) $message->conversation_id);
        return [
            'message_id'         => (int) $message->id,
            'sent_at'            => $message->created_at,
            'edited_at'          => $message->edited_at ?? null,
            'is_group'           => (bool) ($conv->is_group ?? false),
            'read_receipts_off'  => !$iSeeReads,
            'recipients'         => $recipients,
        ];
    }

    // مفضلة الملصقات / GIF (شخصية)

    public function favouriteStickers($userId): array
    {
        return DB::table('favourite_stickers')->where('user_id', (int) $userId)
            ->orderByDesc('id')->limit(300)
            ->get(['kind', 'item_key', 'url', 'label', 'created_at'])->all();
    }

    public function removeFavouriteSticker($userId, string $key): void
    {
        DB::table('favourite_stickers')->where('user_id', (int) $userId)->where('item_key', $key)->delete();
    }

    /** @return array{is_favourite:bool,item_key:string} toggle */
    public function toggleFavouriteSticker($userId, int $messageId): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Message not found.');
        }
        $type = $message->message_type ?? 'text';
        if (!in_array($type, ['sticker', 'gif'], true) || empty($message->is_deleted) === false) {
            throw new \RuntimeException('Only stickers and GIFs can be added to favourites.');
        }
        $meta = is_string($message->metadata ?? null) ? json_decode($message->metadata, true) : (array) ($message->metadata ?? []);
        $url = (string) ($meta['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('This item has no image.');
        }
        $key = sha1($url);
        $existing = DB::table('favourite_stickers')->where('user_id', (int) $userId)->where('item_key', $key);
        if ($existing->exists()) {
            $existing->delete();
            return ['is_favourite' => false, 'item_key' => $key];
        }
        DB::table('favourite_stickers')->insert([
            'user_id' => (int) $userId, 'kind' => $type, 'item_key' => $key,
            'url' => mb_substr($url, 0, 1000), 'label' => mb_substr((string) ($meta['label'] ?? $meta['title'] ?? ''), 0, 190) ?: null,
            'created_at' => now(),
        ]);
        return ['is_favourite' => true, 'item_key' => $key];
    }

    // -- Stickers (ستيكراتي) + GIF ------------------------------------------------

    private const STICKER_EXT = ['webp', 'png', 'gif', 'jpg', 'jpeg', 'webm', 'mp4'];
    private const STICKER_MAX_BYTES = 4 * 1024 * 1024;
    private const STICKER_MAX_PER_USER = 200;

    /** @return array<int,array<string,mixed>> */
    public function myStickers($userId): array
    {
        return DB::table('user_stickers')->where('user_id', (int) $userId)->orderByDesc('id')->limit(1000)
            ->get(['id', 'kind', 'label', 'created_at'])
            ->map(fn ($r) => [
                'id' => (int) $r->id, 'kind' => $r->kind, 'label' => $r->label, 'created_at' => $r->created_at,
                'url' => '/api/v1/messaging/stickers/' . (int) $r->id . '/file',
            ])->all();
    }

    /** يخزّن ستيكر جديد في مكتبة المستخدم (webp/png/gif/jpg أو فيديو قصير webm/mp4). */
    public function createSticker($userId, ?UploadedFile $file, ?string $label = null): array
    {
        $this->assertStickerFile($file);
        $pol = app(ChatMediaPolicyService::class)->get();
        $cap = (int) $pol['sticker_max_per_user'];
        if (DB::table('user_stickers')->where('user_id', (int) $userId)->count() >= $cap) {
            throw new \RuntimeException('You can keep up to ' . $cap . ' stickers. Delete some to add more.');
        }
        $stored = $this->uploads->store($file, 'messages', 'stickers/u_' . (int) $userId, (int) $pol['sticker_max_kb'], self::STICKER_EXT);
        $kind = in_array($stored['extension'], ['webm', 'mp4'], true) ? 'video' : 'image';
        $id = DB::table('user_stickers')->insertGetId([
            'user_id' => (int) $userId, 'kind' => $kind, 'stored_path' => $stored['stored_path'],
            'original_name' => mb_substr((string) $stored['original_name'], 0, 190), 'mime_type' => $stored['mime_type'] ?? null,
            'label' => $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 120) : null,
            'size_bytes' => (int) ($stored['size_bytes'] ?? 0), 'created_at' => now(),
        ]);
        return ['id' => (int) $id, 'kind' => $kind, 'label' => $label, 'url' => '/api/v1/messaging/stickers/' . $id . '/file'];
    }

    /**
     * يحوّل GIF من Giphy لاستيكر في مكتبة المستخدم (ستيكراتي).
     * بنقبل روابط Giphy بس، وبنعيد التحقق من تصنيفه/عنوانه من Giphy نفسها (نفس إرسال الـ GIF)، وبننزّله من السيرفر من غير redirects،
     * وبنخزّنه عبر createSticker — يعني نفس فحص المحتوى (صورة/GIF) وحدود الحجم وعدد الستيكرات. لو متضاف قبل كده بيرجّع الموجود (already=true).
     *
     * @return array{id:int,kind:string,label:?string,url:string,already:bool}
     */
    public function createStickerFromGif($userId, string $url, ?string $title = null): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!str_starts_with($url, 'https://') || !($host === 'giphy.com' || str_ends_with($host, '.giphy.com'))) {
            throw new \RuntimeException('Unsupported GIF source.');
        }
        $safety = app(\App\Services\ContentSafetyService::class);
        if ($title && app(ChatMediaPolicyService::class)->containsBlockedWord((string) $title)) {
            $safety->record('gif', 'custom', 'blocked word in gif title');
            throw new \App\Services\ContentBlockedException($safety->message('custom'), 'custom', 'gif');
        }
        if ($title) {
            $safety->assertText((string) $title, true, 'gif_title');
        }
        $this->assertGifVerified($url);

        $gid = preg_replace('/[^A-Za-z0-9]/', '', (string) ($this->giphyIdFromUrl($url) ?: substr(sha1($url), 0, 12)));
        $maxKb = (int) app(ChatMediaPolicyService::class)->get()['sticker_max_kb'];
        $fail = fn () => new \RuntimeException('Could not download the GIF. Please try again.');
        try {
            $r = \Illuminate\Support\Facades\Http::timeout(20)->withOptions(['allow_redirects' => false])->get($url);
        } catch (\Throwable $e) {
            throw $fail();
        }
        $body = $r->ok() ? $r->body() : '';
        if (strlen($body) < 100) {
            throw $fail();
        }
        if (strlen($body) > $maxKb * 1024) {
            throw new \RuntimeException('This GIF is too large to be a sticker (max ' . ($maxKb >= 1024 ? round($maxKb / 1024, 1) . ' MB' : $maxKb . ' KB') . ').');
        }
        $head = substr($body, 0, 12);
        $ext = str_starts_with($head, 'GIF8') ? 'gif' : ((str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') ? 'webp' : null);
        if ($ext === null) {
            throw new \RuntimeException('Unsupported GIF format.');
        }
        $name = 'giphy-' . $gid . '.' . $ext;

        $existing = DB::table('user_stickers')->where('user_id', (int) $userId)->where('original_name', $name)->first(['id', 'kind', 'label']);
        if ($existing) {
            return ['id' => (int) $existing->id, 'kind' => $existing->kind, 'label' => $existing->label, 'url' => '/api/v1/messaging/stickers/' . (int) $existing->id . '/file', 'already' => true];
        }

        $tmp = tempnam(sys_get_temp_dir(), 'stk');
        if ($tmp === false || file_put_contents($tmp, $body) === false) {
            throw $fail();
        }
        try {
            $saved = $this->createSticker($userId, new UploadedFile($tmp, $name, $ext === 'gif' ? 'image/gif' : 'image/webp', null, true), $title);
        } finally {
            \App\Support\SafePath::delete($tmp);
        }

        return $saved + ['already' => false];
    }

    public function deleteSticker($userId, int $id): void
    {
        $row = DB::table('user_stickers')->where('id', $id)->where('user_id', (int) $userId)->first();
        if (!$row) {
            throw new \RuntimeException('Sticker not found.');
        }
        $packIds = DB::table('sticker_pack_items')->where('sticker_id', $id)->pluck('pack_id')->all();
        DB::table('sticker_pack_items')->where('sticker_id', $id)->delete();
        DB::table('user_stickers')->where('id', $id)->delete();
        $this->pruneEmptyStickerPacks($userId, $packIds); // أي باك فضيت بعد حذف الستيكر بتتمسح تلقائي
        $abs = FileUploadService::absolutePath((string) $row->stored_path);
        if (is_file($abs)) {
            \App\Support\SafePath::delete($abs);
        }
    }

    /** @return array{path:string,mime:string,name:string}|null  (صاحب الستيكر بس) */
    public function stickerForServing($userId, int $id): ?array
    {
        $row = DB::table('user_stickers')->where('id', $id)->where('user_id', (int) $userId)->first();
        if (!$row) {
            return null;
        }
        $abs = FileUploadService::absolutePath((string) $row->stored_path);
        if (!is_file($abs)) {
            return null;
        }
        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        $mimes = ['webp' => 'image/webp', 'png' => 'image/png', 'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webm' => 'video/webm', 'mp4' => 'video/mp4'];
        return ['path' => $abs, 'mime' => $mimes[$ext] ?? 'application/octet-stream', 'name' => (string) ($row->original_name ?: 'sticker.' . $ext)];
    }

    /**
     * يبعت ستيكر. المصدر واحد من: ملف مرفوع ($file) | ستيكر من مكتبتي ($stickerId) | ستيكر/مرفق وصلني أو بعتّه ($attachmentId).
     * الملف بيتنسخ كمرفق للرسالة (ماينفعش نشارك ملف مكتبة شخصية مع حد تاني).
     */
    public function sendSticker(int $conversationId, $userId, ?UploadedFile $file, ?int $stickerId, ?int $attachmentId, ?string $label = null): array
    {
        $tmp = null;
        if ($file) {
            $this->assertStickerFile($file);
            $upload = $file;
            $kind = in_array(strtolower((string) $file->getClientOriginalExtension()), ['webm', 'mp4'], true) ? 'video' : 'image';
        } elseif ($stickerId) {
            $src = $this->stickerForServing($userId, $stickerId);
            if (!$src) {
                throw new \RuntimeException('Sticker not found.');
            }
            [$upload, $tmp] = $this->tempUploadFrom($src['path'], $src['name'], $src['mime']);
            $kind = str_starts_with($src['mime'], 'video/') ? 'video' : 'image';
        } elseif ($attachmentId) {
            $row = $this->attachmentForServing($attachmentId, $userId);
            if (!$row || !in_array($row['kind'], ['image', 'video'], true)
                || !in_array(DB::table('messages')->where('id', (int) $row['message_id'])->value('message_type'), ['sticker', 'gif'], true)) {
                throw new \RuntimeException('Sticker not found.');
            }
            $abs = FileUploadService::absolutePath((string) $row['stored_path']);
            if (!is_file($abs)) {
                throw new \RuntimeException('Sticker not found.');
            }
            [$upload, $tmp] = $this->tempUploadFrom($abs, (string) $row['original_name'], (string) ($row['mime_type'] ?? ''));
            $kind = $row['kind'];
        } else {
            throw new \RuntimeException('Choose a sticker to send.');
        }

        try {
            $shaped = $this->sendMessage($conversationId, $userId, '', [
                'message_type' => 'sticker',
                'attachments'  => [$upload],
                'metadata'     => ['label' => $label !== null ? mb_substr(trim($label), 0, 120) : null, 'kind' => $kind],
            ]);
        } finally {
            if ($tmp && is_file($tmp)) {
                \App\Support\SafePath::delete($tmp);
            }
        }

        // metadata.url = رابط المرفق المحمي (الـ bubble بيعرضه بنفس نظام الوسائط المحمية)
        $att = DB::table('message_attachments')->where('message_id', (int) $shaped['id'])->whereNull('deleted_at')->orderBy('id')->first(['id']);
        if ($att) {
            $meta = ['url' => '/api/v1/messaging/attachments/' . (int) $att->id . '/file', 'kind' => $kind, 'label' => $label !== null && trim($label) !== '' ? mb_substr(trim($label), 0, 120) : null];
            DB::table('messages')->where('id', (int) $shaped['id'])->update(['metadata' => json_encode($meta)]);
            $shaped = $this->shapeMessage($this->messages->withRelations((int) $shaped['id']), $userId);
        }
        return $shaped;
    }

    /** يبعت GIF من نتيجة بحث (Giphy) — بنقبل روابط Giphy بس، وبنتأكد من تصنيفه وعنوانه من Giphy نفسها (مش من اللي العميل بعته). */
    public function sendGif(int $conversationId, $userId, string $url, ?string $title = null, ?string $preview = null): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $ok = fn (string $h) => $h === 'giphy.com' || str_ends_with($h, '.giphy.com');
        if (!str_starts_with($url, 'https://') || !$ok($host)) {
            throw new \RuntimeException('Unsupported GIF source.');
        }
        $safety = app(\App\Services\ContentSafetyService::class);
        if ($title && app(ChatMediaPolicyService::class)->containsBlockedWord((string) $title)) {
            $safety->record('gif', 'custom', 'blocked word in gif title');
            throw new \App\Services\ContentBlockedException($safety->message('custom'), 'custom', 'gif');
        }
        if ($title) {
            $safety->assertText((string) $title, true, 'gif_title'); // ContentBlockedException (RuntimeException)
        }
        $this->assertGifVerified($url);
        $meta = ['url' => $url, 'title' => mb_substr(trim((string) $title), 0, 140)];
        if ($preview && str_starts_with($preview, 'https://') && $ok(strtolower((string) parse_url($preview, PHP_URL_HOST)))) {
            $meta['preview'] = $preview;
        }
        return $this->sendMessage($conversationId, $userId, '', ['message_type' => 'gif', 'metadata' => $meta]);
    }

    /** id الـ GIF من رابط Giphy (media/{id}/..., media/v1.xxx/{id}/..., i.giphy.com/{id}.gif). */
    private function giphyIdFromUrl(string $url): ?string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('#^/media/(?:v1\.[^/]+/)?([A-Za-z0-9]{5,})/#', $path, $m) || preg_match('#^/([A-Za-z0-9]{5,})\.(?:gif|webp)$#', $path, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * إعادة تحقق وقت الإرسال: بنسأل Giphy عن الـ GIF بالـ id ونرفض لو تصنيفه أعلى من المسموح أو عنوانه/slug مخالف.
     * fail-closed: لو Giphy مردّتش أو الرابط مش مفهوم => مفيش إرسال.
     * @throws \RuntimeException
     */
    private function assertGifVerified(string $url): void
    {
        $safety = app(\App\Services\ContentSafetyService::class);
        $media = app(ChatMediaPolicyService::class);
        $id = $this->giphyIdFromUrl($url);
        $key = $media->giphyKey();
        if (!$id || $key === '') {
            $safety->record('gif', 'unverifiable', $id ?: 'no-id');
            throw new \App\Services\ContentBlockedException($safety->message('scanner_unavailable'), 'scanner_unavailable', 'gif');
        }
        $info = \Illuminate\Support\Facades\Cache::remember('gifv2:' . $id . ':' . sha1($key), 86400, function () use ($id, $key) {
            try {
                $r = \Illuminate\Support\Facades\Http::timeout(6)->get('https://api.giphy.com/v1/gifs/' . $id, ['api_key' => $key]);
            } catch (\Throwable $e) {
                return null;
            }
            if (!$r->ok() || !is_array($r->json('data'))) {
                return null;
            }

            return [
                'rating' => strtolower((string) $r->json('data.rating', '')),
                'text' => trim((string) $r->json('data.title', '') . ' ' . (string) $r->json('data.slug', '') . ' ' . (string) $r->json('data.username', '')
                    . ' ' . implode(' ', array_map('strval', (array) $r->json('data.tags', [])))),
                'still' => (string) ($r->json('data.images.fixed_width_small_still.url') ?: $r->json('data.images.fixed_width_still.url') ?: ''),
            ];
        });
        if (!$info) {
            \Illuminate\Support\Facades\Cache::forget('gifv2:' . $id . ':' . sha1($key));
            throw new \App\Services\ContentBlockedException($safety->message('scanner_unavailable'), 'scanner_unavailable', 'gif');
        }
        $pol = $media->get();
        if (!in_array($info['rating'], $safety->allowedGifRatings((string) $pol['gif_rating']), true)) {
            $safety->record('gif', 'sexual', 'rating=' . $info['rating']);
            throw new \App\Services\ContentBlockedException($safety->message('sexual'), 'sexual', 'gif');
        }
        if ($media->containsBlockedWord($info['text'])) {
            $safety->record('gif', 'custom', 'blocked word in giphy title');
            throw new \App\Services\ContentBlockedException($safety->message('custom'), 'custom', 'gif');
        }
        $safety->assertText($info['text'], true, 'gif_title');
        // تصنيف Giphy بيحطّه اللي رفع الـ GIF (ومش دقيق) => نفحص الصورة نفسها كمان (لو فاحص الصور متظبط). النتيجة متكاشة من البحث.
        $safety->assertRemoteStillSafe($info['still'] ?: null, 'gif');
    }

    /** بحث/ترند GIF عن طريق Giphy (مفتاح GIPHY_API_KEY في .env). من غير مفتاح => configured=false والواجهة بتعرض رسالة. */
    public function searchGifs(string $q, int $offset = 0): array
    {
        $media = app(ChatMediaPolicyService::class);
        $safety = app(\App\Services\ContentSafetyService::class);
        $key = $media->giphyKey();
        if ($key === '') {
            return ['configured' => false, 'items' => [], 'next' => null];
        }
        $q = trim($q);
        if ($q !== '') {
            // قاموس المحتوى (الطبقة الأشد ممنوعة في بحث الـ GIF) + كلمات الأدمن.
            $hit = $safety->checkText($q, true);
            if ($hit) {
                $safety->record('gif_query', $hit['category'], $hit['term']);

                return ['configured' => true, 'items' => [], 'next' => null, 'blocked' => true, 'message' => $safety->message($hit['category'])];
            }
            if ($media->containsBlockedWord($q)) {
                return ['configured' => true, 'items' => [], 'next' => null, 'blocked' => true, 'message' => $safety->message('sexual')];
            }
        }
        $pol = $media->get();
        $limit = (int) $pol['gif_per_page'];
        $rating = (string) $pol['gif_rating'];
        $allowedRatings = $safety->allowedGifRatings($rating);
        $cacheKey = 'gif5:' . sha1($q . '|' . $offset . '|' . $limit . '|' . $rating . '|' . $pol['gif_blocked_words'] . '|' . sha1($key));
        return \Illuminate\Support\Facades\Cache::remember($cacheKey, $q === '' ? 600 : 300, function () use ($key, $q, $offset, $limit, $rating, $media, $safety, $allowedRatings) {
            $resp = \Illuminate\Support\Facades\Http::timeout(6)->get('https://api.giphy.com/v1/gifs/' . ($q === '' ? 'trending' : 'search'), array_filter([
                'api_key' => $key, 'q' => $q ?: null, 'limit' => $limit, 'offset' => $offset, 'rating' => $rating, 'bundle' => 'messaging_non_clips',
            ], fn ($v) => $v !== null));
            if (!$resp->ok()) {
                return ['configured' => true, 'items' => [], 'next' => null, 'error' => true];
            }
            $items = [];
            foreach ((array) $resp->json('data', []) as $g) {
                $img = $g['images'] ?? [];
                $full = $img['downsized']['url'] ?? ($img['fixed_height']['url'] ?? null);
                $thumb = $img['fixed_width_small']['url'] ?? ($img['fixed_width']['url'] ?? $full);
                // صورة ثابتة خفيفة (بضع KB) للعرض في الشبكة — الـ GIF المتحرك بيتحمّل بس لما المستخدم يقف عليه.
                $still = $img['fixed_width_small_still']['url'] ?? ($img['fixed_width_still']['url'] ?? null);
                $text = (string) ($g['title'] ?? '') . ' ' . (string) ($g['slug'] ?? '') . ' ' . (string) ($g['username'] ?? '') . ' ' . implode(' ', array_map('strval', (array) ($g['tags'] ?? [])));
                // تصنيف Giphy لازم يكون موجود ومسموح (من غير تصنيف = بنرفض)، والعنوان/الـ slug نضاف.
                if (!$full || !in_array(strtolower((string) ($g['rating'] ?? '')), $allowedRatings, true)) {
                    continue;
                }
                if ($media->containsBlockedWord($text) || $safety->checkText($text, true)) {
                    continue;
                }
                // اختياري (CONTENT_SAFETY_GIF_VERIFIED_ONLY=true): GIFs القنوات الموثّقة بس — أشد أمانًا لأن تصنيف الرفع العادي بيتحط من أي حد.
                if (config('content_safety.gif_verified_only', false) && empty($g['user']['is_verified'])) {
                    continue;
                }
                $items[] = [
                    'id' => (string) ($g['id'] ?? ''), 'title' => (string) ($g['title'] ?? ''), 'url' => $full, 'preview' => $thumb, 'still' => $still,
                    'w' => (int) ($img['fixed_width_small']['width'] ?? 0), 'h' => (int) ($img['fixed_width_small']['height'] ?? 0),
                ];
            }
            // فحص الصورة نفسها (لقطة ثابتة) بفاحص الصور — بيشيل أي GIF غير لائق اتصنّف "g/pg" غلط.
            $items = $safety->filterSafeGifItems($items);
            $total = (int) $resp->json('pagination.total_count', 0);
            $next = $offset + $limit < $total ? $offset + $limit : null;
            return ['configured' => true, 'items' => $items, 'next' => $next];
        });
    }

    private function assertStickerFile(?UploadedFile $file): void
    {
        if (!$file || !$file->isValid()) {
            throw new \RuntimeException('No sticker file was uploaded.');
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (!in_array($ext, self::STICKER_EXT, true)) {
            throw new \RuntimeException('Sticker must be an image (webp, png, gif, jpg) or a short video (webm, mp4).');
        }
        $pol = app(ChatMediaPolicyService::class)->get();
        $maxKb = (int) $pol['sticker_max_kb'];
        if ((int) $file->getSize() > $maxKb * 1024) {
            throw new \RuntimeException('Sticker is too large (max ' . ($maxKb >= 1024 ? round($maxKb / 1024, 1) . ' MB' : $maxKb . ' KB') . ').');
        }
        if (!$pol['sticker_allow_video'] && in_array($ext, ['webm', 'mp4'], true)) {
            throw new \RuntimeException('Video stickers are turned off by the platform admin.');
        }
        $real = (string) $file->getMimeType();
        $isVideo = in_array($ext, ['webm', 'mp4'], true);
        if ($isVideo ? !str_starts_with($real, 'video/') : !str_starts_with($real, 'image/')) {
            throw new \RuntimeException('The file is not a valid sticker.');
        }
    }

    /** @return array{0:UploadedFile,1:string} نسخة مؤقتة (store() بيعمل move للملف، فمينفعش نديله الأصل). */
    private function tempUploadFrom(string $absPath, string $name, ?string $mime): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'stk');
        if ($tmp === false || !@copy($absPath, $tmp)) {
            throw new \RuntimeException('Sticker not found.');
        }
        return [new UploadedFile($tmp, $name !== '' ? $name : 'sticker', $mime ?: null, null, true), $tmp];
    }

    // -- Sticker packs (باكات الستيكرز) --------------------------------------------

    private const PACK_MAX_PER_USER = 30;
    private const PACK_MAX_ITEMS = 120;

    private function ownPack($userId, int $packId): object
    {
        $p = DB::table('sticker_packs')->where('id', $packId)->where('user_id', (int) $userId)->first();
        if (!$p) {
            throw new \RuntimeException('Sticker pack not found.');
        }
        return $p;
    }

    private function packName(?string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
        if ($name === '') {
            throw new \RuntimeException('Give the pack a name.');
        }
        if (mb_strlen($name) > 40) {
            throw new \RuntimeException('Pack name is too long (max 40 characters).');
        }
        return $name;
    }

    /**
     * ستيكر المكتبة المقابل للمصدر: sticker_id (من مكتبتي) أو attachment_id (ستيكر وصلني/بعتّه — بيتنسخ للمكتبة مرة واحدة).
     * @return int|null id في user_stickers (null لو مش موجود ومطلوب عدم الإنشاء)
     */
    private function resolveLibrarySticker($userId, ?int $stickerId, ?int $attachmentId, bool $create): ?int
    {
        if ($stickerId) {
            $ok = DB::table('user_stickers')->where('id', $stickerId)->where('user_id', (int) $userId)->exists();
            if (!$ok) {
                throw new \RuntimeException('Sticker not found.');
            }
            return $stickerId;
        }
        if (!$attachmentId) {
            throw new \RuntimeException('Choose a sticker.');
        }
        $id = DB::table('user_stickers')->where('user_id', (int) $userId)->where('source_attachment_id', $attachmentId)->value('id');
        if ($id) {
            return (int) $id;
        }
        if (!$create) {
            return null;
        }
        $row = $this->attachmentForServing($attachmentId, $userId);
        if (!$row || !in_array($row['kind'], ['image', 'video'], true)
            || !in_array(DB::table('messages')->where('id', (int) $row['message_id'])->value('message_type'), ['sticker', 'sticker_pack'], true)) {
            throw new \RuntimeException('Sticker not found.');
        }
        $abs = FileUploadService::absolutePath((string) $row['stored_path']);
        if (!is_file($abs)) {
            throw new \RuntimeException('Sticker not found.');
        }
        [$upload, $tmp] = $this->tempUploadFrom($abs, (string) $row['original_name'], (string) ($row['mime_type'] ?? ''));
        try {
            $created = $this->createSticker($userId, $upload, null);
        } finally {
            if ($tmp && is_file($tmp)) {
                \App\Support\SafePath::delete($tmp);
            }
        }
        DB::table('user_stickers')->where('id', (int) $created['id'])->update(['source_attachment_id' => $attachmentId]);
        return (int) $created['id'];
    }

    private function stickerRow(object $r): array
    {
        return ['id' => (int) $r->id, 'kind' => $r->kind, 'label' => $r->label ?? null, 'url' => '/api/v1/messaging/stickers/' . (int) $r->id . '/file'];
    }

    /** @return array<int,array<string,mixed>> كل باكاتي: id, name, count, cover, sticker_ids */
    /**
     * بيمسح الباكات الفاضية (من غير أي ستيكر موجود) بتاعة المستخدم.
     * $onlyPackIds = null → كل باكاته (مع مهلة $graceSeconds عشان باك لسه بتتعمل ما تتمسحش في نص العملية).
     */
    private function pruneEmptyStickerPacks($userId, ?array $onlyPackIds = null, int $graceSeconds = 0): void
    {
        if ($onlyPackIds !== null && !$onlyPackIds) {
            return;
        }
        $q = DB::table('sticker_packs as p')->where('p.user_id', (int) $userId)
            ->whereNotExists(function ($s) {
                $s->select(DB::raw(1))->from('sticker_pack_items as i')
                    ->join('user_stickers as st', 'st.id', '=', 'i.sticker_id')
                    ->whereColumn('i.pack_id', 'p.id');
            });
        if ($onlyPackIds !== null) {
            $q->whereIn('p.id', array_map('intval', $onlyPackIds));
        }
        if ($graceSeconds > 0) {
            $q->where('p.updated_at', '<', now()->subSeconds($graceSeconds));
        }
        $ids = $q->pluck('p.id')->all();
        if ($ids) {
            DB::table('sticker_pack_items')->whereIn('pack_id', $ids)->delete();
            DB::table('sticker_packs')->whereIn('id', $ids)->delete();
        }
    }

    public function stickerPacks($userId): array
    {
        $this->pruneEmptyStickerPacks($userId, null, 60); // تنضيف الباكات الفاضية القديمة
        $packs = DB::table('sticker_packs')->where('user_id', (int) $userId)->orderByDesc('updated_at')->orderByDesc('id')->get();
        if ($packs->isEmpty()) {
            return [];
        }
        $items = DB::table('sticker_pack_items as i')->join('user_stickers as s', 's.id', '=', 'i.sticker_id')
            ->whereIn('i.pack_id', $packs->pluck('id')->all())->orderBy('i.id')
            ->get(['i.pack_id', 's.id', 's.kind', 's.label'])->groupBy('pack_id');
        return $packs->map(function ($p) use ($items) {
            $rows = $items->get($p->id, collect());
            $first = $rows->first();
            return [
                'id' => (int) $p->id, 'name' => $p->name, 'count' => $rows->count(), 'updated_at' => $p->updated_at,
                'cover' => $first ? $this->stickerRow($first) : null,
                'sticker_ids' => $rows->pluck('id')->map(fn ($v) => (int) $v)->all(),
            ];
        })->all();
    }

    /** باك واحدة مع ستيكراتها. */
    public function stickerPack($userId, int $packId): array
    {
        $p = $this->ownPack($userId, $packId);
        $rows = DB::table('sticker_pack_items as i')->join('user_stickers as s', 's.id', '=', 'i.sticker_id')
            ->where('i.pack_id', $packId)->orderBy('i.id')->get(['s.id', 's.kind', 's.label']);
        return ['id' => (int) $p->id, 'name' => $p->name, 'count' => $rows->count(), 'items' => $rows->map(fn ($r) => $this->stickerRow($r))->all()];
    }

    /** حالة ستيكر: موجود في مكتبتي؟ في أنهي باكات؟ (للـ bottom sheet) */
    public function stickerState($userId, ?int $stickerId, ?int $attachmentId): array
    {
        $id = $stickerId ?: $this->resolveLibrarySticker($userId, null, $attachmentId, false);
        $packs = $id
            ? DB::table('sticker_pack_items as i')->join('sticker_packs as p', 'p.id', '=', 'i.pack_id')
                ->where('p.user_id', (int) $userId)->where('i.sticker_id', $id)->pluck('p.id')->map(fn ($v) => (int) $v)->all()
            : [];
        return ['sticker_id' => $id ? (int) $id : null, 'pack_ids' => $packs];
    }

    public function createStickerPack($userId, ?string $name, ?int $stickerId = null, ?int $attachmentId = null): array
    {
        $name = $this->packName($name);
        if (DB::table('sticker_packs')->where('user_id', (int) $userId)->count() >= self::PACK_MAX_PER_USER) {
            throw new \RuntimeException('You can have up to ' . self::PACK_MAX_PER_USER . ' sticker packs.');
        }
        if (DB::table('sticker_packs')->where('user_id', (int) $userId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new \RuntimeException('You already have a pack with this name.');
        }
        $libId = ($stickerId || $attachmentId) ? $this->resolveLibrarySticker($userId, $stickerId, $attachmentId, true) : null;
        $packId = DB::table('sticker_packs')->insertGetId(['user_id' => (int) $userId, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        if ($libId) {
            DB::table('sticker_pack_items')->insert(['pack_id' => $packId, 'sticker_id' => $libId, 'created_at' => now()]);
        }
        return ['pack_id' => (int) $packId, 'sticker_id' => $libId, 'packs' => $this->stickerPacks($userId)];
    }

    public function renameStickerPack($userId, int $packId, ?string $name): array
    {
        $this->ownPack($userId, $packId);
        $name = $this->packName($name);
        if (DB::table('sticker_packs')->where('user_id', (int) $userId)->where('id', '!=', $packId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new \RuntimeException('You already have a pack with this name.');
        }
        DB::table('sticker_packs')->where('id', $packId)->update(['name' => $name, 'updated_at' => now()]);
        return $this->stickerPacks($userId);
    }

    /** بيمسح الباك بس — الستيكرات نفسها بتفضل في مكتبتي. */
    public function deleteStickerPack($userId, int $packId): array
    {
        $this->ownPack($userId, $packId);
        DB::table('sticker_packs')->where('id', $packId)->delete();
        return $this->stickerPacks($userId);
    }

    public function addToStickerPack($userId, int $packId, ?int $stickerId, ?int $attachmentId): array
    {
        $this->ownPack($userId, $packId);
        if (DB::table('sticker_pack_items')->where('pack_id', $packId)->count() >= self::PACK_MAX_ITEMS) {
            throw new \RuntimeException('This pack is full (max ' . self::PACK_MAX_ITEMS . ' stickers).');
        }
        $libId = $this->resolveLibrarySticker($userId, $stickerId, $attachmentId, true);
        DB::table('sticker_pack_items')->insertOrIgnore(['pack_id' => $packId, 'sticker_id' => $libId, 'created_at' => now()]);
        DB::table('sticker_packs')->where('id', $packId)->update(['updated_at' => now()]);
        return ['sticker_id' => $libId, 'packs' => $this->stickerPacks($userId)];
    }

    public function removeFromStickerPack($userId, int $packId, int $stickerId): array
    {
        $this->ownPack($userId, $packId);
        DB::table('sticker_pack_items')->where('pack_id', $packId)->where('sticker_id', $stickerId)->delete();
        DB::table('sticker_packs')->where('id', $packId)->update(['updated_at' => now()]);
        $this->pruneEmptyStickerPacks($userId, [$packId]); // آخر ستيكر اتشال → الباك بتتمسح تلقائي
        return $this->stickerPacks($userId);
    }

    /**
     * يبعت باك ستيكرز كامل (أو جزء منه لو $stickerIds) في رسالة واحدة من نوع sticker_pack.
     * كل ستيكر بيتنسخ كمرفق للرسالة (نفس نظام الوسائط المحمية)، فالمستلم يقدر يشوفهم ويحفظ الباك كله أو اللي يختاره.
     */
    public function sendStickerPack(int $conversationId, $userId, int $packId, array $stickerIds = []): array
    {
        $pack = $this->ownPack($userId, $packId);
        $q = DB::table('sticker_pack_items as i')->join('user_stickers as s', 's.id', '=', 'i.sticker_id')
            ->where('i.pack_id', $packId)->where('s.user_id', (int) $userId)->orderBy('i.id');
        $ids = array_values(array_unique(array_filter(array_map('intval', $stickerIds))));
        if ($ids) {
            $q->whereIn('s.id', $ids);
        }
        $rows = $q->limit(self::PACK_MAX_ITEMS)->get(['s.id']);
        if ($rows->isEmpty()) {
            throw new \RuntimeException('This pack is empty.');
        }

        $uploads = [];
        $tmps = [];
        $kinds = [];
        try {
            foreach ($rows as $r) {
                $src = $this->stickerForServing($userId, (int) $r->id);
                if (!$src) {
                    continue;
                }
                [$up, $tmp] = $this->tempUploadFrom($src['path'], $src['name'], $src['mime']);
                $uploads[] = $up;
                $tmps[] = $tmp;
                $kinds[] = str_starts_with($src['mime'], 'video/') ? 'video' : 'image';
            }
            if (!$uploads) {
                throw new \RuntimeException('This pack is empty.');
            }
            $shaped = $this->sendMessage($conversationId, $userId, '', [
                'message_type' => 'sticker_pack',
                'attachments'  => $uploads,
                'metadata'     => ['pack_name' => (string) $pack->name, 'count' => count($uploads)],
            ]);
        } finally {
            foreach ($tmps as $t) {
                if ($t && is_file($t)) {
                    \App\Support\SafePath::delete($t);
                }
            }
        }

        $items = [];
        $atts = DB::table('message_attachments')->where('message_id', (int) $shaped['id'])->whereNull('deleted_at')->orderBy('id')->get(['id']);
        foreach ($atts as $i => $a) {
            $items[] = ['id' => (int) $a->id, 'kind' => $kinds[$i] ?? 'image', 'url' => '/api/v1/messaging/attachments/' . (int) $a->id . '/file'];
        }
        DB::table('messages')->where('id', (int) $shaped['id'])->update(['metadata' => json_encode(['pack_name' => (string) $pack->name, 'count' => count($items), 'items' => $items])]);

        return $this->shapeMessage($this->messages->withRelations((int) $shaped['id']), $userId);
    }

    /**
     * يحفظ باك وصلني (رسالة sticker_pack) كله أو ستيكرات منه: بينسخهم لمكتبتي وبيعمل باك جديد باسم الباك الأصلي،
     * أو بيضيفهم لباك عندي ($packId). الستيكر اللي عندي أصلًا (من نفس الرسالة) بيتعاد استخدامه من غير تكرار.
     * @return array{pack_id:int,saved:int,packs:array}
     */
    public function saveStickerPackFromMessage($userId, int $messageId, array $attachmentIds = [], ?string $name = null, ?int $packId = null): array
    {
        $msg = $this->messages->find($messageId);
        if (!$msg || !$this->conversations->isParticipant((int) $msg->conversation_id, $userId) || !empty($msg->is_deleted) || ($msg->message_type ?? '') !== 'sticker_pack') {
            throw new \RuntimeException('Sticker pack not found.');
        }
        $all = DB::table('message_attachments')->where('message_id', $messageId)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $want = array_values(array_unique(array_filter(array_map('intval', $attachmentIds))));
        $ids = $want ? array_values(array_intersect($all, $want)) : $all;
        if (!$ids) {
            throw new \RuntimeException('Choose at least one sticker.');
        }
        $meta = is_string($msg->metadata ?? null) ? json_decode($msg->metadata, true) : (array) ($msg->metadata ?? []);

        $created = false;
        if ($packId) {
            $this->ownPack($userId, $packId);
            $targetId = $packId;
        } else {
            if (DB::table('sticker_packs')->where('user_id', (int) $userId)->count() >= self::PACK_MAX_PER_USER) {
                throw new \RuntimeException('You can have up to ' . self::PACK_MAX_PER_USER . ' sticker packs.');
            }
            $base = $this->packName($name !== null && trim($name) !== '' ? $name : (string) ($meta['pack_name'] ?? 'Stickers'));
            $final = $base;
            $n = 2;
            while (DB::table('sticker_packs')->where('user_id', (int) $userId)->whereRaw('LOWER(name) = ?', [mb_strtolower($final)])->exists()) {
                $final = mb_substr($base, 0, 34) . ' (' . $n++ . ')';
            }
            $targetId = (int) DB::table('sticker_packs')->insertGetId(['user_id' => (int) $userId, 'name' => $final, 'created_at' => now(), 'updated_at' => now()]);
            $created = true;
        }

        $room = self::PACK_MAX_ITEMS - (int) DB::table('sticker_pack_items')->where('pack_id', $targetId)->count();
        $saved = 0;
        $lastError = null;
        foreach ($ids as $attId) {
            if ($room <= 0) {
                $lastError = 'This pack is full (max ' . self::PACK_MAX_ITEMS . ' stickers).';
                break;
            }
            try {
                $libId = $this->resolveLibrarySticker($userId, null, $attId, true);
            } catch (\RuntimeException $e) {
                $lastError = $e->getMessage(); // مثلًا حد أقصى لمكتبة الستيكرز أو فيديو ممنوع — بنكمّل الباقي
                continue;
            }
            if (DB::table('sticker_pack_items')->insertOrIgnore(['pack_id' => $targetId, 'sticker_id' => $libId, 'created_at' => now()])) {
                $saved++;
                $room--;
            }
        }
        if ($saved === 0 && $created) {
            DB::table('sticker_packs')->where('id', $targetId)->delete();
            throw new \RuntimeException($lastError ?: 'Could not save the stickers.');
        }
        DB::table('sticker_packs')->where('id', $targetId)->update(['updated_at' => now()]);

        return ['pack_id' => $targetId, 'saved' => $saved, 'packs' => $this->stickerPacks($userId)];
    }

    public function isFavouriteSticker($userId, string $url): bool
    {
        return DB::table('favourite_stickers')->where('user_id', (int) $userId)->where('item_key', sha1($url))->exists();
    }


    public function heartbeat($userId): void
    {
        // "online" window is 30s, so writing more than once per ~10s per person only burns DB writes
        // (every open tab used to do select+update on every beat).
        if (!\Illuminate\Support\Facades\Cache::add('presence:hb:' . (int) $userId, 1, 10)) {
            return;
        }
        DB::table('user_presence')->updateOrInsert(
            ['user_id' => $userId],
            ['last_seen_at' => now()]
        );
    }

    /** بيضبط/يمسح "بيكتب في المحادثة X" — مرّر $conversationId = null عشان تمسح. */
    public function setTyping($userId, ?int $conversationId): void
    {
        // "مؤشر الكتابة" مقفول: نحدّث آخر ظهور بس ومنقولش للتاني إني بكتب.
        if ($conversationId !== null && !$this->chatSettings->typingVisible((int) $userId)) {
            $conversationId = null;
        }
        DB::table('user_presence')->updateOrInsert(
            ['user_id' => $userId],
            [
                'last_seen_at'      => now(),
                'is_typing_in'      => $conversationId,
                'typing_started_at' => $conversationId ? now() : null,
            ]
        );
    }

    /** مين (غير $viewerId) بيكتب دلوقتي في $conversationId، جوّه TTL الكتابة المضبوط. */
    public function typingIn(int $conversationId, $viewerId): array
    {
        $ttl = (int) config('messaging.presence.typing_ttl_s', 6);
        return DB::table('user_presence as up')
            ->join('users as u', 'u.id', '=', 'up.user_id')
            ->where('up.is_typing_in', $conversationId)
            ->where('up.user_id', '!=', $viewerId)
            ->where('up.typing_started_at', '>=', now()->subSeconds($ttl))
            ->select('up.user_id', 'u.full_name')
            ->get()
            ->all();
    }

    /** حالة أونلاين/آخر ظهور لمجموعة من الـ user ids. */
    public function presenceFor(array $userIds, $viewerId = null): array
    {
        if (!$userIds) {
            return [];
        }
        // اللي مخفي آخر ظهوره عن المشاهد ده مبيرجعش ليه أي حالة (الفرونت مبيعرضش حاجة).
        if ($viewerId !== null) {
            $userIds = array_values(array_filter($userIds, fn ($id) => $this->chatSettings->allows((int) $id, (int) $viewerId, 'last_seen')));
            if (!$userIds) {
                return [];
            }
        }
        $threshold = (int) config('messaging.presence.online_threshold_s', 30);
        $rows = DB::table('user_presence')->whereIn('user_id', $userIds)->get(['user_id', 'last_seen_at']);

        $result = [];
        foreach ($rows as $row) {
            $result[$row->user_id] = [
                'last_seen_at' => $row->last_seen_at,
                'is_online'    => $row->last_seen_at && strtotime($row->last_seen_at) >= time() - $threshold,
            ];
        }
        return $result;
    }

    /** "إيه اللي اتغير من آخر poll" — رسايل جديدة في $conversationId بعد $sinceMessageId + مين بيكتب دلوقتي. */
    public function poll(int $conversationId, $userId, int $sinceMessageId = 0, ?string $changesSince = null): array
    {
        if (!$this->conversations->isParticipant($conversationId, $userId)) {
            throw new \RuntimeException('Conversation not found.');
        }
        $rows = DB::select(
            "SELECT m.*, u.full_name AS sender_name, u.avatar_path AS sender_avatar,
                    p.body AS parent_body, pu.full_name AS parent_sender_name
             FROM messages m
             INNER JOIN users u ON u.id = m.sender_id
             LEFT JOIN messages p ON p.id = m.parent_message_id
             LEFT JOIN users pu ON pu.id = p.sender_id
             WHERE m.conversation_id = ? AND m.id > ?
               AND m.id NOT IN (SELECT message_id FROM message_hidden_for_user WHERE user_id = ?)
             ORDER BY m.id ASC",
            [$conversationId, $sinceMessageId, $userId]
        );
        $rows = array_map(fn ($r) => (array) $r, $rows);
        // attachments/reactions/mentions — poll used to skip this, so any message
        // with a file/video arrived as an empty bubble until the page was reloaded.
        $rows = $this->messages->attachRelations($rows);

        // رسائل أقدم من since_id اتحذفت/اتعدّلت من بعد آخر poll (حذف للجميع، إلغاء الإرسال، تعديل) —
        // من غير الجزء ده الطرف التاني مكانش بيشوف أي تغيير في رسالة قديمة غير بعد refresh.
        $updated = [];
        if ($changesSince !== null && ($ts = strtotime($changesSince)) !== false) {
            $from = date('Y-m-d H:i:s', $ts - 5); // هامش أمان؛ الواجهة بتدمج بالـ id فمفيش مشكلة لو اتكرر
            $changed = DB::select(
                "SELECT m.*, u.full_name AS sender_name, u.avatar_path AS sender_avatar,
                        p.body AS parent_body, pu.full_name AS parent_sender_name
                 FROM messages m
                 INNER JOIN users u ON u.id = m.sender_id
                 LEFT JOIN messages p ON p.id = m.parent_message_id
                 LEFT JOIN users pu ON pu.id = p.sender_id
                 WHERE m.conversation_id = ? AND m.id <= ?
                   AND (m.deleted_at >= ? OR m.edited_at >= ?)
                   AND m.id NOT IN (SELECT message_id FROM message_hidden_for_user WHERE user_id = ?)
                 ORDER BY m.id ASC
                 LIMIT 200",
                [$conversationId, $sinceMessageId, $from, $from, $userId]
            );
            $changed = $this->messages->attachRelations(array_map(fn ($r) => (array) $r, $changed));
            $updated = array_map(fn ($m) => $this->shapeMessage($m, $userId), $changed);
        }

        $recentMine = DB::table('messages')
            ->where('conversation_id', $conversationId)->where('sender_id', $userId)
            ->orderByDesc('id')->limit(100)->pluck('id')->map(fn ($i) => (int) $i)->all();

        return [
            'messages'    => array_map(fn ($m) => $this->shapeMessage($m, $userId), $rows),
            'updated'     => $updated,
            'reactions'   => (object) $this->recentReactionsMap($conversationId),
            'polls'       => (object) $this->recentPollsMap($conversationId, $userId),
            'receipts'    => (object) $this->receiptStatusMap($conversationId, $recentMine),
            'server_time' => now()->format('Y-m-d H:i:s'),
            'typing'      => $this->typingIn($conversationId, $userId),
        ];
    }

    /**
     * رياكشنات آخر ~80 رسالة في المحادثة (message_id => [{emoji,count,users}]) — بتتبعت مع كل poll
     * عشان إضافة/إزالة رياكشن من الطرف التاني تظهر فورًا (الحذف مش بيسيب أثر يتتبّع بـ timestamp).
     * الرسايل من غير رياكشن بترجع [] عشان الواجهة تمسح أي رياكشن اتشال.
     */
    private function recentReactionsMap(int $conversationId): array
    {
        $ids = DB::table('messages')->where('conversation_id', $conversationId)
            ->orderByDesc('id')->limit(80)->pluck('id')->map(fn ($i) => (int) $i)->all();
        if (!$ids) {
            return [];
        }
        $out = array_fill_keys($ids, []);
        $rows = DB::table('message_reactions as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->whereIn('r.message_id', $ids)
            ->orderBy('r.id')
            ->select('r.message_id', 'r.emoji', 'r.user_id', 'u.full_name')
            ->get();
        $by = [];
        foreach ($rows as $r) {
            $by[$r->message_id][$r->emoji]['emoji'] = $r->emoji;
            $by[$r->message_id][$r->emoji]['count'] = ($by[$r->message_id][$r->emoji]['count'] ?? 0) + 1;
            $by[$r->message_id][$r->emoji]['users'][] = ['id' => $r->user_id, 'full_name' => $r->full_name];
        }
        foreach ($by as $mid => $list) {
            $out[$mid] = array_values($list);
        }
        return $out;
    }

    // -- Polls -----------------------------------------------------------

    /** @param array<int,string> $options 2+ خيار */
    public function createPoll(int $conversationId, $userId, string $question, array $options): array
    {
        $options = array_values(array_filter(array_map('trim', $options), fn ($o) => $o !== ''));
        if (trim($question) === '' || count($options) < 2) {
            throw new \RuntimeException('A poll needs a question and at least two options.');
        }
        return $this->sendMessage($conversationId, $userId, '', [
            'message_type' => 'poll',
            'metadata'     => ['question' => trim($question), 'options' => $options],
        ]);
    }

    // -- Location sharing (current + live, WhatsApp style) ----------------

    /** Allowed live-share durations in minutes: 15 min / 1 hour / 8 hours. */
    private const LIVE_LOCATION_MINUTES = [15, 60, 480];

    /** @return array{0: float, 1: float, 2: ?int} lat, lng, accuracy(m) */
    private function validLocation($lat, $lng, $accuracy = null): array
    {
        if (!is_numeric($lat) || !is_numeric($lng)) {
            throw new \RuntimeException('Invalid location.');
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new \RuntimeException('Invalid location.');
        }
        $acc = is_numeric($accuracy) ? (int) max(0, min(100000, round((float) $accuracy))) : null;
        return [round($lat, 6), round($lng, 6), $acc];
    }

    /** One-off "current location" message. */
    public function sendLocation(int $conversationId, $userId, $lat, $lng, $accuracy = null): array
    {
        [$lat, $lng, $acc] = $this->validLocation($lat, $lng, $accuracy);
        // The body is a plain Maps link so older clients (and notifications) still show something useful.
        return $this->sendMessage($conversationId, $userId, "📍 https://www.google.com/maps?q={$lat},{$lng}", [
            'message_type' => 'location',
            'metadata'     => ['lat' => $lat, 'lng' => $lng, 'accuracy' => $acc],
        ]);
    }

    /** Starts a live-location share. A new share ends any earlier live share of the same user in this chat. */
    public function startLiveLocation(int $conversationId, $userId, $lat, $lng, $accuracy = null, int $minutes = 15): array
    {
        [$lat, $lng, $acc] = $this->validLocation($lat, $lng, $accuracy);
        if (!in_array($minutes, self::LIVE_LOCATION_MINUTES, true)) {
            throw new \RuntimeException('Invalid live location duration.');
        }
        $now = time();
        $message = $this->sendMessage($conversationId, $userId, '📍 Live location', [
            'message_type' => 'live_location',
            'metadata'     => [
                'lat' => $lat, 'lng' => $lng, 'accuracy' => $acc,
                'started_ts' => $now, 'expires_ts' => $now + $minutes * 60, 'updated_ts' => $now,
                'duration_min' => $minutes, 'ended' => false,
            ],
        ]);
        $newId = (int) ($message['id'] ?? 0);
        $older = DB::table('messages')
            ->where('conversation_id', $conversationId)->where('sender_id', $userId)
            ->where('message_type', 'live_location')->where('is_deleted', 0)->where('id', '<', $newId)
            ->orderByDesc('id')->limit(20)->get(['id', 'metadata']);
        foreach ($older as $row) {
            $meta = $row->metadata ? json_decode($row->metadata, true) : null;
            if (is_array($meta) && empty($meta['ended'])) {
                $meta['ended'] = true;
                $meta['ended_ts'] = $now;
                DB::table('messages')->where('id', $row->id)->update(['metadata' => json_encode($meta), 'edited_at' => now()]);
            }
        }
        return $message;
    }

    /** Sender pushes a fresh position. Returns the updated message (metadata.ended = true once finished). */
    public function updateLiveLocation(int $messageId, $userId, $lat, $lng, $accuracy = null): array
    {
        [$lat, $lng, $acc] = $this->validLocation($lat, $lng, $accuracy);
        $row = $this->messages->find($messageId);
        if (!$row || $row->message_type !== 'live_location' || (string) $row->sender_id !== (string) $userId) {
            throw new \RuntimeException('Live location not found.');
        }
        $meta = $row->metadata ? json_decode($row->metadata, true) : [];
        $now = time();
        if (!empty($row->is_deleted) || !empty($meta['ended']) || $now >= (int) ($meta['expires_ts'] ?? 0)) {
            if (empty($meta['ended'])) {
                $meta['ended'] = true;
                $meta['ended_ts'] = $now;
                DB::table('messages')->where('id', $messageId)->update(['metadata' => json_encode($meta), 'edited_at' => now()]);
            }
        } else {
            $meta['lat'] = $lat;
            $meta['lng'] = $lng;
            $meta['accuracy'] = $acc;
            $meta['updated_ts'] = $now;
            // edited_at (not is_edited) is what makes poll() hand this row to the other side again.
            DB::table('messages')->where('id', $messageId)->update(['metadata' => json_encode($meta), 'edited_at' => now()]);
        }
        return $this->shapeMessage($this->messages->withRelations($messageId), $userId);
    }

    public function stopLiveLocation(int $messageId, $userId): array
    {
        $row = $this->messages->find($messageId);
        if (!$row || $row->message_type !== 'live_location' || (string) $row->sender_id !== (string) $userId) {
            throw new \RuntimeException('Live location not found.');
        }
        $meta = $row->metadata ? json_decode($row->metadata, true) : [];
        if (empty($meta['ended'])) {
            $meta['ended'] = true;
            $meta['ended_ts'] = time();
            DB::table('messages')->where('id', $messageId)->update(['metadata' => json_encode($meta), 'edited_at' => now()]);
        }
        return $this->shapeMessage($this->messages->withRelations($messageId), $userId);
    }

    /**
     * تصويت (اختيار واحد). الضغط على نفس الخيار تاني بيشيل صوتك (زي الواتساب)،
     * والضغط على خيار تاني بينقل صوتك. بيرجّع ملخص الاستفتاء كامل للمستخدم ده.
     */
    public function votePoll(int $messageId, $userId, int $optionIndex): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || $message->message_type !== 'poll' || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Poll not found.');
        }
        $meta = $message->metadata ? json_decode($message->metadata, true) : ['options' => []];
        if (!isset($meta['options'][$optionIndex])) {
            throw new \RuntimeException('Invalid poll option.');
        }

        DB::transaction(function () use ($messageId, $userId, $optionIndex) {
            $current = DB::table('message_poll_votes')
                ->where('message_id', $messageId)->where('user_id', $userId)
                ->lockForUpdate()->pluck('option_index')->map(fn ($i) => (int) $i)->all();
            DB::table('message_poll_votes')->where('message_id', $messageId)->where('user_id', $userId)->delete();
            if (!in_array($optionIndex, $current, true)) {
                MessagePollVote::create(['message_id' => $messageId, 'user_id' => $userId, 'option_index' => $optionIndex]);
            }
        });

        return $this->pollSummary($messageId, $userId);
    }

    /** @return array<int,int> option_index => عدد الأصوات */
    public function pollResults(int $messageId): array
    {
        return $this->pollSummary($messageId, 0)['pollResults'];
    }

    /**
     * ملخص استفتاء لمستخدم معيّن: pollResults (index => count)، pollTotal، myVote (index أو null).
     *
     * @return array{pollResults: array<int,int>, pollTotal: int, myVote: ?int}
     */
    public function pollSummary(int $messageId, $viewerId): array
    {
        $rows = DB::table('message_poll_votes')->where('message_id', $messageId)
            ->select('option_index', DB::raw('COUNT(*) as votes'))->groupBy('option_index')->get();
        $results = [];
        $total = 0;
        foreach ($rows as $row) {
            $results[(int) $row->option_index] = (int) $row->votes;
            $total += (int) $row->votes;
        }
        $mine = DB::table('message_poll_votes')->where('message_id', $messageId)->where('user_id', $viewerId)->value('option_index');
        return [
            'pollResults' => (object) $results,
            'pollTotal'   => $total,
            'myVote'      => $mine !== null ? (int) $mine : null,
        ];
    }

    /** ملخص آخر ~30 استفتاء في المحادثة (message_id => summary) — بيتبعت مع كل poll عشان الأصوات الجديدة تظهر عند الكل. */
    private function recentPollsMap(int $conversationId, $viewerId): array
    {
        $ids = DB::table('messages')
            ->where('conversation_id', $conversationId)->where('message_type', 'poll')->whereNull('deleted_at')
            ->orderByDesc('id')->limit(30)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $this->pollSummary($id, $viewerId);
        }
        return $out;
    }

    /**
     * مين صوّت على إيه (للقايمة اللي بتفتح تحت الاستفتاء).
     *
     * @return array{question: string, total: int, options: array<int,array{index:int,text:string,count:int,voters:array}>}
     */
    public function pollVoters(int $messageId, $userId): array
    {
        $message = $this->messages->find($messageId);
        if (!$message || $message->message_type !== 'poll' || !$this->conversations->isParticipant((int) $message->conversation_id, $userId)) {
            throw new \RuntimeException('Poll not found.');
        }
        $meta = $message->metadata ? json_decode($message->metadata, true) : ['question' => '', 'options' => []];
        $rows = DB::table('message_poll_votes as v')
            ->join('users as u', 'u.id', '=', 'v.user_id')
            ->where('v.message_id', $messageId)
            ->orderBy('v.created_at')
            ->select('v.option_index', 'u.id', 'u.full_name', 'u.avatar_path', 'v.created_at')
            ->get();
        $by = [];
        foreach ($rows as $r) {
            $by[(int) $r->option_index][] = [
                'id'         => (int) $r->id,
                'full_name'  => $r->full_name,
                'avatar'     => $this->isAvatarHidden((int) $r->id, $userId) ? null : ($r->avatar_path ?: null),
                'is_me'      => (string) $r->id === (string) $userId,
                'voted_at'   => $r->created_at,
            ];
        }
        $options = [];
        foreach (($meta['options'] ?? []) as $i => $text) {
            $voters = $by[$i] ?? [];
            $options[] = ['index' => (int) $i, 'text' => $text, 'count' => count($voters), 'voters' => $voters];
        }
        return ['question' => $meta['question'] ?? '', 'total' => count($rows), 'options' => $options];
    }

    // -- Attachments -----------------------------------------------------

    /** Secure File Access — المرفق يتحمّل بس لو اليوزر عضو في محادثة الرسالة اللي المرفق ده تابعلها. */
    public function attachmentAuthorized(int $attachmentId, $userId): ?array
    {
        $row = DB::table('message_attachments as a')
            ->join('messages as m', 'm.id', '=', 'a.message_id')
            ->where('a.id', $attachmentId)
            ->whereNull('a.deleted_at')
            ->select('a.*', 'm.conversation_id')
            ->first();

        if (!$row || !$this->conversations->isParticipant((int) $row->conversation_id, $userId)) {
            return null;
        }
        return (array) $row;
    }

    /**
     * مرفق جاهز للتسليم (file/thumbnail/download/link): المستخدم عضو في المحادثة، الرسالة مش محذوفة للكل، والمرفق مش "مرة واحدة /
     * تايمر" (دول ليهم route خاص بيسلّمهم لمرة واحدة بس). null = مش موجود/مش مسموح.
     */
    public function attachmentForServing(int $attachmentId, $userId): ?array
    {
        $row = $this->attachmentAuthorized($attachmentId, $userId);
        if (!$row || !empty($row['view_mode'])) {
            return null;
        }
        if ((int) DB::table('messages')->where('id', (int) $row['message_id'])->value('is_deleted') === 1) {
            return null;
        }
        return $row;
    }

    /**
     * "مرة واحدة / تايمر": بيحجز المرفق لأول مستلم يفتحه (UPDATE ذرّي) ويرجّع بياناته عشان الكنترولر يبعت الملف ويمسحه.
     * المرسل نفسه مايقدرش يفتحه، ولا أي حد بعد أول فتح.
     * @return array|null null = مش موجود/مش مسموح، ['row'=>..., 'gone'=>true] لو اتفتح قبل كده
     */
    public function claimViewOnce(int $attachmentId, $userId): ?array
    {
        $row = $this->attachmentAuthorized($attachmentId, $userId);
        if (!$row || empty($row['view_mode'])) {
            return null;
        }
        if ((string) $row['uploader_id'] === (string) $userId) {
            return null; // المرسل مالوش فتح
        }
        $claimed = DB::table('message_attachments')
            ->where('id', $attachmentId)
            ->whereNull('viewed_at')
            ->update(['viewed_at' => now(), 'viewed_by' => $userId]);
        if ($claimed !== 1) {
            return ['row' => $row, 'gone' => true];
        }
        return ['row' => $row, 'gone' => false];
    }

    /** بيمسح ملفات مرفق "مرة واحدة" من السيرفر بعد ما اتسلّم (الصف بيفضل علشان يظهر "اتفتحت"). */
    public function purgeViewOnceFiles(array $row): void
    {
        foreach (['stored_path', 'thumbnail_path'] as $k) {
            if (!empty($row[$k])) {
                $this->uploads->delete($row[$k]);
            }
        }
    }

    /** حذف مرفق — صاحب الرسالة أو owner/admin بس. */
    public function deleteAttachment(int $attachmentId, $userId): void
    {
        $row = $this->attachmentAuthorized($attachmentId, $userId);
        if (!$row) {
            throw new \RuntimeException('Attachment not found.');
        }
        $message = $this->messages->find((int) $row['message_id']);
        $isSender = $message && (string) $message->sender_id === (string) $userId;
        $isConvoAdmin = in_array($this->conversations->memberRole((int) $row['conversation_id'], $userId), ['owner', 'admin'], true);
        if (!$isSender && !$isConvoAdmin) {
            throw new \RuntimeException('You cannot delete this attachment.');
        }

        DB::table('message_attachments')->where('id', $attachmentId)->update(['deleted_at' => now(), 'deleted_by' => $userId]);
    }

    // =====================================================================
    // -- Admin Messaging Oversight (بند 25 batch 5) ------------------------
    // =====================================================================
    // كل ميثود تحت دي platform-admin-only (الـ caller — AdminMessagingOversightApiController
    // + middleware uip.admin — هو اللي بيتأكد من ده) وبتتخطى عمدًا فحوصات
    // العضوية/الملكية اللي النظائر فوق بتفرضها: الأدمن يقدر يشوف ويشرف على
    // أي محادثة في المنصة، مش بس اللي هو عضو فيها. كل تعديل بيتسجل audit
    // من الكنترولر (AuditLogService) زي القديمة بالظبط.

    /** @return array{items:array,total:int,page:int,per_page:int} لشاشة Messaging Oversight، عبر كل البورتالات. */
    public function adminSearchConversations(array $filters = []): array
    {
        return $this->conversations->adminSearch($filters);
    }

    /** رسالة لشاشة الإشراف: المحتوى الأصلي حتى لو اتحذف (للجميع/تراجع) + كل المرفقات (المحذوفة وview-once). */
    private function shapeAdminMessage(array $m): array
    {
        $deleted = !empty($m['is_deleted']);
        $view = $m;
        if ($deleted) {
            $view['is_deleted'] = 0;
            $view['body'] = (string) ($m['original_body'] ?? '');
            $view['metadata'] = $m['original_metadata'] ?? null;
        }
        $view['attachments'] = [];
        $shaped = $this->shapeMessage($view, null);

        $atts = [];
        foreach ((array) ($m['attachments'] ?? []) as $a) {
            $atts[] = [
                'id'               => (int) $a['id'],
                'kind'             => $a['kind'] ?? 'file',
                // endpoint الأدمن المحمي بالتصريح (Bearer) — بيشتغل حتى لو اليوزر حذف المرفق. ?variant=thumbnail للمصغّرة.
                'url'              => '/api/v1/admin/messaging/oversight/attachments/' . (int) $a['id'] . '/file',
                'original_name'    => $a['original_name'] ?? null,
                'mime_type'        => $a['mime_type'] ?? null,
                'extension'        => $a['extension'] ?? null,
                'size_bytes'       => (int) ($a['size_bytes'] ?? 0),
                'width'            => isset($a['width']) ? (int) $a['width'] : null,
                'height'           => isset($a['height']) ? (int) $a['height'] : null,
                'duration_seconds' => isset($a['duration_seconds']) ? (int) $a['duration_seconds'] : null,
                'has_thumbnail'    => !empty($a['thumbnail_path']),
                'view_mode'        => $a['view_mode'] ?? null,
                'consumed'         => !empty($a['viewed_at']),
                'removed'          => !empty($a['deleted_at']),
            ];
        }
        $shaped['attachments'] = $atts;
        $shaped['is_deleted'] = $deleted;
        $shaped['deleted_reason'] = $deleted ? ($m['deleted_reason'] ?? null) : null;
        $shaped['content_lost'] = $deleted && ($m['original_body'] ?? null) === null && !$atts;

        return $shaped;
    }

    /** مرفق لشاشة الإشراف (حتى المحذوف / view-once) + تاريخ الرسالة لفحص التصريح. */
    public function adminAttachment(int $attachmentId): ?array
    {
        $row = DB::table('message_attachments as a')
            ->join('messages as m', 'm.id', '=', 'a.message_id')
            ->where('a.id', $attachmentId)
            ->select('a.*', 'm.conversation_id', 'm.created_at as message_created_at')
            ->first();

        return $row ? (array) $row : null;
    }

    /** عرض ثريد قراءة-فقط لشاشة الإشراف — مفيش فحص عضوية، ومفيش تأثير markRead. */
    public function adminThread(int $conversationId): ?array
    {
        $found = $this->conversations->adminFind($conversationId);
        if (!$found) {
            return null;
        }

        $messages = array_map(
            fn ($m) => $this->shapeAdminMessage($m),
            $this->messages->forConversationAdmin($conversationId)
        );

        return [
            'conversation' => $found['conversation'],
            'participants' => $found['participants'],
            'messages'     => $messages,
        ];
    }

    /**
     * حذف إجباري لرسالة للجميع — نسخة الأدمن من deleteForEveryone() من
     * غير فحص مرسل/عضو-إداري ومن غير نافذة زمنية، لإزالة محتوى لقاه
     * الأدمن على Messaging Oversight. نفس سلوك soft-delete/tombstone
     * بتاع النسخة اللي لليوزر (قابل للاسترجاع عبر restoreMessage() من
     * أي عضو، زي أي deleteForEveryone() تانية).
     * @throws \RuntimeException لو الرسالة مش موجودة
     */
    public function adminDeleteMessage(int $messageId, $adminUserId): int
    {
        $message = $this->messages->find($messageId);
        if (!$message) {
            throw new \RuntimeException('Message not found.');
        }
        $conversationId = (int) $message->conversation_id;

        $this->messages->deleteForEveryone($messageId, $adminUserId);

        return $conversationId;
    }

    /**
     * حذف إجباري لمرفق — نسخة الأدمن من deleteAttachment() من غير فحص
     * رافع/عضو-إداري، لإزالة ملف غير لائق لقاه الأدمن على Messaging
     * Oversight. حذف فعلي (hard delete)، زي النسخة اللي لليوزر.
     * @throws \RuntimeException لو المرفق مش موجود
     */
    public function adminDeleteAttachment(int $attachmentId, $adminUserId): array
    {
        $row = DB::table('message_attachments as a')
            ->join('messages as m', 'm.id', '=', 'a.message_id')
            ->where('a.id', $attachmentId)
            ->select('a.*', 'm.conversation_id')
            ->first();
        if (!$row) {
            throw new \RuntimeException('Attachment not found.');
        }
        $row = (array) $row;

        if (!empty($row['stored_path'])) {
            $this->uploads->delete($row['stored_path']);
        }
        if (!empty($row['thumbnail_path'])) {
            $this->uploads->delete($row['thumbnail_path']);
        }

        DB::table('message_attachments')->where('id', $attachmentId)->delete();

        return [
            'conversation_id' => (int) $row['conversation_id'],
            'message_id'      => (int) $row['message_id'],
            'attachment_id'   => $attachmentId,
        ];
    }

    /** @return array<string,mixed> مشكّلة لداشبورد Messaging Analytics */
    public function adminAnalytics(): array
    {
        return $this->conversations->adminAnalyticsSummary();
    }
}
