<?php

namespace App\Flows;

/**
 * Plain text with variables: `{{item.title}}` becomes the title of the item
 * that set the flow off. Nothing is generated; a name that is not a
 * variable of the trigger is left exactly as written.
 */
final class Template
{
    /**
     * @param  array<string, string>  $variables
     */
    public static function render(string $template, array $variables): string
    {
        $text = (string) preg_replace_callback(
            '/\{\{\s*([a-z_]+\.[a-z_]+)\s*\}\}/i',
            fn (array $match) => array_key_exists(strtolower($match[1]), $variables) ? $variables[strtolower($match[1])] : $match[0],
            $template,
        );

        // An empty variable should not leave a hole of blank lines or doubled spaces.
        $text = (string) preg_replace("/[ \t]{2,}/", ' ', $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    /**
     * The variable names a template uses.
     *
     * @return list<string>
     */
    public static function variablesIn(string $template): array
    {
        preg_match_all('/\{\{\s*([a-z_]+\.[a-z_]+)\s*\}\}/i', $template, $matches);

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }
}
