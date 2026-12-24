<?php

/*
 * W-0983: puts the fixed English of the server code through the translation call.
 *
 *   php scripts/i18n/server_text.php            lists what is fixed or has no English entry
 *   php scripts/i18n/server_text.php --write    puts fixed text through __() in the code and adds
 *                                               the English entries to lang/en.json
 *
 * Wave R: the scan also finds a phrase with a capital ('Exhausted ballots'), a one-word label in a
 * list of labels by code, and words given as a value to a translated sentence. It prints the count
 * of each kind.
 *
 * Run it after new server code joins, then read the diff. It changes only what the test
 * tests/Unit/ServerFixedTextTest.php refuses, and a second run changes nothing. It starts no
 * translation. The rules and the allowed cases are in tests/Support/ServerText.php. The text of data
 * (the exercise library, the routine templates, the router list) is listed by tests/Support/DataTexts.php.
 */

use Tests\Support\DataTexts;
use Tests\Support\ServerText;

require __DIR__.'/../../vendor/autoload.php';

// Some lists of words are built by a call of __(). The keys are the English texts, so an empty translator gives them back.
Illuminate\Container\Container::getInstance()->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en'));

$root = realpath(__DIR__.'/../..');
$write = in_array('--write', $argv, true);
$tool = new ServerText;
$catalogue = json_decode((string) file_get_contents($root.'/lang/en.json'), true, flags: JSON_THROW_ON_ERROR);
$moved = $files = $static = 0;
$new = [];
foreach (ServerText::files($root) as $path => $file) {
    $code = (string) file_get_contents($file);
    $fixed = array_filter($tool->findings($path, $code), fn ($f) => $f['kind'] === 'fixed');
    if ($fixed !== [] && ! $write) {
        foreach ($fixed as $f) {
            echo $path.':'.$f['line'].'  '.str_replace("\n", ' ', $f['text'])."\n";
        }
    }
    if ($fixed !== [] && $write) {
        $code = $tool->rewrite($path, $code);
        token_get_all($code, TOKEN_PARSE);
        file_put_contents($file, $code);
    }
    $moved += count($fixed);
    $static += count($tool->findings($path, $code)) - ($write ? 0 : count($fixed));
    $files += $fixed === [] ? 0 : 1;
    foreach ($tool->needed($path, $code) as $text) {
        if (! isset($catalogue[$text])) {
            $new[$text] = ServerText::english($text);
        }
    }
}
// Wave R: the texts that come from data (word lists, exercises, node lists, words of stored codes, guide files).
foreach (array_merge(ServerText::viewTexts($root), ServerText::connectorTexts($root), ServerText::connectGuideTexts($root), ServerText::guideTexts($root), ServerText::dataTexts($root), array_keys(DataTexts::all($root))) as $text) {
    if (! isset($catalogue[$text])) {
        $new[$text] = ServerText::english($text);
    }
}
if ($write && $new !== []) {
    $catalogue += $new;
    ksort($catalogue, SORT_STRING);
    file_put_contents($root.'/lang/en.json', json_encode($catalogue, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
}
printf("%s %d fixed texts in %d files, %d English entries %s. %d texts stand in a constant or a config file and go through the call where they are read.\n", $write ? 'Moved' : 'Found', $moved, $files, count($new), $write ? 'added' : 'missing', $static);
exit($write || ($moved === 0 && $new === []) ? 0 : 1);
