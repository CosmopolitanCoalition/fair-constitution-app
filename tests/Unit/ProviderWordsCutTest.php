<?php

namespace Tests\Unit;

use App\Services\Integrations\ChoiceAnswers;
use App\Services\Integrations\ProviderWords;
use GuzzleHttp\Psr7\Response as Psr;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The words of a service are cut at a sentence or a word, and a refused choice is kept until a better answer. */
class ProviderWordsCutTest extends TestCase
{
    public function test_the_refusal_of_facebook_ends_at_its_sentence_and_shows_no_half_address(): void
    {
        $said = "Unsupported get request. Object with ID '1001' does not exist, cannot be loaded due to missing permissions, or does not support this operation. Please read the Graph API documentation at https://developers.facebook.com/docs/graph-api";
        $this->assertSame("Unsupported get request. Object with ID '1001' does not exist, cannot be loaded due to missing permissions, or does not support this operation.", ProviderWords::of(self::answer(400, ['error' => ['message' => $said, 'code' => 100]])));
    }

    #[DataProvider('texts')]
    public function test_a_text_is_never_cut_in_a_word_or_an_address(string $text, int $most, string $want): void
    {
        $got = ProviderWords::cut($text, $most);
        $this->assertSame($want, $got);
        $this->assertLessThanOrEqual($most, mb_strlen($got), 'the words go in a column of this length');
    }

    public static function texts(): array
    {
        return [
            'short' => ['No permission.', 20, 'No permission.'],
            'a word' => ['The app has no permission for this', 20, 'The app has no…'],
            'a word that ends at the limit' => ['The app has no permission', 15, 'The app has no…'],
            'an address' => ['Read https://example.org/a/very/long/path first', 20, 'Read…'],
            'an address that fits' => ['See https://a.org/b now or later', 24, 'See https://a.org/b now…'],
            'a number is no end of a sentence' => ['Version 3.5 is too old for this call', 19, 'Version 3.5 is too…'],
            'no spaces' => ['这个应用没有权限。请再次登录并允许所有权限', 12, '这个应用没有权限。'],
            'one long word' => ['aaaaaaaaaaaaaaaaaaaa', 8, 'aaaaaaa…'],
            'no room for the mark' => ['The app has no permission', 14, 'The app has…'],
            'a whole address at the end' => ['See https://a.org/b now or later', 22, 'See https://a.org/b …'],
            'no spaces and an address' => ['这个应用没有权限，请阅读https://example.org/docs/graph', 24, '这个应用没有权限，请阅读…'],
            'a short word, no spaces and an address' => ['错误 这个应用没有权限，请阅读https://example.org/docs/graph', 28, '错误 这个应用没有权限，请阅读…'],
            'Arabic' => ['لا يملك التطبيق الإذن المطلوب لهذا الطلب', 24, 'لا يملك التطبيق الإذن…'],
        ];
    }

    public function test_a_refused_choice_is_kept_until_another_value_or_a_good_answer(): void
    {
        $ping = '/{page_id|me}?fields=id,name';
        $no = self::answer(400, ['error' => ['message' => 'Unsupported get request.', 'code' => 100]]);
        $config = ['client_id' => '555', 'page_id' => '1001'];
        $refused = ChoiceAnswers::after($config, $ping, $no);
        $this->assertSame(['page_id'], ChoiceAnswers::refused($refused));
        $this->assertSame([], ChoiceAnswers::refused(['page_id' => '1002'] + $refused), 'another Page is not refused');
        $this->assertSame($config, ChoiceAnswers::after($refused, $ping, self::answer(200, ['id' => '1001'])));

        // The sign-in, too many calls or a fault of the service say nothing about the Page. No Page: nothing to refuse.
        foreach ([[401, 0], [429, 0], [500, 0], [400, 190], [400, 4]] as [$status, $code]) {
            $this->assertSame($config, ChoiceAnswers::after($config, $ping, self::answer($status, ['error' => ['code' => $code]])));
            $this->assertSame($refused, ChoiceAnswers::after($refused, $ping, self::answer($status, ['error' => ['code' => $code]])));
        }
        $this->assertSame(['client_id' => '555'], ChoiceAnswers::after(['client_id' => '555'], $ping, $no));
        $this->assertSame($config, ChoiceAnswers::after($config, '/me', $no));
    }

    private static function answer(int $status, array $body): Response
    {
        return new Response(new Psr($status, ['Content-Type' => 'application/json'], (string) json_encode($body)));
    }
}
