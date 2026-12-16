<?php
/**
 * Viewer for one attached file. PDFs and images are displayed as they are; Word and Excel
 * files as a text-and-tables preview.
 *
 * @var array<string, mixed> $attachment
 * @var array<string, mixed> $document
 * @var string $kind pdf|image|word|excel
 * @var array<string, mixed>|null $preview Word/Excel content, null when it could not be read
 * @var int|null $newerId Current version's ID when this is an earlier copy
 * @var bool $canReplace
 */
$id = (int) $attachment['id'];
$fileUrl = url("/attachments/$id/file");
$documentUrl = url("/documents/{$document['id']}");
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb small">
        <li class="breadcrumb-item"><a href="<?= e(url('/documents')) ?>">Documents</a></li>
        <li class="breadcrumb-item"><a href="<?= e($documentUrl) ?>"><?= e($document['tracking_no']) ?></a></li>
        <li class="breadcrumb-item active text-break" aria-current="page"><?= e($attachment['original_name']) ?></li>
    </ol>
</nav>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h5 mb-0 text-break"><?= e($attachment['original_name']) ?></h1>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary" href="<?= e($documentUrl) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back to document</a>
        <?php if ($kind === 'pdf' || $kind === 'image'): ?>
            <a class="btn btn-outline-secondary" href="<?= e($fileUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open full screen</a>
        <?php endif; ?>
        <a class="btn btn-primary" href="<?= e(url("/attachments/$id/download")) ?>"><i class="bi bi-download" aria-hidden="true"></i> Download</a>
    </div>
</div>

<?php if ($newerId !== null): ?>
    <div class="alert alert-warning" role="status">
        This is an earlier copy. <a class="alert-link" href="<?= e(url("/attachments/$newerId/view")) ?>">View the latest copy</a>
    </div>
<?php elseif ($canReplace): ?>
    <p class="small text-body-secondary">
        Need to sign or fill this in? Download it, make your changes, then use <strong>Upload signed copy</strong> on the
        <a href="<?= e($documentUrl) ?>#attachments">document page</a> before sending it on.
    </p>
<?php endif; ?>

<div class="card shadow-sm">
    <?php if ($kind === 'pdf'): ?>
        <iframe class="file-viewer" src="<?= e($fileUrl) ?>" title="<?= e($attachment['original_name']) ?>"></iframe>
        <div class="card-footer bg-body small text-body-secondary">
            If the file does not appear here (some phones cannot show PDFs inside a page), use “Open full screen” or “Download”.
        </div>
    <?php elseif ($kind === 'image'): ?>
        <div class="card-body text-center">
            <img class="img-fluid" src="<?= e($fileUrl) ?>" alt="<?= e($attachment['original_name']) ?>">
        </div>
    <?php elseif ($preview === null): ?>
        <div class="card-body text-center py-5">
            <p class="mb-1">This file could not be previewed.</p>
            <p class="small text-body-secondary mb-0">Download it to open it in <?= $kind === 'excel' ? 'Excel' : 'Word' ?>.</p>
        </div>
    <?php else: ?>
        <div class="card-header bg-body small text-body-secondary">
            Preview of the text and tables only. Pictures, signatures and the exact layout are not shown; download the file to see them.
            <?php if ($preview['truncated']): ?><strong>This file is long, so only part of it is shown.</strong><?php endif; ?>
        </div>
        <div class="card-body file-preview">
            <?php if ($kind === 'word'): ?>
                <?php if ($preview['blocks'] === []): ?><p class="text-body-secondary mb-0">This file has no text to preview.</p><?php endif; ?>
                <?php foreach ($preview['blocks'] as $block): ?>
                    <?php if ($block['type'] === 'table'): ?>
                        <div class="table-responsive mb-3">
                            <table class="table table-bordered table-sm mb-0">
                                <?php foreach ($block['rows'] as $row): ?>
                                    <tr><?php foreach ($row as $cell): ?><td class="text-prewrap"><?= e($cell) ?></td><?php endforeach; ?></tr>
                                <?php endforeach; ?>
                            </table>
                        </div>
                    <?php elseif ($block['type'] === 'heading'): ?>
                        <h2 class="h6 text-prewrap"><?= e($block['text']) ?></h2>
                    <?php elseif ($block['type'] === 'item'): ?>
                        <p class="file-preview-item text-prewrap"><?= e($block['text']) ?></p>
                    <?php else: ?>
                        <p class="text-prewrap"><?= e($block['text']) ?></p>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php else: ?>
                <?php foreach ($preview['sheets'] as $sheet): ?>
                    <h2 class="h6"><?= e($sheet['name']) ?></h2>
                    <?php if ($sheet['rows'] === []): ?>
                        <p class="small text-body-secondary">This sheet is empty.</p>
                    <?php else: ?>
                        <div class="table-responsive mb-4">
                            <table class="table table-bordered table-sm mb-0">
                                <?php foreach ($sheet['rows'] as $row): ?>
                                    <tr><?php foreach ($row as $cell): ?><td class="text-prewrap"><?= e($cell) ?></td><?php endforeach; ?></tr>
                                <?php endforeach; ?>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
