<?php

namespace App\Services\Assistant\Community;

/**
 * W-0599 - the six community read tools of the assistant, behind one door.
 *
 * AssistantTools calls answer() after the permission check gave a permit for the person.
 * Each tool only reads. It reads as the person: by the person's own id, or by the ids of
 * the places the person is a resident of, always with a limit. Each answer is short plain
 * text and ends with the address of the page that shows the same thing.
 */
final class CommunityReadTools
{
    public const ELECTIONS = 'community_elections';

    public const REPRESENTATIVES = 'community_representatives';

    public const BILLS = 'community_bills';

    public const MEETING = 'community_meeting';

    public const CASES = 'community_cases';

    public const BALANCE = 'community_balance';

    /** The ids of the six tools, as the tool catalog lists them. */
    public const IDS = [self::ELECTIONS, self::REPRESENTATIVES, self::BILLS, self::MEETING, self::CASES, self::BALANCE];

    /**
     * Runs one tool for one person.
     *
     * @param  array<string, mixed>  $args  community_bills takes "query", community_meeting takes "body"
     * @return array{text: string, data: array<string, mixed>}
     */
    public function answer(string $userId, string $toolId, array $args = []): array
    {
        return match ($toolId) {
            self::ELECTIONS => app(OpenElections::class)->answer($userId),
            self::REPRESENTATIVES => app(MyRepresentatives::class)->answer($userId),
            self::BILLS => app(BillStatus::class)->answer($userId, is_string($args['query'] ?? null) ? $args['query'] : ''),
            self::MEETING => app(MeetingAgenda::class)->answer($userId, is_string($args['body'] ?? null) ? $args['body'] : ''),
            self::CASES => app(MyCases::class)->answer($userId),
            self::BALANCE => app(MyBalance::class)->answer($userId),
            default => ['text' => __('That tool is not built yet.'), 'data' => []],
        };
    }

    /**
     * The arguments the phrase router passes: the words after the phrase name the bill or the body.
     *
     * @return array<string, string>
     */
    public static function words(string $toolId, string $rest): array
    {
        return match ($toolId) {
            self::BILLS => ['query' => $rest],
            self::MEETING => ['body' => $rest],
            default => [],
        };
    }
}
