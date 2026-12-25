<?php

namespace Tests\Feature;

use App\Services\OutsideArchive\ArchiveReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * W-1114: the reader of each export file. Each test makes a small made-up export in the form of one
 * platform, brings it in, looks at the posts, and brings it in a second time: nothing is written twice.
 */
class OutsideArchiveReadersTest extends TestCase
{
    use OutsideArchiveFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootArchive();
    }

    protected function tearDown(): void
    {
        $this->clearArchive();
        parent::tearDown();
    }

    /** Reads the same file again: every post is known, and the tables do not grow. */
    private function assertSecondRunWritesNothing($user, string $path, int $posts, array $choices = []): void
    {
        $count = fn () => [DB::table('outside_archive_posts')->count(), DB::table('outside_archive_media')->count(), DB::table('import_items')->count()];
        $before = $count();
        $again = $this->bring($user, $path, $choices);
        $this->assertSame(['done', 0, $posts, 0], [$again['state'], $again['counts']['new'], $again['counts']['known'], $again['counts']['files_new']]);
        $this->assertSame($before, $count());
        Http::assertNothingSent();
    }

    public function test_facebook(): void
    {
        $ann = $this->person('ann');
        $base = 'your_facebook_activity/';
        $post = fn (int $at, string $text, array $more = []) => ['timestamp' => $at, 'title' => 'Ann shared something with Bo.', 'data' => [['post' => $text]]] + $more;
        $path = $this->zip([
            'personal_information/profile_information/profile_information.json' => ['profile_v2' => ['name' => ['full_name' => 'Ann Example']]],
            // Meta writes the bytes of "Café" as single characters.
            $base.'posts/your_posts__check_ins__photos_and_videos_1.json' => [
                $post(1551687300, "Caf\u{00C3}\u{00A9} by the lake", ['attachments' => [['data' => [['media' => ['uri' => $base.'posts/media/album_1/pic_1.jpg', 'creation_timestamp' => 1551687200, 'description' => 'The lake']]]]]]),
                $post(1577836800, 'Read this', ['attachments' => [['data' => [['external_context' => ['url' => 'https://example.org/page']]]]]]),
                ['timestamp' => 1577836900, 'title' => 'Ann updated her profile.'],
            ],
            $base.'posts/your_uncategorized_photos.json' => ['other_photos_v2' => [
                ['uri' => $base.'posts/media/album_1/pic_1.jpg', 'creation_timestamp' => 1551687200], // the picture of the first post
                ['uri' => $base.'posts/media/loose/pic_2.jpg', 'creation_timestamp' => 1600000000, 'description' => 'Alone'],
            ]],
            $base.'posts/media/album_1/pic_1.jpg' => 'jpeg-one',
            $base.'posts/media/loose/pic_2.jpg' => 'jpeg-two',
            $base.'comments_and_reactions/comments.json' => ['comments_v2' => [['timestamp' => 1610000000, 'title' => "Ann commented on Bo's post.", 'data' => [['comment' => ['timestamp' => 1610000000, 'comment' => 'Well said', 'author' => 'Ann Example']]]]]],
            $base."posts/other_people's_posts_to_your_timeline.json" => ['wall_posts_sent_to_you' => ['activity_log_data' => [$post(1500000000, 'Happy birthday Ann')]]],
            $base.'messages/inbox/bo_123/message_1.json' => ['participants' => [['name' => 'Bo'], ['name' => 'Ann Example']], 'messages' => [
                ['sender_name' => 'Bo', 'timestamp_ms' => 1620000000000, 'content' => 'A secret of Bo'],
                ['sender_name' => 'Ann Example', 'timestamp_ms' => 1620000001000, 'content' => 'A secret of Ann'],
            ], 'title' => 'Bo'],
        ]);

        $run = $this->bring($ann, $path);
        $this->assertSame(['done', 'facebook', 4, 1, 1, 1, 2, 0], [$run['state'], $run['platform'], $run['counts']['new'], $run['counts']['known'], $run['counts']['empty'], $run['counts']['message_files'], $run['counts']['files_new'], $run['counts']['files_missing']]);
        $this->assertSame([
            ['answer', 'Well said', '2021-01-07T06:13:20+00:00', []],
            ['post', 'Alone', '2020-09-13T12:26:40+00:00', ['pic_2.jpg']],
            ['post', 'Read this', '2020-01-01T00:00:00+00:00', []],
            ['post', 'Café by the lake', '2019-03-04T08:15:00+00:00', ['pic_1.jpg']],
        ], $this->rows($ann));
        $this->assertSame('https://example.org/page', DB::table('outside_archive_posts')->where('body', 'Read this')->value('shared_link'));
        // Without an order nothing of another person and no private message is in the tables, and no name of another person.
        foreach (DB::table('outside_archive_posts')->get() as $row) {
            $this->assertStringNotContainsString('Bo', json_encode($row));
            $this->assertStringNotContainsString('birthday', json_encode($row));
        }
        $this->assertSecondRunWritesNothing($ann, $path, 5);

        // The same export with the owner's order: own messages first, then also what other people wrote.
        $this->assertSame([1, 1], [($r = $this->bring($ann, $path, ['messages' => true]))['counts']['new'], $r['counts']['others_left']]);
        $this->assertSame([['message', 'A secret of Ann']], array_map(fn ($r) => array_slice($r, 0, 2), $this->rows($ann, 'kind=message')));
        $this->assertSame(2, $this->bring($ann, $path, ['messages' => true, 'others' => true])['counts']['new']);
        $this->assertSame(['Bo'], DB::table('outside_archive_posts')->where('by_other', true)->whereNotNull('author')->pluck('author')->all());
    }

    public function test_instagram(): void
    {
        $ann = $this->person('ann');
        $path = $this->zip([
            'your_instagram_activity/media/posts_1.json' => [
                ['media' => [['uri' => 'media/posts/202001/one.jpg', 'creation_timestamp' => 1577836800, 'title' => "Tr\u{00C3}\u{00A8}s bien"]]],
                ['media' => [['uri' => 'media/posts/202002/two.jpg', 'creation_timestamp' => 1580515200, 'title' => ''], ['uri' => 'media/posts/202002/three.mp4', 'creation_timestamp' => 1580515200, 'title' => '']], 'title' => 'Two of them', 'creation_timestamp' => 1580515300],
            ],
            'your_instagram_activity/media/stories.json' => ['ig_stories' => [['uri' => 'media/stories/202003/four.jpg', 'creation_timestamp' => 1583020800, 'title' => '']]],
            'your_instagram_activity/media/reels.json' => ['ig_reels_media' => [['media' => [['uri' => 'media/reels/202004/five.mp4', 'creation_timestamp' => 1585699200, 'title' => 'A reel']]]]],
            'your_instagram_activity/messages/inbox/bo_1/message_1.json' => ['messages' => []],
            'media/posts/202001/one.jpg' => '1', 'media/posts/202002/two.jpg' => '22', 'media/posts/202002/three.mp4' => '333', 'media/stories/202003/four.jpg' => '4444',
        ]);
        $run = $this->bring($ann, $path);
        // The messages of Facebook and Instagram have one form. The posts say which platform it is.
        $this->assertSame(['done', 'instagram', 4, 4, 1], [$run['state'], $run['platform'], $run['counts']['new'], $run['counts']['files_new'], $run['counts']['files_missing']]);
        $this->assertSame([
            ['video', 'A reel', '2020-04-01T00:00:00+00:00', ['missing']],
            ['story', '', '2020-03-01T00:00:00+00:00', ['four.jpg']],
            ['post', 'Two of them', '2020-02-01T00:01:40+00:00', ['two.jpg', 'three.mp4']],
            ['post', 'Très bien', '2020-01-01T00:00:00+00:00', ['one.jpg']],
        ], $this->rows($ann));
        $this->assertSecondRunWritesNothing($ann, $path, 4);

        // The second part of the same export holds only the film. It goes to the post that waits for it.
        $second = $this->bring($ann, $this->zip(['media/reels/202004/five.mp4' => '55555'], 'part2.zip'), ['platform' => 'instagram']);
        $this->assertSame(['done', 0, 1, 0], [$second['state'], $second['counts']['new'], $second['counts']['files_new'], $second['counts']['files_missing']]);
        $this->assertSame(['five.mp4'], $this->rows($ann)[0][3]);
    }

    public function test_tiktok(): void
    {
        $ann = $this->person('ann');
        $path = $this->zip(['user_data_tiktok.json' => [
            'Activity' => ['Video Browsing History' => ['VideoList' => [['Date' => '2024-01-01 00:00:00', 'Link' => 'https://www.tiktokv.com/share/video/9/']]]],
            'Comment' => ['Comments' => ['CommentsList' => [['Date' => '2023-05-01 10:00:00', 'Comment' => 'Nice']]]],
            'Direct Messages' => ['Chat History' => ['ChatHistory' => ['Chat History with bo:' => [['Date' => '2023-06-01 10:00:00', 'From' => 'bo', 'Content' => 'From Bo'], ['Date' => '2023-06-01 10:01:00', 'From' => 'ann', 'Content' => 'From Ann']]]]],
            'Post' => ['Posts' => ['VideoList' => [
                ['Date' => '2023-04-01 08:30:00', 'Link' => 'https://files.example.org/a?signature=one', 'Likes' => '5', 'WhoCanView' => 'Friends', 'Title' => 'My "first" {video}'],
                ['Date' => 'no date', 'Link' => '', 'Title' => 'Lost'],
            ]]],
        ]]);
        $run = $this->bring($ann, $path);
        $this->assertSame(['done', 'tiktok', 2, 1], [$run['state'], $run['platform'], $run['counts']['new'], $run['counts']['refused']]);
        $this->assertCount(1, $run['problems']);
        // The export holds an address of the video, not the video: it is a link and nothing is fetched.
        $this->assertSame([['answer', 'Nice', '2023-05-01T10:00:00+00:00', []], ['video', 'My "first" {video}', '2023-04-01T08:30:00+00:00', ['link']]], $this->rows($ann));
        $this->assertSecondRunWritesNothing($ann, $path, 2);
        // Only the own message of a conversation comes in without the order for texts of other people.
        $this->bring($ann, $path, ['messages' => true]);
        $this->assertSame([['message', 'From Ann']], array_map(fn ($r) => array_slice($r, 0, 2), $this->rows($ann, 'kind=message')));
    }

    public function test_youtube(): void
    {
        $ann = $this->person('ann');
        $head = "Video ID,Approx Duration (ms),Video Audio Language,Video Category,Video Description (Original),Channel ID,Video Title (Original),Video Title (Original) Language,Privacy,Video State,Video Create Timestamp,Video Publish Timestamp\n";
        $long = 'A very long title that Google cuts off in the name of the file somewhere';
        $path = $this->zip([
            'Takeout/YouTube and YouTube Music/video metadata/videos.csv' => $head
                ."aaaaaaaaaaa,1000,en,Music,\"Line one\nline two\",UCx,\"What? A film: part 1\",en,Public,Processed,2020-01-01T00:00:00+00:00,2020-01-02T03:04:05+00:00\n"
                ."bbbbbbbbbbb,1000,en,Music,,UCx,Twins,en,Private,Processed,2020-02-01T00:00:00+00:00,\n"
                ."ccccccccccc,1000,en,Music,,UCx,{$long},en,Unlisted,Processed,2020-03-01T00:00:00+00:00,\n",
            'Takeout/YouTube and YouTube Music/videos/What_ A film_ part 1.mp4' => 'film-1',
            'Takeout/YouTube and YouTube Music/videos/Twins.mp4' => 'twin-1',
            'Takeout/YouTube and YouTube Music/videos/Twins(1).mp4' => 'twin-2',
            'Takeout/YouTube and YouTube Music/videos/A very long title that Google cuts off in the.mp4' => 'film-3',
            'Takeout/YouTube and YouTube Music/comments/comments.csv' => "Comment ID,Channel ID,Comment Create Timestamp,Price,Parent Comment ID,Post ID,Video ID,Comment Text\nUgx1,UCx,2021-01-01T00:00:00+00:00,0,,,zzz,\"{\"\"text\"\":\"\"Good \"\"},{\"\"text\"\":\"\"one\"\"}\"\n",
            'Takeout/YouTube and YouTube Music/history/watch-history.json' => [['title' => 'Watched something']],
        ]);
        $run = $this->bring($ann, $path);
        $this->assertSame(['done', 'youtube', 4, 2, 1], [$run['state'], $run['platform'], $run['counts']['new'], $run['counts']['files_new'], $run['counts']['files_missing']]);
        $this->assertSame([
            ['answer', 'Good one', '2021-01-01T00:00:00+00:00', []],
            ['video', '', '2020-03-01T00:00:00+00:00', ['A very long title that Google cuts off in the.mp4']],
            ['video', '', '2020-02-01T00:00:00+00:00', ['missing']], // two films could be meant, so none is taken
            ['video', "Line one\nline two", '2020-01-02T03:04:05+00:00', ['What_ A film_ part 1.mp4']],
        ], $this->rows($ann));
        $first = DB::table('outside_archive_posts')->where('outside_id', 'aaaaaaaaaaa')->first();
        $this->assertSame(['What? A film: part 1', 'Public', 'https://www.youtube.com/watch?v=aaaaaaaaaaa'], [$first->title, $first->outside_audience, $first->link]);
        $this->assertSecondRunWritesNothing($ann, $path, 4);
    }

    public function test_linkedin(): void
    {
        $ann = $this->person('ann');
        $path = $this->zip([
            'Profile.csv' => "First Name,Last Name\nAnn,Example\n",
            'Shares.csv' => "Date,ShareLink,ShareCommentary,SharedUrl,MediaUrl,Visibility\n"
                ."2022-03-01 09:00:00,https://www.linkedin.com/feed/update/urn%3Ali%3Ashare%3A6904000000000000001,\"First line\"\"\n\"\"second line\",https://example.org/job,https://media.example.org/p.png,MEMBER_NETWORK\n",
            'Comments.csv' => "Date,Link,Message\n2022-04-01 09:00:00,https://www.linkedin.com/feed/update/urn%3Ali%3Aactivity%3A1,Congratulations\n",
            'messages.csv' => "CONVERSATION ID,CONVERSATION TITLE,FROM,TO,DATE,SUBJECT,CONTENT\nc1,,Bo Example,Ann Example,2022-05-01 09:00:00 UTC,,From Bo\nc1,,Ann Example,Bo Example,2022-05-01 09:01:00 UTC,,From Ann\n",
        ]);
        $run = $this->bring($ann, $path);
        $this->assertSame(['done', 'linkedin', 2, 1], [$run['state'], $run['platform'], $run['counts']['new'], $run['counts']['message_files']]);
        $this->assertSame([['answer', 'Congratulations', '2022-04-01T09:00:00+00:00', []], ['post', "First line\nsecond line", '2022-03-01T09:00:00+00:00', ['link']]], $this->rows($ann));
        $this->assertSame('6904000000000000001', DB::table('outside_archive_posts')->where('kind', 'post')->value('outside_id'));
        $this->assertSecondRunWritesNothing($ann, $path, 2);
        $run = $this->bring($ann, $path, ['messages' => true]);
        $this->assertSame([1, 1], [$run['counts']['new'], $run['counts']['others_left']]);
        $this->assertSame('From Ann', DB::table('outside_archive_posts')->where('kind', 'message')->value('body'));
    }

    public function test_x(): void
    {
        $ann = $this->person('ann');
        $tweet = fn (string $id, string $at, string $text, array $more = []) => ['tweet' => ['id_str' => $id, 'created_at' => $at, 'full_text' => $text] + $more];
        $photo = ['url' => 'https://t.co/pic', 'media_url_https' => 'https://pbs.example.org/media/AbC-1.jpg', 'type' => 'photo'];
        $video = ['url' => 'https://t.co/vid', 'media_url_https' => 'https://pbs.example.org/thumb.jpg', 'type' => 'video', 'video_info' => ['variants' => [
            ['content_type' => 'application/x-mpegURL', 'url' => 'https://video.example.org/x.m3u8'], ['bitrate' => '256000', 'content_type' => 'video/mp4', 'url' => 'https://video.example.org/low.mp4?tag=1'],
            ['bitrate' => '2176000', 'content_type' => 'video/mp4', 'url' => 'https://video.example.org/high.mp4?tag=1']]]];
        $path = $this->zip([
            'data/account.js' => 'window.YTD.account.part0 = '.json_encode([['account' => ['accountId' => '77', 'username' => 'ann']]]),
            'data/tweets.js' => 'window.YTD.tweets.part0 = '.json_encode([
                $tweet('101', 'Wed Oct 10 20:19:24 +0000 2018', 'Salt &amp; pepper https://t.co/link https://t.co/pic', ['entities' => ['urls' => [['url' => 'https://t.co/link', 'expanded_url' => 'https://example.org/salt']]], 'extended_entities' => ['media' => [$photo]]]),
                $tweet('102', 'Thu Oct 11 20:19:24 +0000 2018', 'RT @bo: words of Bo'),
                $tweet('103', 'Fri Oct 12 20:19:24 +0000 2018', '@bo I agree', ['in_reply_to_status_id_str' => '9']),
                $tweet('104', 'Sat Oct 13 20:19:24 +0000 2018', 'This is the start of a long post that X cuts off… https://t.co/vid', ['extended_entities' => ['media' => [$video]]]),
            ]),
            'data/note-tweet.js' => 'window.YTD.note_tweet.part0 = '.json_encode([['noteTweet' => ['noteTweetId' => '1', 'createdAt' => '2018-10-13T20:19:24.000Z', 'core' => ['text' => 'This is the start of a long post that X cuts off, and here is the rest.']]]]),
            'data/direct-messages.js' => 'window.YTD.direct_messages.part0 = '.json_encode([['dmConversation' => ['conversationId' => '77-88', 'messages' => [
                ['messageCreate' => ['id' => 'm1', 'senderId' => '88', 'text' => 'From Bo', 'createdAt' => '2019-01-01T00:00:00.000Z']], ['messageCreate' => ['id' => 'm2', 'senderId' => '77', 'text' => 'From Ann', 'createdAt' => '2019-01-01T00:01:00.000Z']]]]]]),
            'data/tweets_media/101-AbC-1.jpg' => 'jpeg', 'data/tweets_media/104-high.mp4' => 'film',
        ]);
        $run = $this->bring($ann, $path);
        $this->assertSame(['done', 'x', 3, 1, 2], [$run['state'], $run['platform'], $run['counts']['new'], $run['counts']['others_left'], $run['counts']['files_new']]);
        $this->assertSame([
            ['post', 'This is the start of a long post that X cuts off, and here is the rest.', '2018-10-13T20:19:24+00:00', ['104-high.mp4']],
            ['answer', '@bo I agree', '2018-10-12T20:19:24+00:00', []],
            ['post', 'Salt & pepper https://example.org/salt', '2018-10-10T20:19:24+00:00', ['101-AbC-1.jpg']],
        ], $this->rows($ann));
        $this->assertSecondRunWritesNothing($ann, $path, 3);
        $this->bring($ann, $path, ['messages' => true]);
        $this->assertSame(['From Ann'], DB::table('outside_archive_posts')->where('kind', 'message')->pluck('body')->all());
        $this->bring($ann, $path, ['others' => true]);
        $this->assertSame(['bo'], DB::table('outside_archive_posts')->where('by_other', true)->pluck('author')->all());
    }

    public function test_discord(): void
    {
        $ann = $this->person('ann');
        $server = ['id' => '100001', 'type' => 'GUILD_TEXT', 'name' => 'general', 'guild' => ['id' => '5', 'name' => 'Garden']];
        $path = $this->zip([
            'package/messages/index.json' => ['100001' => 'general in Garden'],
            'package/messages/c100001/channel.json' => $server,
            'package/messages/c100001/messages.json' => [['ID' => 1001, 'Timestamp' => '2021-02-03 04:05:06', 'Contents' => 'Hello garden', 'Attachments' => 'https://cdn.example.org/a.png https://cdn.example.org/b.png']],
            'package/messages/c100002/channel.json' => ['id' => '100002', 'type' => 'GUILD_TEXT', 'name' => 'old', 'guild' => ['id' => '5', 'name' => 'Garden']],
            'package/messages/c100002/messages.csv' => "ID,Timestamp,Contents,Attachments\n1002,2020-02-03 04:05:06.123000+00:00,\"Older, form\",\n",
            'package/messages/c100003/channel.json' => ['id' => '100003', 'type' => 'DM', 'recipients' => ['1', '2']],
            'package/messages/c100003/messages.json' => [['ID' => 1003, 'Timestamp' => '2021-03-03 04:05:06', 'Contents' => 'A private word', 'Attachments' => '']],
        ]);
        $run = $this->bring($ann, $path);
        $this->assertSame(['done', 'discord', 2, 1], [$run['state'], $run['platform'], $run['counts']['new'], $run['counts']['message_files']]);
        $this->assertSame([['post', 'Hello garden', '2021-02-03T04:05:06+00:00', ['link', 'link']], ['post', 'Older, form', '2020-02-03T04:05:06+00:00', []]], $this->rows($ann));
        $this->assertSame('Garden / general', DB::table('outside_archive_posts')->where('outside_id', '1001')->value('place'));
        $this->assertSecondRunWritesNothing($ann, $path, 2);
        $this->assertSame(1, $this->bring($ann, $path, ['messages' => true])['counts']['new']);
        $this->assertSame(['message', 'A private word'], array_slice($this->rows($ann, 'kind=message')[0], 0, 2));
    }

    public function test_an_export_in_the_wrong_form_is_refused_with_the_reason(): void
    {
        $ann = $this->person('ann');
        $html = $this->bring($ann, $this->zip(['your_facebook_activity/posts/your_posts.html' => '<html></html>']));
        $this->assertSame('failed', $html['state']);
        $this->assertStringContainsString('JSON', $html['reason']);
        $none = $this->bring($ann, $this->zip(['notes/readme.txt' => 'hello'], 'other.zip'));
        $this->assertSame('failed', $none['state']);
        $this->assertStringContainsString('No posts were found', $none['reason']);
        $broken = $this->bring($ann, $this->zip(['data/tweets.js' => 'window.YTD.tweets.part0 = [{"tweet": {"id_str": "1"'], 'broken.zip'));
        $this->assertSame('failed', $broken['state']);
        $this->assertStringContainsString('damaged', $broken['reason']);
        $this->assertSame(0, DB::table('outside_archive_posts')->count());
        $this->assertSame(0, app(ArchiveReader::class)->due(1.0));
    }
}
