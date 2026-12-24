<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Api\AcademicController;
use App\Controllers\Api\SearchController;
use App\Repositories\AcademicRepository;
use App\Repositories\BiblioRepository;
use App\Repositories\ReadingListRepository;
use App\Services\AiClientService;
use App\Services\CitationService;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryOpacPdo;

final class Phase5AcademicToolsTest extends TestCase
{
    public function testCitationServiceFormatsEnglishThaiMissingFieldsEscapingAndBatchExport(): void
    {
        $svc = new CitationService();

        // 1. English book with 2 authors + special LaTeX chars in title
        $enBook = [
            'id' => 101,
            'title' => 'Algorithms & Data_Structures {100%}',
            'subtitle' => 'A Modern Guide',
            'author' => 'Jane Marie Doe',
            'additional_authors' => json_encode(['Smith, John']),
            'publisher' => 'MIT Press',
            'pub_year' => 2024,
            'edition' => '2nd ed.',
            'isbn' => '9780262046305',
            'call_number' => 'QA76.9 .D64',
            'language' => 'eng',
            'item_type' => 'BOOK',
            'subjects' => json_encode(['Algorithms', 'Data Structures']),
            'abstract' => "Line one\nLine two",
        ];

        $all = $svc->generateAll($enBook);
        $this->assertStringContainsString('Doe, J. M., & Smith, J.', $all['apa']);
        $this->assertStringContainsString('(2024).', $all['apa']);
        $this->assertStringContainsString('Algorithms & Data_Structures {100%}: A Modern Guide (2nd ed.).', $all['apa']);
        $this->assertStringContainsString('MIT Press.', $all['apa']);

        $this->assertStringContainsString('Doe, Jane Marie, and John Smith.', $all['mla']);
        $this->assertStringContainsString('MIT Press, 2024.', $all['mla']);

        $this->assertStringContainsString('Doe, Jane Marie, and John Smith.', $all['chicago']);
        $this->assertStringContainsString('2nd ed.', $all['chicago']);
        $this->assertStringContainsString('MIT Press, 2024.', $all['chicago']);

        $this->assertStringContainsString('J. M. Doe, and J. Smith', $all['ieee']);
        $this->assertStringContainsString('2024.', $all['ieee']);

        // BibTeX escaping check
        $this->assertStringContainsString('@book{janemariedoe2024_101,', $all['bibtex']);
        $this->assertStringContainsString('\\&', $all['bibtex']);
        $this->assertStringContainsString('\\_', $all['bibtex']);
        $this->assertStringContainsString('\\{100\\%\\}', $all['bibtex']);

        // RIS escaping & fields check (newlines collapsed)
        $this->assertStringContainsString("TY  - BOOK\r\n", $all['ris']);
        $this->assertStringContainsString('TI  - Algorithms & Data_Structures {100%}: A Modern Guide', $all['ris']);
        $this->assertStringContainsString('AU  - Jane Marie Doe', $all['ris']);
        $this->assertStringContainsString('AU  - Smith, John', $all['ris']);
        $this->assertStringContainsString('AB  - Line one Line two', $all['ris']);
        $this->assertStringContainsString('KW  - Algorithms', $all['ris']);
        $this->assertStringContainsString("ER  - \r\n", $all['ris']);

        // 2. Thai thesis with missing year & missing publisher
        $thThesis = [
            'id' => 202,
            'title' => 'การประมวลผลภาษาไทยด้วยปัญญาประดิษฐ์',
            'author' => 'สมชาย ใจดี',
            'additional_authors' => ['สมหญิง รักเรียน'],
            'language' => 'tha',
            'item_type' => 'THESIS',
        ];
        $thAll = $svc->generateAll($thThesis);
        $this->assertStringContainsString('สมชาย ใจดี และ สมหญิง รักเรียน.', $thAll['apa']);
        $this->assertStringContainsString('(ม.ป.ป.).', $thAll['apa']);
        $this->assertStringContainsString('@phdthesis{', $thAll['bibtex']);
        $this->assertStringContainsString("TY  - THES\r\n", $thAll['ris']);

        // 3. Batch export (BibTeX & RIS)
        $batchBib = $svc->exportBatch([$enBook, $thThesis], 'bibtex');
        $this->assertSame('citations_batch.bib', $batchBib['filename']);
        $this->assertStringContainsString('@book{', $batchBib['content']);
        $this->assertStringContainsString('@phdthesis{', $batchBib['content']);

        $batchRis = $svc->exportBatch([$enBook, $thThesis], 'ris');
        $this->assertSame('citations_batch.ris', $batchRis['filename']);
        $this->assertStringContainsString('TY  - BOOK', $batchRis['content']);
        $this->assertStringContainsString('TY  - THES', $batchRis['content']);
    }

