<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * Writes down a short recording with a Whisper server of the operator's own (any server with the
 * usual address /v1/audio/transcriptions). The recording is only passed on, never stored.
 */
class SpeechToText
{
    /**
     * What Whisper makes up when nobody speaks: it learned from subtitles.
     */
    private const MADE_UP = '/^(?:untertitel\b.*|.*amara\.org.*|vielen dank(?: fürs (?:zuschauen|zuhören))?|copyright\b.*|.*\b(?:zdf|wdr|swr|ard|br|orf)\b.*\d{4}|thank you(?: for watching)?|bis zum nächsten mal)$/iu';

    public static function isReady(): bool
    {
        return self::endpoint() !== null;
    }

    /**
     * The text, or an empty string when nothing was said.
     *
     * @throws ConnectionException|RequestException
     */
    public static function transcribe(UploadedFile $audio, string $language = 'de'): string
    {
        $url = (string) self::endpoint();
        $request = Http::withOptions(Vpn::httpOptions($url))->acceptJson()->connectTimeout(5)->timeout(30)->withoutRedirecting();

        if (filled($key = config('services.speech.key'))) {
            $request = $request->withToken((string) $key);
        }

        $text = $request
            ->attach('file', $audio->getContent(), 'speech.'.self::extension($audio))
            ->post($url, [
                'model' => (string) config('services.speech.model'),
                'language' => $language,
                'response_format' => 'json',
                'temperature' => '0',
            ])
            ->throw()
            ->json('text');

        $text = trim((string) preg_replace('/\s+/u', ' ', is_string($text) ? $text : ''));

        return preg_match(self::MADE_UP, rtrim($text, ' .!…')) === 1 ? '' : $text;
    }

    private static function endpoint(): ?string
    {
        $url = rtrim(trim((string) config('services.speech.url')), '/');

        if ($url === '') {
            return null;
        }

        return match (true) {
            str_ends_with($url, '/audio/transcriptions') => $url,
            str_ends_with($url, '/v1') => $url.'/audio/transcriptions',
            default => $url.'/v1/audio/transcriptions',
        };
    }

    /**
     * Whisper servers tell the format by the name of the file.
     */
    private static function extension(UploadedFile $audio): string
    {
        $extension = strtolower($audio->getClientOriginalExtension());

        return in_array($extension, ['mp4', 'm4a', 'webm', 'ogg', 'wav', 'mp3'], true) ? $extension : 'mp4';
    }
}
