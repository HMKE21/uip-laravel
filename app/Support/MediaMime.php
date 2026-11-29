<?php

namespace App\Support;

/**
 * Content-Type that a browser's <video> / <audio> element can actually play.
 *
 * The stored `mime_type` of a file is whatever the uploading browser / PHP guessed: `.mov` arrives as video/quicktime, `.mkv` as
 * video/x-matroska, some files as application/octet-stream or empty. Chrome / Edge refuse (or randomly refuse) to play a media
 * element whose response is labelled with such a type and then show "this video can't be played". The bytes are fine — only the
 * label is wrong — so for playback we label them by their extension with the type the browser's demuxer is known to accept.
 */
final class MediaMime
{
    private const BY_EXT = [
        // video (QuickTime / M4V share the MP4 box structure: Chrome demuxes them as MP4)
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/mp4', 'qt' => 'video/mp4',
        '3gp' => 'video/3gpp', '3g2' => 'video/3gpp2',
        'webm' => 'video/webm', 'mkv' => 'video/webm',
        'ogv' => 'video/ogg',
        // audio
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav',
        'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'weba' => 'audio/webm', 'flac' => 'audio/flac',
    ];

    /** The playable type for this file name, or null when it is not a media file we know (the caller keeps the stored type). */
    public static function forPlayback(string $name, ?string $stored = null): ?string
    {
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || !isset(self::BY_EXT[$ext])) {
            return null;
        }
        // an audio-only recording stored as audio/* (e.g. a chat voice note saved as .webm) keeps its audio type
        $s = strtolower(trim((string) explode(';', (string) $stored)[0]));
        if ($s !== '' && str_starts_with($s, 'audio/') && str_starts_with(self::BY_EXT[$ext], 'video/')) {
            return $s;
        }
        return self::BY_EXT[$ext];
    }
}
