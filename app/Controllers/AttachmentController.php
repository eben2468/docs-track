<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Attachment;
use App\Models\Document;
use App\Models\DocumentMovement;
use App\Policies\DocumentPolicy;
use App\Services\AuditService;
use App\Services\DocumentService;
use App\Services\OfficePreviewService;
use App\Services\ServiceException;
use App\Services\UploadService;
use Core\Auth;
use Core\HttpException;
use Core\Request;
use Core\Response;

/**
 * Viewing, downloading and re-uploading attachments (files are only ever served here, after
 * a permission check) and admin hide/unhide. Files live in storage/uploads, outside the web root.
 */
final class AttachmentController extends Controller
{
    /** Types a browser can display itself. Anything else is never sent inline. */
    private const INLINE_TYPES = ['application/pdf', 'image/jpeg', 'image/png'];

    /**
     * GET /attachments/{id}/view: read the file inside the system.
     */
    public function show(Request $request, string $id): Response
    {
        [$attachment, $document, $user, $path] = $this->viewable($id);
        $mime = (string) $attachment['mime_type'];
        $currentId = (new Attachment())->currentVersionId((int) ($attachment['version_of'] ?? $attachment['id']));
        $isCurrent = $currentId === (int) $attachment['id'];

        $kind = match (true) {
            $mime === 'application/pdf' => 'pdf',
            str_starts_with($mime, 'image/') => 'image',
            str_contains($mime, 'spreadsheet') => 'excel',
            default => 'word',
        };
        $preview = match ($kind) {
            'word' => (new OfficePreviewService())->word($path),
            'excel' => (new OfficePreviewService())->excel($path),
            default => null,
        };
        // PDFs and images are logged when the file itself is fetched (see inline()).
        if (!in_array($mime, self::INLINE_TYPES, true)) {
            $this->audit('attachment.viewed', $attachment);
        }

        return $this->view('documents/attachment', [
            'title' => $attachment['original_name'],
            'attachment' => $attachment,
            'document' => $document,
            'kind' => $kind,
            'preview' => $preview,
            'newerId' => $isCurrent ? null : $currentId,
            'canReplace' => $isCurrent && (new DocumentPolicy())->canEdit($user, $document),
        ]);
    }

    /**
     * GET /attachments/{id}/file: the raw PDF or image, shown by the viewer page.
     */
    public function inline(Request $request, string $id): Response
    {
        [$attachment, , , $path] = $this->viewable($id);
        if (!in_array($attachment['mime_type'], self::INLINE_TYPES, true)) {
            throw new HttpException(404);
        }
        $this->audit('attachment.viewed', $attachment);

        return Response::file($path, (string) $attachment['original_name'], (string) $attachment['mime_type'], true);
    }

    public function download(Request $request, string $id): Response
    {
        [$attachment, , , $path] = $this->viewable($id);
        $this->audit('attachment.downloaded', $attachment);

        return Response::file($path, (string) $attachment['original_name'], (string) $attachment['mime_type']);
    }

    /**
     * POST /attachments/{id}/versions: upload the signed or updated copy of a file.
     */
    public function uploadVersion(Request $request, string $id): Response
    {
        [$attachment, $document, $user] = $this->viewable($id);
        $target = "/documents/{$document['id']}";

        try {
            (new DocumentService())->addAttachmentVersion(
                (int) $attachment['id'],
                UploadService::normalise($request->file('new_copy')),
                $user
            );
        } catch (ServiceException $e) {
            return Response::redirect($target)->with('danger', $e->getMessage());
        }

        return Response::redirect($target)
            ->with('success', "New copy of \"{$attachment['original_name']}\" uploaded. The earlier copy is kept.");
    }

    public function visibility(Request $request, string $id): Response
    {
        $user = Auth::user() ?? throw new HttpException(403);
        $attachment = (new Attachment())->find((int) $id) ?? throw new HttpException(404);
        $hidden = $request->input('hidden') === '1';

        try {
            (new DocumentService())->setAttachmentHidden((int) $attachment['id'], $hidden, $user);
        } catch (ServiceException $e) {
            return $this->failed($request, $e, "/documents/{$attachment['document_id']}");
        }

        return Response::redirect("/documents/{$attachment['document_id']}")
            ->with('success', "\"{$attachment['original_name']}\" " . ($hidden ? 'hidden.' : 'is visible again.'));
    }

    /**
     * An attachment the current user may read, with its document and file on disk
     * (404 if missing or hidden, 403 if the document is outside the user's route).
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: string}
     *         [attachment, document, user, absolute path]
     */
    private function viewable(string $id): array
    {
        $user = Auth::user() ?? throw new HttpException(403);
        $attachment = (new Attachment())->find((int) $id) ?? throw new HttpException(404);
        $document = (new Document())->find((int) $attachment['document_id']) ?? throw new HttpException(404);
        $policy = new DocumentPolicy();

        $route = (new DocumentMovement())->routeDepartmentIds((int) $document['id']);
        if (!$policy->canView($user, $document, $route)) {
            throw new HttpException(403);
        }
        if ((int) $attachment['is_hidden'] === 1 && !$policy->canManageHiddenAttachments($user)) {
            throw new HttpException(404);
        }

        $path = UploadService::absolutePath((string) $attachment['stored_path']);
        if ($path === null || !is_file($path)) {
            throw new HttpException(404, 'The file could not be found on the server.');
        }

        return [$attachment, $document, $user, $path];
    }

    /**
     * @param array<string, mixed> $attachment
     */
    private function audit(string $action, array $attachment): void
    {
        (new AuditService())->log($action, [
            'attachment_id' => (int) $attachment['id'],
            'name' => $attachment['original_name'],
        ], (int) $attachment['document_id']);
    }
}
