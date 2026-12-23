<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Repositories\BiblioRepository;
use App\Services\IlsAvailabilityService;
use App\Support\MarcLinkExtractor;

final class BookController
{
    public function __construct(
        private readonly BiblioRepository $biblioRepository,
        private readonly IlsAvailabilityService $ilsAvailabilityService
    ) {
    }

    /**
     * GET /api/v1/books/{id}
     *
     * @param array<string, mixed> $request
     */
    public function show(array $request): Response
    {
        $rawId = (string) ($request['params']['id'] ?? '');
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return Response::validationError('Invalid book ID.');
        }

        $id = (int) $rawId;
        $book = $this->biblioRepository->findById($id);
        if ($book === null) {
            return Response::notFound('Book record not found.');
        }

        $similar = $this->biblioRepository->findSimilarBySubjects($id, 6);
        $cachedAvailability = $this->ilsAvailabilityService->getCachedSummary($id);

        return Response::success([
            'book' => $this->formatFullBook($book),
            'availability_cache' => $cachedAvailability,
            'similar_books' => array_map(static fn (array $item): array => [
                'id' => (int) $item['id'],
                'title' => (string) $item['title'],
                'subtitle' => $item['subtitle'] ?? null,
                'author' => $item['author'] ?? null,
                'pub_year' => isset($item['pub_year']) && $item['pub_year'] !== null ? (int) $item['pub_year'] : null,
                'call_number' => $item['call_number'] ?? null,
                'language' => $item['language'] ?? null,
                'cover_url' => $item['cover_url'] ?? null,
                'avg_rating' => (float) ($item['avg_rating'] ?? 0.0),
                'rating_count' => (int) ($item['rating_count'] ?? 0),
                'url' => '/books/' . (int) $item['id'],
            ], $similar),
        ]);
    }

    /**
     * GET /api/v1/books/{id}/availability
     *
     * @param array<string, mixed> $request
     */
    public function availability(array $request): Response
    {
        $rawId = (string) ($request['params']['id'] ?? '');
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return Response::validationError('Invalid book ID.');
        }

        $id = (int) $rawId;
        $book = $this->biblioRepository->findById($id);
        if ($book === null) {
            return Response::notFound('Book record not found.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $forceRefresh = isset($query['refresh']) && in_array(strtolower((string) $query['refresh']), ['1', 'true'], true);

        $availability = $this->ilsAvailabilityService->getAvailability($book, $forceRefresh);
        $ebookLinks = MarcLinkExtractor::extract($book['raw_marc_json'] ?? null);
        $availability['is_ebook'] = $ebookLinks !== [];
        $availability['ebook_links'] = $ebookLinks;

        return Response::success($availability);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatFullBook(array $row): array
    {
        $subjects = is_string($row['subjects'] ?? null) ? json_decode($row['subjects'], true) : ($row['subjects'] ?? []);
        $additionalAuthors = is_string($row['additional_authors'] ?? null) ? json_decode($row['additional_authors'], true) : ($row['additional_authors'] ?? []);
        $rawMarc = is_string($row['raw_marc_json'] ?? null) ? json_decode($row['raw_marc_json'], true) : null;
        $ebookLinks = MarcLinkExtractor::extract($rawMarc ?? ($row['raw_marc_json'] ?? null));

        return [
            'id' => (int) $row['id'],
            'control_number' => (string) $row['control_number'],
            'isbn' => $row['isbn'] ?? null,
            'title' => (string) $row['title'],
            'subtitle' => $row['subtitle'] ?? null,
            'author' => $row['author'] ?? null,
            'additional_authors' => is_array($additionalAuthors) ? $additionalAuthors : [],
            'publisher' => $row['publisher'] ?? null,
            'pub_year' => isset($row['pub_year']) && $row['pub_year'] !== null ? (int) $row['pub_year'] : null,
            'edition' => $row['edition'] ?? null,
            'call_number' => $row['call_number'] ?? null,
            'subjects' => is_array($subjects) ? $subjects : [],
            'abstract' => $row['abstract'] ?? null,
            'language' => $row['language'] ?? null,
            'cover_url' => $row['cover_url'] ?? null,
            'ils_biblio_id' => $row['ils_biblio_id'] ?? null,
            'is_ebook' => $ebookLinks !== [],
            'ebook_links' => $ebookLinks,
            'raw_marc' => is_array($rawMarc) ? $rawMarc : null,
            'popularity_score' => (float) ($row['popularity_score'] ?? 0.0),
            'avg_rating' => (float) ($row['avg_rating'] ?? 0.0),
            'rating_count' => (int) ($row['rating_count'] ?? 0),
            'imported_at' => $row['imported_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
