<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentNote;
use App\Policies\DocumentPolicy;
use Core\Database;

/**
 * Notes attached to a document. They travel with it: every department on the route can
 * read them. Only the department holding the document can add one, before completion.
 */
final class DocumentNoteService
{
    public const MAX_LENGTH = 5000;

    private readonly Database $db;

    public function __construct(
        private readonly Document $documents = new Document(),
        private readonly DocumentNote $notes = new DocumentNote(),
        private readonly DocumentPolicy $policy = new DocumentPolicy(),
        private readonly AuditService $audit = new AuditService(),
        ?Database $db = null,
    ) {
        $this->db = $db ?? Database::instance();
    }

    /**
     * Add a note to a document held by the user's department. Returns the note's ID.
     *
     * @param array<string, mixed> $user
     */
    public function add(int $documentId, string $body, array $user): int
    {
        return $this->db->transaction(function () use ($documentId, $body, $user): int {
            $document = $this->documents->lockForUpdate($documentId) ?? throw new ServiceException('Document not found.');

            return $this->record($document, $body, $user, 'note_body');
        });
    }

    /**
     * Save a note inside the caller's transaction. The document row must already be locked.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $user
     * @param string $field Form field that validation errors belong to
     */
    public function record(array $document, string $body, array $user, string $field): int
    {
        if (!$this->policy->canEdit($user, $document)) {
            throw new ServiceException('Only the department holding this document can add notes, and only before it is completed.');
        }
        $body = trim($body);
        if ($body === '') {
            throw new ServiceException('Please write the note first.', $field);
        }
        if (mb_strlen($body) > self::MAX_LENGTH) {
            throw new ServiceException('Please keep the note to ' . self::MAX_LENGTH . ' characters or fewer.', $field);
        }

        $noteId = $this->notes->insert([
            'document_id' => (int) $document['id'],
            'department_id' => (int) $user['department_id'],
            'user_id' => (int) $user['id'],
            'body' => $body,
        ]);
        $this->audit->log('document.note_added', [
            'tracking_no' => $document['tracking_no'],
            'note_id' => $noteId,
        ], (int) $document['id'], (int) $user['id']);

        return $noteId;
    }
}