    public function testAdvancedSearchFiltersBooleanOpsAndSortWhitelistPreventSqlInjection(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(1, [
            'title' => 'Alpha Machine Learning',
            'author' => 'Somchai Dev',
            'pub_year' => 2022,
            'avg_rating' => 4.2,
            'item_type' => 'BOOK',
            'branch_code' => 'MAIN',
            'shelving_location' => 'FL2',
            'isbn' => '9781111111111',
            'call_number' => 'QA76.1',
            'subjects' => '["Machine Learning"]',
        ]);
        $pdo->seedBiblio(2, [
            'title' => 'Beta Deep Learning Thesis',
            'author' => 'Suda Researcher',
            'pub_year' => 2025,
            'avg_rating' => 4.9,
            'item_type' => 'THESIS',
            'branch_code' => 'ENG',
            'shelving_location' => 'THESIS-RACK',
            'isbn' => '9782222222222',
            'call_number' => 'QA76.2',
            'subjects' => '["Deep Learning"]',
        ]);
        $pdo->seedBiblio(3, [
            'title' => 'Gamma Network Security',
            'author' => 'Somchai Dev',
            'pub_year' => 2020,
            'avg_rating' => 3.5,
            'item_type' => 'JOURNAL',
            'branch_code' => 'ENG',
            'shelving_location' => 'PER-1',
            'isbn' => '9783333333333',
            'call_number' => 'TK5105.5',
            'subjects' => '["Cybersecurity"]',
        ]);

        $repo = new BiblioRepository($pdo);
        $aiDown = new class extends AiClientService {
            public function __construct()
            {
                parent::__construct('http://127.0.0.1:8001', 'key', 1);
            }
            public function hybridSearch(array $payload, ?int $timeoutSeconds = null): array
            {
                return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => 'offline'];
            }
        };
        $controller = new SearchController($repo, $aiDown);

        // 1. Faceted filter: item_type=THESIS, branch=ENG, location=THESIS-RACK
        $resFacet = $controller->search([
            'query' => ['item_type' => 'THESIS', 'branch' => 'ENG', 'location' => 'THESIS-RACK'],
            'ip' => '127.0.0.1',
        ]);
        $this->assertSame(200, $resFacet->getStatusCode());
        $facetItems = $resFacet->getPayload()['data']['items'];
        $this->assertCount(1, $facetItems);
        $this->assertSame(2, $facetItems[0]['id']);
        $this->assertSame('THESIS', $facetItems[0]['item_type']);
        $this->assertSame('ENG', $facetItems[0]['branch_code']);
        $this->assertSame('THESIS-RACK', $facetItems[0]['shelving_location']);

        // 2. Advanced Search: author=Somchai AND title=Security
        $resAnd = $controller->search([
            'query' => [
                'q' => 'Somchai',
                'adv_field' => 'author',
                'adv_op' => 'AND',
                'adv_q2' => 'Security',
                'adv_field2' => 'title',
            ],
            'ip' => '127.0.0.1',
        ]);
        $andItems = $resAnd->getPayload()['data']['items'];
        $this->assertCount(1, $andItems);
        $this->assertSame(3, $andItems[0]['id']);

