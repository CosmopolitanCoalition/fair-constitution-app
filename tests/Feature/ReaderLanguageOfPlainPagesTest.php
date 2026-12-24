<?php

namespace Tests\Feature;

use App\Support\SetupTerminalText;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Wave R, installer-app: what is shown outside the pages of the app speaks the language of the reader:
 * the plain error page and the installer lines of the rehearsal. Reads files only, no database.
 */
class ReaderLanguageOfPlainPagesTest extends TestCase
{
    public function test_the_plain_error_page_has_the_language_and_the_direction_of_the_reader(): void
    {
        foreach (['ar' => 'rtl', 'en' => 'ltr'] as $locale => $dir) {
            app()->setLocale($locale);
            foreach ([401, 404, 419, 429, 500, 503] as $code) {
                $html = view()->make('errors.minimal', ['exception' => new HttpException($code, 'internal detail')])->render();
                $this->assertStringContainsString('<html lang="'.$locale.'" dir="'.$dir.'">', $html);
                $this->assertStringContainsString('<p class="code">'.$code.'</p>', $html);
                $this->assertStringNotContainsString('internal detail', $html);
            }
        }
        $html = view()->make('errors.minimal', ['exception' => new HttpException(422, 'Choose a day.')])->render();
        $this->assertStringContainsString('Choose a day.', $html);
    }

    public function test_the_rehearsal_reads_the_lines_of_the_reader_and_leaves_other_programs_out(): void
    {
        $lines = SetupTerminalText::lines('S0.1', 'en');
        $this->assertArrayHasKey('S0_1_step1', $lines);
        foreach (['S0_1_usb_', 'S0_1_card_', 'S0_1_cloud_', 'S0_1_windows_'] as $other) {
            $this->assertSame([], array_filter(array_keys($lines), fn ($k) => str_starts_with($k, $other)), $other);
        }
        // A language with no text file is read in English. A name that is not a language names no file.
        $this->assertSame($lines, SetupTerminalText::lines('S0.1', 'xx'));
        $this->assertNull(SetupTerminalText::pathFor('../../x'));
    }
}
