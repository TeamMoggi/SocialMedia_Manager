<?php

namespace App\Domain\LinkedIn;

/**
 * LinkedIn's "little text format" for a post's commentary (Microsoft Learn, Little Text Format, read 8 Dec 2026):
 * "All reserved characters need to be escaped with a backslash, even if those characters are not used in one of
 * the supported elements or templates." The grammar's escapes are \| \{ \} \@ \[ \] \( \) \< \> \# \\ \* \_ \~.
 * A hashtag is the template {hashtag|\#|tag}. Unescaped characters can make LinkedIn drop text (spec §4).
 */
final class LittleText
{
    private const RESERVED = '|{}@[]()<>#\\*_~';

    /**
     * A hashtag: "#" at the start or after whitespace, then a word with at least one letter (so "#5" stays text).
     * Marks (\p{M}) belong to the word: Hindi vowel signs such as the "ि" in "#निर्यात" must not end it.
     */
    private const HASHTAG = '(?<=^|\s)#((?=[\p{N}_]*\p{L})[\p{L}\p{M}\p{N}_]+)';

    /** Plain text as LinkedIn must receive it: hashtags as templates, every other reserved character escaped. */
    public static function escape(string $plain): string
    {
        $reserved = preg_quote(self::RESERVED, '/');

        return (string) preg_replace_callback(
            '/'.self::HASHTAG.'|(['.$reserved.'])/u',
            fn (array $m): string => ($m[1] ?? '') !== '' ? '{hashtag|\\#|'.$m[1].'}' : '\\'.$m[2],
            $plain,
        );
    }

    /** Text reduced to what a reader sees, to compare a sent text with one LinkedIn gives back. */
    public static function normalise(string $text): string
    {
        $text = (string) preg_replace('/\{hashtag\|\\\\?(?:#|＃)\|([^}]*)\}/u', '#$1', $text);
        $text = (string) preg_replace('/\\\\(['.preg_quote(self::RESERVED, '/').'])/u', '$1', $text);

        return trim(str_replace("\r\n", "\n", $text));
    }
}
