<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Repositories\BiblioRepository;
use App\Services\AiClientService;

final class FeedbackController
{
    private const ALLOWED_EVENT_TYPES = [
        'click',
        'dwell',
        'bookmark',
        'unbookmark',
        'check_availability',
        'borrow_click',
        'rec_click',
    ];

    private const ALLOWED_FEEDBACK_TARGETS = [
        'search_result',
        'recommendation',
        'rag_answer',
    ];

    public function __construct(
        private readonly BiblioRepository $biblioRepository,
        private readonly AiClientService $aiClientService
    ) {
    }

    /**
     * POST /api/v1/events/interaction
     * Record implicit feedback (click, dwell, bookmark, unbookmark, check_availability, borrow_click, rec_click).
     *
     * @param array<string, mixed> $request
     */
    public function recordInteraction(array $request): Response
    {
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];

        $biblioId = isset($body['biblio_id']) && is_numeric($body['biblio_id']) ? (int) $body['biblio_id'] : 0;
        $eventType = is_string($body['event_type'] ?? null) ? strtolower(trim($body['event_type'])) : '';

        if ($biblioId <= 0) {
            return Response::validationError('Valid biblio_id is required.', ['biblio_id' => 'Must be positive integer']);
        }

        if (!in_array($eventType, self::ALLOWED_EVENT_TYPES, true)) {
            return Response::validationError('Invalid event_type.', [
                'event_type' => 'Allowed: ' . implode(', ', self::ALLOWED_EVENT_TYPES),
            ]);
        }

        if ($this->biblioRepository->findById($biblioId) === null) {
            return Response::notFound('Referenced book not found.');
        }

        $searchLogId = isset($body['search_log_id']) && is_numeric($body['search_log_id']) && (int) $body['search_log_id'] > 0
            ? (int) $body['search_log_id']
            : null;
        $dwellSeconds = isset($body['dwell_seconds']) && is_numeric($body['dwell_seconds'])
            ? max(0, min(86400, (int) $body['dwell_seconds']))
            : 0;
        $rankPosition = isset($body['rank_position']) && is_numeric($body['rank_position']) && (int) $body['rank_position'] > 0
            ? min(65535, (int) $body['rank_position'])
            : null;
        $metadata = is_array($body['metadata'] ?? null) ? $body['metadata'] : null;

        $userId = is_array($request['user'] ?? null) ? (int) $request['user']['id'] : null;
        $sessionHash = (string) ($request['session_hash'] ?? hash('sha256', 'guest|' . (string) ($request['ip'] ?? '127.0.0.1')));

        $eventId = $this->biblioRepository->recordInteractionEvent([
            'user_id' => $userId,
            'session_hash' => $sessionHash,
            'search_log_id' => $searchLogId,
            'biblio_id' => $biblioId,
            'event_type' => $eventType,
            'dwell_seconds' => $dwellSeconds,
            'rank_position' => $rankPosition,
            'metadata' => $metadata,
        ]);

        // Online personalization EMA update for logged-in members (best-effort, non-blocking failure)
        $vectorUpdated = false;
        if ($userId !== null) {
            try {
                $aiRes = $this->aiClientService->updateUserVector([
                    'user_id' => $userId,
                    'biblio_id' => $biblioId,
                    'event_type' => $eventType,
                    'dwell_seconds' => $dwellSeconds,
                ]);
                $vectorUpdated = $aiRes['ok'];
            } catch (\Throwable $e) {
                error_log('[OPAC-FEEDBACK] Online vector update skipped: ' . $e->getMessage());
            }
        }

        return Response::created([
            'event_id' => $eventId,
            'biblio_id' => $biblioId,
            'event_type' => $eventType,
            'vector_updated' => $vectorUpdated,
        ]);
    }

    /**
     * POST /api/v1/ratings
     * Record explicit 1-5 star rating for search results, recommendations, or RAG chat answers.
     *
     * @param array<string, mixed> $request
     */
    public function recordRating(array $request): Response
    {
        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];

        $target = is_string($body['feedback_target'] ?? null) ? strtolower(trim($body['feedback_target'])) : '';
        $rating = isset($body['rating']) && is_numeric($body['rating']) ? (int) $body['rating'] : 0;

        if (!in_array($target, self::ALLOWED_FEEDBACK_TARGETS, true)) {
            return Response::validationError('Invalid feedback_target.', [
                'feedback_target' => 'Allowed: ' . implode(', ', self::ALLOWED_FEEDBACK_TARGETS),
            ]);
        }

        if ($rating < 1 || $rating > 5) {
            return Response::validationError('Rating must be an integer between 1 and 5.', [
                'rating' => 'Must be between 1 and 5',
            ]);
        }

        $biblioId = isset($body['biblio_id']) && is_numeric($body['biblio_id']) && (int) $body['biblio_id'] > 0
            ? (int) $body['biblio_id']
            : null;
        if ($biblioId !== null && $this->biblioRepository->findById($biblioId) === null) {
            return Response::notFound('Referenced book not found.');
        }

        $searchLogId = isset($body['search_log_id']) && is_numeric($body['search_log_id']) && (int) $body['search_log_id'] > 0
            ? (int) $body['search_log_id']
            : null;
        $comment = is_string($body['comment'] ?? null) && trim($body['comment']) !== ''
            ? mb_substr(trim($body['comment']), 0, 1000)
            : null;

        $userId = is_array($request['user'] ?? null) ? (int) $request['user']['id'] : null;
        $sessionHash = (string) ($request['session_hash'] ?? hash('sha256', 'guest|' . (string) ($request['ip'] ?? '127.0.0.1')));

        $result = $this->biblioRepository->recordRating([
            'user_id' => $userId,
            'session_hash' => $sessionHash,
            'search_log_id' => $searchLogId,
            'biblio_id' => $biblioId,
            'feedback_target' => $target,
            'rating' => $rating,
            'comment' => $comment,
        ]);

        $vectorUpdated = false;
        if ($userId !== null && $biblioId !== null) {
            try {
                $aiRes = $this->aiClientService->updateUserVector([
                    'user_id' => $userId,
                    'biblio_id' => $biblioId,
                    'event_type' => 'rating',
                    'rating' => $rating,
                ]);
                $vectorUpdated = $aiRes['ok'];
            } catch (\Throwable $e) {
                error_log('[OPAC-RATING] Online vector update skipped: ' . $e->getMessage());
            }
        }

        return Response::created([
            'rating_id' => $result['rating_id'],
            'feedback_target' => $target,
            'rating' => $rating,
            'biblio_id' => $biblioId,
            'avg_rating' => $result['avg_rating'],
            'rating_count' => $result['rating_count'],
            'vector_updated' => $vectorUpdated,
        ]);
    }
}
