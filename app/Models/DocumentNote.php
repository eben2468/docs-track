<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Notes written on a document by the departments that hold it. Never edited or deleted.
 */
final class DocumentNote extends Model
{
    protected string $table = 'document_notes';

    /** @var list<string> */
    protected array $fillable = ['document_id', 'department_id', 'user_id', 'body'];

    /**
     * A document's notes with author and department names, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forDocument(int $documentId): array
    {
        return $this->db->fetchAll(
            'SELECT n.*, u.full_name AS user_name, d.name AS department_name
             FROM document_notes n
             JOIN users u ON u.id = n.user_id
             JOIN departments d ON d.id = n.department_id
             WHERE n.document_id = ?
             ORDER BY n.id',
            [$documentId]
        );
    }
}