        // 3. Advanced Search: author=Somchai NOT title=Security
        $resNot = $controller->search([
            'query' => [
                'q' => 'Somchai',
                'adv_field' => 'author',
                'adv_op' => 'NOT',
                'adv_q2' => 'Security',
                'adv_field2' => 'title',
            ],
            'ip' => '127.0.0.1',
        ]);
        $notItems = $resNot->getPayload()['data']['items'];
        $this->assertCount(1, $notItems);
        $this->assertSame(1, $notItems[0]['id']);

        // 4. Sort: year_desc -> 2025 (#2), 2022 (#1), 2020 (#3)
        $resSort = $controller->search([
            'query' => ['sort' => 'year_desc'],
            'ip' => '127.0.0.1',
        ]);
        $sortItems = $resSort->getPayload()['data']['items'];
        $this->assertCount(3, $sortItems);
        $this->assertSame(2, $sortItems[0]['id']);
        $this->assertSame(1, $sortItems[1]['id']);
        $this->assertSame(3, $sortItems[2]['id']);

        // 5. SQL Injection attempt in sort & adv_field must be neutralized by whitelist
        $pdo->executedSqlLog = [];
        $resSqli = $controller->search([
            'query' => [
                'q' => 'Learning',
                'sort' => 'year_desc; DROP TABLE biblios; --',
                'adv_field' => 'title; DROP TABLE users; --',
                'adv_op' => 'OR 1=1 --',
            ],
            'ip' => '127.0.0.1',
        ]);
        $this->assertSame(200, $resSqli->getStatusCode());
        foreach ($pdo->executedSqlLog as $sql) {
            $this->assertStringNotContainsString('DROP TABLE', $sql);
            $this->assertStringNotContainsString('OR 1=1', $sql);
        }
    }

    public function testReadingListsOwnershipIdorProtectionAndPublicTokenEnforcement(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(10, ['title' => 'Clean Architecture', 'author' => 'Robert Martin', 'pub_year' => 2017]);
        $pdo->seedBiblio(20, ['title' => 'Designing Data-Intensive Applications', 'author' => 'Martin Kleppmann', 'pub_year' => 2017]);
        $pdo->users[1] = ['id' => 1, 'username' => 'alice', 'full_name' => 'Alice Student', 'role' => 'member'];
        $pdo->users[2] = ['id' => 2, 'username' => 'bob', 'full_name' => 'Bob Attacker', 'role' => 'member'];

        $controller = new AcademicController(
            new BiblioRepository($pdo),
            new ReadingListRepository($pdo),
            new AcademicRepository($pdo),
            new CitationService()
        );

        // 1. Alice creates a PRIVATE list
        $createRes = $controller->createMemberList([
            'user' => $pdo->users[1],
            'body' => ['name' => 'Thesis Reading', 'description' => 'Core papers', 'is_public' => false],
        ]);
        $this->assertSame(201, $createRes->getStatusCode());
        $list = $createRes->getPayload()['data']['list'];
        $listId = (int) $list['id'];
        $shareToken = (string) $list['share_token'];
        $this->assertFalse($list['is_public']);
        $this->assertNotSame('', $shareToken);

        // 2. Private list MUST NOT be accessible via public token endpoint
        $privPubRes = $controller->getPublicList(['params' => ['token' => $shareToken]]);
        $this->assertSame(404, $privPubRes->getStatusCode());

        // 3. Alice adds book #10 to her list
        $addRes = $controller->addMemberListItem([
            'user' => $pdo->users[1],
            'params' => ['id' => (string) $listId],
            'body' => ['biblio_id' => 10, 'note' => 'Chapter 3'],
        ]);
        $this->assertSame(201, $addRes->getStatusCode());
        $this->assertCount(1, $addRes->getPayload()['data']['items']);

        // 4. Bob (different user) CANNOT rename, add items, remove items, or delete Alice's list (IDOR protection)
        $bobPatch = $controller->updateMemberList([
            'user' => $pdo->users[2],
            'params' => ['id' => (string) $listId],
            'body' => ['name' => 'Hacked List', 'is_public' => true],
        ]);
        $this->assertSame(404, $bobPatch->getStatusCode());

        $bobAdd = $controller->addMemberListItem([
            'user' => $pdo->users[2],
            'params' => ['id' => (string) $listId],
            'body' => ['biblio_id' => 20],
        ]);
        $this->assertSame(404, $bobAdd->getStatusCode());

        $bobDelItem = $controller->removeMemberListItem([
            'user' => $pdo->users[2],
            'params' => ['id' => (string) $listId, 'biblio_id' => '10'],
        ]);
        $this->assertSame(404, $bobDelItem->getStatusCode());

        $bobDelList = $controller->deleteMemberList([
            'user' => $pdo->users[2],
            'params' => ['id' => (string) $listId],
        ]);
        $this->assertSame(404, $bobDelList->getStatusCode());

        // 5. Alice lists with include_items=1 and sees book #10
        $aliceLists = $controller->listMemberLists([
            'user' => $pdo->users[1],
            'query' => ['include_items' => '1'],
        ]);
        $this->assertSame(200, $aliceLists->getStatusCode());
        $this->assertCount(1, $aliceLists->getPayload()['data']['items'][0]['items']);

        // 6. Alice toggles list to PUBLIC -> now public token endpoint succeeds
        $pubToggle = $controller->updateMemberList([
            'user' => $pdo->users[1],
            'params' => ['id' => (string) $listId],
            'body' => ['is_public' => true],
        ]);
        $this->assertSame(200, $pubToggle->getStatusCode());
        $this->assertTrue($pubToggle->getPayload()['data']['list']['is_public']);

        $pubRes = $controller->getPublicList(['params' => ['token' => $shareToken]]);
        $this->assertSame(200, $pubRes->getStatusCode());
        $this->assertSame('Thesis Reading', $pubRes->getPayload()['data']['list']['name']);
        $this->assertSame('Alice Student', $pubRes->getPayload()['data']['list']['owner_name']);
        $this->assertCount(1, $pubRes->getPayload()['data']['items']);

        // 7. Alice removes item and deletes list
        $rmItem = $controller->removeMemberListItem([
            'user' => $pdo->users[1],
            'params' => ['id' => (string) $listId, 'biblio_id' => '10'],
        ]);
        $this->assertSame(200, $rmItem->getStatusCode());

        $delList = $controller->deleteMemberList([
            'user' => $pdo->users[1],
            'params' => ['id' => (string) $listId],
        ]);
        $this->assertSame(200, $delList->getStatusCode());
    }

    public function testShelfBrowserCourseReservesAndSerialsHoldingsEndpoints(): void
    {
        $pdo = new InMemoryOpacPdo();
        $pdo->seedBiblio(1, ['title' => 'Book A', 'call_number' => 'QA76.10']);
        $pdo->seedBiblio(2, ['title' => 'Book B', 'call_number' => 'QA76.20']);
        $pdo->seedBiblio(3, ['title' => 'Book C (Target)', 'call_number' => 'QA76.30']);
        $pdo->seedBiblio(4, ['title' => 'Book D', 'call_number' => 'QA76.40']);
        $pdo->seedBiblio(5, ['title' => 'Journal of AI', 'call_number' => 'QA76.50', 'item_type' => 'JOURNAL']);

        $controller = new AcademicController(
            new BiblioRepository($pdo),
            new ReadingListRepository($pdo),
            new AcademicRepository($pdo),
            new CitationService()
        );

        // 1. Virtual Shelf Browser around #3 (QA76.30)
        $shelfRes = $controller->shelfBrowse(['params' => ['id' => '3'], 'query' => ['window' => '5']]);
        $this->assertSame(200, $shelfRes->getStatusCode());
        $shelfData = $shelfRes->getPayload()['data'];
        $this->assertSame(3, $shelfData['current']['id']);
        $this->assertTrue($shelfData['current']['is_current']);
        $this->assertCount(2, $shelfData['previous']);
        $this->assertSame(1, $shelfData['previous'][0]['id']);
        $this->assertSame(2, $shelfData['previous'][1]['id']);
        $this->assertCount(2, $shelfData['next']);
        $this->assertSame(4, $shelfData['next'][0]['id']);
        $this->assertSame(5, $shelfData['next'][1]['id']);
        $this->assertCount(5, $shelfData['items']);

        // 2. Course Reserves create, search/filter, delete
        $crCreate = $controller->createCourseReserve([
            'body' => [
                'course_code' => 'CS101',
                'course_name' => 'Introduction to Computer Science',
                'instructor_name' => 'Dr. Somchai',
                'department' => 'Computer Science',
                'semester' => '1/2568',
                'biblio_id' => 3,
                'note' => 'Required textbook',
            ],
        ]);
        $this->assertSame(201, $crCreate->getStatusCode());
        $crId = (int) $crCreate->getPayload()['data']['course_reserve']['id'];

        $crList = $controller->listCourseReserves([
            'query' => ['course_code' => 'CS101', 'semester' => '1/2568'],
        ]);
        $this->assertSame(200, $crList->getStatusCode());
        $this->assertCount(1, $crList->getPayload()['data']['items']);
        $this->assertSame('Book C (Target)', $crList->getPayload()['data']['items'][0]['book_title']);
        $this->assertSame(1, $crList->getPayload()['data']['pagination']['total']);

        $crDel = $controller->deleteCourseReserve(['params' => ['id' => (string) $crId]]);
        $this->assertSame(200, $crDel->getStatusCode());

        // 3. Serials Holdings create, book serials, search by status/branch, validation, delete
        $badStatus = $controller->createSerial([
            'body' => ['biblio_id' => 5, 'status' => 'invalid_status'],
        ]);
        $this->assertSame(422, $badStatus->getStatusCode());

        $shCreate = $controller->createSerial([
            'body' => [
                'biblio_id' => 5,
                'branch_code' => 'MAIN',
                'issn' => '0125-9999',
                'volume' => '12',
                'issue' => '3',
                'pub_date' => '2025-06',
                'status' => 'received',
                'call_number' => 'QA76.50',
                'note' => 'Latest issue',
            ],
        ]);
        $this->assertSame(201, $shCreate->getStatusCode());
        $shId = (int) $shCreate->getPayload()['data']['serial']['id'];

        $bookSerials = $controller->bookSerials(['params' => ['id' => '5']]);
        $this->assertSame(200, $bookSerials->getStatusCode());
        $this->assertCount(1, $bookSerials->getPayload()['data']['items']);

        $searchSerials = $controller->listSerials([
            'query' => ['status' => 'received', 'branch' => 'MAIN', 'q' => '0125-9999'],
        ]);
        $this->assertSame(200, $searchSerials->getStatusCode());
        $this->assertCount(1, $searchSerials->getPayload()['data']['items']);
        $this->assertSame(1, $searchSerials->getPayload()['data']['pagination']['total']);

        $shDel = $controller->deleteSerial(['params' => ['id' => (string) $shId]]);
        $this->assertSame(200, $shDel->getStatusCode());

        // 4. Book citations & batch citations API endpoints
        $citRes = $controller->bookCitations(['params' => ['id' => '5']]);
        $this->assertSame(200, $citRes->getStatusCode());
        $this->assertStringContainsString('@article{', $citRes->getPayload()['data']['citations']['bibtex']);

        $batchRes = $controller->batchCitations([
            'body' => ['biblio_ids' => [1, 5], 'format' => 'ris'],
        ]);
        $this->assertSame(200, $batchRes->getStatusCode());
        $this->assertSame(2, $batchRes->getPayload()['data']['count']);
        $this->assertStringContainsString('TY  - JOUR', $batchRes->getPayload()['data']['content']);
    }
}
