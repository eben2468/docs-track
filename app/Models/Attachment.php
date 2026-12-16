<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Files attached to a document. Never deleted; an admin can only hide them (is_hidden).
 * A re-uploaded copy (e.g. a signed one) is a new row whose version_of is the first copy's ID.
 */
final class Attachment extends Model
{
    protected string $table = 'attachments';

    /** @var list<string> */
    protected array $fillable = [
        'document_id', 'version_of', 'original_name', 'stored_path', 'mime_type', 'size_bytes', 'uploaded_by', 'is_hidden',
    ];

    /**
     * A document's attachments with uploader names, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forDocument(int $documentId, bool $includeHidden): array
    {
        return $this->db->fetchAll(
            'SELECT a.*, u.full_name AS uploaded_by_name
             FROM attachments a JOIN users u ON u.id = a.uploaded_by
             WHERE a.document_id = ?' . ($includeHidden ? '' : ' AND a.is_hidden = 0') . '
             ORDER BY a.created_at, a.id',
            [$documentId]
        );
    }

    /**
     * A document's files, one entry per file: the current (newest visible) version with its
     * 'version' number and its 'earlier' versions, newest first. Hidden versions are left out
     * unless $includeHidden, but still count towards the numbering.
     *
     * @return list<array<string, mixed>>
     */
    public function groupedForDocument(int $documentId, bool $includeHidden): array
    {
        $groups = [];
        foreach ($this->forDocument($documentId, true) as $row) {
            $root = (int) ($row['version_of'] ?? $row['id']);
            $row['version'] = count($groups[$root] ?? []) + 1;
            $groups[$root][] = $row;
        }

        $files = [];
        foreach ($groups as $versions) {
            $visible = array_values(array_filter($versions, static fn (array $v): bool => (int) $v['is_hidden'] === 0));
            $shown = $includeHidden ? $versions : $visible;
            if ($shown === []) {
                continue;
            }
            $current = $visible === [] ? $versions[count($versions) - 1] : $visible[count($visible) - 1];
            $others = array_filter($shown, static fn (array $v): bool => (int) $v['id'] !== (int) $current['id']);
            $files[] = $current + ['earlier' => array_reverse(array_values($others))];
        }

        return $files;
    }

    /**
     * ID of the newest visible version of a file, or null when every version is hidden.
     */
    public function currentVersionId(int $rootId): ?int
    {
        $id = $this->db->fetchValue(
            'SELECT MAX(id) FROM attachments WHERE (id = ? OR version_of = ?) AND is_hidden = 0',
            [$rootId, $rootId]
        );

        return $id === null ? null : (int) $id;
    }

    /**
     * Number of visible attachments on a document.
     */
    public function visibleCount(int $documentId): int
    {
        return $this->count(['document_id' => $documentId, 'is_hidden' => 0]);
    }
}
