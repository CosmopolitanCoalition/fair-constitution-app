<?php

namespace Tests\Feature;

use App\Services\Assistant\BallotTools;
use App\Services\Assistant\Content\ContentTools;
use App\Services\Assistant\Modes\ModeVoice;
use App\Services\Assistant\Network\NetworkTools;
use App\Services\Assistant\Publish\PublishTools;
use App\Services\Assistant\TurnRedactor;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\Voice\PersonalRoomVoice;
use App\Services\Assistant\Voice\PhraseOrder;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenScript;
use App\Services\Flows\Spoken\SpokenWords;
use App\Services\Music\MusicLibrary;
use App\Services\Timers\TimerWords;
use App\Services\Watches\WatchWords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Work row W-1110. What a person says in a language that is not written like English: no space between
 * the words, other digits, a half hour that names the coming hour, another order of the words, letters
 * with more than one spelling.
 *
 * The words are samples (tests/fixtures/spoken_scripts/lists.json). They are no translation of the box:
 * the test writes them into a catalogue folder of its own. What is proved is that the code needs the
 * words of a language and nothing else.
 */
class SpokenScriptsTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/spoken-scripts-'.uniqid());
        File::copyDirectory(resource_path('js/i18n/locales/en'), $this->dir.'/en');
        $flow = json_decode((string) file_get_contents($this->dir.'/en/c_flow.json'), true);
        foreach (json_decode((string) file_get_contents(base_path('tests/fixtures/spoken_scripts/lists.json')), true) as $locale => $lists) {
            $files = ['c_flow' => [], 'c_spoken' => []];
            foreach ($lists as $list => $text) {
                $files[isset($flow['spoken_words_'.$list]) ? 'c_flow' : 'c_spoken']['spoken_words_'.$list] = $text;
            }
            File::ensureDirectoryExists($this->dir.'/'.$locale);
            foreach ($files as $name => $rows) {
                file_put_contents($this->dir.'/'.$locale.'/'.$name.'.json', json_encode($rows, JSON_UNESCAPED_UNICODE));
            }
        }
        $this->app->instance(SpokenWords::class, new SpokenWords($this->dir));
        SpokenLexicon::forget();
        CommandWords::forget();
    }

    protected function tearDown(): void
    {
        SpokenLexicon::forget();
        CommandWords::forget();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function speak(string $locale): void
    {
        app()->setLocale($locale);
        $this->assertSame($locale, CommandWords::current()->locale);
    }

    /** Every wrong pair of a table is named at once. */
    private function reads(array $table, callable $read, string $what): void
    {
        $wrong = [];
        foreach ($table as $said => $want) {
            $got = $read((string) $said);
            if ($got !== $want) {
                $wrong[(string) $said] = ['want' => $want, 'got' => $got];
            }
        }
        $this->assertSame([], $wrong, $what);
    }

    /** @return array<string, array{0: string, 1: array<string, ?string>}> */
    public static function times(): array
    {
        return [
            'Chinese' => ['zh-Hans', ['七点' => '07:00', '七点半' => '07:30', '下午三点半' => '15:30', '下午三点一刻' => '15:15', '差五分八点' => '07:55', '晚上八点二十分' => '20:20',
                '7点30分' => '07:30', '下午３点' => '15:00', '早上 7 点' => '07:00', '二十一点三十五分' => '21:35', '中午' => '12:00', '电影' => null]],
            'Japanese' => ['ja', ['七時' => '07:00', '七時半' => '07:30', '午後三時半' => '15:30', '午後3時20分' => '15:20', '午前 7時' => '07:00', '八時五分前' => '07:55', '正午' => '12:00', '映画' => null]],
            'Hindi' => ['hi', ['सात बजे' => '07:00', 'सुबह सात बजे' => '07:00', 'शाम को सात बजे' => '19:00', 'साढ़े सात बजे' => '07:30', 'साढ़े सात' => '07:30', 'सवा सात बजे' => '07:15',
                'पौने आठ बजे' => '07:45', 'डेढ़ बजे' => '01:30', 'ढाई बजे' => '02:30', '७ बजे' => '07:00', 'शाम ७ बजे' => '19:00', 'सात बजकर दस मिनट' => '07:10', 'आठ बजने में दस मिनट' => '07:50', 'गाना' => null]],
            'Arabic' => ['ar', ['الساعة السابعة' => '07:00', 'السابعه صباحا' => '07:00', 'الساعة السابعة والنصف' => '07:30', 'السابعة والنصف مساءً' => '19:30', 'الثالثة إلا ربعا' => '02:45', 'الثالثة الا ربعاً' => '02:45',
                'السابعة وعشر دقائق' => '07:10', 'الثامنة إلا خمس دقائق' => '07:55', '٧ مساء' => '19:00', 'الساعة ٧:٣٠' => '07:30', 'أغنية' => null]],
            'German' => ['de', ['sieben uhr' => '07:00', 'um sieben uhr dreißig' => '07:30', 'halb acht' => '07:30', 'um halb acht abends' => '19:30', 'viertel nach sieben' => '07:15', 'viertel vor acht' => '07:45',
                'dreiviertel acht' => '07:45', 'fünf vor halb acht' => '07:25', 'fünf nach halb acht' => '07:35', 'zehn vor acht' => '07:50', 'einundzwanzig uhr fünfunddreißig' => '21:35', '15 uhr nachmittags' => '15:00',
                'mitternacht' => '00:00', 'das lied' => null]],
            'Bengali' => ['bn', ['সকাল সাতটা' => '07:00', 'সাড়ে সাতটা' => '07:30', 'দেড়টা' => '01:30', '৭টা' => '07:00', 'বিকাল ৫টায়' => '17:00']],
            'Russian' => ['ru', ['семь часов' => '07:00', 'половина восьмого' => '07:30', 'в половине' => null, 'полтретьего' => '02:30', 'без пяти семь' => null, 'без десять восемь' => '07:50', 'без четверти восемь' => '07:45']],
            'Indonesian' => ['id', ['jam tujuh' => '07:00', 'setengah delapan' => '07:30', 'jam setengah delapan malam' => '19:30', 'jam delapan kurang lima menit' => '07:55']],
            'Swahili' => ['sw', ['saa moja asubuhi' => '07:00', 'saa moja na nusu' => '07:30']],
            'Persian' => ['fa', ['ساعت هفت' => '07:00', 'ساعت هفت و نیم' => '07:30', 'ساعت ۷ و نیم شب' => '19:30']],
            'Korean' => ['ko', ['오전 일곱시' => '07:00', '일곱 시 반' => '07:30', '오후 세시 삼십분' => '15:30', '오후 3시 30분' => '15:30']],
            'Urdu' => ['ur', ['سات بجے' => '07:00', 'ساڑھے سات بجے' => '07:30', 'سوا سات بجے' => '07:15', 'پونے آٹھ بجے' => '07:45', 'ڈیڑھ بجے' => '01:30', 'شام سات بجے' => '19:00', '۷ بجے' => '07:00', 'سات بج کر دس منٹ' => '07:10', 'آٹھ بجنے میں دس منٹ' => '07:50', 'گانا' => null]],
            'Marathi' => ['mr', ['सात वाजता' => '07:00', 'साडेसात' => '07:30', 'साडे सात वाजता' => '07:30', 'सव्वा सात वाजता' => '07:15', 'पावणे आठ वाजता' => '07:45', 'दीड वाजता' => '01:30', 'संध्याकाळी ७ वाजता' => '19:00']],
            'Vietnamese' => ['vi', ['bảy giờ' => '07:00', 'lúc bảy giờ rưỡi' => '07:30', 'ba giờ chiều' => '15:00', 'ba giờ rưỡi chiều' => '15:30', 'tám giờ kém năm' => '07:55', 'bảy giờ ba mươi phút' => '07:30', '7 giờ 30' => '07:30', '7h30' => null, 'bài hát' => null]],
            'Turkish' => ['tr', ['saat yedi' => '07:00', 'yedi buçuk' => '07:30', 'akşam yedi buçukta' => '19:30', 'yediyi çeyrek geçe' => '07:15', 'sekize çeyrek var' => '07:45', 'yediyi on geçe' => '07:10', 'sekize beş var' => '07:55', 'YEDİ BUÇUK' => '07:30']],
            'Tamil' => ['ta', ['ஏழு மணி' => '07:00', 'ஏழரை மணிக்கு' => '07:30', 'மாலை ஐந்து மணிக்கு' => '17:00', '௭ மணி' => '07:00', 'காலை ஏழேகால்' => '07:15']],
            'Telugu' => ['te', ['ఏడు గంటలకు' => '07:00', 'ఏడున్నర గంటలకు' => '07:30', 'సాయంత్రం ఐదు గంటలకు' => '17:00', '౭ గంటలకు' => '07:00']],
            'Filipino' => ['fil', ['alas siyete' => '07:00', 'alas-siyete y medya ng gabi' => '19:30', 'alas otso menos kuwarto' => '07:45', 'ikapito ng umaga' => '07:00']],
        ];
    }

    #[DataProvider('times')]
    public function test_a_time_of_day_is_read_from_the_words_of_the_language(string $locale, array $table): void
    {
        $this->speak($locale);
        $this->reads($table, fn (string $s) => SpokenAnswers::time($s), $locale);
    }

    #[DataProvider('times')]
    public function test_an_alarm_reads_the_same_times(string $locale, array $table): void
    {
        $this->speak($locale);
        // At one minute after midnight the next such time is on the same day, and an hour with no half of the day is the morning one.
        $now = Carbon::parse('2027-01-20 00:01:00', 'UTC');
        unset($table['mitternacht']);
        $this->reads($table, fn (string $s) => TimerWords::clock(SpokenAnswers::norm($s), 'UTC', $now)?->format('H:i'), $locale);
    }

    public function test_a_late_hour_with_pm_is_not_guessed_in_english(): void
    {
        $this->speak('en');
        $this->assertNull(SpokenAnswers::time('thirteen pm'));
        $this->assertNull(TimerWords::clock('13 pm', 'UTC'));
    }

    public function test_the_hour_before_one_is_noon_or_midnight(): void
    {
        $this->speak('de');
        $at = fn (string $now) => TimerWords::clock(SpokenAnswers::norm('viertel vor eins'), 'UTC', Carbon::parse("2027-01-20 $now", 'UTC'))?->format('H:i');
        $this->assertSame('12:45', $at('08:00:00'));
        $this->assertSame('00:45', $at('20:00:00'));
    }

    /** @return array<string, array{0: string, 1: array<string, ?int>}> */
    public static function lengths(): array
    {
        return [
            'Chinese' => ['zh-Hans', ['五分钟' => 300, '5分钟' => 300, '５ 分钟' => 300, '三十五秒' => 35, '两个小时' => 7200, '半小时' => 1800, '两个半小时' => 9000, '一刻钟' => 900, '一小时二十分钟' => 4800, '红烧肉' => null]],
            'Japanese' => ['ja', ['五分' => 300, '10分' => 600, '二十五分' => 1500, '一時間半' => 5400, '一時間十分' => 4200, '30秒' => 30, 'カレー' => null]],
            'Hindi' => ['hi', ['पाँच मिनट' => 300, 'पांच मिनट' => 300, '५ मिनट' => 300, 'डेढ़ घंटा' => 5400, 'साढ़े तीन घंटे' => 12600, 'आधा घंटा' => 1800, 'एक घंटा और दस मिनट' => 4200, 'चावल' => null]],
            'Arabic' => ['ar', ['خمس دقائق' => 300, '٥ دقائق' => 300, 'نصف ساعة' => 1800, 'ساعة ونصف' => 5400, 'دقيقتان' => 120, 'خمسة وعشرون دقيقة' => 1500, 'أرز' => null]],
            'German' => ['de', ['fünf minuten' => 300, 'fünfundzwanzig minuten' => 1500, 'anderthalb stunden' => 5400, 'dreieinhalb stunden' => 12600, 'eine halbe stunde' => 1800, 'eine stunde und zehn minuten' => 4200, 'nudeln' => null]],
            'Bengali' => ['bn', ['৫ মিনিট' => 300, 'দশ মিনিট' => 600]],
            'Russian' => ['ru', ['полчаса' => 1800, 'полтора часа' => 5400, 'двадцать пять минут' => 1500]],
            'Swahili' => ['sw', ['dakika tano' => 300, 'saa mbili' => 7200]],
            'Persian' => ['fa', ['۵ دقیقه' => 300, 'نیم ساعت' => 1800, 'نیم‌ساعت' => 1800]],
            'Korean' => ['ko', ['30분' => 1800, '오분' => null, '오 분' => 300]],
            'Thai' => ['th', ['ห้านาที' => 300, '๕ นาที' => 300, 'ครึ่งชั่วโมง' => 1800]],
            'Urdu' => ['ur', ['پانچ منٹ' => 300, '۵ منٹ' => 300, 'آدھا گھنٹہ' => 1800, 'ڈیڑھ گھنٹہ' => 5400, 'ساڑھے تین گھنٹے' => 12600, 'ایک گھنٹہ اور دس منٹ' => 4200, 'چاول' => null]],
            'Marathi' => ['mr', ['पाच मिनिटे' => 300, '५ मिनिटे' => 300, 'अर्धा तास' => 1800, 'साडेतीन तास' => 12600, 'साडे तीन तास' => 12600]],
            'Vietnamese' => ['vi', ['năm phút' => 300, 'hai mươi lăm phút' => 1500, 'nửa tiếng' => 1800, 'hai tiếng rưỡi' => 9000, 'một giờ mười phút' => 4200]],
            'Turkish' => ['tr', ['beş dakika' => 300, 'yirmi beş dakika' => 1500, 'yarım saat' => 1800, 'iki buçuk saat' => 9000, 'bir saat on dakika' => 4200]],
            'Tamil' => ['ta', ['ஐந்து நிமிடங்கள்' => 300, 'அரை மணி நேரம்' => 1800, 'ஒரு மணிநேரம் பத்து நிமிடம்' => 4200]],
            'Telugu' => ['te', ['ఐదు నిమిషాలు' => 300, 'అరగంట' => 1800, 'గంటన్నర' => 5400, 'రెండున్నర గంటలు' => 9000]],
            'Filipino' => ['fil', ['limang minuto' => 300, 'kalahating oras' => 1800, 'dalawang oras' => 7200]],
        ];
    }

    #[DataProvider('lengths')]
    public function test_a_length_of_time_is_read_from_the_words_of_the_language(string $locale, array $table): void
    {
        $this->speak($locale);
        $this->reads($table, fn (string $s) => TimerWords::duration(SpokenAnswers::norm($s)), $locale);
    }

    public function test_the_digits_and_the_letters_of_every_script_have_one_form(): void
    {
        $this->reads([
            '٣٫٥' => '3 5', '۱۲' => '12', '१२' => '12', '৪৫' => '45', '１２' => '12', '๙' => '9',
            'كِتَاب' => 'كتاب', "می\u{200C}خواهم" => 'می خواهم', "क्\u{200D}ष" => 'क्ष', "\u{202B}غرفة\u{202C}" => 'غرفة', 'ｶﾀｶﾅ' => 'カタカナ', "u\u{0308}ber" => 'über', 'İSTANBUL' => 'istanbul',
            // What the languages in use already give stays as it is.
            'Don’t stop!' => 'dont stop', "l'agenda" => 'l agenda', 'la 2ª opción' => 'la 2ª opción', 'Müller-Straße' => 'müller straße',
        ], fn (string $s) => SpokenLexicon::plain($s), 'plain');
        $this->assertSame(SpokenScript::fold('الثانيه'), SpokenScript::fold('الثانية'));
        $this->assertSame(SpokenScript::fold('सड़क'), SpokenScript::fold('सडक'));
        // Vietnamese: the tone sign of two vowels stands on the one or on the other.
        $this->assertSame(SpokenScript::fold('hủy'), SpokenScript::fold('huỷ'));
        $this->assertMatchesRegularExpression('/^'.SpokenScript::spelling('xóa hoàn toàn').'$/u', 'xoá hoàn toàn');
        $this->assertDoesNotMatchRegularExpression('/^'.SpokenScript::spelling('xóa').'$/u', 'xoa');
        $this->assertSame('打开tv', SpokenScript::tight('打开 tv'));
        $this->assertSame([['turn on', ''], ['turn', 'on']], SpokenScript::cuts('turn on'));
        $this->assertSame(['红色', '色的'], SpokenScript::pieces('红色的'));
        $this->assertTrue(SpokenScript::holds('山田太郎', '太郎'));
        $this->assertFalse(SpokenScript::holds('dinner', 'in'));
        $this->assertSame(['put the photo', '打开'], [SpokenScript::drop('put the river club photo', 'river club'), SpokenScript::drop('打开河社', '河社')]);
        $this->assertSame(['dinner', '河社'], [SpokenScript::drop('dinner', 'in'), SpokenScript::after('请打开河社', '打开')]);
        $this->assertSame(['old photo', null], [SpokenScript::after('find my old photo', 'find my'), SpokenScript::after('dinner', 'in')]);
    }

    public function test_numbers_of_tens_and_ones_are_put_together_in_the_order_of_the_language(): void
    {
        foreach (['zh-Hans' => ['三十五' => 35, '一百' => 100, '35' => null], 'ja' => ['四十二' => 42], 'de' => ['fünfunddreißig' => 35, 'fünfunddreissig' => 35, 'einundzwanzig' => 21],
            'ar' => ['خمسة وعشرون' => 25, 'خمسه وعشرون' => 25], 'hi' => ['पैंतीस' => 35], 'en' => ['forty two' => 42]] as $locale => $table) {
            $this->speak($locale);
            $this->reads($table, fn (string $s) => CommandWords::current()->number('command_numbers', $s), $locale);
        }
        // No order is given: nothing is put together.
        $this->speak('hi');
        $this->assertNull(CommandWords::current()->number('command_numbers', 'तीस पाँच'));
    }

    public function test_an_answer_in_a_guide_is_read(): void
    {
        $this->speak('zh-Hans');
        $lex = SpokenLexicon::current();
        $this->assertTrue($lex->is('yes', SpokenAnswers::norm('好的。')), 'a yes that begins with a polite word stays whole');
        $this->assertSame('next', $lex->control(SpokenAnswers::norm('请下一步吧')));
        $this->reads(['第二个' => 2, '我选第三个' => 3, '第2个' => 2, '十二' => 12, '选项一' => 1, '蓝色' => null], fn (string $s) => SpokenAnswers::number(SpokenAnswers::norm($s)), 'zh-Hans');
        $this->assertSame([1], array_values(SpokenAnswers::names('山田', ['李明', '山田太郎'])['order'] ?? []));
        $this->reads(['٣٫٥' => 3.5, '１２' => 12.0], fn (string $s) => ($n = SpokenAnswers::amount($s)) === null ? null : (float) $n, 'digits of an amount');

        $this->speak('ja');
        $lex = SpokenLexicon::current();
        $this->assertSame('next', $lex->control(SpokenAnswers::norm('次お願いします')));
        $this->reads(['2番目' => 2, '二番目' => 2, '三つ目' => 3], fn (string $s) => SpokenAnswers::number(SpokenAnswers::norm($s)), 'ja');

        $this->speak('ar');
        $this->reads(['الثانيه' => 2, 'رقم ٣' => 3, 'الخيار الثالث' => 3], fn (string $s) => SpokenAnswers::number(SpokenAnswers::norm($s)), 'ar');
        $this->assertTrue(SpokenLexicon::current()->is('yes', SpokenAnswers::norm('اجل')));
        $this->speak('hi');
        $this->assertTrue(SpokenLexicon::current()->is('yes', SpokenAnswers::norm('हां')), 'the two signs of a nasal vowel are one word');
        $this->reads(['नंबर २' => 2, 'दूसरा वाला' => 2], fn (string $s) => SpokenAnswers::number(SpokenAnswers::norm($s)), 'hi');
        $this->speak('de');
        $this->reads(['die zweite' => 2, 'Nummer drei bitte' => 3, 'ich nehme die erste' => 1], fn (string $s) => SpokenAnswers::number(SpokenAnswers::norm($s)), 'de');
        $this->speak('ru');
        $this->assertTrue(SpokenLexicon::current()->is('yes', SpokenAnswers::norm('Все верно')));
        $this->speak('th');
        $this->assertSame('next', SpokenLexicon::current()->control(SpokenAnswers::norm('ต่อไปครับ')));
    }

    public function test_a_command_finds_its_name_with_no_space_and_in_another_order(): void
    {
        foreach (['zh-Hans' => ['打开厨房灯' => '厨房灯', '把厨房灯打开' => '厨房灯', '打开 TV' => 'tv', '打开tv' => 'tv', '关掉厨房灯' => null],
            'ja' => ['台所の電気をつけて' => '台所の電気', 'テレビ を オンにして' => 'テレビ'], 'de' => ['Schalte das Licht in der Küche ein' => 'licht in der küche'],
            'hi' => ['रसोई की बत्ती चालू करो' => 'रसोई की बत्ती'], 'ar' => ['شغّل ضوء المطبخ' => 'ضوء المطبخ'], 'fa' => ['چراغ آشپزخانه را روشن کن' => 'چراغ آشپزخانه'],
            'ko' => ['거실 불 켜 줘' => '거실 불'], 'th' => ['เปิดไฟห้องครัว' => 'ไฟห้องครัว'],
            'ur' => ['کچن کی بتی چلاؤ' => 'کچن کی بتی'], 'vi' => ['Bật đèn bếp lên' => 'đèn bếp', 'mở TV' => 'tv'], 'tr' => ['mutfak ışığını AÇ' => 'mutfak ışığını']] as $locale => $table) {
            $this->speak($locale);
            $this->reads($table, fn (string $s) => CommandWords::current()->name('thing_on', CommandWords::norm($s)), $locale);
        }
        $this->speak('vi');
        $this->reads(['khoá cửa' => 'cửa', 'khóa cửa' => 'cửa'], fn (string $s) => CommandWords::current()->name('thing_off', CommandWords::norm($s)), 'the tone sign of two vowels');
        $this->assertTrue(CommandWords::current()->owns('thing_off'));
        $this->speak('zh-Hans');
        $this->assertTrue(PhraseOrder::startsCommand('请打开灯', ['打开']));
        $this->assertSame(['name' => '安娜', 'text' => '我晚点到'], CommandWords::current()->whole('personal_message_whole', '给安娜发消息说我晚点到。'));
        $this->speak('ja');
        $this->assertSame(['name' => 'アンナ', 'text' => '遅れます'], CommandWords::current()->whole('personal_message_whole', 'アンナに遅れますとメッセージを送って'));
        $this->assertSame(['text' => '了解です'], CommandWords::current()->whole('mail_reply_whole', '了解ですと返信して。'));
        $this->speak('hi');
        $this->assertSame(['name' => 'अन्ना', 'text' => 'मैं देर से आऊँगा'], CommandWords::current()->whole('personal_message_whole', 'अन्ना को संदेश भेजो कि मैं देर से आऊँगा'));
        $this->speak('en');
        $this->assertNull(CommandWords::current()->whole('personal_message_whole', 'send a message to Ann saying hello'), 'English keeps its usual reading');
    }

    public function test_a_secret_is_not_kept_in_a_language_with_no_space(): void
    {
        foreach (['zh-Hans' => ['密码是secret99', '我的密码是 secret99', '密码secret99', '密码：secret99'], 'ja' => ['パスワードはsecret99です'], 'th' => ['รหัสผ่านคือsecret99'],
            'ar' => ['كلمة المرور هي secret99'], 'hi' => ['पासवर्ड secret99'], 'de' => ['mein Passwort lautet secret99'], 'ur' => ['میرا پاس ورڈ secret99 ہے'], 'vi' => ['mật khẩu là secret99']] as $locale => $said) {
            $this->speak($locale);
            foreach ($said as $s) {
                $this->assertStringNotContainsString('secret99', TurnRedactor::text($s), "$locale: $s");
                $this->assertStringContainsString(TurnRedactor::MARK, TurnRedactor::text($s), "$locale: $s");
            }
        }
    }

    public function test_dictated_words_end_and_take_their_marks_with_no_space(): void
    {
        $this->speak('zh-Hans');
        $this->assertSame(['买牛奶', true], ModeVoice::splitEnd('买牛奶。停止听写。', ['停止听写']));
        $this->assertSame(['买牛奶', false], ModeVoice::splitEnd('买牛奶', ['停止听写']));
        $this->assertSame('你好, 世界?', ModeVoice::marks('你好逗号世界问号'));
        $this->assertSame('打弁电视', ModeVoice::snap('打弁电视', ['打开电视']), 'another letter is another word');
        $this->speak('ja');
        $this->assertSame(['牛乳を買う', true], ModeVoice::splitEnd('牛乳を買う、書き取り終わり', ['書き取り終わり']));
        $this->speak('de');
        $this->assertSame(['Milch kaufen', true], ModeVoice::splitEnd('Milch kaufen. Diktat beenden.', ['diktat beenden']));
    }

    public function test_the_times_of_a_post_the_parts_of_a_film_and_a_language_are_read(): void
    {
        Carbon::setTestNow('2027-01-20 08:00:00');
        try {
            $at = fn (string $s) => PublishTools::readTime($s, 'UTC')?->format('Y-m-d H:i');
            $this->speak('zh-Hans');
            $this->reads(['明天下午3点' => '2027-01-21 15:00', '明天早上九点半' => '2027-01-21 09:30', '3月5日上午9点' => '2027-03-05 09:00'], $at, 'zh-Hans');
            $this->reads(['前三十五秒' => [0.0, 35.0], '最后一分钟' => [540.0, 600.0], '从1:00到1:30' => [60.0, 90.0]], fn (string $s) => ContentTools::range($s, 600.0), 'range');
            $this->assertSame('de', ContentTools::languageIn('翻译成德语')['code'] ?? null);
            $this->speak('ja');
            $this->reads(['明日の午後3時' => '2027-01-21 15:00'], $at, 'ja');
            $this->speak('de');
            $this->reads(['morgen um halb acht' => '2027-01-21 07:30', 'am 5. märz um 9 uhr' => '2027-03-05 09:00'], $at, 'de');
            $this->speak('hi');
            $this->reads(['कल सुबह ९ बजे' => '2027-01-21 09:00'], $at, 'hi');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_names_are_found_where_no_space_stands(): void
    {
        $this->speak('zh-Hans');
        $people = [['id' => 'a', 'name' => '李明'], ['id' => 'b', 'name' => '王芳'], ['id' => 'c', 'name' => 'Ann Lee']];
        $this->assertSame(['b', 'c', 'a'], BallotTools::inOrder('先王芳，然后Ann Lee，再李明', $people));
        $this->assertSame([PersonalRoomVoice::BOX], PersonalRoomVoice::choice('除了抖音全部', [['key' => 'a', 'name' => '抖音', 'service' => '抖音']]));
        $this->assertSame(['a'], PersonalRoomVoice::choice('在抖音上直播', [['key' => 'a', 'name' => '抖音', 'service' => '抖音']]));
        $this->assertSame(['value' => 90.0, 'unit' => '%'], WatchWords::number('百分之九十'));
        $this->assertSame(['value' => 80.0, 'unit' => 'ms'], WatchWords::number('80毫秒'));
        $this->assertSame(['value' => 2.5, 'unit' => 's'], WatchWords::number('二点五秒'));
        $this->assertSame(['value' => -5.0, 'unit' => 'degrees'], WatchWords::number('零下五度'));
        // The vowel signs of Hindi are a part of the word.
        $this->assertSame(['मेरी', 'सूची'], MusicLibrary::words('मेरी सूची'));
    }

    public function test_a_device_and_a_measure_are_found_where_no_space_stands(): void
    {
        $call = fn (string $method, mixed ...$args) => (new \ReflectionMethod(NetworkTools::class, $method))->invoke(null, ...$args);
        $this->speak('zh-Hans');
        $this->assertSame(['客厅', '电视'], $call('tokens', '我的客厅的电视'));
        $this->assertSame(['nas', '硬盘'], $call('tokens', '我的NAS的硬盘问题'));
        $this->assertSame(['nas2'], $call('tokens', 'NAS２'));
        $this->assertSame(['硬盘', 'nas'], $call('nameWords', '硬盘的NAS'));
        $this->assertTrue($call('covers', NetworkTools::normal('NAS 硬盘空间不足'), $call('tokens', '我的NAS的硬盘问题')));
        $this->assertFalse($call('covers', NetworkTools::normal('网关 硬盘空间不足'), $call('tokens', '我的NAS的硬盘问题')));
        // Words with spaces are read as before.
        $this->speak('en');
        $this->assertSame(['living', 'room', 'tv'], $call('tokens', 'the living room TV'));
        $this->assertSame(['bits', 'received'], $call('nameWords', 'the bits received'));
    }

    public function test_the_room_loop_knows_the_same_scripts_with_no_spaces(): void
    {
        preg_match('/^UNSPACED = \((.+?)\)$/ms', (string) file_get_contents(base_path('voice-assistant/statecraft_voice/script.py')), $m);
        preg_match_all('/\\\\[uU]([0-9A-Fa-f]{8}|[0-9A-Fa-f]{4})(?:-\\\\[uU]([0-9A-Fa-f]{8}|[0-9A-Fa-f]{4}))?/', $m[1] ?? '', $rows, PREG_SET_ORDER);
        $this->assertNotEmpty($rows);
        $ranges = array_map(fn (array $r) => [hexdec($r[1]), hexdec($r[2] ?? $r[1])], $rows);
        $differ = [];
        for ($c = 0x80; $c <= 0x323AF; $c++) {
            $ch = ($c >= 0xD800 && $c <= 0xDFFF) ? '' : mb_chr($c, 'UTF-8');
            if ($ch === '' || preg_match('/^\pL$/u', $ch) !== 1) {
                continue;
            }
            $loop = array_filter($ranges, fn (array $r) => $c >= $r[0] && $c <= $r[1]) !== [];
            if ($loop !== (preg_match('/^['.SpokenLexicon::NO_SPACE.']$/u', $ch) === 1)) {
                $differ[] = sprintf('%04X', $c);
            }
        }
        // Letters of the wide forms are read as usual letters before this, and rare old forms are left out of the loop.
        $this->assertSame([], array_values(array_filter($differ, fn (string $x) => hexdec($x) < 0xF900 && ! in_array($x[0].$x[1], ['A9', 'AA'], true))));
    }

    public function test_the_room_loop_is_served_the_small_words_and_the_parts_of_a_day(): void
    {
        $zh = SpokenLexicon::for('zh-Hans', app(SpokenWords::class))->served();
        $this->assertArrayHasKey('lead_joined', $zh);
        $this->assertMatchesRegularExpression('/'.$zh['carry'].'/u', '我想要买牛奶和');
        $this->assertDoesNotMatchRegularExpression('/'.$zh['carry'].'/u', '我想要买牛奶');
        // The part of the day stands before the hour in Hindi, and there are more than two parts.
        $hi = SpokenLexicon::for('hi', app(SpokenWords::class))->served();
        $this->assertCount(24, $hi['clock']['halves']);
        $this->assertTrue($hi['clock']['half_first']);
        foreach (['es', 'fr', 'it', 'pt'] as $locale) {
            $served = SpokenLexicon::for($locale, new SpokenWords(resource_path('js/i18n/locales')))->served();
            $this->assertArrayNotHasKey('lead_joined', $served);
            $this->assertArrayNotHasKey('halves', $served['clock']);
        }
        // What the voice loop reads in its own tests is what the node serves for the sample words.
        $file = base_path('voice-assistant/tests/fixtures/spoken_words_samples.json');
        $now = [];
        foreach (['zh-Hans', 'ja', 'hi', 'ar', 'de'] as $locale) {
            $now[$locale] = SpokenLexicon::for($locale, app(SpokenWords::class))->served();
        }
        if (getenv('WRITE_SPOKEN_SAMPLES')) {
            file_put_contents($file, json_encode($now, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n");
        }
        $this->assertEquals(json_decode((string) file_get_contents($file), true), $now, 'write it with WRITE_SPOKEN_SAMPLES=1');
    }
}
