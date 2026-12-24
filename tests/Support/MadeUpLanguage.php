<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Lang;

/**
 * Wave R: a made-up language for tests. It puts "xx " before each English text of lang/en.json, so a
 * text that reaches a person without the mark did not go through the translation call.
 */
trait MadeUpLanguage
{
    private string $wordsDir = '';

    /** Reads the box in the made-up language. @param array<string, string> $own texts with words of their own */
    private function inXx(array $own = []): void
    {
        $this->wordsDir = sys_get_temp_dir().'/cga_data_words_'.bin2hex(random_bytes(4));
        mkdir($this->wordsDir);
        $english = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents($this->wordsDir.'/xx.json', json_encode($own + array_map(fn ($t) => 'xx '.$t, $english)));
        Lang::addJsonPath($this->wordsDir);
        Lang::setLoaded([]);
        app()->setLocale('xx');
        // The file is read now, so nothing is left behind when the test ends.
        __('Calendar');
        unlink($this->wordsDir.'/xx.json');
        rmdir($this->wordsDir);
    }
}
