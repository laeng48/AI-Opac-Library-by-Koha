<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\FeedbackController;
use App\Controllers\Api\MemberController;
use App\Repositories\BiblioRepository;
use App\Repositories\UserRepository;
use App\Services\AiClientService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class Phase3MemberFeedbackTest extends TestCase
{
    public function testInteractionEventsAndRatingsUpdatePopularityAvgRatingAndTriggerVectorUpdate(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(10, ['title' => 'AI for Libraries', 'popularity_score' => 1.0, 'avg_rating' => 0.0, 'rating_count' => 0]);

        $biblioRepo = new BiblioRepository($pdo);
        $aiStub = new class extends AiClientService {
            /** @var list<array<string, mixed>> */
            public array $vectorUpdates = [];

            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'test-key', 2);
            }

            public function updateUserVector(array $payload): array
            {
                $this->vectorUpdates[] = $payload;
                return ['ok' => true, 'status_code' => 200, 'data' => ['updated' => true], 'error' => null];
            }
        };

        $controller = new FeedbackController($biblioRepo, $aiStub);

        // 1. Invalid event_type -> 422
        $badEvent = $controller->recordInteraction(['body' => ['biblio_id' => 10, 'event_type' => 'invalid']]);
        $this->assertSame(422, $badEvent->getStatusCode());

        // 2. Guest dwell event -> 201, popularity increases, no user vector update
        $guestDwell = $controller->recordInteraction([
            'user' => null,
            'session_hash' => hash('sha256', 'guest-1'),
            'body' => ['biblio_id' => 10, 'event_type' => 'dwell', 'dwell_seconds' => 30],
        ]);
        $this->assertSame(201, $guestDwell->getStatusCode());
        $this->assertFalse($guestDwell->getPayload()['data']['vector_updated']);
        $this->assertCount(1, $pdo->interactions);
        $this->assertGreaterThanOrEqual(1.5, (float) $pdo->biblios[10]['popularity_score']);

        // 3. Member borrow_click -> 201 + online vector update fired
        $memberClick = $controller->recordInteraction([
            'user' => ['id' => 7, 'role' => 'member'],
            'session_hash' => hash('sha256', 'member-7'),
            'body' => ['biblio_id' => 10, 'event_type' => 'borrow_click', 'rank_position' => 2],
        ]);
        $this->assertSame(201, $memberClick->getStatusCode());
        $this->assertTrue($memberClick->getPayload()['data']['vector_updated']);
        $this->assertCount(1, $aiStub->vectorUpdates);

        // 4. Ratings validation & recalculation of avg_rating / rating_count
        $badRating = $controller->recordRating(['body' => ['feedback_target' => 'search_result', 'rating' => 6]]);
        $this->assertSame(422, $badRating->getStatusCode());

        $r1 = $controller->recordRating([
            'user' => ['id' => 7, 'role' => 'member'],
            'body' => ['feedback_target' => 'recommendation', 'rating' => 5, 'biblio_id' => 10, 'comment' => 'Great!'],
        ]);
        $this->assertSame(201, $r1->getStatusCode());
        $this->assertSame(5.0, (float) $r1->getPayload()['data']['avg_rating']);
        $this->assertSame(1, $r1->getPayload()['data']['rating_count']);
        $this->assertTrue($r1->getPayload()['data']['vector_updated']);

        $r2 = $controller->recordRating([
            'user' => null,
            'body' => ['feedback_target' => 'search_result', 'rating' => 3, 'biblio_id' => 10],
        ]);
        $this->assertSame(201, $r2->getStatusCode());
        $this->assertSame(4.0, (float) $r2->getPayload()['data']['avg_rating']);
        $this->assertSame(2, $r2->getPayload()['data']['rating_count']);
    }

    public function testMemberPortalHistoryPdpaInterestsBookmarksNotificationsAndRecommendations(): void
    {
        $pdo = new InMemoryOpacPdo();
        $userRepo = new UserRepository($pdo);
        $biblioRepo = new BiblioRepository($pdo);

        $member1 = $userRepo->upsertFromLdap([
            'ldap_uid' => 'm1',
            'username' => 'm1',
            'full_name' => 'Member One',
            'email' => 'm1@univ.ac.th',
            'faculty' => 'Engineering',
            'department' => 'CPE',
            'user_type' => 'student',
            'role' => 'member',
        ]);
        $member2 = $userRepo->upsertFromLdap([
            'ldap_uid' => 'm2',
            'username' => 'm2',
            'full_name' => 'Member Two',
            'email' => 'm2@univ.ac.th',
            'faculty' => 'Science',
            'department' => 'CS',
            'user_type' => 'student',
            'role' => 'member',
        ]);

        $pdo->seedBiblio(1, ['title' => 'Deep Learning Fundamentals', 'subjects' => '["AI","Deep Learning"]']);
        $pdo->seedBiblio(2, ['title' => 'Thai NLP Handbook', 'subjects' => '["Thai NLP"]']);

        // Seed search logs for member1 and member2
        $log1 = $biblioRepo->logSearch([
            'user_id' => (int) $member1['id'],
            'session_hash' => hash('sha256', 's1'),
            'query_text' => 'Deep Learning',
            'search_mode' => 'hybrid',
            'result_count' => 2,
        ]);
        $log2 = $biblioRepo->logSearch([
            'user_id' => (int) $member1['id'],
            'session_hash' => hash('sha256', 's1'),
            'query_text' => 'Thai NLP',
            'search_mode' => 'hybrid',
            'result_count' => 1,
        ]);
        $otherLog = $biblioRepo->logSearch([
            'user_id' => (int) $member2['id'],
            'session_hash' => hash('sha256', 's2'),
            'query_text' => 'Private Query',
            'search_mode' => 'hybrid',
            'result_count' => 1,
        ]);

        // Seed notifications for member1
        $n1 = $pdo->allocateNotificationId();
        $pdo->notifications[$n1] = [
            'id' => $n1,
            'user_id' => (int) $member1['id'],
            'biblio_id' => 1,
            'matched_keyword' => 'AI',
            'similarity_score' => 0.89,
            'title' => 'New arrival matching AI',
            'message' => 'Deep Learning Fundamentals is now available.',
            'is_read' => 0,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ];
        $n2 = $pdo->allocateNotificationId();
        $pdo->notifications[$n2] = [
            'id' => $n2,
            'user_id' => (int) $member1['id'],
            'biblio_id' => 2,
            'matched_keyword' => 'Thai NLP',
            'similarity_score' => 0.92,
            'title' => 'New arrival matching Thai NLP',
            'message' => 'Thai NLP Handbook is now available.',
            'is_read' => 0,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ];

        $aiClient = new class extends AiClientService {
            public bool $failRecs = false;
            /** @var list<array<string, mixed>> */
            public array $vectorPayloads = [];

            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'test-key', 2);
            }

            public function getRecommendations(array $payload): array
            {
                if ($this->failRecs) {
                    return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => 'Timeout'];
                }
                return [
                    'ok' => true,
                    'status_code' => 200,
                    'data' => [
                        'strategy' => 'personalized_ema',
                        'items' => [
                            ['biblio_id' => 2, 'score' => 0.94, 'reason' => 'Matches Thai NLP'],
                            ['biblio_id' => 1, 'score' => 0.88, 'reason' => 'Popular in Engineering'],
                        ],
                    ],
                    'error' => null,
                ];
            }

            public function updateUserVector(array $payload): array
            {
                $this->vectorPayloads[] = $payload;
                return ['ok' => true, 'status_code' => 200, 'data' => ['ok' => true], 'error' => null];
            }
        };

        $controller = new MemberController($userRepo, $biblioRepo, $aiClient);

        // 1. Recommendations (AI personalized + Cold-start fallback)
        $recRes = $controller->recommendations(['user' => $member1, 'query' => ['limit' => '10']]);
        $this->assertSame(200, $recRes->getStatusCode());
        $this->assertSame('personalized_ema', $recRes->getPayload()['data']['source']);
        $this->assertSame(2, $recRes->getPayload()['data']['items'][0]['id']);

        $aiClient->failRecs = true;
        $recFallback = $controller->recommendations(['user' => $member1, 'query' => ['limit' => '10']]);
        $this->assertSame(200, $recFallback->getStatusCode());
        $this->assertSame('cold_start_fallback', $recFallback->getPayload()['data']['source']);
        $this->assertCount(2, $recFallback->getPayload()['data']['items']);

        // 2. Interests CRUD + verify Python interest_keyword / event_type='interest' payload
        $addInt = $controller->addInterest(['user' => $member1, 'body' => ['keyword' => 'Thai NLP', 'notify_new_arrivals' => true]]);
        $this->assertSame(201, $addInt->getStatusCode());
        $this->assertSame('Thai NLP', $aiClient->vectorPayloads[0]['interest_keyword']);
        $this->assertSame('interest', $aiClient->vectorPayloads[0]['event_type']);
        $interestId = (int) $addInt->getPayload()['data']['item']['id'];
        $listInt = $controller->listInterests(['user' => $member1]);
        $this->assertCount(1, $listInt->getPayload()['data']['items']);
        $delInt = $controller->deleteInterest(['user' => $member1, 'params' => ['id' => (string) $interestId]]);
        $this->assertSame(200, $delInt->getStatusCode());

        // 3. Bookmarks CRUD + implicit event logging
        $addBm = $controller->addBookmark(['user' => $member1, 'body' => ['biblio_id' => 1, 'note' => 'For thesis']]);
        $this->assertSame(201, $addBm->getStatusCode());
        $listBm = $controller->listBookmarks(['user' => $member1, 'query' => []]);
        $this->assertCount(1, $listBm->getPayload()['data']['items']);
        $this->assertSame('For thesis', $listBm->getPayload()['data']['items'][0]['note']);
        $delBm = $controller->deleteBookmark(['user' => $member1, 'params' => ['biblio_id' => '1']]);
        $this->assertSame(200, $delBm->getStatusCode());

        // 4. Notifications list & mark read (single + mark_all)
        $notifs = $controller->listNotifications(['user' => $member1, 'query' => []]);
        $this->assertSame(2, $notifs->getPayload()['data']['unread_count']);
        $markOne = $controller->markNotificationsRead(['user' => $member1, 'body' => ['id' => $n1]]);
        $this->assertSame(1, $markOne->getPayload()['data']['unread_count']);
        $markAll = $controller->markNotificationsRead(['user' => $member1, 'body' => ['mark_all' => true]]);
        $this->assertSame(0, $markAll->getPayload()['data']['unread_count']);

        // 5. History DataTables listing + PDPA single/bulk delete scoped strictly to user_id
        $histRes = $controller->listHistory(['user' => $member1, 'query' => ['draw' => '3', 'start' => '0', 'length' => '10']]);
        $this->assertSame(3, $histRes->getPayload()['data']['draw']);
        $this->assertSame(2, $histRes->getPayload()['data']['recordsTotal']);

        // Cannot delete member2's history item!
        $crossDel = $controller->deleteHistoryItem(['user' => $member1, 'params' => ['id' => (string) $otherLog]]);
        $this->assertSame(404, $crossDel->getStatusCode());

        // Can delete own item and bulk clear remaining own history without touching member2
        $delOne = $controller->deleteHistoryItem(['user' => $member1, 'params' => ['id' => (string) $log1]]);
        $this->assertSame(200, $delOne->getStatusCode());
        $clearAll = $controller->clearHistory(['user' => $member1]);
        $this->assertSame(1, $clearAll->getPayload()['data']['deleted_count']);
        $this->assertCount(1, $pdo->searchLogs); // member2's log remains intact
    }
}
