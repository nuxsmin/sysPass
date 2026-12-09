<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Presenters;

use function SP\__;

final class StandaloneErrorPage
{
    public static function render(): string
    {
        $locale = setlocale(LC_MESSAGES, '0') ?: '';
        preg_match('/^[a-z]{2}(?=[_.@-]|$)/', $locale, $language);
        $lang = $language[0] ?? 'en';
        $title = htmlspecialchars(__('Internal error'), ENT_QUOTES);
        $explanation = htmlspecialchars(__('The request could not be completed. Please try again.'), ENT_QUOTES);
        $recovery = htmlspecialchars(__('Continue to sysPass'), ENT_QUOTES);

        return <<<HTML
            <!DOCTYPE html>
            <html lang="$lang">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <meta name="color-scheme" content="light dark">
                <title>$title | sysPass</title>
                <style>
                    :root { color-scheme: light dark; background: Canvas; color: CanvasText; }
                </style>
            </head>
            <body>
            <main>
                <section aria-labelledby="generic-error-title">
                    <h1 id="generic-error-title">$title</h1>
                    <p>$explanation</p>
                    <a href="index.php">$recovery</a>
                </section>
            </main>
            </body>
            </html>
            HTML;
    }
}
