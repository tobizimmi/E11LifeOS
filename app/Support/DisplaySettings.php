<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\HtmlString;

/**
 * Text size and contrast of the pages, chosen in the profile. The sizes of the whole layout are in
 * rem, so a larger root size enlarges everything; app.css holds both.
 */
class DisplaySettings
{
    public const TEXT = ['normal', 'large', 'larger'];

    /**
     * @return array{text: string, contrast: bool}
     */
    public static function of(?User $user): array
    {
        $stored = ($user->nav_preferences ?? [])['display'] ?? [];

        return ['text' => in_array($stored['text'] ?? '', self::TEXT, true) ? $stored['text'] : 'normal', 'contrast' => (bool) ($stored['contrast'] ?? false)];
    }

    public static function save(User $user, string $text, bool $contrast): void
    {
        abort_unless(in_array($text, self::TEXT, true), 422);
        $user->forceFill(['nav_preferences' => ['display' => ['text' => $text, 'contrast' => $contrast]] + ($user->nav_preferences ?? [])])->save();
    }

    /**
     * Attributes for the <html> element.
     */
    public static function attributes(?User $user): HtmlString
    {
        $settings = self::of($user);

        return new HtmlString('data-text="'.$settings['text'].'" data-contrast="'.($settings['contrast'] ? 'more' : 'normal').'"');
    }
}
